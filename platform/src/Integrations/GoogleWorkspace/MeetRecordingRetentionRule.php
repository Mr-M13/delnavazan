<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

/**
 * Pure retention policy for Google Meet recordings.
 *
 * Short recordings are removed from Drive only after their duration, visibility and integrity have
 * been verified. Processed recordings leave Drive only after a verified Mbox confirmation proves
 * the destination copy has the exact same byte length and SHA-256 as the source.
 */
final class MeetRecordingRetentionRule {
    public const SHORT_MAX_SECONDS=300;
    public const SHORT_MAX_MS=300000;
    public const TRANSCRIPT_GRACE_SECONDS=86400;
    public const MAX_ATTEMPTS=8;
    public const BACKOFF_BASE_SECONDS=300;
    public const BACKOFF_MAX_SECONDS=21600;

    public static function isShort(?int $durationMs):bool{
        return $durationMs!==null&&$durationMs>0&&$durationMs<self::SHORT_MAX_MS;
    }

    /**
     * Prefer Drive's media duration when present; otherwise use the Meet artifact start/end.
     * Unknown or non-positive durations return null and are never treated as short.
     */
    public static function durationMs(?string $startTime,?string $endTime,array $drive=array()):?int{
        $media=$drive['videoMediaMetadata']??null;
        if(is_array($media)){
            $value=$media['durationMillis']??null;
            if(is_numeric($value)&&(int)$value>0)return (int)$value;
        }
        $start=trim((string)($startTime??''));
        $end=trim((string)($endTime??''));
        if($start===''||$end==='')return null;
        $startTs=strtotime($start.' UTC');
        $endTs=strtotime($end.' UTC');
        if($startTs===false||$endTs===false||$endTs<=$startTs)return null;
        return ($endTs-$startTs)*1000;
    }

    /**
     * Gate for removing a short Meet recording directly from Drive.
     *
     * @return array{allowed:bool,reason:string}
     */
    public static function shortDeletionDecision(array $context):array{
        $state=(string)($context['state']??'');
        if(!in_array($state,array('ENDED','FILE_GENERATED'),true))return self::deny('recording_not_ended');
        $duration=$context['duration_ms']??null;
        if(!is_numeric($duration)||(int)$duration<=0)return self::deny('recording_duration_unknown');
        if(!self::isShort((int)$duration))return self::deny('recording_not_short');
        if((string)($context['privacy_state']??'')!==MeetRecordingPrivacyRule::VERIFIED_PRIVATE)return self::deny('privacy_not_verified');
        if(!empty($context['legal_hold']))return self::deny('legal_hold_active');
        $fileId=trim((string)($context['drive_file_id']??''));
        if($fileId===''||!preg_match('/^[A-Za-z0-9_-]{10,200}$/D',$fileId))return self::deny('drive_file_missing');
        $mime=strtolower(trim((string)($context['mime_type']??'')));
        if($mime!==''&&$mime!=='video/mp4')return self::deny('recording_not_mp4');
        if(isset($context['size'])&&is_numeric($context['size'])&&(int)$context['size']<1)return self::deny('recording_empty');
        $capabilities=is_array($context['capabilities']??null)?$context['capabilities']:array();
        if(array_key_exists('canDelete',$capabilities)&&$capabilities['canDelete']===false)return self::deny('delete_capability_missing');
        $owners=$context['owners']??null;
        if(is_array($owners)&&$owners!==array()){
            $organizer=strtolower(trim((string)($context['organizer_email']??'')));
            $owned=false;
            foreach($owners as $owner){
                $email=is_array($owner)?strtolower(trim((string)($owner['emailAddress']??''))):'';
                if($organizer!==''&&$email===$organizer){$owned=true;break;}
            }
            if(!$owned)return self::deny('owner_not_organizer');
        }
        return array('allowed'=>true,'reason'=>'short_recording_policy');
    }

    /**
     * Gate for removing an original recording after Mbox upload. A matching confirmation plus a
     * fresh destination verification is mandatory; any uncertainty leaves the original untouched.
     *
     * @return array{allowed:bool,reason:string}
     */
    public static function archivedDeletionDecision(array $context):array{
        if((string)($context['privacy_state']??'')!==MeetRecordingPrivacyRule::VERIFIED_PRIVATE)return self::deny('privacy_not_verified');
        if(!empty($context['legal_hold']))return self::deny('legal_hold_active');
        $fileId=trim((string)($context['drive_file_id']??''));
        if($fileId===''||!preg_match('/^[A-Za-z0-9_-]{10,200}$/D',$fileId))return self::deny('drive_file_missing');
        $confirmation=$context['confirmation']??null;
        if(!is_array($confirmation))return self::deny('archive_confirmation_missing');
        $objectKey=trim((string)($confirmation['object_key']??''));
        $sourceSha=strtolower(trim((string)($confirmation['source_sha256']??'')));
        $destinationSha=strtolower(trim((string)($confirmation['destination_sha256']??'')));
        $sourceBytes=(int)($confirmation['source_bytes']??0);
        $destinationBytes=(int)($confirmation['destination_bytes']??0);
        $expectedSha=strtolower(trim((string)($context['source_sha256']??'')));
        $expectedBytes=(int)($context['source_bytes']??0);
        if($objectKey===''||str_contains($objectKey,'..'))return self::deny('archive_object_missing');
        if(!preg_match('/^[a-f0-9]{64}$/D',$sourceSha)||!preg_match('/^[a-f0-9]{64}$/D',$destinationSha))return self::deny('archive_digest_invalid');
        if($sourceBytes<1||$destinationBytes<1)return self::deny('archive_size_invalid');
        if(!hash_equals($sourceSha,$destinationSha)||$sourceBytes!==$destinationBytes)return self::deny('archive_integrity_mismatch');
        if($expectedSha!==''&&(!hash_equals($expectedSha,$sourceSha)||$expectedBytes!==$sourceBytes))return self::deny('archive_confirmation_mismatch');
        if(empty($confirmation['verified_at']))return self::deny('archive_not_verified');
        if(empty($context['destination_verified']))return self::deny('archive_destination_not_verified');
        return array('allowed'=>true,'reason'=>'archive_integrity_verified');
    }

    /** @return array{allowed:bool,reason:string} */
    private static function deny(string $reason):array{
        return array('allowed'=>false,'reason'=>$reason);
    }

    public static function nextAttemptAt(int $attempt,int $now):int{
        $exponent=max(0,min(10,$attempt-1));
        $delay=min(self::BACKOFF_MAX_SECONDS,self::BACKOFF_BASE_SECONDS*(2**$exponent));
        return $now+$delay;
    }

    public static function retryable(int $attempt):bool{
        return $attempt<self::MAX_ATTEMPTS;
    }
}
