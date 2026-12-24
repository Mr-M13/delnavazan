<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

/**
 * Builds deterministic metadata, tags, transcript document and search index text for archive and
 * future processing. It never includes access tokens, email addresses or public share links.
 */
final class MeetRecordingMetadataBuilder {
    public const METADATA_SCHEMA='meet_recording_metadata_v1';
    public const TRANSCRIPT_SCHEMA='meet_recording_transcript_v1';

    /**
     * @param array<string,mixed> $context
     * @param array<string,mixed> $transcript
     * @return array{metadata:array<string,mixed>,tags:array<int,string>,search_index:string,metadata_json:string,metadata_sha256:string}
     */
    public static function build(array $context,array $transcript=array(),?int $now=null):array{
        $instrument=(string)($context['instrument_name']??'');
        $instrumentSlug=(string)($context['instrument_folder']??MeetRecordingNamingRule::slug($instrument));
        $term=(int)($context['term_number']??0);
        $lesson=(int)($context['lesson_number']??0);
        $title=(string)($context['title']??'');
        $durationMs=max(0,(int)($context['duration_ms']??0));
        $short=MeetRecordingRetentionRule::isShort($durationMs);
        $transcriptState=(string)($transcript['state']??'unavailable');
        $researchAllowed=!empty($context['research_allowed']);
        $lessonType=(string)($context['lesson_type']??'');
        $tags=array('meet-recording','instrument:'.$instrumentSlug,'term:'.$term,'lesson:'.$lesson);
        if($lessonType!=='')$tags[]='lesson-type:'.$lessonType;
        $tags[]='duration:'.($short?'short':'standard');
        $tags[]='transcript:'.($transcriptState==='retrieved'?'available':'unavailable');
        $tags[]='research:'.($researchAllowed?'allowed':'not_allowed');
        $metadata=array(
            'schema_version'=>self::METADATA_SCHEMA,
            'recording_uid'=>(string)($context['recording_uid']??''),
            'title'=>$title,
            'file_name'=>(string)($context['file_name']??''),
            'instrument'=>array('id'=>(int)($context['instrument_id']??0),'uid'=>(string)($context['instrument_uid']??''),'name'=>$instrument,'folder'=>$instrumentSlug),
            'term_number'=>$term,
            'lesson_number'=>$lesson,
            'lesson_uid'=>(string)($context['lesson_uid']??''),
            'course_uid'=>(string)($context['course_uid']??''),
            'lesson_type'=>$lessonType,
            'duration_ms'=>$durationMs,
            'short_recording'=>$short,
            'recorded_start_at'=>(string)($context['start_time']??''),
            'recorded_end_at'=>(string)($context['end_time']??''),
            'privacy_state'=>(string)($context['privacy_state']??''),
            'consent'=>array(
                'model'=>(string)($context['consent_model']??'lesson_affirmative_consent_research_opt_in'),
                'eligible'=>!empty($context['consent_eligible']),
                'research_allowed'=>$researchAllowed,
                'snapshot_digest'=>(string)($context['consent_snapshot_digest']??''),
            ),
            'transcript'=>array(
                'state'=>$transcriptState,
                'name'=>(string)($transcript['name']??''),
                'entry_count'=>(int)($transcript['entry_count']??0),
                'languages'=>is_array($transcript['languages']??null)?array_values($transcript['languages']):array(),
                'sha256'=>(string)($transcript['sha256']??''),
            ),
            'tags'=>$tags,
            'generated_at'=>gmdate('Y-m-d H:i:s',$now??time()),
        );
        $indexParts=array($title,$instrument,'term '.$term,'lesson '.$lesson,$lessonType,implode(' ',$tags));
        if(isset($transcript['plain_text'])&&is_string($transcript['plain_text']))$indexParts[]=$transcript['plain_text'];
        $searchIndex=trim(preg_replace('/\s+/u',' ',implode(' ',$indexParts))??'');
        $json=self::json($metadata);
        return array(
            'metadata'=>$metadata,
            'tags'=>$tags,
            'search_index'=>$searchIndex,
            'metadata_json'=>$json,
            'metadata_sha256'=>hash('sha256',$json),
        );
    }

    /**
     * Normalise Meet transcriptEntries into an internal transcript document.
     *
     * @param list<array<string,mixed>> $entries
     * @return array<string,mixed>
     */
    public static function transcriptDocument(string $transcriptName,array $entries,string $state='FILE_GENERATED'):array{
        $normalised=array();
        $languages=array();
        $lines=array();
        foreach($entries as $entry){
            if(!is_array($entry))continue;
            $text=trim((string)($entry['text']??''));
            if($text==='')continue;
            $language=trim((string)($entry['languageCode']??''));
            if($language!=='')$languages[$language]=true;
            $row=array(
                'participant'=>(string)($entry['participant']??''),
                'text'=>$text,
                'language_code'=>$language,
                'start_time'=>(string)($entry['startTime']??''),
                'end_time'=>(string)($entry['endTime']??''),
            );
            $normalised[]=$row;
            $prefix=$row['start_time']!==''?'['.$row['start_time'].'] ':'';
            $lines[]=$prefix.$row['participant'].': '.$text;
        }
        $plain=implode("\n",$lines);
        $doc=array(
            'schema_version'=>self::TRANSCRIPT_SCHEMA,
            'transcript_name'=>$transcriptName,
            'state'=>$state,
            'entry_count'=>count($normalised),
            'languages'=>array_keys($languages),
            'entries'=>$normalised,
            'plain_text'=>$plain,
        );
        $json=self::json($doc);
        $doc['sha256']=hash('sha256',$json);
        $doc['json']=$json;
        return $doc;
    }

    public static function json(array $data):string{
        $encoded=function_exists('wp_json_encode')
            ?wp_json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)
            :json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        return is_string($encoded)?$encoded:'{}';
    }
}
