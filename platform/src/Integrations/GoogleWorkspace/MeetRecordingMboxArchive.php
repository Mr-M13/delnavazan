<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

/**
 * Local Mbox archive adapter for processed Google Meet recordings.
 *
 * The archive root must exist on a mounted Mbox volume with the identity marker. Every write is
 * confined below meet-recordings/, streamed through a .part file, hashed while writing, fsynced,
 * renamed atomically and verified again before any caller may remove the Drive original.
 */
final class MeetRecordingMboxArchive {
    private string $root;
    private string $marker;

    public function __construct(?string $root=null,?string $marker=null){
        $envRoot=getenv('DZN_MEET_MBOX_ROOT');
        if(!is_string($envRoot)||trim($envRoot)==='')$envRoot=getenv('DZN_ARCHIVE_ROOT');
        $envMarker=getenv('DZN_ARCHIVE_MOUNT_MARKER');
        $this->root=rtrim($root??(is_string($envRoot)&&trim($envRoot)!==''?$envRoot:'/mnt/mbox/DelnavazanRecordings'),'/');
        $this->marker=$marker??(is_string($envMarker)&&trim($envMarker)!==''?$envMarker:'/mnt/mbox/.delnavazan-mount');
    }

    /** @return array{available:bool,node_identity:string,reason:string} */
    public function availability():array{
        if($this->root===''||$this->root==='/'||str_contains($this->root,"\0"))return array('available'=>false,'node_identity'=>'','reason'=>'root_invalid');
        if(!is_dir($this->root)||is_link($this->root))return array('available'=>false,'node_identity'=>'','reason'=>'root_missing');
        if(!is_file($this->marker)||is_link($this->marker))return array('available'=>false,'node_identity'=>'','reason'=>'mount_marker_missing');
        $identity=trim((string)@file_get_contents($this->marker));
        if($identity==='')return array('available'=>false,'node_identity'=>'','reason'=>'mount_identity_missing');
        if(strlen($identity)>191)$identity=substr($identity,0,191);
        return array('available'=>true,'node_identity'=>$identity,'reason'=>'ready');
    }

    public function root():string{return $this->root;}

    public function objectKey(string $instrumentFolder,int $termNumber,int $lessonNumber,string $recordingUid,string $fileName):string{
        $folder=self::safeSegment($instrumentFolder,'instrument');
        $recording=self::safeSegment($recordingUid,'recording');
        $name=self::safeSegment($fileName,'recording.mp4');
        if($termNumber<1||$lessonNumber<1)throw new \InvalidArgumentException('archive_lesson_number_invalid');
        return 'meet-recordings/'.$folder.'/term-'.$termNumber.'/lesson-'.$lessonNumber.'/'.$recording.'/'.$name;
    }

    public function sidecarKey(string $videoKey,string $name):string{
        self::validateRelativeKey($videoKey);
        $base=dirname($videoKey);
        return ($base==='.'?'':$base.'/').self::safeSegment($name,'sidecar.json');
    }

