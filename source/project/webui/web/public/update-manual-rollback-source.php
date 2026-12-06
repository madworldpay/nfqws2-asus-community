<?php
require_once __DIR__.'/update-checkpoint.php';
require_once __DIR__.'/update-manifest.php';

/** Match a locally captured predecessor to a release signed by the existing updater key. */
final class AsusManualRollbackSource
{
    public function __construct(private AsusUpdateStore $store,private AsusUpdatePrepare $prepare,private int $owner=0,
        private ?string $publicKey=null) {}

    public function candidate(?callable $work=null):?array
    {
        // The signed source is optional evidence held outside rotating update operations.
        if($this->store->readFile('last-good/current.json',4096)===null)return null;
        try {
            return (new AsusUpdateCheckpoint($this->store,$this->owner))->withPreflight($this->prepare,
                function(array $entry)use($work):array {
                    if($entry['schema']!==2)return [null];
                    $signed=$this->prove($entry);
                    return [$signed===null||$work===null?$signed:$work($signed)];
                })[0];
        } catch(RuntimeException $error){
            if(in_array($error->getMessage(),['rollback_unavailable','rollback_metadata_unavailable','invalid_manifest','invalid_signature',
                'signature_unavailable','version_mismatch','settings_changed','dependency_change','pending_packages',
                'unsupported_abi','invalid_package','rollback_target_unsupported','rollback_current_unsupported'],true))return null;
            throw $error;
        }
    }

    /** Recheck the previously displayed signature and checkpoint under the preparer's lease. */
    public function requireSelection(array $entry,string $revision):void
    {
        $selection=$entry['schema']===2?$this->prove($entry):null;
        if($selection===null||!hash_equals($selection['revision'],$revision))throw new RuntimeException('stale_revision');
    }

    private function prove(array $entry):?array
    {
        $checkpoint=new AsusUpdateCheckpoint($this->store,$this->owner);
        if($checkpoint->sealedSignedSource($entry)===false)return null;
        $slot='last-good/'.$entry['slot'];$proof=$this->sourcePath($slot,$entry['previous_version']);
        if($proof===null)return null;
        $actual=$checkpoint->pinnedMetadata($entry)['metadata'];
        $source=$this->verifySource($proof,$slot.'/package.ipk',$entry['package'],$actual,
            $entry['previous_version'],$this->prepare->environment());
        if($source===null)return null;
        return ['revision'=>hash('sha256',json_encode([$entry,$source['manifest_revision']],JSON_THROW_ON_ERROR)),
            'version'=>$entry['previous_version'],'installed_version'=>$entry['installed_version'],
            'checkpoint_sha256'=>$entry['package']['sha256']];
    }

    /** The caller holds apply.lock before completion can prune retained releases. */
    public function retainedCustody(string $archive,array $snapshot,array $environment):?array
    {
        $previous=$snapshot['version'];
        $relative=$this->sourcePath(null,$previous);
        if($relative===null)return null;
        $job=$this->store->readOperation(basename($relative));
        if(($job['phase']??null)!=='finished'||($job['settings_verified']??null)!==true||
            !is_string($job['revision']??null))return null;
        $source=$this->verifySource($relative,$archive.'/package.ipk',$snapshot['package'],$snapshot['metadata'],
            $previous,$environment);
        return $source!==null&&hash_equals($job['revision'],$source['manifest_revision'])?$source:null;
    }

