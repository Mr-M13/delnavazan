<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

/**
 * Controlled vocabulary for the Delnavazan-owned Google Workspace classroom.
 *
 * One organizer account (classroom@delnavazan.com) owns every lesson space. Teachers are external
 * co-hosts and never authorize Delnavazan against their personal Google account. This class is
 * pure: it performs no I/O, stores nothing and never renders a credential.
 */
final class GoogleWorkspaceClassroomRule {
    public const PROVIDER_CODE='google_meet_workspace';
    public const CONNECTION_STATES=array('disconnected','authorizing','connected','refresh_failed','revoking','revoke_failed','revoked');
    public const CLASSROOM_STATES=array('provisioning','ready','rescheduled','blocked','cancelled','failed','retired');
    public const RECORDING_STATES=array('STARTED','ENDED','FILE_GENERATED');
    public const OPERATIONS=array('create','update','cancel','replace_teacher','sync_recording','cancel_recording');
    public const MAX_ATTEMPTS=8;

    /**
     * Least-privilege OAuth grant for the organizer account.
     *
     * - calendar.events: create/update the lesson event and its conferenceData.
     * - meetings.space.created: create/read app-owned spaces and assign co-host members only on
     *   those app-created spaces. It does not grant member management on Calendar-created spaces.
     * - meetings.space.settings: patch access/recording configuration on the created space.
     * - meetings.space.readonly: read conference records, participants and recordings.
     * - drive: verify, rename and retain recordings, archive them to Mbox, and remove the original
     *   only after verified archive integrity. The organizer account owns every recording.
     * - openid email: verify that the authorized account is exactly the configured organizer.
     *
     * `drive` is required for the retention pipeline (rename, delete after verified Mbox archive).
     * Workspace sharing policy must still prevent public Drive links; the platform verifies and alerts
     * on sharing and never widens access.
     */
    public const SCOPES=array(
        'https://www.googleapis.com/auth/calendar.events',
        'https://www.googleapis.com/auth/meetings.space.created',
        'https://www.googleapis.com/auth/meetings.space.settings',
        'https://www.googleapis.com/auth/meetings.space.readonly',
        'https://www.googleapis.com/auth/drive',
        'openid',
        'email',
    );
    public const SCOPE_SNAPSHOT='https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/meetings.space.created https://www.googleapis.com/auth/meetings.space.settings https://www.googleapis.com/auth/meetings.space.readonly https://www.googleapis.com/auth/drive openid email';

    /**
     * Google normalises OpenID Connect shorthand scopes when it returns the grant.
     *
     * The authorization response and token response can contain the canonical userinfo URL in
     * addition to (or instead of) the shorthand requested in the `scope` parameter. Google's
     * OpenID Connect documentation shows `scope=openid email
     * https://www.googleapis.com/auth/userinfo.email` for a request that only asked for
     * `openid email`. Both spellings denote the same permission, so they are canonicalised
     * before the exact set comparison. `openid` has no full-URL equivalent and stays literal.
     *
     * @var array<string,string>
     */
    private const SCOPE_EQUIVALENTS=array(
        'email'=>'https://www.googleapis.com/auth/userinfo.email',
        'profile'=>'https://www.googleapis.com/auth/userinfo.profile',
    );

    public const ORGANIZER_EMAIL_DEFAULT='classroom@delnavazan.com';
    public const ORGANIZER_BINDING_PREFIX='meet-organizer-authority:';
    public const ORGANIZER_BINDING_PATTERN='/^meet-organizer-authority:[A-Za-z0-9]{26}:[a-f0-9]{64}$/D';
    public const ORGANIZER_SPACE_OWNERSHIP_UNVERIFIED='organizer_space_ownership_unverified';
    public const ORGANIZER_MANUAL_REVIEW_GUIDANCE='Existing join access is preserved. Automatic Meet attribution is deferred because organizer-space ownership is not verified; confirm attendance manually from the class or adjudicate it in Attendance review.';
    public const CONSENT_VERSION='google_workspace_classroom_v1';
    public const CALENDAR_ORIGIN='https://www.googleapis.com';
    public const MEET_ORIGIN='https://meet.googleapis.com';
    public const DRIVE_ORIGIN='https://www.googleapis.com';
    public const CALENDAR_SCOPE_SET='https://www.googleapis.com/auth/calendar.events';

    public static function organizerEmail():string {
        $configured=defined('DZN_MEET_ORGANIZER_EMAIL')?trim((string)constant('DZN_MEET_ORGANIZER_EMAIL')):'';
        if($configured===''){$env=getenv('DZN_MEET_ORGANIZER_EMAIL');if(is_string($env))$configured=trim($env);}
        return $configured!==''?$configured:self::ORGANIZER_EMAIL_DEFAULT;
    }