    /**
     * Store the recording and its sidecars, then verify the destination bytes and SHA-256.
     *
     * @param array<string,string> $sidecars file name => contents
     * @param array<string,mixed> $manifestExtra
     * @return array{verified:bool,object_key:string,bytes:int,sha256:string,manifest_key:string,manifest_sha256:string,sidecar_keys:array<string,string>,node_identity:string}
     */
    public function store(string $videoKey,string $sourcePath,string $expectedSha256,int $expectedBytes,array $sidecars,array $manifestExtra=array()):array{
        $state=$this->availability();
        if(!$state['available'])throw new \RuntimeException('mbox_archive_unavailable:'.$state['reason']);
        $expectedSha256=strtolower(trim($expectedSha256));
        if(!preg_match('/^[a-f0-9]{64}$/D',$expectedSha256)||$expectedBytes<1)throw new \InvalidArgumentException('archive_source_integrity_invalid');
        if(!is_file($sourcePath)||is_link($sourcePath))throw new \RuntimeException('archive_source_missing');
        $actualBytes=filesize($sourcePath);
        $actualSha=hash_file('sha256',$sourcePath);
        if($actualBytes!==$expectedBytes||!is_string($actualSha)||!hash_equals($expectedSha256,strtolower($actualSha)))throw new \RuntimeException('archive_source_integrity_mismatch');
        self::validateRelativeKey($videoKey);
        if(!str_starts_with($videoKey,'meet-recordings/'))throw new \InvalidArgumentException('archive_key_outside_instrument_root');
        $destination=$this->absolutePath($videoKey);
        $this->ensureDirectory(dirname($destination));
        $this->installFile($destination,$sourcePath,$expectedBytes,$expectedSha256);
        $sidecarKeys=array();
        $manifestSidecars=array();
        foreach($sidecars as $name=>$contents){
            $name=(string)$name;
            if(!str_ends_with($name,'.json'))$name.='.json';
            $key=$this->sidecarKey($videoKey,$name);
            $path=$this->absolutePath($key);
            $this->ensureDirectory(dirname($path));
            $bytes=strlen($contents);
            $sha=hash('sha256',$contents);
            $this->installContents($path,$contents,$bytes,$sha);
            $sidecarKeys[$name]=$key;
            $manifestSidecars[$name]=array('key'=>$key,'bytes'=>$bytes,'sha256'=>$sha);
        }
        $manifestKey=$this->sidecarKey($videoKey,'manifest.json');
        $manifestPath=$this->absolutePath($manifestKey);
        if(is_file($manifestPath)){
            $existing=json_decode((string)file_get_contents($manifestPath),true);
            if(is_array($existing)&&(int)($existing['bytes']??0)===$expectedBytes&&hash_equals($expectedSha256,(string)($existing['sha256']??''))){
                $this->verifyObject($videoKey,$expectedBytes,$expectedSha256);
                if(isset($existing['sidecars'])&&is_array($existing['sidecars'])&&$this->verifySidecars($existing['sidecars'])){
                    return array(
                        'verified'=>true,'object_key'=>$videoKey,'bytes'=>$expectedBytes,'sha256'=>$expectedSha256,
                        'manifest_key'=>$manifestKey,'manifest_sha256'=>(string)($existing['manifest_sha256']??hash_file('sha256',$manifestPath)),
                        'sidecar_keys'=>$sidecarKeys,'node_identity'=>$state['node_identity'],
                    );
                }
            }
        }
        $manifest=array_merge(array(
            'schema_version'=>'meet_recording_archive_manifest_v1',
            'object_key'=>$videoKey,
            'bytes'=>$expectedBytes,
            'sha256'=>$expectedSha256,
            'sidecars'=>$manifestSidecars,
            'node_identity'=>$state['node_identity'],
            'generated_at'=>gmdate('Y-m-d H:i:s'),
        ),$manifestExtra);
        $manifestJson=MeetRecordingMetadataBuilder::json($manifest);
        $manifestSha=hash('sha256',$manifestJson);
        $this->installContents($manifestPath,$manifestJson,strlen($manifestJson),$manifestSha);
        if(!$this->verifyObject($videoKey,$expectedBytes,$expectedSha256))throw new \RuntimeException('mbox_archive_verify_failed');
        if(!$this->verifySidecars($manifestSidecars))throw new \RuntimeException('mbox_archive_sidecar_verify_failed');
        return array(
            'verified'=>true,'object_key'=>$videoKey,'bytes'=>$expectedBytes,'sha256'=>$expectedSha256,
            'manifest_key'=>$manifestKey,'manifest_sha256'=>$manifestSha,
            'sidecar_keys'=>$sidecarKeys,'node_identity'=>$state['node_identity'],
        );
    }

