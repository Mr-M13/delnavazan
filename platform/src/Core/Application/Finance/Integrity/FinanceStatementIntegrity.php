<?php
namespace Delnavazan\Platform\Core\Application\Finance\Integrity;

use Delnavazan\Platform\Core\Application\Finance\{FinanceRule,FinanceSupport};
use Delnavazan\Platform\Core\Infrastructure\Repository\{FinancePayabilityRepository,FinanceSnapshotRepository,FinanceStatementRepository};

/**
 * Pure, non-mutating proof of a statement's recorded totals, its line set, its owner and its derivation (§10.3).
 *
 * `assertTotals()` recomputes every total and the `derivation_digest` from the stored lines and compares
 * them exactly with the recorded values. Any inequality fails closed with `statement_totals_mismatch`,
 * `statement_derivation_mismatch` or `statement_owner_mismatch`; it never adjusts a total, never re-sums
 * into the record and never silently drops a line.
 *
 * The derivation digest is versioned by the statement's own recorded `rule_version`: a v2 statement binds
 * its owner, timezone representation and every line's owner, while a v1 row recorded before that binding
 * still re-proves itself under the v1 field set. Existing statements are never invalidated or rewritten.
 */
final class FinanceStatementIntegrity {
    public static function lineDigest(object $line):string{
        // Capture builds the line digest from typed values; a stored row returns strings. Normalise
        // the integer fields so a recorded line can be re-proved from its own storage.
        $integerFields=array('lesson_id','snapshot_id','snapshot_correction_id','payability_evaluation_id','rate_id','rate_version','line_amount_minor');
        $values=array();
        foreach(FinanceRule::STATEMENT_LINE_DIGEST_FIELDS as $field){
            $value=$line->{$field}??null;
            if($value!==null&&in_array($field,$integerFields,true))$value=(int)$value;
            $values[$field]=$value;
        }
        return FinanceSupport::digest(FinanceRule::STATEMENT_LINE_DIGEST_FIELDS,$values);
    }
    /**
     * The digest version a recorded statement re-proves itself under.
     *
     * `null` means the recorded `rule_version` is not a declared statement version, so the row can never
     * be re-proved and `assertTotals()` refuses it instead of guessing a formula.
     */
    public static function derivationVersion(object $statement):?string{
        $rule=(string)($statement->rule_version??'');
        if($rule===FinanceRule::STATEMENT_RULE_VERSION)return 'v2';
        if($rule===FinanceRule::STATEMENT_LEGACY_RULE_VERSION)return 'v1';
        return null;
    }
    /**
     * §10.2 (v2): the digest over the recorded owner, period, currency, timezone representation and
     * ordered lines, with every line's own owner bound in.
     */
    public static function derivationDigest(object $statement,array $lines):string{
        $ordered=array();
        foreach($lines as $line)$ordered[]=array('line_sequence'=>(int)$line->line_sequence,'lesson_id'=>(int)$line->lesson_id,'teacher_id'=>(int)$line->teacher_id,'line_digest'=>(string)$line->derivation_digest);
        return FinanceSupport::digest(FinanceRule::STATEMENT_DIGEST_FIELDS,array(
            'teacher_id'=>(int)$statement->teacher_id,
            'period_start_utc'=>(string)$statement->period_start_utc,'period_end_utc'=>(string)$statement->period_end_utc,
            'period_timezone'=>$statement->period_timezone===null?null:(string)$statement->period_timezone,
            'period_label'=>$statement->period_label===null?null:(string)$statement->period_label,
            'currency'=>(string)$statement->currency,'statement_version'=>(int)$statement->statement_version,
            'rule_version'=>(string)$statement->rule_version,'line_count'=>(int)$statement->total_line_count,
            'payable_amount_minor'=>(int)$statement->payable_amount_minor,'excluded_archived_count'=>(int)$statement->excluded_archived_count,
            'lines'=>$ordered,
        ));
    }
    /**
     * The v1 digest, kept only so a statement recorded under `finance_statement_v1` still re-proves from
     * its own storage. It is never written by a new draft.
     */
    public static function legacyDerivationDigest(object $statement,array $lines):string{
        $ordered=array();
        foreach($lines as $line)$ordered[]=array('line_sequence'=>(int)$line->line_sequence,'lesson_id'=>(int)$line->lesson_id,'line_digest'=>(string)$line->derivation_digest);
        return FinanceSupport::digest(FinanceRule::STATEMENT_LEGACY_DIGEST_FIELDS,array(
            'period_start_utc'=>(string)$statement->period_start_utc,'period_end_utc'=>(string)$statement->period_end_utc,
            'currency'=>(string)$statement->currency,'statement_version'=>(int)$statement->statement_version,
            'rule_version'=>(string)$statement->rule_version,'line_count'=>(int)$statement->total_line_count,
            'payable_amount_minor'=>(int)$statement->payable_amount_minor,'excluded_archived_count'=>(int)$statement->excluded_archived_count,
            'lines'=>$ordered,
        ));
    }
    /** The digest the recorded statement must reproduce under its own declared rule version, or `null`. */
    public static function recordedDerivationDigest(object $statement,array $lines):?string{
        return match(self::derivationVersion($statement)){
            'v2'=>self::derivationDigest($statement,$lines),
            'v1'=>self::legacyDerivationDigest($statement,$lines),
            default=>null,
        };
    }
    /** Whether the recorded `derivation_digest` reproduces under the statement's own declared version. */
    public static function derivationMatches(object $statement,array $lines):bool{
        $expected=self::recordedDerivationDigest($statement,$lines);
        return $expected!==null&&hash_equals((string)$statement->derivation_digest,$expected);
    }
    /**
     * Identity-only ownership diagnosis: which recorded lines name a Teacher other than the statement's
     * own. It reads no amount, no rate and no lesson label, so an administrator can see the conflict
     * without exposing compensation.
     *
     * @param iterable<object> $lines
     * @return array{mismatched:bool,statement_teacher_id:int,line_sequences:list<int>,line_teacher_ids:list<int>}
     */
    public static function ownershipDiagnostic(object $statement,iterable $lines):array{
        $owner=(int)$statement->teacher_id;$sequences=array();$teachers=array();
        foreach($lines as $line){
            if((int)$line->teacher_id===$owner)continue;
            $sequences[]=(int)$line->line_sequence;$teachers[]=(int)$line->teacher_id;
        }
        return array('mismatched'=>$sequences!==array(),'statement_teacher_id'=>$owner,'line_sequences'=>$sequences,'line_teacher_ids'=>$teachers);
    }
    /**
     * Recompute the recorded totals and digest, compare exactly, prove that every line belongs to the
     * statement's own Teacher, and prove every line against its own snapshot, payability evaluation and
     * currency.
     *
     * @return array<string,int|string> the recomputed totals
     */
    public static function assertTotals(int $statementId,?FinanceStatementRepository $statements=null,?FinanceSnapshotRepository $snapshots=null,?FinancePayabilityRepository $evaluations=null):array{
        $statements??=new FinanceStatementRepository();
        $snapshots??=new FinanceSnapshotRepository();
        $evaluations??=new FinancePayabilityRepository();
        $statement=$statements->byId($statementId);
        if(!$statement)throw new \InvalidArgumentException('finance_statement_not_found');
        if(!FinanceRule::member((string)$statement->state,FinanceRule::STATEMENT_STATES))throw new \RuntimeException('statement_state_transition_conflict');
        if((string)$statement->state==='issued'&&($statement->issued_at===null||$statement->issued_by===null))throw new \RuntimeException('statement_derivation_mismatch');
        if(in_array((string)$statement->state,array('draft','withdrawn'),true)&&($statement->issued_at!==null||$statement->issued_by!==null))throw new \RuntimeException('statement_derivation_mismatch');
        $lines=$statements->lines($statementId);
        $statementTeacherId=(int)$statement->teacher_id;
        $total=0;$payable=0;$nonPayable=0;$pending=0;$amount=0;$currencies=array();
        foreach($lines as $line){
            // §10.2: a statement's lines belong to the statement's own Teacher. A line naming another
            // Teacher is a recorded ownership conflict and is refused before any total is computed, so a
            // tampered statement can never carry — or later expose — another Teacher's line.
            if((int)$line->teacher_id!==$statementTeacherId)throw new \RuntimeException('statement_owner_mismatch');
            $total++;
            $disposition=(string)$line->disposition;
            if(!FinanceRule::member($disposition,FinanceRule::DISPOSITIONS))throw new \RuntimeException('statement_derivation_mismatch');
            $lineAmount=(int)$line->line_amount_minor;
            if($disposition==='payable'){$payable++;$amount+=$lineAmount;}
            elseif($disposition==='non_payable'){$nonPayable++;if($lineAmount!==0)throw new \RuntimeException('statement_totals_mismatch');}
            else{$pending++;if($lineAmount!==0)throw new \RuntimeException('statement_totals_mismatch');}
            $currencies[(string)$line->currency]=true;
            $snapshot=$snapshots->byId((int)$line->snapshot_id);
            if(!$snapshot||(int)$snapshot->lesson_id!==(int)$line->lesson_id||(int)$snapshot->teacher_id!==(int)$line->teacher_id)throw new \RuntimeException('statement_derivation_mismatch');
            $evaluation=$evaluations->evaluationById((int)$line->payability_evaluation_id);
            if(!$evaluation||(int)$evaluation->lesson_id!==(int)$line->lesson_id||(int)$evaluation->snapshot_id!==(int)$line->snapshot_id)throw new \RuntimeException('statement_derivation_mismatch');
            if((string)$evaluation->disposition!==$disposition)throw new \RuntimeException('statement_derivation_mismatch');
            if($line->snapshot_correction_id!==null){$correction=$snapshots->correctionById((int)$line->snapshot_correction_id);if(!$correction||(int)$correction->snapshot_id!==(int)$snapshot->id)throw new \RuntimeException('statement_derivation_mismatch');}
            if(!hash_equals((string)$line->derivation_digest,self::lineDigest($line)))throw new \RuntimeException('statement_derivation_mismatch');
        }
        if(count($currencies)>1)throw new \RuntimeException('currency_mismatch_for_statement');
        if($currencies!==array()&&!isset($currencies[(string)$statement->currency]))throw new \RuntimeException('currency_mismatch_for_statement');
        // §10.5 rule 5: an issued, paid or reversed statement can never carry a pending line.
        if(in_array((string)$statement->state,array('issued','paid','reversed'),true)&&(int)$statement->pending_line_count>0)throw new \RuntimeException('statement_derivation_mismatch');
        $recomputed=array('total_line_count'=>$total,'payable_line_count'=>$payable,'payable_amount_minor'=>$amount,'non_payable_line_count'=>$nonPayable,'pending_line_count'=>$pending);
        foreach($recomputed as $key=>$value)if((int)$statement->{$key}!==(int)$value)throw new \RuntimeException('statement_totals_mismatch');
        if(!self::derivationMatches($statement,$lines))throw new \RuntimeException('statement_derivation_mismatch');
        return $recomputed;
    }
    /** §10.1: the all-or-nothing timezone triple, proved exactly as the read model requires. */
    public static function assertTimezoneTriple(object $statement):string{
        $zone=$statement->period_timezone;$label=$statement->period_label;$version=$statement->timezone_policy_version;
        $set=array($zone!==null,$label!==null,$version!==null);
        if(count(array_unique($set))!==1)throw new \RuntimeException('statement_timezone_representation_invalid');
        if($zone===null)return 'unset';
        if(!FinanceRule::timezone((string)$zone)||(int)$version<1)throw new \RuntimeException('statement_timezone_representation_invalid');
        return 'recorded';
    }