    /** Canonical non-secret organizer connection binding reference for one verified connection. */
    public static function organizerBindingReference(string $connectionUid,string $connectionIdentityDigest):string {
        if(preg_match('/^[A-Za-z0-9]{26}$/D',$connectionUid)!==1||preg_match('/^[a-f0-9]{64}$/D',$connectionIdentityDigest)!==1){
            throw new \InvalidArgumentException('meet_organizer_identity_invalid');
        }
        return self::ORGANIZER_BINDING_PREFIX.$connectionUid.':'.$connectionIdentityDigest;
    }

    /** Binding reference for the connection used by one successful provider request, or null. */
    public static function organizerBindingReferenceFromConnection(object $connection):?string {
        if((string)($connection->identity_state??'')!=='verified')return null;
        try{return self::organizerBindingReference((string)($connection->uid??''),(string)($connection->identity_digest??''));}
        catch(\Throwable){return null;}
    }

    public static function validOrganizerBindingReference(string $binding):bool {
        return preg_match(self::ORGANIZER_BINDING_PATTERN,$binding)===1;
    }

    public static function scopeSnapshot():string {
        return self::SCOPE_SNAPSHOT;
    }

    /**
     * Exact canonical scope-set comparison; any missing or extra grant requires new consent.
     *
     * Google may return the shorthand `email` scope and/or its full
     * `https://www.googleapis.com/auth/userinfo.email` equivalent, so both spellings are
     * canonicalised first. Every other permission must match exactly: a missing API scope fails
     * closed, and an unexpected grant (for example `profile`, full Drive or full Calendar) also
     * fails closed rather than being silently tolerated.
     */
    public static function scopeSetMatches(string $granted):bool {
        $diagnostics=self::scopeDiagnostics($granted);
        return $diagnostics['requested']!==array()
            &&$diagnostics['missing']===array()
            &&$diagnostics['unexpected']===array();
    }

    /**
     * Secret-free comparison evidence for logs and tests.
     *
     * @return array{requested:array<int,string>,granted:array<int,string>,missing:array<int,string>,unexpected:array<int,string>}
     */
    public static function scopeDiagnostics(string $granted):array {
        $requested=self::scopeList(self::SCOPE_SNAPSHOT);
        $provided=self::scopeList($granted);
        return array(
            'requested'=>$requested,
            'granted'=>$provided,
            'missing'=>array_values(array_diff($requested,$provided)),
            'unexpected'=>array_values(array_diff($provided,$requested)),
        );
    }

    public static function normaliseScopes(string $scopes):string {
        return implode(' ',self::scopeList($scopes));
    }

    /** @return array<int,string> */
    private static function scopeList(string $scopes):array {
        $parts=preg_split('/\s+/',trim($scopes))?:array();
        $canonical=array();
        foreach($parts as $scope){
            $scope=trim($scope);
            if($scope==='')continue;
            // Google may echo both spellings. Canonicalising and de-duplicating them preserves
            // strict set equality without granting any additional permission.
            $scope=self::SCOPE_EQUIVALENTS[$scope]??$scope;
            $canonical[$scope]=true;
        }
        $canonical=array_keys($canonical);
        sort($canonical,SORT_STRING);
        return array_values($canonical);
    }

    public static function connectionState(string $state):string {
        $state=strtolower(trim($state));
        if(!in_array($state,self::CONNECTION_STATES,true))throw new \InvalidArgumentException('meet_connection_state_invalid');
        return $state;
    }

    public static function classroomState(string $state):string {
        $state=strtolower(trim($state));
        if(!in_array($state,self::CLASSROOM_STATES,true))throw new \InvalidArgumentException('meet_classroom_state_invalid');
        return $state;
    }