    public function verifyObject(string $objectKey,int $expectedBytes,string $expectedSha256):bool{
        try{$path=$this->existingPath($objectKey);}catch(\Throwable $error){return false;}
        if($path===null)return false;
        $bytes=filesize($path);
        $sha=hash_file('sha256',$path);
        return $bytes===$expectedBytes&&is_string($sha)&&hash_equals(strtolower($expectedSha256),strtolower($sha));
    }

    /** Absolute path for an already verified archive object, confined under the Mbox root. */
    public function existingPath(string $objectKey):?string{
        self::validateRelativeKey($objectKey);
        $path=$this->root.'/'.$objectKey;
        if(!is_file($path)||is_link($path))return null;
        $real=realpath($path);
        $root=realpath($this->root);
        if($real===false||$root===false)return null;
        $root=rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if(!str_starts_with($real,$root))return null;
        return $real;
    }

    /** @param array<string,array{key:string,bytes:int,sha256:string}> $sidecars */
    private function verifySidecars(array $sidecars):bool{
        foreach($sidecars as $sidecar){
            if(!is_array($sidecar))return false;
            $key=(string)($sidecar['key']??'');
            if($key==='')return false;
            try{$path=$this->existingPath($key);}catch(\Throwable $error){return false;}
            if($path===null)return false;
            if(filesize($path)!==(int)($sidecar['bytes']??-1))return false;
            $sha=hash_file('sha256',$path);
            if(!is_string($sha)||!hash_equals(strtolower((string)($sidecar['sha256']??'')),strtolower($sha)))return false;
        }
        return true;
    }

    private function installFile(string $destination,string $sourcePath,int $expectedBytes,string $expectedSha256):void{
        if(is_file($destination)){
            if($this->verifyObject($this->relativeToRoot($destination),$expectedBytes,$expectedSha256))return;
            throw new \RuntimeException('mbox_archive_conflict');
        }
        $temp=$destination.'.part.'.bin2hex(random_bytes(4));
        $in=@fopen($sourcePath,'rb');
        $out=@fopen($temp,'wb');
        if(!is_resource($in)||!is_resource($out)){
            if(is_resource($in))fclose($in);
            if(is_resource($out))fclose($out);
            @unlink($temp);
            throw new \RuntimeException('mbox_archive_write_failed');
        }
        $context=hash_init('sha256');
        $bytes=0;
        try{
            while(!feof($in)){
                $chunk=fread($in,1048576);
                if($chunk===false)throw new \RuntimeException('mbox_archive_read_failed');
                if($chunk==='')continue;
                hash_update($context,$chunk);
                $bytes+=strlen($chunk);
                if(fwrite($out,$chunk)!==strlen($chunk))throw new \RuntimeException('mbox_archive_write_failed');
            }
            if(function_exists('fflush'))fflush($out);
            if(function_exists('fsync'))@fsync($out);
        }catch(\Throwable $error){
            fclose($in);fclose($out);@unlink($temp);
            throw $error;
        }
        fclose($in);fclose($out);
        $sha=hash_final($context);
        if($bytes!==$expectedBytes||!hash_equals($expectedSha256,strtolower($sha))){
            @unlink($temp);
            throw new \RuntimeException('mbox_archive_copy_integrity_mismatch');
        }
        @chmod($temp,0640);
        if(!@rename($temp,$destination)){@unlink($temp);throw new \RuntimeException('mbox_archive_commit_failed');}
        $this->syncDirectory(dirname($destination));
    }

