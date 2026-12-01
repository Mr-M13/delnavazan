<?php
namespace Delnavazan\Platform\Core\Application\Finance\Integrity;

use Delnavazan\Platform\Core\Application\Finance\{FinanceIdempotency,FinanceSupport};

/**
 * Pure, non-mutating statement-issuance gate over recorded reconciliation findings (§10.5, §11.1).
 *
 * A reconciliation run records findings and repairs nothing, so a finding is a debt until an operator
 * resolves it. A *blocking* finding is surfaced as one open `finance_exceptions` row at the finding's
 * recorded location (`reconciliation_finding_open`), and it keeps blocking the Teacher's statements
 * that its own run period covers until that row is resolved through
 * `FinanceReconciliationService::resolveException()`. An informational finding is visibility only and
 * never blocks.
 *
 * The finding rows stay append-only: resolution is proved by the resolution instant, never by
 * rewriting the finding. A resolution only closes the findings detected at or before it, so a later run
 * that re-detects the same difference at the same location re-opens the debt and blocks again.
 */
final class FinanceReconciliationGate {
    /**
     * The one durable reason a blocking reconciliation finding records, and the one code a statement
     * issuance refuses with while that debt is unresolved.
     */
    public const REASON='reconciliation_finding_open';

    /**
     * The declared location of one finding — the exact scope its resolution converges on.
     *
     * Only these four selectors are projected, and each is normalised to an integer or `null`, so the
     * fingerprint of a stored row and of the array a run just detected are the same digest.
     *
     * @param array<string,mixed>|object $finding
     * @return array<string,int|null>
     */
    public static function scope(array|object $finding):array{
        $read=static function(string $key)use($finding):?int{
            $value=is_array($finding)?($finding[$key]??null):($finding->{$key}??null);
            return $value===null?null:(int)$value;
        };
        return array(
            'teacher_id'=>$read('teacher_id'),'lesson_id'=>$read('lesson_id'),
            'statement_id'=>$read('statement_id'),'snapshot_id'=>$read('snapshot_id'),
        );
    }

    /** The resolution fingerprint of one finding location. */
    public static function fingerprint(array|object $finding):string{
        return FinanceIdempotency::fingerprint(self::REASON,self::scope($finding));
    }

    /** The bounded, amount-free summary of the debt one finding records. */
    public static function summary(array|object $finding):string{
        $read=static function(string $key)use($finding):?int{
            $value=is_array($finding)?($finding[$key]??null):($finding->{$key}??null);
            return $value===null?null:(int)$value;
        };
        $code=(string)(is_array($finding)?($finding['finding_code']??''):($finding->finding_code??''));
        $scope=self::scope($finding);
        $subject=$scope['lesson_id']!==null?'Lesson #'.$scope['lesson_id']
            :($scope['statement_id']!==null?'Statement #'.$scope['statement_id']
            :($scope['teacher_id']!==null?'Teacher #'.$scope['teacher_id']:'finance'));
        return FinanceSupport::summary($code===''?self::REASON:$code,$subject);
    }

    /**
     * The findings that still block an issuance.
     *
     * A finding blocks when it is `blocking` and its location carries no resolution recorded at or after
     * the finding's own detection instant. Informational findings — and blocking findings whose location
     * was resolved after they were detected — never block.
     *
     * @param array<int,array<string,mixed>|object> $findings
     * @param array<string,string>                  $resolvedAt fingerprint => latest resolution instant
     * @return array<int,array<string,mixed>|object>
     */
    public static function openBlocking(array $findings,array $resolvedAt):array{
        $open=array();
        foreach($findings as $finding){
            $severity=(string)(is_array($finding)?($finding['severity']??''):($finding->severity??''));
            if($severity!=='blocking')continue;
            $detected=(string)(is_array($finding)?($finding['detected_at']??''):($finding->detected_at??''));
            if($detected===''){$open[]=$finding;continue;}
            $fingerprint=self::fingerprint($finding);
            if(isset($resolvedAt[$fingerprint])&&(string)$resolvedAt[$fingerprint]>=$detected)continue;
            $open[]=$finding;
        }
        return $open;
    }
}