    /**
     * FIN-014: prove the statement's appended settlement ledger and its immutable version lineage.
     *
     * @return array<string,int> the current balances derived from the recorded events
     */
    public static function assertLifecycle(int $statementId,?FinanceStatementRepository $statements=null):array{
        $statements??=new FinanceStatementRepository();
        $statement=$statements->byId($statementId);
        if(!$statement)throw new \InvalidArgumentException('finance_statement_not_found');
        $events=$statements->events($statementId);
        $balances=FinanceStatementLedger::assertEvents($statement,$events);
        $versions=$statements->versions($statementId);
        if((string)$statement->state!=='draft'||$statement->issued_at!==null){
            if($versions===array()&&in_array((string)$statement->state,array('issued','paid','reversed','superseded'),true))throw new \RuntimeException('statement_derivation_mismatch');
        }
        if($versions!==array()){
            $expected=1;$previousId=null;
            foreach($versions as $version){
                if((int)$version->version_number!==$expected)throw new \RuntimeException('statement_derivation_mismatch');
                $row=get_object_vars($version);
                if(!FinanceStatementLedger::versionDigestMatches($row))throw new \RuntimeException('statement_derivation_mismatch');
                if((int)$version->statement_id!==$statementId)throw new \RuntimeException('statement_derivation_mismatch');
                if((int)$version->payable_amount_minor!==(int)$statement->payable_amount_minor)throw new \RuntimeException('statement_totals_mismatch');
                if((int)$version->line_count!==(int)$statement->total_line_count||!hash_equals((string)$version->lines_digest,(string)$statement->derivation_digest))throw new \RuntimeException('statement_derivation_mismatch');
                if((int)$version->source_version_id>0){
                    $source=$statements->versionById((int)$version->source_version_id);
                    if(!$source)throw new \RuntimeException('statement_derivation_mismatch');
                    if((int)$source->id!==$previousId&&(int)$source->statement_id===$statementId)throw new \RuntimeException('statement_derivation_mismatch');
                }
                $previousId=(int)$version->id;$expected++;
            }
            $latest=$versions[count($versions)-1];
            if((string)$latest->state!==(string)$statement->state)throw new \RuntimeException('statement_derivation_mismatch');
            foreach(array('adjustments_net_minor','net_paid_minor','effective_payable_minor','outstanding_minor','credit_minor') as $key){
                if((int)$latest->{$key}!==(int)$balances[$key])throw new \RuntimeException('statement_totals_mismatch');
            }
            if((string)$statement->state==='issued'&&$statement->issued_at!==null&&(string)($latest->issued_at??'')!==(string)$statement->issued_at)throw new \RuntimeException('statement_derivation_mismatch');
        }
        return $balances;
    }
}