    private function installContents(string $path,string $contents,int $expectedBytes,string $expectedSha256):void{
        if(is_file($path)){
            if(filesize($path)===$expectedBytes&&hash_equals($expectedSha256,strtolower((string)hash_file('sha256',$path))))return;
            throw new \RuntimeException('mbox_archive_sidecar_conflict');
        }
        $temp=$path.'.part.'.bin2hex(random_bytes(4));
        $out=@fopen($temp,'wb');
        if(!is_resource($out))throw new \RuntimeException('mbox_archive_write_failed');
        $written=fwrite($out,$contents);
        if($written!==strlen($contents)){fclose($out);@unlink($temp);throw new \RuntimeException('mbox_archive_write_failed');}
        if(function_exists('fflush'))fflush($out);
        if(function_exists('fsync'))@fsync($out);
        fclose($out);
        if(filesize($temp)!==$expectedBytes||!hash_equals($expectedSha256,strtolower((string)hash_file('sha256',$temp)))){
            @unlink($temp);
            throw new \RuntimeException('mbox_archive_sidecar_integrity_mismatch');
        }
        @chmod($temp,0640);
        if(!@rename($temp,$path)){@unlink($temp);throw new \RuntimeException('mbox_archive_commit_failed');}
        $this->syncDirectory(dirname($path));
    }

    private function ensureDirectory(string $directory):void{
        $root=realpath($this->root);
        if($root===false)throw new \RuntimeException('mbox_archive_unavailable:root_missing');
        $root=rtrim($root,DIRECTORY_SEPARATOR);
        if(!str_starts_with($directory,$root.DIRECTORY_SEPARATOR)&&$directory!==$root)throw new \RuntimeException('mbox_archive_path_escape');
        $relative=trim(substr($directory,strlen($root)),DIRECTORY_SEPARATOR);
        if($relative==='')return;
        $cursor=$root;
        foreach(explode(DIRECTORY_SEPARATOR,$relative) as $segment){
            if($segment===''||$segment==='.'||$segment==='..')throw new \RuntimeException('mbox_archive_path_escape');
            $cursor.=$cursor===DIRECTORY_SEPARATOR?'':DIRECTORY_SEPARATOR;
            $cursor=rtrim($cursor,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$segment;
            if(is_link($cursor))throw new \RuntimeException('mbox_archive_symlink_refused');
            if(is_dir($cursor))continue;
            if(file_exists($cursor))throw new \RuntimeException('mbox_archive_directory_conflict');
            if(!@mkdir($cursor,0750))throw new \RuntimeException('mbox_archive_directory_failed');
            @chmod($cursor,0750);
            $this->syncDirectory(dirname($cursor));
        }
    }

    private function absolutePath(string $relativeKey):string{
        self::validateRelativeKey($relativeKey);
        $root=realpath($this->root);
        if($root===false)throw new \RuntimeException('mbox_archive_unavailable:root_missing');
        $path=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relativeKey);
        if(!str_starts_with($path,$root.DIRECTORY_SEPARATOR))throw new \RuntimeException('mbox_archive_path_escape');
        return $path;
    }

    private function relativeToRoot(string $absolutePath):string{
        $root=rtrim((string)realpath($this->root),DIRECTORY_SEPARATOR);
        if(!str_starts_with($absolutePath,$root.DIRECTORY_SEPARATOR))throw new \RuntimeException('mbox_archive_path_escape');
        return str_replace(DIRECTORY_SEPARATOR,'/',substr($absolutePath,strlen($root)+1));
    }

    private function syncDirectory(string $directory):void{
        if(!function_exists('fopen'))return;
        $handle=@fopen($directory,'rb');
        if(is_resource($handle)){
            if(function_exists('fsync'))@fsync($handle);
            fclose($handle);
        }
    }

    private static function safeSegment(string $value,string $fallback):string{
        $value=trim($value);
        $value=preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u','-',$value)??'';
        $value=trim($value,' .');
        if($value==='')$value=$fallback;
        if(function_exists('mb_substr'))$value=mb_substr($value,0,180,'UTF-8');
        else $value=substr($value,0,180);
        return $value;
    }

    private static function validateRelativeKey(string $key):void{
        if($key===''||str_contains($key,"\0")||str_starts_with($key,'/')||str_contains($key,'\\'))throw new \InvalidArgumentException('archive_key_invalid');
        foreach(explode('/',$key) as $segment){
            if($segment===''||$segment==='.'||$segment==='..')throw new \InvalidArgumentException('archive_key_invalid');
        }
    }
}
