<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

/**
 * Canonical Drive/Mbox naming for processed lesson recordings: Instrument – Term – Lesson.
 */
final class MeetRecordingNamingRule {
    public const SEPARATOR=' – ';
    public const MAX_TITLE_LENGTH=180;

    public static function title(string $instrumentName,int $termNumber,int $lessonNumber):string{
        $instrument=self::sanitizeInstrument($instrumentName);
        if($instrument==='')throw new \InvalidArgumentException('recording_instrument_missing');
        if($termNumber<1||$lessonNumber<1)throw new \InvalidArgumentException('recording_lesson_number_missing');
        $value=$instrument.self::SEPARATOR.$termNumber.self::SEPARATOR.$lessonNumber;
        if(function_exists('mb_substr'))$value=mb_substr($value,0,self::MAX_TITLE_LENGTH,'UTF-8');
        else $value=substr($value,0,self::MAX_TITLE_LENGTH);
        return $value;
    }

    public static function fileName(string $instrumentName,int $termNumber,int $lessonNumber):string{
        return self::title($instrumentName,$termNumber,$lessonNumber).'.mp4';
    }

    public static function sanitizeInstrument(string $instrumentName):string{
        $value=trim($instrumentName);
        if($value==='')return '';
        $value=preg_replace('/[\x00-\x1F\x7F]+/u',' ',$value)??'';
        $value=preg_replace('/[\/\\\\:*?"<>|]+/u','-',$value)??'';
        $value=preg_replace('/\s+/u',' ',$value)??'';
        return trim($value," \t\n\r\0\x0B.-");
    }

    /** Safe folder segment used under the Mbox instrument folder. */
    public static function slug(string $value):string{
        $value=self::sanitizeInstrument($value);
        $ascii=$value;
        if(function_exists('iconv')){
            $converted=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);
            if(is_string($converted)&&$converted!=='')$ascii=$converted;
        }
        $slug=strtolower(trim(preg_replace('/[^A-Za-z0-9]+/','-',$ascii)??'','-'));
        if($slug===''||strlen($slug)>80)$slug='instrument-'.substr(hash('sha256',$value),0,12);
        return $slug;
    }

    /** @param object|array<string,mixed> $context */
    public static function contextTitle(object|array $context):string{
        $get=static function(string $key)use($context):mixed{
            if(is_array($context))return $context[$key]??null;
            return $context->{$key}??null;
        };
        $instrument=trim((string)($get('instrument_name_fa')??''));
        if($instrument==='')$instrument=trim((string)($get('instrument_name_en')??''));
        $term=(int)($get('term_sequence_number')??0);
        $lesson=(int)($get('lesson_sequence_number')??0);
        return self::title($instrument,$term,$lesson);
    }
}