    public static function utc(mixed $value):bool {
        return is_string($value)&&(bool)preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value)&&false!==strtotime($value.' UTC');
    }

    public static function rfc3339(string $utc):string {
        if(!self::utc($utc))throw new \InvalidArgumentException('meet_utc_instant_required');
        return str_replace(' ','T',substr($utc,0,19)).'Z';
    }

    /** UTC database shape from a Google RFC3339 timestamp. */
    public static function fromRfc3339(?string $value):?string {
        $value=trim((string)$value);
        if($value==='')return null;
        $timestamp=strtotime($value);
        return $timestamp===false?null:gmdate('Y-m-d H:i:s',$timestamp);
    }

    /** A deterministic Calendar event id for one canonical occurrence. */
    public static function eventId(string $identity):string {
        return substr(hash('sha256','dzn-meet-classroom:'.$identity),0,32);
    }

    /** Deterministic idempotency digest for a classroom command. */
    public static function commandDigest(string $identity,string $operation):string {
        if(!in_array($operation,self::OPERATIONS,true))throw new \InvalidArgumentException('meet_operation_invalid');
        return hash('sha256','dzn-meet-command:'.$operation.':'.$identity);
    }

    public static function validEmail(mixed $value):bool {
        $value=strtolower(trim((string)$value));
        if($value===''||strlen($value)>254)return false;
        return function_exists('is_email')?is_email($value):(filter_var($value,FILTER_VALIDATE_EMAIL)!==false);
    }

    public static function email(mixed $value):string {
        $value=strtolower(trim((string)$value));
        if(!self::validEmail($value))throw new \InvalidArgumentException('meet_participant_email_required');
        return $value;
    }

    /** Join links are accepted only from meet.google.com and never carry credentials. */
    public static function meetUri(mixed $value):string {
        $uri=trim((string)$value);
        if($uri===''||strlen($uri)>2048)throw new \InvalidArgumentException('meet_join_uri_untrusted');
        $parts=parse_url($uri);
        if(!is_array($parts)
            ||strtolower((string)($parts['scheme']??''))!=='https'
            ||strtolower((string)($parts['host']??''))!=='meet.google.com'
            ||isset($parts['user'])||isset($parts['pass'])
            ||trim((string)($parts['path']??''),'/')==='')throw new \InvalidArgumentException('meet_join_uri_untrusted');
        return $uri;
    }

    public static function meetingCode(string $meetUri):string {
        $uri=self::meetUri($meetUri);
        $path=trim((string)parse_url($uri,PHP_URL_PATH),'/');
        if(!preg_match('/^[a-z]{3}-[a-z]{4}-[a-z]{3}$/D',$path))throw new \InvalidArgumentException('meet_meeting_code_untrusted');
        return $path;
    }

    /** A Google Meet space resource name, as returned by the Meet API. */
    public static function spaceName(mixed $value):string {
        $name=trim((string)$value);
        if(!preg_match('/^spaces\/[A-Za-z0-9_-]{3,128}$/D',$name))throw new \InvalidArgumentException('meet_space_name_invalid');
        return $name;
    }

    public static function conferenceRecordName(mixed $value):string {
        $name=trim((string)$value);
        if(!preg_match('/^conferenceRecords\/[A-Za-z0-9_-]{3,160}$/D',$name))throw new \InvalidArgumentException('meet_conference_record_invalid');
        return $name;
    }

    public static function recordingName(mixed $value):string {
        $name=trim((string)$value);
        if(!preg_match('/^conferenceRecords\/[A-Za-z0-9_-]{3,160}\/recordings\/[A-Za-z0-9_-]{3,160}$/D',$name))throw new \InvalidArgumentException('meet_recording_name_invalid');
        return $name;
    }

    /** Google Drive file ids are opaque; only a bounded character set is accepted. */
    public static function driveFileId(mixed $value):string {
        $id=trim((string)$value);
        if(!preg_match('/^[A-Za-z0-9_-]{10,200}$/D',$id))throw new \InvalidArgumentException('meet_drive_file_id_invalid');
        return $id;
    }

    /** Access types we are willing to configure: OPEN is required when the organizer is absent. */
    public static function accessType():string {
        $configured=defined('DZN_MEET_ACCESS_TYPE')?strtoupper(trim((string)constant('DZN_MEET_ACCESS_TYPE'))):'OPEN';
        return in_array($configured,array('OPEN','TRUSTED','RESTRICTED'),true)?$configured:'OPEN';
    }

    /**
     * The space's moderation policy.
     *
     * Moderation ON holds every participant who is not a space co-host in a waiting room until
     * somebody admits them. The Meet link is reachable only through the authenticated portal now, so
     * the link itself is the boundary and a waiting room mostly strands a class whose co-host has not
     * joined yet. Moderation is therefore OFF unless the operator pins it back with
     * `define('DZN_MEET_SPACE_MODERATION', 'ON')`.
     */
    public static function moderation():string {
        $configured=defined('DZN_MEET_SPACE_MODERATION')?strtoupper(trim((string)constant('DZN_MEET_SPACE_MODERATION'))):'OFF';
        return in_array($configured,array('ON','OFF'),true)?$configured:'OFF';
    }

    /**
     * The space's entry point access.
     *
     * `ALL` lets anybody holding the link reach the call. A narrower value can leave an external
     * participant at the door until a host admits them, which is exactly what stranded a class when
     * the organizer companion was not in the room, so `ALL` is the default and an operator has to
     * pin a narrower policy deliberately.
     */
    public static function entryPointAccess():string {
        $configured=defined('DZN_MEET_ENTRY_POINT_ACCESS')?strtoupper(trim((string)constant('DZN_MEET_ENTRY_POINT_ACCESS'))):'ALL';
        return in_array($configured,array('ALL','CREATOR_ORGANIZATION_ONLY'),true)?$configured:'ALL';
    }
}