    private function verifySource(string $proof,string $archive,array $saved,array $actual,string $version,array $env):?array
    {
        $document=$this->store->readFile($proof.'/manifest.json',32768);
        $signature=$this->store->readFile($proof.'/manifest.sig',1024);
        if($document===null||$signature===null)return null;
        $pub=$this->publicKey;
        if($pub===null){
            $path=AsusUpdateStore::installed('share/nfqws2-asus/update-release-key.pem');
            AsusUpdateStore::noLinks($path);$meta=@lstat($path);
            if(!$meta||($meta['mode']&0170000)!==0100000||($meta['mode']&0022)!==0||$meta['uid']!==$this->owner||
                $meta['nlink']!==1||$meta['size']>8192)throw new RuntimeException('signature_unavailable');
            $pub=file_get_contents($path,false,null,0,8193);
            if(!is_string($pub))throw new RuntimeException('signature_unavailable');
        }
        $manifest=AsusPackageManifest::verify($document,$signature,$pub);
        if($manifest['package_version']!==$version)return null;
        $packages=array_values(array_filter($manifest['packages'],fn(array $package)=>$package['family']===$env['family']));
        if(count($packages)!==1)return null;
        $package=$packages[0];
        $signedPath=$this->store->path($proof.'/package.ipk');
        $meta=AsusUpdateSettingsIndex::protectedFile($signedPath,$this->owner);
        if($meta['size']!==$package['size']||!hash_equals($package['sha256'],(string)hash_file('sha256',$signedPath)))return null;
        $captured=$this->store->path($archive);
        $luaConffiles=null;$expected=AsusUpdatePackage::signedRestoreControls($signedPath,$env['family'],$version,$luaConffiles);
        $keys=['mode'=>true,'size'=>true,'sha256'=>true];$actual=array_map(fn(array $file)=>array_intersect_key($file,$keys),$actual);
        ksort($expected,SORT_STRING);ksort($actual,SORT_STRING);
        if($actual!==$expected)return null;
        $signedPayload=AsusUpdatePackage::manualRestorePayload($signedPath,$env['opt'],$this->owner);
        if(!isset($signedPayload['share/nfqws-asus-web/update-manual-rollback-api.php'])||
            !self::matchingPayload($signedPayload,AsusUpdatePackage::manualRestorePayload($captured,$env['opt'],$this->owner),$luaConffiles)||
            !hash_equals($package['sha256'],(string)hash_file('sha256',$signedPath))||
            !hash_equals($saved['sha256'],(string)hash_file('sha256',$captured))||
            $document!==$this->store->readFile($proof.'/manifest.json',32768)||
            $signature!==$this->store->readFile($proof.'/manifest.sig',1024))return null;
        return ['relative'=>$proof,'manifest_revision'=>$manifest['revision'],'files'=>[
            'manifest.json'=>['size'=>strlen($document),'sha256'=>hash('sha256',$document)],
            'manifest.sig'=>['size'=>strlen($signature),'sha256'=>hash('sha256',$signature)],
            'package.ipk'=>['size'=>$package['size'],'sha256'=>$package['sha256']],
        ]];
    }

    private static function matchingPayload(array $signed,array $captured,array $luaConffiles):bool
    {
        if(array_keys($signed)!==array_keys($captured))return false;
        foreach($signed as $path=>$source){
            $saved=$captured[$path];
            if($source===$saved)continue;
            if($source['size']!==$saved['size']||!hash_equals($source['sha256'],$saved['sha256']))return false;
            // These fixed scripts require root-only execute permission in the native guardian.
            if($source['mode']===0755&&$saved['mode']===0700&&in_array($path,[
                'lib/nfqws2-asus/smartdns/runtime.sh','lib/nfqws2-asus/smartdns/live-finish.sh',
            ],true))continue;
            if($source['mode']!==0644||$saved['mode']!==0600)return false;
            // A private mode disables the optional pilot while preserving its exact contents.
            if($path==='share/nfqws2-asus/smartdns-live-pilot'&&
                $source['size']===2&&hash_equals(hash('sha256',"1\n"),$source['sha256']))continue;
            // Capture rewrites declared Lua conffiles from their stock factory copy.
            // The live owner copy remains independently protected by the settings snapshot.
            if(!isset($luaConffiles['opt/'.$path]))return false;
            $factory='share/nfqws2-asus/factory/lua/'.basename($path);
            $stock=$signed[$factory]??null;
            if($stock===null||$stock!==($captured[$factory]??null)||($stock['mode']&0022)!==0||
                $stock['size']!==$source['size']||!hash_equals($stock['sha256'],$source['sha256']))return false;
        }
        return true;
    }

    private function sourcePath(?string $slot,string $version):?string
    {
        if($slot!==null){
            $owned=$slot.'/signed-source';
            if(@lstat($this->store->path($owned))!==false)return $owned;
        }
        // A normally installed prior release may still have its existing signed
        // bytes in update history. No network request or new download is needed.
        foreach($this->store->status()['history'] as $job){
            $id=$job['id']??null;
            if(($job['state']??null)==='succeeded'&&($job['installed_version']??null)===$version&&
                ($job['package_version']??null)===$version&&is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)===1){
                $relative='operations/'.$id;
                if(@lstat($this->store->path($relative.'/package.ipk'))!==false)return $relative;
            }
        }
        return null;
    }
}
