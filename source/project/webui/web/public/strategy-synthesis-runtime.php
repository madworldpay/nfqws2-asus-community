<?php
require_once __DIR__.'/strategy-synthesis.php';
require_once __DIR__.'/strategy-synthesis-export.php';

/** Runs under the picker's existing process guard and shared mutation writer. */
trait NfqwsStrategySynthesisRuntime
{
    private const MAIN_SERVICES_POLICY='from-scratch-main-services-v1';
    private const SERVICE_AVAILABILITY_POLICY='from-scratch-service-availability-v1';
    private const FROM_SCRATCH_SNI_TARGETS=[
        'hcaptcha.com','vk.com','2gis.com','yandex.ru','ozon.ru','avito.ru','www.wildberries.ru','www.sberbank.ru',
        'www.tbank.ru','alfabank.ru','www.vtb.ru','www.mts.ru','beeline.ru','megafon.ru','rt.ru','t2.ru',
        'www.dns-shop.ru','www.citilink.ru','rutube.ru','www.kinopoisk.ru','magnit.ru','lenta.com','www.detmir.ru','lemanapro.ru',
    ];
    private array $synthesisExplored=[];
    private float $synthesisProbePeak=0;
    private array $synthesisSniControl=[];
    private static function expectedResourcesDigest(array $job):?string
    {
        // Keep the original digest in saved measurement bindings. Only an
        // observed original-service restart can advance the strict live pin.
        $digest=$job['current_resources_sha256']??$job['resources_sha256']??null;
        return is_string($digest)?$digest:null;
    }
    private function synthesisCustom(array $job):bool
    {
        if(!array_key_exists('custom_hosts',$job))return false;
        require_once __DIR__.'/strategy-picker-targets.php';
        $hosts=$job['custom_hosts'];
        if(!is_array($hosts)||!array_is_list($hosts)||count($hosts)<1||count($hosts)>10)
            throw new RuntimeException('invalid_request');
        foreach($hosts as $host)if(!is_string($host))throw new RuntimeException('invalid_request');
        $targets=NfqwsStrategyPickerTargets::inspectMixed(implode("\n",$hosts));
        if(!$targets['valid']||$targets['hosts']!==$hosts)throw new RuntimeException('invalid_request');
        if(($targets['schema_version']??null)===2){
            $selection=NfqwsStrategyPickerRequest::selection($job['extended']??false,$job['goal']??'all',true,
                ['hosts'=>$hosts,'only'=>$job['custom_only']??null],$job['concurrency']??'auto',(string)($job['rounds']??1));
            NfqwsStrategyPickerRequest::assertTargetIdentity($job,$selection);
            if(($job['selection_sha256']??null)!==NfqwsStrategyPickerRequest::digest($selection)||
                !array_key_exists('concurrency_choice',$job))throw new RuntimeException('invalid_request');
        }
        return true;
    }
    private function synthesisScopeRecipe(array $recipe,?array $control=null):array
    {
        $j=$this->store->read();
        if(!isset($j['custom_target_policy']))return $recipe;
        if($control===null){
            $controls=array_values(array_filter($j['profiles']??[],static fn($p)=>($p['rank']['reason']??null)==='baseline'));
            if(count($controls)!==1)throw new RuntimeException('incomparable_result');$control=$controls[0];
        }
        return $this->synthesisJoint()->scopeRecipe($recipe,$control);
    }
    private function synthesisTrial(array $entry,string $name,?array $recipe,int $repeats,bool $warm=false,?callable $onNative=null,?callable $beforeNative=null,bool $sniControl=false,array $sniTargets=[]):array
    {
        if($sniControl)$this->synthesisSniControl=[];
        if(!in_array($repeats,[1,2],true))throw new RuntimeException('invalid_request');
        if($beforeNative!==null&&$onNative===null)throw new RuntimeException('invalid_request');
        if($onNative!==null){
            require_once __DIR__.'/strategy-picker-native-capture.php';
            // The existing source callback always owns a real reservation.
            // An external observer/preflight cannot replace it with a label.
            $capture=new NfqwsStrategyPickerNativeCapture($this->store,function():void{$this->checkpoint();},$this->store->owner());
            $observer=$onNative;$preflight=$beforeNative;
            $onNative=function(array $snapshot,array $input)use($capture,$observer):void{
                $capture->capture($snapshot,$input);$observer($snapshot,$input);
            };
            $beforeNative=function(string $request,array $input)use($capture,$preflight):void{
                $capture->reserve($request,$input);
                if($preflight!==null&&$preflight($request,$input)!==null)throw new RuntimeException('invalid_request');
            };
        }
        $this->checkpoint();$j=$this->store->read();NfqwsStrategyPickerConcurrency::admit($j,true);$custom=$this->synthesisCustom($j);
        $expectedResources=self::expectedResourcesDigest($j);
        if($custom){
            $this->customCheckpoint();
            // Admission includes the full registered native bound, all custom
            // children, three service calls and independent restoration time.
            // Never fund a new trial with only its previous average duration.
            $seconds=NfqwsStrategyPickerBudget::RESTORE_SECONDS+
                NfqwsStrategyPickerBudget::customTrialSeconds($j['budget'],$repeats,$warm,($j['custom_manifest']??null)===null);
            $deadline=NfqwsStrategyPickerBudget::overallDeadline($j);if($deadline!==null&&$deadline-AsusUpdateStore::uptime()<$seconds)throw new RuntimeException('timed_out');
        }
        $source=$recipe!==null?'synthesis':($entry['id']==='stock'?'stock':'current');
        $p=['id'=>$entry['id'],'name'=>$name,'source'=>$source,'sample_type'=>$repeats===1?'exploratory':'repeated'];
        if($custom){$p['custom_role']='trial-'.bin2hex(random_bytes(12));$p['custom_runs']=[];}
        if($recipe!==null){
            $recipe=$this->synthesisScopeRecipe($recipe);
            if(($recipe['basis']??'empty')==='current'){
                if($custom||($j['current_basis_entry']??null)!==$entry['id']||
                    $this->library()->entry($entry['id'])['config']!==$entry['config'])throw new RuntimeException('source_changed');
            }
            $p['recipe']='s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16);$p['components']=$recipe;
            $entry['config']=NfqwsStrategySynthesis::bind($recipe,$entry['config']);
        }
        $p['variant']=$entry['config'];
        $this->phase('switching',['current_name'=>$name,'active_recipe'=>$recipe]);$this->service('stop');$this->resetAuto($entry);
        $raw=$this->candidate($entry);$this->config->replace($raw);$this->service('start');$p['config_sha256']=hash('sha256',$raw);$p['runs']=[];
        $sniEvidence=[];
        for($i=$warm?-1:0;$i<$repeats;$i++){
            $this->phase($i<0?'warming':($repeats===1?'discovering':'measuring_'.($i+1)));$start=AsusUpdateStore::uptime();
            try{
                // Internal input binding only. The trusted collector must
                // preserve the original snapshot before any postchecks. This
                // callback supplies no accepted receipt or Apply authority.
                if($onNative===null){
                    $capture=$i<0&&$sniControl;
                    $native=$capture?$this->probe([2,3,4],allowSniTimeout:true,sniTargets:$sniTargets):$this->probe([2,3]);
                    if($capture){
                        $allowed=$sniTargets?:preg_split('/\r?\n/',AsusDpiOptions::metadata()['files']['whitelist_sni.txt']);
                        $sniEvidence=self::synthesisSniEvidence($native,$allowed);
                    }
                }else{
                    $input=['mode'=>'picker-trial-native-input-v1','parent_id'=>$j['id'],
                        'parent_request_id'=>$j['request_id']??null,'parent_boot'=>$j['boot']??null,
                        'profile_id'=>$p['id'],'source'=>$p['source'],'recipe'=>$p['recipe']??null,
                        'config_sha256'=>$p['config_sha256'],'resource_fingerprint_sha256'=>$j['resources_sha256'],
                        'resource_binding_scope'=>'existing_fingerprint_excludes_mutable_AUTO',
                        'warmup'=>$i<0,'repeat'=>$i<0?null:$i+1];
                    $prepare=$beforeNative===null?null:fn(string $request)=>$beforeNative($request,$input);
                    $native=$this->probe([2,3],function(array $snapshot)use($onNative,$input,$expectedResources):void{
                        $onNative($snapshot,$input);$this->checkpoint();$current=$this->store->read();
                        if(($current['id']??null)!==$input['parent_id']||
                            ($current['request_id']??null)!==$input['parent_request_id']||
                            ($current['boot']??null)!==$input['parent_boot']||
                            ($current['current']??null)!==$input['config_sha256']||
                            hash('sha256',$this->config->raw())!==$input['config_sha256']||
                            ($current['resources_sha256']??null)!==$input['resource_fingerprint_sha256']||
                            self::expectedResourcesDigest($current)!==$expectedResources||
                            $this->resourcesFingerprint()!==$expectedResources)
                            throw new RuntimeException('source_changed');
                    },null,$prepare);
                }
                if($i>=0){
                    $score=NfqwsStrategyPickerConcurrency::measure($j,$native);$p['runs'][]=$score;
                    if($custom)$p['custom_runs'][]=$this->customSample($p['custom_role'],$i+1,$score['context_sha256']);
                }
            }finally{$this->synthesisProbePeak=max($this->synthesisProbePeak,AsusUpdateStore::uptime()-$start);}
        }
        // Preserve completed measurements before a later actuator can fail.
        // AUTO is accepted only after the existing stop observer has closed
        // engine_trial and committed the stable, same-copy resource identity.
        $names=self::synthesisSniNames($sniEvidence,$p['runs']);
        $p=$this->synthesisKeepMeasurement($p,$raw,$names?$sniEvidence:[]);
        if($sniControl)$this->synthesisSniControl=$names;
        $this->service('stop');$p=$this->synthesisSealMeasured($p,$entry,$raw);
        $this->config->restore();$this->phase($this->store->read()['phase'],['restored'=>false]);return $p;
    }
    /** The native guard finished both mandatory warmup groups and timed out
     * only while collecting optional SNI hints. These samples are never ranked. */
    private static function synthesisSniWarmupTimeout(array $native):bool
    {
        if(($native['type']??null)!=='nfqws2_dpi_native'||($native['origin']??null)!=='router'||
            ($native['state']??null)!=='timed_out'||($native['selected_tests']??null)!==[2,3,4]||
            ($native['context']['changed']??null)!==false||!is_array($native['context']['before']??null)||
            $native['context']['before']!==($native['context']['after']??null))return false;
        $groups=$native['groups']??[];
        if(!is_array($groups)||!array_is_list($groups)||array_column($groups,'group')!==[2,3])return false;
        foreach(['domain_inspection','tcp16']as $index=>$key){
            $document=$groups[$index]['document']??null;$rows=$document['results'][$key]??null;
            if(($document['schema_version']??null)!==1||!is_array($rows)||!array_is_list($rows)||!$rows)return false;
        }
        return true;
    }

    private static function synthesisSniEvidence(array $native,array $allowed):array
    {
        $context=$native['context']['before']??null;
        if(($native['type']??null)!=='nfqws2_dpi_native'||($native['origin']??null)!=='router'||
            ($native['state']??null)!=='completed'||($native['selected_tests']??null)!==[2,3,4]||
            ($native['context']['changed']??null)!==false||!is_array($context)||
            ($native['context']['after']??null)!==$context)return [];
        $groups=array_values(array_filter($native['groups']??[],static fn($group)=>($group['group']??null)===4));
        if(count($groups)!==1)return [];
        $whitelist=$groups[0]['document']['results']['whitelist_sni']??null;$matches=$whitelist['matches']??null;
        $found=$whitelist['found_as']??null;$detected=$whitelist['detected_as']??null;
        if(!is_int($found)||$found<1||!is_int($detected)||$detected<$found||
            !is_array($matches)||!array_is_list($matches)||!$matches||count($matches)>24)return [];
        $allowed=array_fill_keys(array_map(static fn(string $name):string=>strtolower(trim($name)),$allowed),true);
        $verified=[];$networks=[];
        foreach($matches as $match){
            $asn=$match['asn']??null;$name=$match['name']??null;
            if(!is_string($asn)||!preg_match('/^[1-9][0-9]{0,9}$/D',$asn)||
                strlen($asn)===10&&strcmp($asn,'4294967295')>0||
                !is_string($name)||!NfqwsStrategySynthesis::domain($name))return [];
            $networks[$asn]=true;
            if(isset($allowed[$name]))$verified[$asn.' '.$name]=['asn'=>$asn,'name'=>$name];
        }
        if(count($networks)>$found||!$verified)return [];
        ksort($context);
        return ['context_sha256'=>hash('sha256',json_encode($context,JSON_THROW_ON_ERROR)),
            'native_sha256'=>hash('sha256',json_encode($native,JSON_THROW_ON_ERROR)),
            'matches'=>array_values($verified)];
    }
    private static function synthesisSniNames(array $evidence,array $runs):array
    {
        if(!$evidence||count($runs)!==2)return [];
        foreach($runs as $run)if(($run['context_sha256']??null)!==$evidence['context_sha256'])return [];
        $count=[];
        foreach($evidence['matches']as $match){$name=$match['name'];$count[$name]=($count[$name]??0)+1;}
        uksort($count,static fn($a,$b)=>$count[$b]<=>$count[$a]?:strcmp($a,$b));
        return array_slice(array_keys($count),0,3);
    }
    private function synthesisKeepMeasurement(array $profile,string $raw,array $sniEvidence=[]):array
    {
        $this->checkpoint();$job=$this->store->read();$sha=hash('sha256',$raw);
        $count=($profile['sample_type']??null)==='repeated'?2:1;
        if(!is_array($profile['runs']??null)||count($profile['runs'])!==$count||
            ($profile['config_sha256']??null)!==$sha||($job['current']??null)!==$sha||
            $this->config->raw()!==$raw||$this->resourcesFingerprint()!==self::expectedResourcesDigest($job))
            throw new RuntimeException('source_changed');
        NfqwsStrategyPickerConcurrency::verifyRuns($job,[$profile]);
        $round=$job['series']['current']??1;
        $binding=array_intersect_key($job,array_flip(['request_id','boot','original_sha256','resources_sha256']));
        $ref=$this->store->createMeasuredResult(['job_id'=>$job['id'],'kind'=>'measurement','round'=>$round,
            'profile'=>$profile,'native_config_base64'=>base64_encode($raw),'binding'=>$binding]+
            ($sniEvidence?['sni_control'=>$sniEvidence]:[]));
        $current=$this->store->read();
        if(($current['id']??null)!==$job['id']||array_intersect_key($current,$binding)!==$binding||
            ($current['current']??null)!==$sha||$this->config->raw()!==$raw)
            throw new RuntimeException('source_changed');
        $catalog=$current['measured_results']??[];
        if(!is_array($catalog)||!array_is_list($catalog))throw new RuntimeException('source_changed');
        $catalog[]=['id'=>$ref['id'],'reference'=>$ref,'number'=>count($catalog)+1,'round'=>$round,
            'name'=>$profile['name'],'sample_type'=>$profile['sample_type'],'document'=>null];
        $current['measured_results']=$catalog;$this->store->write($current);
        $profile['measured_reference']=$ref;return $profile;
    }
    private function synthesisMeasuredBundle(array $entry,array $profile):array
    {
        $job=$this->store->read();$source=$this->store->profileRoot($job['id']).'/'.$entry['id'];
        $entry['config']=$profile['variant'];
        if(isset($profile['components']))$entry['synthesis_recipe']=$profile['components'];
        $seed=NfqwsStrategyPickerResources::snapshotMutable($entry,$source,$this->store->owner(),$this->store);
        $bundle=isset($profile['components'])
            ?NfqwsStrategySynthesisExport::bundle($entry,$source,$seed,$this->store->owner(),false,$job,$profile)
            :NfqwsStrategySynthesisExport::measuredControl($entry,$source,$seed,$this->store->owner(),$job,$profile);
        if(NfqwsStrategyPickerResources::snapshotMutable($entry,$source,$this->store->owner(),$this->store)!==$seed)
            throw new RuntimeException('source_changed');
        return $bundle;
    }
    private function synthesisSealMeasured(array $profile,array $entry,string $raw):array
    {
        $this->checkpoint();$job=$this->store->read();$ref=$profile['measured_reference']??null;
        if(!is_array($ref)||($job['current']??null)!==hash('sha256',$raw)||$this->config->raw()!==$raw)
            throw new RuntimeException('source_changed');
        $measured=$this->store->measuredResult($ref,$job['id']);
        if(($measured['kind']??null)!=='measurement'||($measured['profile']['config_sha256']??null)!==hash('sha256',$raw))
            throw new RuntimeException('source_changed');
        try{
            $bundle=$this->synthesisMeasuredBundle($entry,$profile);
        }catch(RuntimeException $error){
            // A measurement can be valid even when its full kit exceeds the
            // portable document limits. Keep the sample and continue testing.
            if(in_array($error->getMessage(),['output_limit','import_limit','unresolved_profile_resource'],true))
                return $profile;
            throw $error;
        }
        $document=$this->store->createMeasuredDocument(['job_id'=>$job['id'],'measurement'=>$ref,
            'round'=>$measured['round'],'config_sha256'=>hash('sha256',$raw)],$bundle['raw']);
        $current=$this->store->read();$matches=0;
        if(($current['id']??null)!==$job['id']||($current['current']??null)!==hash('sha256',$raw)||$this->config->raw()!==$raw)
            throw new RuntimeException('source_changed');
        foreach($current['measured_results']as &$item)if(($item['reference']??null)===$ref){
            if(($item['document']??null)!==null)throw new RuntimeException('source_changed');
            $item['document']=$document;$matches++;
        }unset($item);
        if($matches!==1)throw new RuntimeException('source_changed');
        $this->store->write($current);return $profile;
    }
    private function synthesisRecord(array $p,array $rank,bool $promote=false,bool $legacyProgress=true):void
    {
        $j=$this->store->read();
        if($promote&&!isset($p['measured_reference']))throw new RuntimeException('source_changed');
        if(isset($p['measured_reference'])){
            $matches=0;
            foreach($j['measured_results']as &$item){
                if($item['reference']!==$p['measured_reference'])continue;
                $item['rank']=array_intersect_key($rank,array_flip(['eligible','reason','gain']));
                $matches++;
            }
            unset($item);
            if($matches!==1)throw new RuntimeException('source_changed');
            unset($p['measured_reference']);
        }
        $p['rank']=$rank;$index=null;
        foreach($j['profiles']as $i=>$old)if(($old['id']??null)===$p['id']&&($old['recipe']??null)===($p['recipe']??null)){$index=$i;break;}
        if($promote){
            if($index===null)throw new RuntimeException('source_changed');
            $old=$j['profiles'][$index];$former=$old;
            unset($former['rank'],$former['previous_attempts']);
            if($former!==array_diff_key($p,['rank'=>true])||($old['rank']['reason']??null)!=='retested')
                throw new RuntimeException('source_changed');
            $j['profiles'][$index]['rank']=$rank;
        }elseif($index===null)$j['profiles'][]=$p;
        else{
            $old=$j['profiles'][$index];$attempts=$old['previous_attempts']??[];unset($old['previous_attempts']);
            $attempts[]=$old;$p['previous_attempts']=$attempts;$j['profiles'][$index]=$p;
        }
        if($legacyProgress)$j['progress']=min(90,5+count($j['profiles'])*5);
        $this->store->write($j);
    }
    private function synthesisJoint():NfqwsStrategyPickerCustomJoint
    {
        require_once __DIR__.'/strategy-picker-custom-joint.php';
        $j=$this->store->read();$original=is_string($j['original']??null)?base64_decode($j['original'],true):false;
        if(!is_string($original)||hash('sha256',$original)!==($j['original_sha256']??null))
            throw new RuntimeException('incomparable_result');
        $samples=new NfqwsStrategyPickerCustomSamples($this->store,fn()=>$this->customCheckpoint(),
            fn()=>$this->customContext(),$this->store->owner());
        return new NfqwsStrategyPickerCustomJoint($samples,$j['id'],$original);
    }
    private function synthesisAvailabilityPolicy(array $job):bool
    {
        return ($job['matrix']['policy_version']??null)===self::SERVICE_AVAILABILITY_POLICY&&!$this->synthesisCustom($job);
    }
    private function synthesisRank(array $baseline,array $candidate,string $goal):array
    {
        $j=$this->store->read();
        if(!$this->synthesisCustom($j)){
            $rank=NfqwsStrategySynthesis::improvementCompare($baseline['runs'],$candidate['runs'],$goal);
            if($rank['eligible']&&($j['matrix']['policy_version']??null)===self::MAIN_SERVICES_POLICY&&
                !NfqwsStrategySynthesis::youtubeTls12Complete($candidate['runs']))
                return ['eligible'=>false,'reason'=>'goal_no_improvement','gain'=>0];
            return $rank;
        }
        $only=$j['custom_only']??false;if(!is_bool($only))throw new RuntimeException('invalid_request');
        return $this->synthesisJoint()->compare($baseline,$candidate,$goal,$only);
    }
    private function synthesisObservation(array $profile,array $recipe):array
    {
        if($this->synthesisCustom($this->store->read()))return $this->synthesisJoint()->observation($profile);
        return ['recipe'=>$recipe,'runs'=>$profile['runs']];
    }
    private function synthesisCheckRecordedProfile(array $job,array $profile):?array
    {
        // Older journals have no separate measurement files. They still go
        // through the same recipe, library and repeated-score checks below.
        if(!array_key_exists('measured_results',$job))return null;
        $round=$job['series']['selected']??$job['series']['current']??1;
        unset($profile['rank'],$profile['previous_attempts']);
        foreach($job['measured_results'] as $item){
            if($item['round']!==$round||$item['name']!==$profile['name']||
                $item['sample_type']!==$profile['sample_type'])continue;
            $saved=$this->synthesisMeasuredSelection($job['id'],$item['id'],$job);
            if($saved['profile']===$profile)return $saved;
        }
        throw new RuntimeException('synthesis_unverified');
    }

    /** A sealed selected measurement is also the authority for learned lists.
     * Older reports without a sealed document retain their original seed. */
    private function synthesisSavedAuto(array $job,array $profile,array $entry,array $fallback):array
    {
        $selected=$this->synthesisCheckRecordedProfile($job,$profile);
        $reference=$selected['item']['document']??null;
        if($reference===null)return $fallback;
        $raw=$this->store->measuredDocument($reference,$job['id']);
        $document=AsusImportDocument::read([$raw]);
        $resources=array_column($document['resources'],null,'id');
        $seed=[];$total=0;
        foreach($entry['mutable_files']??[] as $relative){
            $identity=NfqwsResourcePaths::relative($relative);
            if(($identity['kind']??null)!=='lists')throw new RuntimeException('source_changed');
            $name=$identity['name'];$id=substr(hash('sha256','lists'."\0".$name),0,32);
            $file=$resources[$id]??null;
            if(!is_array($file)||($file['kind']??null)!=='lists'||($file['name']??null)!==$name)
                throw new RuntimeException('source_changed');
            if(($total+=$file['byte_length'])>393216)throw new RuntimeException('output_limit');
            $seed[$relative]=['sha256'=>$file['sha256'],'data'=>$file['data_base64']];
        }
        return $seed;
    }
    /** Completion flags are presentation metadata, never Apply/export authority.
     * Reopen the committed evidence even after the live trial has ended. */
    private function synthesisVerifiedProfile(string $key,bool $apply=false):array
    {
        try{
            $j=$this->store->read();NfqwsStrategyPickerConcurrency::verifyRuns($j,$j['profiles']);$matches=[];
            foreach($j['profiles']as $profile)
                if($profile['id'].':'.($profile['recipe']??'')===$key)$matches[]=$profile;
            if(count($matches)!==1)throw new RuntimeException('synthesis_unverified');
            $selected=$matches[0];$custom=$this->synthesisCustom($j);
            $currentBasis=($selected['components']['basis']??null)==='current'||
                ($selected['source']??null)==='synthesis'&&($j['current_basis_entry']??null)===$selected['id'];
            if(($j['search']??null)!=='synthesis'||($j['generated']??null)!==$key||
                ($j['generation']['verified']??null)!==true||($selected['source']??null)!=='synthesis'||
                ($selected['sample_type']??null)!=='repeated'||
                ($selected['recipe']??null)!=='s-'.substr(NfqwsStrategySynthesis::key($selected['components']),0,16))
                throw new RuntimeException('synthesis_unverified');
            $controls=['baseline'=>[],'zero_baseline'=>[]];
            foreach($j['profiles']as $profile){$reason=$profile['rank']['reason']??null;
                if(is_string($reason)&&isset($controls[$reason]))$controls[$reason][]=$profile;
            }
            if(count($controls['baseline'])!==1||count($controls['zero_baseline'])!==1)
                throw new RuntimeException('synthesis_unverified');
            $control=$controls['baseline'][0];$zero=$controls['zero_baseline'][0];
            if(($control['source']??null)!=='current'||($control['sample_type']??null)!=='repeated'||
                ($zero['source']??null)!=='synthesis'||($zero['sample_type']??null)!=='repeated'||
                ($zero['components']??null)!==$this->synthesisScopeRecipe(NfqwsStrategySynthesis::blank(),$control)||
                $selected['components']!==$this->synthesisScopeRecipe($selected['components'],$control))throw new RuntimeException('synthesis_unverified');
            $entry=$this->library()->entry($selected['id']);
            if(NfqwsStrategySynthesis::bind($selected['components'],$entry['config'])!==$selected['variant'])
                throw new RuntimeException('synthesis_unverified');
            if($currentBasis){
                if($custom||($selected['components']['basis']??null)!=='current'||
                    ($j['current_basis_entry']??null)!==$selected['id']||$control['id']!==$selected['id']||
                    $control['variant']!==$entry['config'])throw new RuntimeException('synthesis_unverified');
            }elseif($selected['id']!==$zero['id']){
                throw new RuntimeException('synthesis_unverified');
            }
            foreach([$selected,$control,$zero] as $profile)$this->synthesisCheckRecordedProfile($j,$profile);
            if($this->synthesisAvailabilityPolicy($j)){
                $rank=NfqwsStrategySynthesis::serviceAvailability($selected['runs'],$j['goal']);
                if(!$rank['eligible']||$rank!==($j['generation']['availability']??null)||$rank!==($selected['rank']??null)||
                    $apply&&($j['winner']??null)!==$key)throw new RuntimeException('synthesis_unverified');
                return $selected;
            }
            $fromZero=$this->synthesisRank($zero,$selected,$j['goal']??'all');
            $versusCurrent=$this->synthesisRank($control,$selected,$j['goal']??'all');
            if(!$fromZero['eligible']||($custom||$currentBasis)&&!in_array($versusCurrent['reason'],['improved','no_improvement'],true)||
                $fromZero!==($j['generation']['from_zero']??null)||
                $versusCurrent!==($j['generation']['versus_current']??null)||$versusCurrent!==($selected['rank']??null)||
                $apply&&(($j['winner']??null)!==$key||!$versusCurrent['eligible']))throw new RuntimeException('synthesis_unverified');
            return $selected;
        }catch(Throwable $e){throw new RuntimeException('synthesis_unverified',0,$e);}
    }
    private function synthesisAdmission():void
    {
        $j=$this->store->read();if(!$this->synthesisCustom($j))return;
        $this->customCheckpoint();
        $policy=NfqwsStrategyPickerBudget::custom($j['budget'],count($j['custom_hosts']));
        $deadline=NfqwsStrategyPickerBudget::overallDeadline($j);
        if(($j['budget']['custom']??null)!==$policy['custom']||
            ($j['budget']['deadline_seconds']??null)!==$policy['deadline_seconds'])
            throw new RuntimeException('stale_state');
        // Compare absolute bounds from one clock sample. Subtracting two
        // fractional uptimes can round an exact boundary outside its policy.
        $now=AsusUpdateStore::uptime();
        if($deadline!==null&&$deadline>$now+$policy['deadline_seconds'])throw new RuntimeException('stale_state');
        if($deadline!==null&&$deadline<$now+$policy['custom']['minimum_series_seconds'])throw new RuntimeException('timed_out');
    }
    private function synthesisTime(int $trials=1):bool
    {
        $j=$this->store->read();
        if($this->synthesisCustom($j)){
            $reserve=NfqwsStrategyPickerBudget::customTrialSeconds($j['budget'],1,false,($j['custom_manifest']??null)===null)+
                NfqwsStrategyPickerBudget::customTrialSeconds($j['budget'],2,true,false)+NfqwsStrategyPickerBudget::RESTORE_SECONDS;
        }else $reserve=max(180,$trials*3*$this->synthesisProbePeak*1.5+120);
        $deadline=NfqwsStrategyPickerBudget::overallDeadline($j);return $deadline===null||$deadline-AsusUpdateStore::uptime()>$reserve;
    }
    /** A small carry-forward pool contains grammar recipes, never scores,
     * copied resources, old target manifests, or Apply/export authority. */
    private function synthesisMemory(array $recipes,?array $selection=null,array $explored=[]):array
    {
        $j=$selection??$this->store->read();$out=[];$seen=[];
        foreach($recipes as $recipe){
            try{
                if(!is_array($recipe))continue;NfqwsStrategySynthesis::compile($recipe);$proposals=[$recipe];
                // An old IPv4 manifest cannot authorize today's trial. Keep
                // protocol and per-destination leaders as fresh base proposals;
                // only the current joint observer may scope today's trials.
                if(isset($recipe['custom_scope'])||($recipe['overrides']??[])!==[]){
                    $base=($recipe['basis']??'empty')==='current'?NfqwsStrategySynthesis::blank():$recipe;
                    unset($base['custom_scope'],$base['basis']);$base['overrides']=[];$proposals=[$base];
                    foreach($recipe['overrides']as $rule){$variant=$base;$variant[$rule['protocol']]=$rule['component'];$proposals[]=$variant;}
                }
                foreach($proposals as $proposal){
                    // Preserve measured recipes in the archive. Automatic
                    // history cannot nominate a name from an older network.
                    if(isset($proposal['tls']['tls_sni']))continue;
                    $key=NfqwsStrategySynthesis::key($proposal);
                    if($key===NfqwsStrategySynthesis::key(NfqwsStrategySynthesis::blank())||isset($seen[$key]))continue;
                    $out[]=$proposal;$seen[$key]=true;if(count($out)>=8)break 2;
                }
            }catch(Throwable $e){continue;}
        }
        $explored=array_values(array_unique(array_filter($explored,static fn($k)=>is_string($k)&&preg_match('/^[a-f0-9]{64}$/D',$k))));
        return ['version'=>'picker-recipe-memory-v1','knowledge_version'=>NfqwsStrategySynthesis::VERSION,
            'scope'=>['goal'=>$j['goal']??'all','custom_hosts'=>$j['custom_hosts']??[],'custom_only'=>$j['custom_only']??false],
            'recipes'=>$out,'explored'=>array_slice($explored,0,64)];
    }
    /** Archived measurements only propose finite recipes. Every proposal is
     * measured again against this run's original and zero-method controls. */
    private function synthesisHistoryRecipes(string $goal,?array $selection=null):array
    {
        $current=$this->store->read();$selection=$selection??$current;$selection['goal']=$goal;
        $basis=$this->synthesisMemory([],$selection);$out=[];$seen=[];$this->synthesisExplored=[];
        $add=function(array $recipes)use(&$out,&$seen,$selection):void{
            foreach($this->synthesisMemory($recipes,$selection)['recipes']as $recipe){
                $key=NfqwsStrategySynthesis::key($recipe);
                if(!isset($seen[$key])&&count($out)<8){$out[]=$recipe;$seen[$key]=true;}
            }
        };
        $coverage=function(array $keys):void{
            foreach($keys as $key)if(is_string($key)&&preg_match('/^[a-f0-9]{64}$/D',$key)&&!in_array($key,$this->synthesisExplored,true)&&count($this->synthesisExplored)<64)$this->synthesisExplored[]=$key;
        };
        $memory=function($document)use($basis,$add,$coverage):void{
            if(!is_array($document)||array_diff(array_keys($document),array_keys($basis))||
                ($document['version']??null)!==$basis['version']||!NfqwsStrategySynthesis::compatibleMemory($document['knowledge_version']??null)||
                ($document['scope']??null)!==$basis['scope']||!is_array($document['recipes']??null)||
                !array_is_list($document['recipes'])||count($document['recipes'])>8||
                isset($document['explored'])&&(!is_array($document['explored'])||!array_is_list($document['explored'])||count($document['explored'])>64))return;
            $add($document['recipes']);
            $coverage($document['explored']??[]);
        };
        // Reserve bounded slots for the just-finished round before older jobs.
        $memory($current['synthesis_memory']??null);
        $this->store->path('state.json');$archives=[];
        foreach(scandir($this->store->root)as $name){
            if(!preg_match('/^job-([a-f0-9]{32})$/D',$name,$m))continue;
            $path=$this->store->root.'/'.$name;clearstatcache(true,$path);$s=@lstat($path);
            if(!$s||($s['mode']&0177777)!==0040700||$s['uid']!==$this->store->owner())continue;
            $archives[]=['id'=>$m[1],'path'=>$path,'mtime'=>$s['mtime']];
        }
        usort($archives,static fn($a,$b)=>$b['mtime']<=>$a['mtime']?:strcmp($a['id'],$b['id']));
        foreach(array_slice($archives,0,8)as $archive){
            try{
                $history=(new NfqwsStrategyPickerState($archive['path'],$this->store->owner()))->read();
                if(($history['id']??null)!==$archive['id']||
                    !in_array($history['state']??null,['completed','failed','cancelled','interrupted'],true)||
                    ($history['restored']??null)!==true||($history['search']??null)!=='synthesis'||
                    !is_array($history['profiles']??null)||count($history['profiles'])>64||
                    $this->synthesisMemory([],$history)['scope']!==$basis['scope'])continue;
                if($history['state']==='completed'){
                    $rows=[];
                    foreach($history['profiles']as $profile)if(is_array($profile['components']??null)&&is_array($profile['runs']??null)&&!isset($profile['components']['custom_scope']))
                        $rows[]=['recipe'=>$profile['components'],'runs'=>$profile['runs']];
                    try{$add(NfqwsStrategySynthesis::bestForRetest($rows,$goal));}catch(Throwable $e){}
                }
                foreach($history['profiles']as $profile){
                    try{if(is_array($profile['components']??null))$coverage([NfqwsStrategySynthesis::key($profile['components'])]);}catch(Throwable $e){}
                }
                // A restored failed/cancelled round carries preceding proposals,
                // not its partial measurements or an invented successful score.
                $memory($history['synthesis_memory']??null);
            }catch(Throwable $e){continue;} // Preserve unreadable/foreign history; never repair it.
        }
        return $out;
    }
    /** Keep this series' completed-round coverage without enlarging its
     * persisted 8-recipe/64-key memory or reusing old measurement scores. */
    private function synthesisPreviouslyExplored(array $job):array
    {
        $keys=array_fill_keys($this->synthesisExplored,true);
        if(!isset($job['series']))return $keys;
        $series=$job['series'];$total=NfqwsStrategyPickerRequest::rounds((string)($job['rounds']??1));
        $number=$series['current']??null;
        if(!is_int($number)||$number<1||$number>$total||($series['total']??null)!==$total||
            ($series['completed']??null)!==$number-1)throw new RuntimeException('source_changed');
        $basis=$this->synthesisMemory([],$job);
        for($n=1;$n<$number;$n++){
            $round=$this->store->round($n)->read();$memory=$round['synthesis_memory']??null;
            if(($round['id']??null)!==($job['id']??null)||($round['series_round']??null)!==$n||
                ($round['state']??null)!=='completed'||($round['restored']??null)!==true||
                !is_array($memory)||array_diff(array_keys($memory),array_keys($basis))||
                ($memory['version']??null)!==$basis['version']||!NfqwsStrategySynthesis::compatibleMemory($memory['knowledge_version']??null)||
                ($memory['scope']??null)!==$basis['scope']||!is_array($memory['explored']??null)||
                !array_is_list($memory['explored'])||count($memory['explored'])>64)throw new RuntimeException('source_changed');
            foreach($memory['explored']as $key){
                if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('source_changed');
                $keys[$key]=true;
            }
        }
        return $keys;
    }
    /** The series controller supplies only a completed, restored round it just archived. */
    private function synthesisPreviousWinner(array $round):?array
    {
        if(($round['goal']??null)!==NfqwsStrategyPickerGoals::MAIN_SERVICES||
            ($round['state']??null)!=='completed'||($round['restored']??null)!==true||
            !is_string($round['winner']??null))return null;
        $availability=$this->synthesisAvailabilityPolicy($round);
        if(!$availability&&(($round['generation']['from_zero']['eligible']??null)!==true||
            ($round['generation']['versus_current']['eligible']??null)!==true||
            ($round['generation']['versus_stock']['eligible']??null)!==true))return null;
        foreach($round['profiles']as $profile){
            if(($profile['id']??'').':'.($profile['recipe']??'')!==$round['winner'])continue;
            $recipe=$profile['components']??null;
            if(($profile['source']??null)!=='synthesis'||($profile['sample_type']??null)!=='repeated'||
                ($profile['rank']['eligible']??null)!==true||!is_array($profile['runs']??null)||count($profile['runs'])!==2||!is_array($recipe)||
                isset($recipe['custom_scope'])||($recipe['basis']??'empty')!=='empty'||
                $profile['recipe']!=='s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16))
                throw new RuntimeException('source_changed');
            $this->synthesisCheckRecordedProfile($round,$profile);
            if($availability){
                $rank=NfqwsStrategySynthesis::serviceAvailability($profile['runs'],$round['goal']);
                if(!$rank['eligible']||$rank!==($round['generation']['availability']??null)||$rank!==$profile['rank'])
                    throw new RuntimeException('source_changed');
            }
            // An SNI learned in a setup round is not carried into another round.
            if(isset($recipe['tls']['tls_sni']))return null;
            foreach($recipe['overrides']??[]as $rule)if(isset($rule['component']['tls_sni']))return null;
            return $recipe;
        }
        throw new RuntimeException('source_changed');
    }
    private function synthesisFinalistSeed(array $entry,array $job):array
    {
        $source=$this->store->profileRoot($job['id']).'/'.$entry['id'];
        return NfqwsStrategyPickerResources::snapshotMutable($entry,$source,$this->store->owner(),$this->store);
    }
    private function synthesisFinalistAuto(array $entry,array $job):array
    {
        return array_map(static fn($file)=>$file['sha256'],$this->synthesisFinalistSeed($entry,$job));
    }
    /** Only promote a paired trial returned by this round, with its original sealed evidence. */
    private function synthesisReuseFinalist(array $retest,array $entry,array $recipe,array $controls):?array
    {
        $this->checkpoint();$this->assertOriginal();$job=$this->store->read();
        $profile=$retest['profile'];$ref=$profile['measured_reference'];
        if($entry!==$retest['entry']||self::expectedResourcesDigest($job)!==$retest['resources'])return null;
        $bound=$entry;$bound['config']=NfqwsStrategySynthesis::bind($recipe,$entry['config']);
        if($bound['config']!==$profile['variant']||hash('sha256',$this->candidate($bound))!==$profile['config_sha256'])return null;
        $runs=$profile['runs'];
        if(count($runs)!==2)return null;
        $targets=$runs[0]['targets']??null;$context=$runs[0]['context_sha256']??null;
        if(!is_string($targets)||!is_string($context))return null;
        foreach(array_merge([$profile],$controls)as $measured)foreach($measured['runs']as $run)
            if(($run['targets']??null)!==$targets||($run['context_sha256']??null)!==$context)return null;
        if($this->synthesisFinalistAuto($entry,$job)!==$retest['auto'])return null;
        $saved=$this->synthesisMeasuredSelection($job['id'],$ref['id'],$job);
        if($saved['item']['reference']!==$ref||$saved['item']['round']!==($job['series']['current']??1)||
            $saved['profile']!==array_diff_key($profile,['measured_reference'=>true]))
            throw new RuntimeException('source_changed');
        $this->checkpoint();return $profile;
    }
    private function synthesisWork():void
    {
        $job=$this->store->read();$total=NfqwsStrategyPickerRequest::rounds((string)($job['rounds']??1));
        $refining=isset($job['seed_job']);
        if($total===1){
            if($refining)$this->synthesisRefinementRound(1);else $this->synthesisRound();
            $this->phase('complete',['state'=>'completed','finished_at'=>time(),'progress'=>100]);return;
        }
        $series=['total'=>$total,'current'=>1,'completed'=>0,'selected'=>null,'runs'=>[],'archive_version'=>2];$best=null;$priority=null;$bestTie=null;$previousWinner=null;
        $this->phase('synthesis_setup',['series'=>$series]);
        for($number=1;$number<=$total;$number++){
            if($number>1){
                // The same existing work/guard pair still owns the series.
                // Each round starts only after actual original restoration,
                // a fresh source/admission check, and no pending actuator.
                $this->checkpoint();$this->assertOriginal();$this->preflight();
                $next=$this->store->read();NfqwsStrategyPickerConcurrency::admit($next,true);
                if(($next['restored']??false)!==true||($next['actuator']??null)!==null||
                    ($next['engine_trial']??null)!==null||($next['custom_worker']??null)!==null||
                    ($next['custom_sample_pending']??null)!==null||($next['custom_sample_cleanup']??null)!==null)
                    throw new RuntimeException('recovery_required');
                foreach(['profiles','skipped']as $key)$next[$key]=[];
                foreach(['winner','generated','generation','matrix','current_basis_entry','active_recipe',
                    'custom_sample_refs','custom_sample_attempts','custom_manifest','custom_manifest_sha256','custom_samples_retired']as $key)unset($next[$key]);
                $next['winner']=null;$next['state']='running';$next['progress']=0;
                $series['current']=$number;$series['selected']=null;$next['series']=$series;$this->store->write($next);
            }
            $roundTie=null;
            if($refining)$this->synthesisRefinementRound($number);else $roundTie=$this->synthesisRound($previousWinner);
            $this->checkpoint();$this->assertOriginal();$done=$this->store->read();
            if(($done['restored']??false)!==true)throw new RuntimeException('recovery_required');
            $archive=$this->store->round($number);
            if($archive->read()!==null)throw new RuntimeException('source_changed');
            $report=$done;$report['state']='completed';$report['phase']='complete';$report['finished_at']=time();$report['series_round']=$number;
            $archive->write($report);
            foreach(['generated-auto.json','winner-auto.json']as $name){$seed=$this->store->read($name);if($seed!==null)$archive->write($seed,$name);}
            if(!$refining&&$number<$total)$previousWinner=$this->synthesisPreviousWinner($report);
            $rank=$done['generation'][$refining?'versus_seed':'versus_current']??[];
            $quality=[(int)($rank['eligible']??false),(int)in_array($rank['reason']??null,['improved','no_improvement','goal_no_improvement'],true),
                (int)($done['generation']['verified']??false),(int)($rank['gain']??0)];
            if($this->synthesisAvailabilityPolicy($done)){
                $rank=$done['generation']['availability'];
                $quality=[(int)$rank['eligible'],$rank['gain']];
            }else{
                $roundTie=null;
                if(isset($done['generation']['versus_stock']))array_unshift($quality,(int)isset($done['winner']),
                    (int)$done['generation']['versus_stock']['eligible'],$done['generation']['versus_stock']['gain']);
            }
            if($best===null||$quality>$priority||($quality===$priority&&
                NfqwsStrategySynthesis::compareServiceTiePriority($roundTie,$bestTie)>0)){
                $best=$number;$priority=$quality;$bestTie=$roundTie;
            }
            $series['completed']=$number;$series['runs'][]=['number'=>$number,'state'=>'completed','restored'=>true,
                'winner'=>$done['winner']??null,'generated'=>$done['generated']??null,'comparison'=>$rank,'tested'=>$done['matrix']['tested']??0];
            $this->phase('series_between',['series'=>$series,'progress'=>0]);
        }
        $selectedStore=$this->store->round($best);$selected=$selectedStore->read();
        $current=$this->store->read();
        // Keep the latest physical Config/resource bindings. Only the selected
        // round's measured result and its own immutable copied kit return here.
        foreach(['profiles','skipped','winner','generated','generation','matrix','current_basis_entry','active_recipe',
            'custom_sample_refs','custom_sample_attempts','custom_manifest','custom_manifest_sha256','custom_samples_retired']as $key){
            unset($current[$key]);if(array_key_exists($key,$selected))$current[$key]=$selected[$key];
        }
        $series['selected']=$best;$current['series']=$series;$this->store->write($current);
        foreach(['generated-auto.json','winner-auto.json']as $name){$seed=$selectedStore->read($name);if($seed!==null)$this->store->write($seed,$name);}
        $this->phase('complete',['state'=>'completed','finished_at'=>time(),'progress'=>100]);
    }
    private function synthesisSniSupported():bool
    {
        require_once __DIR__.'/dpi-install.php';
        return (new AsusDpiInstaller())->supportsSniMatches();
    }

    private static function synthesisSameSniContext(array $basis,array $runs):bool
    {
        $targets=$basis[0]['targets']??null;$context=$basis[0]['context_sha256']??null;
        if(!is_string($targets)||!is_string($context)||!$runs)return false;
        foreach($runs as $run)if(($run['targets']??null)!==$targets||($run['context_sha256']??null)!==$context)return false;
        return true;
    }

    private static function synthesisPhaseProgress(int $start,int $end,int $completed,int $total):int
    {
        return $start+intdiv(($end-$start)*min($completed,$total),max(1,$total));
    }

    private function synthesisRound(?array $previousWinner=null):?array
    {
        $this->synthesisAdmission();
        $j=$this->store->read();$custom=$this->synthesisCustom($j);$customOnly=$custom?($j['custom_only']??false):false;
        $goal=$j['goal']??'all';
        $mainServices=!$custom&&($j['goal']??'all')===NfqwsStrategyPickerGoals::MAIN_SERVICES;
        if(!is_bool($customOnly))throw new RuntimeException('invalid_request');
        $matrix=NfqwsStrategySynthesis::matrix($j['budget']);
        // The existing custom artifact limit includes warm-ups, two controls,
        // repeated leaders and the final verification. Do not raise that cap.
        if($custom)$matrix['max_trials']=min(11,$matrix['max_trials']);
        $history=$this->synthesisHistoryRecipes($j['goal']??'all');
        $summary=$matrix;unset($summary['initial']);$summary+=['tested'=>0,'stopped_by_budget'=>false,'history_candidates'=>count($history),'best_retested'=>0];
        $this->phase('synthesis_setup',['state'=>'running','matrix'=>$summary,'synthesis_memory'=>$this->synthesisMemory($history,null,$this->synthesisExplored)]+($custom?[]:['progress'=>0]));$lib=$this->library();$captured=$lib->capture('Исходная стратегия · контроль');
        $control=$this->synthesisTrial($lib->entry($captured['id']),$captured['name'],null,2,true);
        $this->synthesisRecord($control,['eligible'=>false,'reason'=>'baseline','gain'=>0],legacyProgress:$custom);
        $this->phase('synthesis_setup',['current_basis_entry'=>$captured['id']]+($custom?[]:['progress'=>4]));
        $stock=null;
        if($mainServices&&NfqwsPlatform::current()==='asus-entware'){
            $stock=$this->synthesisTrial($lib->stock(null,true),'Стоковая стратегия · контроль',null,2);
            $this->synthesisRecord($stock,['eligible'=>false,'reason'=>'stock_baseline','gain'=>0],legacyProgress:false);
            $this->phase('synthesis_setup',['progress'=>7]);
        }
        $reference=$stock??$control;
        $scope=array_keys($control['runs'][0]['domains']);
        foreach($control['runs'][0]['probe_hosts']??[]as $host)$scope[]=$host;
        if($custom)$scope=array_merge($scope,$j['custom_hosts']);
        $scope=array_values(array_unique(array_filter(array_map([NfqwsStrategySynthesis::class,'host'],$scope))));
        $fresh=$lib->synthesis($scope);$entry=$lib->entry($fresh['id']);$searchBudget=$j['budget'];
        $searchBudget['synthesis_payloads']=NfqwsStrategySynthesis::availablePayloads($entry['config']??[]);
        $space=NfqwsStrategySynthesis::matrix($searchBudget);
        foreach(['dimensions','space_size']as $key)$summary[$key]=$space[$key];
        $blank=$this->synthesisScopeRecipe(NfqwsStrategySynthesis::blank(),$control);
        $this->synthesisSniControl=[];
        $captureSni=!$custom&&($j['series']['current']??1)===1&&$this->synthesisSniSupported();
        $none=$captureSni?$this->synthesisTrial($entry,'Без методов обхода · контроль',$blank,2,true,
            sniControl:true,sniTargets:self::FROM_SCRATCH_SNI_TARGETS):
            $this->synthesisTrial($entry,'Без методов обхода · контроль',$blank,2,true);
        $this->synthesisRecord($none,['eligible'=>false,'reason'=>'zero_baseline','gain'=>0],legacyProgress:$custom);
        if(!$custom)$this->phase('synthesis_setup',['progress'=>10]);
        $sniQueue=NfqwsStrategySynthesis::measuredSniQueue($none['runs'],$goal,$this->synthesisSniControl);
        $sniControl=$sniQueue[0]??null;$sniBest=null;$sniPriority=null;$sniPairedControl=null;
        $sniVariants=array_fill_keys(array_map([NfqwsStrategySynthesis::class,'key'],array_slice($sniQueue,1)),true);
        if($captureSni)$summary+=['sni_candidates'=>0,'sni_paired_retest'=>0];
        $observations=[$this->synthesisObservation($none,$blank)];$improvements=[];$seen=[NfqwsStrategySynthesis::key($blank)=>true];
        $previouslyExplored=$this->synthesisPreviouslyExplored($j);
        // New generation starts from the independent empty kit. The captured
        // original is a comparison/restoration control, never a candidate base.
        $seedLimit=max(3,intdiv($matrix['max_trials'],2));
        $remainingCoarse=NfqwsStrategySynthesis::queue($searchBudget,$history,$this->synthesisExplored,null,$j['goal']??'all',$matrix['max_trials']);
        $remainingCoarse=array_merge($sniQueue,$remainingCoarse);
        $queue=array_splice($remainingCoarse,0,$seedLimit);$tested=0;
        $oldKeys=array_fill_keys(array_map([NfqwsStrategySynthesis::class,'key'],$history),true);
        $summary['policy_version']=$custom?'from-scratch-adaptive-v4':self::SERVICE_AVAILABILITY_POLICY;
        $summary['coarse_candidates']=count($queue);$summary['feedback_batches']=0;$summary['history_available']=count($history);
        $summary['history_candidates']=count(array_filter($queue,fn($r)=>isset($oldKeys[NfqwsStrategySynthesis::key($r)])));
        $summary['current_basis_candidates']=count(array_filter($queue,fn($r)=>($r['basis']??'empty')==='current'));
        $feedbackAt=null;
        while($tested<$matrix['max_trials']){
            $this->checkpoint();if(!$this->synthesisTime()){$summary['stopped_by_budget']=true;break;}
            if(!$queue){
                $feedbackAt=$tested;
                $queue=array_merge(NfqwsStrategySynthesis::refine($observations,$searchBudget,$j['goal']??'all',$customOnly),$remainingCoarse);
                if($mainServices&&($scoped=NfqwsStrategySynthesis::youtubeScopedCandidate(
                    $observations,$reference,$searchBudget,$previouslyExplored+$seen))!==null)array_unshift($queue,$scoped);
                $remainingCoarse=[];$summary['feedback_batches']++;$this->phase('discovering',['matrix'=>$summary]);
            }
            $recipe=null;while($queue){$r=$this->synthesisScopeRecipe(array_shift($queue),$control);$key=NfqwsStrategySynthesis::key($r);if(!isset($previouslyExplored[$key])&&!isset($seen[$key])){$recipe=$r;$seen[$key]=true;break;}}
            if($recipe===null){
                // The archive filter may empty a batch. Refill once for
                // the observations collected so far, then stop if still empty.
                if($feedbackAt===$tested)break;
                continue;
            }
            $tested++;
            $this->synthesisExplored=array_slice(array_values(array_unique(array_merge([NfqwsStrategySynthesis::key($recipe)],$this->synthesisExplored))),0,64);
            $this->phase('discovering',['synthesis_memory'=>$this->synthesisMemory($history,null,$this->synthesisExplored)]);
            try{
                $current=($recipe['basis']??'empty')==='current';
                $p=$this->synthesisTrial($current?$lib->entry($captured['id']):$entry,($current?'Улучшение исходной стратегии · ':'Вариант обхода · ').$tested,$recipe,1,true);
                if(isset($sniVariants[$key])){
                    $summary['sni_candidates']++;
                    if(self::synthesisSameSniContext($none['runs'],$p['runs'])){
                        $host=$sniControl['overrides'][0]['domains'][0];$scopeGain=0;
                        foreach(['tls12','tls13']as $column){
                            if($none['runs'][0]['domains'][$host][$column]===false&&$none['runs'][1]['domains'][$host][$column]===false&&
                                ($p['runs'][0]['domains'][$host][$column]??null)===true)$scopeGain++;
                        }
                        $priority=[$scopeGain,NfqwsStrategySynthesis::serviceAvailability($p['runs'],$goal,1)['gain']];
                        if($sniPriority===null||$priority>$sniPriority){$sniPriority=$priority;$sniBest=$recipe;}
                    }
                }elseif($current)$improvements[]=['recipe'=>$recipe,'runs'=>$p['runs']];
                else $observations[]=$this->synthesisObservation($p,$recipe);
                $this->synthesisRecord($p,['eligible'=>false,'reason'=>'exploratory','gain'=>0],legacyProgress:$custom);
            }catch(Throwable $e){
                if($custom||in_array($e->getMessage(),['cancelled','timed_out','source_changed','insufficient_memory','guard_lost'],true))throw $e;
                $this->stopOwnedProbe();$this->service('stop');$this->config->restore();$this->phase('discovering',['restored'=>false]);$this->skip('matrix-'.$tested,$e);
            }
            $summary['tested']=$tested;$summary['distinct_programs']=count($seen)-1;
            $progress=self::synthesisPhaseProgress(10,70,$tested,$matrix['max_trials']);
            $this->phase('discovering',['matrix'=>$summary]+($custom?[]:['progress'=>$progress]));
        }
        $repeated=[$observations[0]];$repeatedImprovements=[];$repeatedComposite=null;$compositeGain=-1;
        $currentRecipes=$custom?[]:NfqwsStrategySynthesis::bestImprovements($improvements,$control,$j['goal']??'all',3);
        $retest=array_merge($currentRecipes,NfqwsStrategySynthesis::bestForRetest($observations,$j['goal']??'all',$customOnly,$custom?3:4-count($currentRecipes)));
        if(!$custom&&($whole=NfqwsStrategySynthesis::bestAvailableRecipe($observations,$goal,1))!==null){
            $ordered=[NfqwsStrategySynthesis::key($whole)=>$whole];
            foreach($retest as $recipe)$ordered[NfqwsStrategySynthesis::key($recipe)]=$recipe;
            $retest=array_slice(array_values($ordered),0,4);
        }
        $sniControlKey=null;$sniBestKey=null;
        if($sniBest!==null){
            $sniControlKey=NfqwsStrategySynthesis::key($sniControl);$sniBestKey=NfqwsStrategySynthesis::key($sniBest);
            $ordered=[$sniControlKey=>$sniControl,$sniBestKey=>$sniBest];
            foreach($retest as $recipe)$ordered[NfqwsStrategySynthesis::key($recipe)]=$recipe;
            $retest=array_slice(array_values($ordered),0,4);
        }
        $paired=[];
        if(!$custom)$this->phase('assembling',['progress'=>70]);
        foreach($retest as $recipe){
            $this->checkpoint();$current=($recipe['basis']??'empty')==='current';$key=NfqwsStrategySynthesis::key($recipe);
            $candidateEntry=$current?$lib->entry($captured['id']):$entry;
            $p=$this->synthesisTrial($candidateEntry,'Лучшие варианты · повторная проверка',$recipe,2,true);
            if($stock!==null&&isset($p['measured_reference'])){
                $trialJob=$this->store->read();
                $paired[$key]=['profile'=>$p,'entry'=>$candidateEntry,
                    'resources'=>self::expectedResourcesDigest($trialJob),'auto'=>$this->synthesisFinalistAuto($candidateEntry,$trialJob)];
            }
            if($key===$sniControlKey||$key===$sniBestKey){
                $summary['sni_paired_retest']++;
                if($key===$sniControlKey)$sniPairedControl=$p['runs'];
            }
            if($key===$sniBestKey){
                if($sniPairedControl!==null&&self::synthesisSameSniContext($none['runs'],$sniPairedControl)&&
                    self::synthesisSameSniContext($none['runs'],$p['runs'])&&
                    NfqwsStrategySynthesis::refinementRank($sniPairedControl,$p['runs'],$goal)['eligible'])
                    $repeated[]=$this->synthesisObservation($p,$recipe);
            }elseif($current)$repeatedImprovements[]=['recipe'=>$recipe,'runs'=>$p['runs']];
            elseif($custom&&($recipe['overrides']??[])!==[]){
                // The joint observer accepts base discovery recipes only.
                // Compare a freshly repeated composite as a whole through
                // the existing artifact-backed final-quality comparison.
                $rank=$this->synthesisRank($none,$p,$j['goal']??'all');
                if($rank['eligible']&&$rank['gain']>$compositeGain){$repeatedComposite=$recipe;$compositeGain=$rank['gain'];}
            }else $repeated[]=$this->synthesisObservation($p,$recipe);
            $this->synthesisRecord($p,['eligible'=>false,'reason'=>'retested','gain'=>0],legacyProgress:$custom);
            $summary['best_retested']++;
            $progress=self::synthesisPhaseProgress(70,85,$summary['best_retested'],count($retest));
            $this->phase('assembling',['matrix'=>$summary]+($custom?[]:['progress'=>$progress]));
        }
        $this->phase('assembling',$custom?[]:['progress'=>85]);
        $finalists=$custom?[$repeatedComposite??NfqwsStrategySynthesis::assemble($repeated,$j['goal']??'all',$matrix['max_rules'],$customOnly)]:
            NfqwsStrategySynthesis::finalists($repeated,$repeatedImprovements,$control,$j['goal']??'all',$matrix['max_rules'],$stock);
        if(!$custom&&($available=NfqwsStrategySynthesis::bestAvailableRecipe($repeated,$goal,2))!==null){
            $ordered=[NfqwsStrategySynthesis::key($available)=>$available];
            foreach($finalists as $recipe)$ordered[NfqwsStrategySynthesis::key($recipe)]=$recipe;
            // Keep the strongest paired result and leave room for an assembled
            // candidate under the existing MAIN two-finalist limit.
            $finalists=array_slice(array_values($ordered),0,$mainServices?2:max(1,count($finalists)));
        }
        $carriedKey=null;
        if($stock!==null&&$previousWinner!==null){
            $carriedKey=NfqwsStrategySynthesis::key($previousWinner);$ordered=[$carriedKey=>$previousWinner];
            foreach($finalists as $recipe)$ordered[NfqwsStrategySynthesis::key($recipe)]=$recipe;
            $finalists=array_slice(array_values($ordered),0,2);
        }
        // Check the optional promotion last so another finalist cannot change its AUTO files afterwards.
        $reuseKey=null;
        foreach($finalists as $i=>$recipe){
            $key=NfqwsStrategySynthesis::key($recipe);
            if($key===$carriedKey||!isset($paired[$key]))continue;
            unset($finalists[$i]);$finalists[]=$recipe;$reuseKey=$key;break;
        }
        $choice=null;$summary['finalists_tested']=0;$summary['finalists_reused']=0;
        $contexts=$stock===null?[]:[$control,$none,$stock];
        foreach($finalists as $proposed){
            $current=($proposed['basis']??'empty')==='current';$candidateEntry=$current?$lib->entry($captured['id']):$entry;
            $key=NfqwsStrategySynthesis::key($proposed);
            $measured=$key===$reuseKey?$this->synthesisReuseFinalist($paired[$key],$candidateEntry,$proposed,$contexts):null;
            $reused=$measured!==null;
            $measured??=$this->synthesisTrial($candidateEntry,'Собранная стратегия · повторная проверка',$proposed,2,true);
            if($stock!==null)$contexts[]=$measured;
            $this->synthesisExplored=array_slice(array_values(array_unique(array_merge([$key],$this->synthesisExplored))),0,64);
            $zeroRank=$this->synthesisRank($none,$measured,$j['goal']??'all');$originalRank=$this->synthesisRank($control,$measured,$j['goal']??'all');
            $stockRank=$stock===null?null:$this->synthesisRank($stock,$measured,$j['goal']??'all');
            $availability=$custom?null:NfqwsStrategySynthesis::serviceAvailability($measured['runs'],$goal);
            $this->synthesisRecord($measured,$availability??$originalRank,$reused,legacyProgress:$custom);$summary[$reused?'finalists_reused':'finalists_tested']++;
            $priority=$availability===null
                ?NfqwsStrategySynthesis::finalistPriority($originalRank,$zeroRank,$proposed,$mainServices)
                :[(int)$availability['eligible'],$availability['gain']];
            $tie=$availability===null||$availability['reason']==='incomparable_result'?null:
                NfqwsStrategySynthesis::serviceTiePriority($measured['runs'],2,NfqwsStrategySynthesis::cost($proposed),
                    ['versus_current'=>$originalRank,'versus_stock'=>$stockRank,'from_zero'=>$zeroRank]);
            if($choice===null||$priority>$choice['priority']||($priority===$choice['priority']&&
                NfqwsStrategySynthesis::compareServiceTiePriority($tie,$choice['tie'])>0)){
                $choice=['priority'=>$priority,'tie'=>$tie,'recipe'=>$proposed,'final'=>$measured,
                    'from_zero'=>$zeroRank,'versus_current'=>$originalRank,'versus_stock'=>$stockRank,'availability'=>$availability];
                $choice['verified']=$availability['eligible']??($zeroRank['eligible']&&in_array($originalRank['reason'],['improved','no_improvement'],true));
                if($choice['verified']){
                    // A later finalist can reset AUTO in this same empty kit.
                    // Preserve the selected pair's stopped, journal-bound bytes now.
                    try{$choice['auto']=$this->synthesisFinalistSeed($candidateEntry,$this->store->read());}
                    catch(RuntimeException $e){
                        if($e->getMessage()!=='output_limit')throw $e;
                        $choice['auto_error']=$e;
                    }
                }
            }
            if(!$custom){
                $done=$summary['finalists_tested']+$summary['finalists_reused'];
                $progress=self::synthesisPhaseProgress(85,95,$done,count($finalists));
                $this->phase('assembling',['matrix'=>$summary,'progress'=>$progress]);
            }
        }
        if($choice===null){
            // The measured pass-through is the control and stays in its own row.
            $noChoice=['eligible'=>false,'reason'=>'goal_no_improvement','gain'=>0];
            $choice=['recipe'=>$blank,'final'=>$none,'from_zero'=>$noChoice,'versus_current'=>$noChoice,
                'versus_stock'=>$stock===null?null:$this->synthesisRank($stock,$none,$j['goal']??'all'),
                'availability'=>$custom?null:['eligible'=>false,'reason'=>'services_unconfirmed','gain'=>0,'services'=>[]]];
        }
        $recipe=$choice['recipe'];$final=$choice['final'];
        $fromZero=$choice['from_zero'];$versusCurrent=$choice['versus_current'];$versusStock=$choice['versus_stock'];
        $key=$final['id'].':'.$final['recipe'];$generated=null;$winner=null;
        $availability=$choice['availability'];
        $verified=$choice['verified']??false;
        if($verified){
            if(isset($choice['auto_error']))throw $choice['auto_error'];
            $generated=$key;
            $seed=['id'=>$j['id'],'generated'=>$key,'files'=>$choice['auto']];$this->store->write($seed,'generated-auto.json');
            if($availability['eligible']??$versusCurrent['eligible']){
                $winner=$key;unset($seed['generated']);$seed['winner']=$key;$this->store->write($seed,'winner-auto.json');
            }
        }
        $leaders=NfqwsStrategySynthesis::bestForRetest($repeated,$j['goal']??'all',$customOnly);
        // The final composite already has its artifact-backed comparison. It
        // is a proposal here, never a fabricated per-method observation.
        $proposals=$generated!==null||($availability['gain']??0)>0?[$recipe]:[];
        $memory=$this->synthesisMemory(array_merge($proposals,$currentRecipes,$leaders,$history),null,$this->synthesisExplored);
        $generation=[
            'independent_of_catalog'=>true,'knowledge_version'=>NfqwsStrategySynthesis::VERSION,'from_zero'=>$fromZero,'versus_current'=>$versusCurrent,'overrides'=>count($recipe['overrides']),
            'scope_guard_rules'=>isset($recipe['custom_scope'])?2:0,'custom_profile_count'=>count($recipe['overrides'])+(isset($recipe['custom_scope'])?2:0),'verified'=>$generated!==null];
        if($versusStock!==null)$generation['versus_stock']=$versusStock;
        if($availability!==null)$generation['availability']=$availability;
        $this->phase('restoring',['state'=>'restoring','winner'=>$winner,'generated'=>$generated,'matrix'=>$summary,'synthesis_memory'=>$memory,'generation'=>$generation]+($custom?[]:['progress'=>95]));
        $this->restore();
        // The series compares the round that just restored, including a partial
        // finalist with no saved winner. No new journal fields or Apply proof.
        return $choice['tie']??null;
    }
    private function synthesisMeasuredSelection(string $id,string $result,?array $job=null,?NfqwsStrategyPickerState $source=null):array
    {
        $source??=$this->store;$job??=$source->read();$items=[];
        if(($job['id']??null)!==$id)throw new RuntimeException('stale_state');
        foreach($job['measured_results']??[]as $item)if(($item['id']??null)===$result)$items[]=$item;
        if(count($items)!==1)throw new RuntimeException('invalid_request');$item=$items[0];
        if(($item['reference']['id']??null)!==$result)throw new RuntimeException('source_changed');
        $measurement=$source->measuredResult($item['reference'],$id);$profile=$measurement['profile']??null;
        $raw=is_string($measurement['native_config_base64']??null)?base64_decode($measurement['native_config_base64'],true):false;
        if(($measurement['kind']??null)!=='measurement'||!is_array($profile)||!is_string($raw)||
            hash('sha256',$raw)!==($profile['config_sha256']??null)||($measurement['round']??null)!==($item['round']??null)||
            ($profile['name']??null)!==($item['name']??null)||($profile['sample_type']??null)!==($item['sample_type']??null)||
            ($measurement['binding']??null)!==array_intersect_key($job,array_flip(['request_id','boot','original_sha256','resources_sha256'])))
            throw new RuntimeException('source_changed');
        NfqwsStrategyPickerConcurrency::verifyRuns($job,[$profile]);
        if(($item['document']??null)!==null){
            $doc=$source->measuredResult($item['document'],$id);
            if(($doc['kind']??null)!=='profile'||($doc['measurement']??null)!==$item['reference']||
                ($doc['round']??null)!==$item['round']||
                ($doc['config_sha256']??null)!==$profile['config_sha256'])throw new RuntimeException('source_changed');
        }
        return ['job'=>$job,'item'=>$item,'profile'=>$profile,'raw'=>$raw];
    }
    private const MEASURED_TERMINAL_STATES=['completed','failed','cancelled','interrupted','applied'];

    private static function synthesisMeasuredExportable(array $job,array $item):bool
    {
        return is_array($item['document']??null)&&($job['restored']??false)===true&&
            ($job['engine_trial']??null)===null&&($job['actuator_intent']??null)===null&&($job['actuator_attention']??null)===null&&
            in_array($job['state']??null,self::MEASURED_TERMINAL_STATES,true);
    }
    private static function synthesisMeasuredRefinable(array $selected):bool
    {
        $job=$selected['job'];$item=$selected['item'];$profile=$selected['profile'];
        $recipe=$profile['components']??null;
        return self::synthesisMeasuredExportable($job,$item)&&($job['search']??null)==='synthesis'&&
            ($job['library_namespace']??null)==='job-v1'&&!array_key_exists('custom_hosts',$job)&&
            ($profile['source']??null)==='synthesis'&&is_array($recipe)&&($recipe['basis']??'empty')==='empty'&&
            !isset($recipe['custom_scope'])&&($profile['recipe']??null)==='s-'.substr(NfqwsStrategySynthesis::key($recipe),0,16);
    }
    private function synthesisRefinementBinding(array $selected,NfqwsDeviceProfilesLibrary $library):array
    {
        if(!self::synthesisMeasuredRefinable($selected))throw new RuntimeException('synthesis_unverified');
        $entry=$library->entry($selected['profile']['id']);
        if(($entry['mutable_files']??null)!==['lists/synthesis-auto.list']||
            ($entry['files']['lists/synthesis-auto.list']??null)!==hash('sha256',''))
            throw new RuntimeException('synthesis_unverified');
        return ['reference'=>$selected['item']['reference'],'document'=>$selected['item']['document'],
            'entry_sha256'=>hash('sha256',json_encode($entry,JSON_THROW_ON_ERROR)),
            'config_sha256'=>$selected['profile']['config_sha256']];
    }
    /** Resume a closed attempt that never reached its first baseline. */
    private function synthesisClosedSniTimeout(array $job):bool
    {
        if(($job['state']??null)!=='failed'||($job['code']??null)!=='detector_failed'||
            ($job['failure_diagnostics']['phase']??null)!=='warming'||($job['matrix']['tested']??null)!==0||
            !is_int($job['matrix']['previously_tested']??null)||$job['matrix']['previously_tested']<1||
            ($job['measured_results']??[])!==[]||($job['profiles']??null)!==[])return false;
        $id=$job['dpi_job']??null;$request=$job['dpi_request']??null;
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_string($request))return false;
        try{
            $store=new AsusDpiStore();$before=$store->status(false);
            if($before['active']!==null)return false;
            $rows=array_values(array_filter($before['history'],static fn($row)=>($row['id']??null)===$id));
            if(count($rows)!==1)return false;$row=$rows[0];
            if(($row['request_id']??null)!==$request||($row['state']??null)!=='timed_out'||
                ($row['boot_id']??null)!==($job['boot']??null)||($row['params']['tests']??null)!==[2,3,4]||
                ($row['native_available']??null)!==true)return false;
            $native=json_decode($store->readNative($id),true,32,JSON_THROW_ON_ERROR);
            $after=$store->status(false);$same=array_column($after['history'],null,'id')[$id]??null;
            return $after['active']===null&&is_array($same)&&
                array_diff_key($same,['last_wall'=>true])===array_diff_key($row,['last_wall'=>true])&&
                is_array($native)&&self::synthesisSniWarmupTimeout($native);
        }catch(Throwable){return false;}
    }
    private function synthesisRefinementSource(array $selection,array $current):NfqwsStrategyPickerState
    {
        $id=$selection['seed_job'];
        if(($current['id']??null)===$id)return $this->store;
        $terminal=($current['state']??null)==='completed'&&($current['code']??null)===null||
            ($current['state']??null)==='cancelled'&&($current['code']??null)==='cancelled'||
            $this->synthesisClosedSniTimeout($current);
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!$terminal||($current['restored']??null)!==true||
            ($current['seed_job']??null)!==$id||($current['seed_results']??null)!==$selection['seed_results']||
            !is_array($current['measured_results']??[]))
            throw new RuntimeException('source_changed');
        foreach(['engine_trial','actuator','actuator_intent','actuator_attention','custom_worker']as $pending)
            if(($current[$pending]??null)!==null)throw new RuntimeException('source_changed');
        return new NfqwsStrategyPickerState($this->store->root.'/job-'.$id,$this->store->owner(),$this->store->configDirectory);
    }
    /** Carry tested keys, baseline references and one sealed candidate for a fresh replay. */
    private function synthesisRefinementHistory(array $job,int $round,array $seed):array
    {
        $history=$job['seed_binding'][$round-1]['history']??['tested'=>[],'controls'=>[]];
        $tested=$history['tested']??null;$controls=$history['controls']??null;
        if(!is_array($tested)||!array_is_list($tested)||!is_array($controls)||!array_is_list($controls))
            throw new RuntimeException('source_changed');
        $base=NfqwsStrategySynthesis::key($seed);$keys=[$base=>true];
        foreach($tested as $key){
            if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||isset($keys[$key]))
                throw new RuntimeException('source_changed');
            $keys[$key]=true;
        }
        $matched=0;$entry=null;$baseline=null;$baselineReference=null;$seen=[];$checkedControl=false;$controlsAgree=true;
        $priority=null;$priorityScore=null;$inconclusive=null;$replayed=$history['priority']['key']??null;
        $catalog=$job['measured_results']??[];
        if(!array_is_list($catalog))throw new RuntimeException('source_changed');
        foreach($catalog as $item){
            if(($item['round']??null)!==$round)continue;
            if(!is_string($item['id']??null))throw new RuntimeException('source_changed');
            $selected=$this->synthesisMeasuredSelection($job['id'],$item['id'],$job);
            $profile=$selected['profile'];$recipe=$profile['components']??null;
            if(($profile['source']??null)!=='synthesis'||($profile['sample_type']??null)!=='repeated'||
                count($profile['runs']??[])!==2||!is_array($recipe))throw new RuntimeException('source_changed');
            $key=NfqwsStrategySynthesis::key($recipe);
            if(($profile['recipe']??null)!=='s-'.substr($key,0,16))throw new RuntimeException('source_changed');
            if($entry===null){
                if($key!==$base||!is_string($profile['id']??null))throw new RuntimeException('source_changed');
                $entry=$profile['id'];$baseline=$profile;$baselineReference=$item['reference'];
                continue;
            }
            if(($profile['id']??null)!==$entry)throw new RuntimeException('source_changed');
            if($key===$base){
                if($checkedControl||$matched===0||$profile['name']!==$baseline['name']||
                    $profile['config_sha256']!==$baseline['config_sha256'])
                    throw new RuntimeException('source_changed');
                $checkedControl=true;
                $controlsAgree=NfqwsStrategySynthesis::refinementControlsAgree($baseline['runs'],$profile['runs']);
                if(!$controlsAgree&&$inconclusive!==null&&($priorityScore===null||$inconclusive['score']<$priorityScore)){
                    $priority=$inconclusive['selection'];$priorityScore=$inconclusive['score'];
                }
                continue;
            }
            if(isset($seen[$key])||(isset($keys[$key])&&($matched!==0||$key!==$replayed)))
                throw new RuntimeException('source_changed');
            $seen[$key]=true;$matched++;
            if(!isset($keys[$key])){$keys[$key]=true;$tested[]=$key;}
            $inconclusive=null;$reason=$item['rank']['reason']??null;
            if(!in_array($reason,['protocol_regression','incomparable_result'],true)||
                $reason==='protocol_regression'&&$key===$replayed||!self::synthesisMeasuredRefinable($selected))continue;
            $tlsPositionHost=NfqwsStrategySynthesis::matchedTlsPositionHost($seed,$recipe);
            $score=NfqwsStrategySynthesis::refinementOpportunity($baseline['runs'],$profile['runs'],$job['goal'],$tlsPositionHost);
            if($score===null)continue;
            if($reason==='incomparable_result'){
                // A promising pair invalidated by the next changed control can be measured again.
                $inconclusive=['selection'=>$selected,'score'=>$score];
            }elseif($priorityScore===null||$score<$priorityScore){
                $priority=$selected;$priorityScore=$score;
            }
        }
        if($baselineReference!==null&&$controlsAgree)$controls[]=['job'=>$job['id'],'reference'=>$baselineReference];
        if(($job['state']??null)==='completed'){
            $prior=$job['matrix']['tested']??null;
            if(isset($job['series'])){
                $row=$job['series']['runs'][$round-1]??null;
                if(($row['number']??null)!==$round||($row['state']??null)!=='completed'||($row['restored']??null)!==true)
                    throw new RuntimeException('source_changed');
                $prior=$row['tested']??null;
            }
            if($entry===null||$prior!==$matched)throw new RuntimeException('source_changed');
        }
        $result=['tested'=>$tested,'controls'=>$controls];
        if($priority!==null){
            $result['priority']=['job'=>$job['id'],
                'key'=>NfqwsStrategySynthesis::key($priority['profile']['components'])]+
                $this->synthesisRefinementBinding($priority,$this->store->profileLibrary($job));
        }
        return $result;
    }
    private function synthesisRefinementSeed(array $selection,?array $old=null):array
    {
        $current=$old??$this->store->read();$id=$selection['seed_job'];
        $source=$this->synthesisRefinementSource($selection,$current);
        $old=$source===$this->store?$current:$source->read();
        if(($old['id']??null)!==$id||($old['goal']??null)!==$selection['goal']||
            ($old['concurrency']??'auto')!==($selection['concurrency']??'auto')||
            hash('sha256',$this->config->raw())!==($old['original_sha256']??null))
            throw new RuntimeException('source_changed');
        $library=$this->store->profileLibrary($old);$reports=[];$labels=[];$bindings=[];
        foreach($selection['seed_results']as $index=>$result){
            $selected=$this->synthesisMeasuredSelection($id,$result,$old,$source);$round=$selected['item']['round'];
            $binding=$this->synthesisRefinementBinding($selected,$library);
            $raw=$source->measuredDocument($selected['item']['document'],$id);
            AsusImportDocument::read([$raw]);
            $reports[$round]??=$this->synthesisMeasuredReport($id,$round,$source);
            $cards=array_values(array_filter($reports[$round]['cards'],static fn($card)=>$card['id']===$result&&$card['can_refine']));
            if(count($cards)!==1)throw new RuntimeException('synthesis_unverified');
            $label=$round.'-'.$cards[0]['number'];
            if($source!==$this->store){
                $prior=$current['seed_binding'][$index]??null;
                if(!is_array($prior)||array_diff_key($prior,['history'=>true])!==$binding||
                    ($current['seed_labels'][$index]??null)!==$label)throw new RuntimeException('source_changed');
                $history=$this->synthesisRefinementHistory($current,$index+1,$selected['profile']['components']);
                if($history['controls']||$history['tested'])$binding['history']=$history;
            }
            $labels[]=$label;$bindings[]=$binding;
        }
        if($this->store->read()!==$current||$source->read()!==$old)throw new RuntimeException('source_changed');
        $media=[];
        if(isset($old['youtube_media_target'])){
            $target=$old['youtube_media_target'];
            if(!NfqwsYoutubeMediaDiscovery::validTarget($target)||!is_array($old['probe_domains']??null)||
                !in_array($target,$old['probe_domains'],true))
                throw new RuntimeException('source_changed');
            $media['youtube_media_target']=$target;
        }
        return ['seed_labels'=>$labels,'seed_binding'=>$bindings]+$media;
    }
    /** Older plans may already contain the first half of a contradictory archived control. */
    private function synthesisRefinementHistoricalControl(array $selected,NfqwsStrategyPickerState $archive):?array
    {
        $profile=$selected['profile'];$job=$selected['job'];$first=$selected['item'];
        if(($profile['source']??null)!=='synthesis'||($profile['sample_type']??null)!=='repeated'||
            count($profile['runs']??[])!==2)throw new RuntimeException('source_changed');
        $matched=false;$post=null;
        foreach($job['measured_results'] as $item){
            if(($item['round']??null)!==$first['round']||($item['name']??null)!==$profile['name'])continue;
            if($item['reference']===$first['reference']){
                if($matched)throw new RuntimeException('source_changed');
                $matched=true;continue;
            }
            if(!$matched||$post!==null||!is_string($item['id']??null))throw new RuntimeException('source_changed');
            $post=$this->synthesisMeasuredSelection($job['id'],$item['id'],$job,$archive)['profile'];
            if(($post['source']??null)!=='synthesis'||($post['sample_type']??null)!=='repeated'||
                ($post['id']??null)!==$profile['id']||($post['components']??null)!==$profile['components']||
                ($post['config_sha256']??null)!==$profile['config_sha256']||count($post['runs']??[])!==2)
                throw new RuntimeException('source_changed');
        }
        if(!$matched)throw new RuntimeException('source_changed');
        return $post===null||NfqwsStrategySynthesis::refinementControlsAgree($profile['runs'],$post['runs'])?$profile['runs']:null;
    }

    private function synthesisRefinementReplaySni(array $recipe):bool
    {
        $fresh=$this->synthesisSniControl;$name=$recipe['tls']['tls_sni']??null;
        if($name!==null&&!in_array($name,$fresh,true))return false;
        foreach($recipe['overrides']??[]as $rule){
            $name=$rule['component']['tls_sni']??null;
            if($name!==null&&!in_array($name,$fresh,true))return false;
        }
        return true;
    }

    private function synthesisRefinementPriority(array $priority,array $job,array $entry,int $number):?array
    {
        $priorId=$priority['job']??null;$reference=$priority['reference']['id']??null;
        if(!is_string($priorId)||!preg_match('/^[a-f0-9]{32}$/D',$priorId)||!is_string($reference))
            throw new RuntimeException('source_changed');
        $archive=new NfqwsStrategyPickerState($this->store->root.'/job-'.$priorId,$this->store->owner(),$this->store->configDirectory);
        $previous=$this->synthesisMeasuredSelection($priorId,$reference,null,$archive);
        $prior=$previous['job'];$profile=$previous['profile'];
        $recipe=$profile['components']??null;
        if(($prior['restored']??null)!==true||($prior['seed_job']??null)!==$job['seed_job']||
            ($prior['seed_results']??null)!==$job['seed_results']||
            ($previous['item']['round']??null)!==$number||
            !in_array($previous['item']['rank']['reason']??null,['protocol_regression','incomparable_result'],true)||
            !is_array($recipe)||($priority['key']??null)!==NfqwsStrategySynthesis::key($recipe)||
            $this->synthesisRefinementBinding($previous,$this->store->profileLibrary($prior))!==array_diff_key($priority,['job'=>true,'key'=>true]))
            throw new RuntimeException('source_changed');
        AsusImportDocument::read([$archive->measuredDocument($priority['document'],$priorId)]);
        $oldPath=NfqwsDeviceProfilesPaths::readPath($this->store->profileRoot($priorId)).'/'.$profile['id'].'/';
        $newPath=NfqwsDeviceProfilesPaths::readPath($this->store->profileRoot($job['id'])).'/'.$entry['id'].'/';
        $entry['config']=NfqwsStrategySynthesis::bind($recipe,$entry['config']);
        if($this->candidate($entry)!==str_replace($oldPath,$newPath,$previous['raw']))
            throw new RuntimeException('source_changed');
        return $this->synthesisRefinementReplaySni($recipe)?$recipe:null;
    }

    private function synthesisRefinementRound(int $number):void
    {
        $this->checkpoint();$job=$this->store->read();$index=$number-1;
        $sourceId=$job['seed_job']??null;
        $result=$job['seed_results'][$index]??null;$binding=$job['seed_binding'][$index]??null;
        $label=$job['seed_labels'][$index]??null;
        if(!is_string($sourceId)||!preg_match('/^[a-f0-9]{32}$/D',$sourceId)||
            !is_string($result)||!is_array($binding)||!is_string($label)||!preg_match('/^[1-9][0-9]*-[1-9][0-9]*$/D',$label))
            throw new RuntimeException('source_changed');
        $archive=new NfqwsStrategyPickerState($this->store->root.'/job-'.$sourceId,$this->store->owner(),$this->store->configDirectory);
        $old=$archive->read();$selected=$this->synthesisMeasuredSelection($sourceId,$result,$old,$archive);
        $source=$this->store->profileLibrary($old);
        if($this->synthesisRefinementBinding($selected,$source)!==array_diff_key($binding,['history'=>true]))
            throw new RuntimeException('source_changed');
        $raw=$archive->measuredDocument($binding['document'],$sourceId);
        AsusImportDocument::read([$raw]);
        $seed=$selected['profile'];$recipe=$seed['components'];$name='Основа · '.$label;
        $excluded=array_fill_keys($binding['history']['tested']??[],true);$previousControls=[];
        foreach($binding['history']['controls']??[]as $control){
            $prior=$control['job']??null;
            if(!is_string($prior)||!preg_match('/^[a-f0-9]{32}$/D',$prior))throw new RuntimeException('source_changed');
            $history=new NfqwsStrategyPickerState($this->store->root.'/job-'.$prior,$this->store->owner(),$this->store->configDirectory);
            $oldTrial=$this->synthesisMeasuredSelection($prior,$control['reference']['id'],null,$history);
            if($oldTrial['item']['reference']!==$control['reference']||$oldTrial['item']['round']!==$number||
                ($oldTrial['job']['restored']??null)!==true||($oldTrial['job']['seed_job']??null)!==$sourceId||
                ($oldTrial['job']['seed_results'][$index]??null)!==$result||
                NfqwsStrategySynthesis::key($oldTrial['profile']['components'])!==NfqwsStrategySynthesis::key($recipe))
                throw new RuntimeException('source_changed');
            $runs=$this->synthesisRefinementHistoricalControl($oldTrial,$history);
            if($runs!==null)$previousControls[]=$runs;
        }
        $library=$this->library();$entry=$library->entry($library->copySynthesis($name,$source,$seed['id'])['id']);
        $oldPath=NfqwsDeviceProfilesPaths::readPath($this->store->profileRoot($sourceId)).'/'.$seed['id'].'/';
        $newPath=NfqwsDeviceProfilesPaths::readPath($this->store->profileRoot($job['id'])).'/'.$entry['id'].'/';
        $baselineConfig=$entry;$baselineConfig['config']=NfqwsStrategySynthesis::bind($recipe,$entry['config']);
        if($this->candidate($baselineConfig)!==str_replace($oldPath,$newPath,$selected['raw']))
            throw new RuntimeException('source_changed');

        $budget=$job['budget'];$budget['synthesis_payloads']=NfqwsStrategySynthesis::availablePayloads($entry['config']);
        $matrix=NfqwsStrategySynthesis::matrix($budget);unset($matrix['initial']);
        // Each selected source gets paired native results. Use at most the
        // ordinary discovery allowance in measured samples for its children.
        $limit=intdiv($matrix['max_trials'],2);
        $matrix['max_trials']=$limit;$matrix['tested']=0;$matrix['control_retests']=0;$matrix['stopped_by_budget']=false;
        $matrix['policy_version']='refine-measured-result-v1';
        if($excluded)$matrix['previously_tested']=count($excluded);
        $this->phase('synthesis_setup',['state'=>'running','matrix'=>$matrix]);
        $this->synthesisSniControl=[];
        $captureSni=NfqwsStrategySynthesis::canRefineMeasuredSni($recipe)&&(new AsusDpiInstaller())->supportsSniMatches();
        $baseline=$this->synthesisTrial($entry,$name,$recipe,2,true,sniControl:$captureSni);
        $this->synthesisRecord($baseline,['eligible'=>false,'reason'=>'baseline','gain'=>0]);
        $queue=NfqwsStrategySynthesis::refinementQueue($recipe,$baseline['runs'],$budget,$job['goal'],$limit,$excluded,
            $this->synthesisSniControl);
        $priority=$binding['history']['priority']??null;
        if($priority!==null&&$limit>=2){
            $candidate=$this->synthesisRefinementPriority($priority,$job,$entry,$number);
            if($candidate!==null){
                if(!isset($excluded[NfqwsStrategySynthesis::key($candidate)]))
                    throw new RuntimeException('source_changed');
                array_unshift($queue,$candidate);
            }
        }
        $best=['eligible'=>false,'reason'=>'no_improvement','gain'=>0];$bestResult=null;
        $comparison=['prior_controls'=>count($previousControls)];
        foreach($queue as $candidate){
            $this->checkpoint();
            $replay=NfqwsStrategySynthesis::key($candidate)===($priority['key']??null);
            if($matrix['tested']+$matrix['control_retests']+($replay?2:1)>$limit||
                !$this->synthesisTime($replay?2:1)){$matrix['stopped_by_budget']=true;break;}
            $position=++$matrix['tested'];
            $profile=$this->synthesisTrial($entry,'Вариант обхода · '.$position,$candidate,2,true);
            $tlsPositionHost=NfqwsStrategySynthesis::matchedTlsPositionHost($recipe,$candidate);
            $rank=NfqwsStrategySynthesis::refinementRank($baseline['runs'],$profile['runs'],$job['goal'],$seed['runs'],$tlsPositionHost);
            foreach($previousControls as $control){
                if(!in_array($rank['reason'],['improved','no_improvement'],true))break;
                $rank=NfqwsStrategySynthesis::refinementRank($baseline['runs'],$profile['runs'],$job['goal'],$control,$tlsPositionHost);
            }
            $controlChanged=false;
            if($replay||($rank['reason']==='protocol_regression'&&$matrix['control_retests']===0&&
                $matrix['tested']<$limit&&$this->synthesisTime()&&
                NfqwsStrategySynthesis::refinementOpportunity($baseline['runs'],$profile['runs'],$job['goal'],$tlsPositionHost)!==null)){
                $post=$this->synthesisTrial($entry,$name,$recipe,2,true);
                if($post['config_sha256']!==$baseline['config_sha256'])throw new RuntimeException('source_changed');
                $this->synthesisRecord($post,['eligible'=>false,'reason'=>'baseline','gain'=>0]);
                $matrix['control_retests']++;
                $controlChanged=!NfqwsStrategySynthesis::refinementControlsAgree($baseline['runs'],$post['runs']);
                if($controlChanged){
                    $comparison['control_changed']=true;
                    $rank=['eligible'=>false,'reason'=>'incomparable_result','gain'=>0];
                }
            }
            $this->synthesisRecord($profile,$rank);
            if($rank['eligible']&&$rank['gain']>$best['gain']){
                $best=$rank;$bestResult=$profile['measured_reference']['id']??null;
            }elseif($bestResult===null&&$rank['reason']==='incomparable_result'&&$position===1)$best=$rank;
            elseif($bestResult===null&&$best['reason']==='incomparable_result'&&$rank['reason']!=='incomparable_result')
                $best=['eligible'=>false,'reason'=>'no_improvement','gain'=>0];
            $this->phase('discovering',['matrix'=>$matrix]);
            if($controlChanged){
                if($bestResult===null)$best=$rank;
                break;
            }
        }
        $this->phase('restoring',['state'=>'restoring','matrix'=>$matrix,'winner'=>null,'generated'=>null,
            'generation'=>['versus_seed'=>$best,'seed_label'=>$label,'seed_best_result'=>$bestResult,
                'seed_comparison'=>$comparison,'verified'=>$best['eligible']]]);
        $this->restore();
    }
    private function synthesisMeasuredView(string $id,string $result,?array $job=null,?NfqwsStrategyPickerState $source=null):array
    {
        $selected=$this->synthesisMeasuredSelection($id,$result,$job,$source);
        $profile=$selected['profile'];
        unset($profile['variant'],$profile['measured_reference']);
        if(isset($selected['item']['rank']))$profile['rank']=$selected['item']['rank'];
        return ['id'=>$result,'round'=>$selected['item']['round'],'profile'=>$profile,
            'can_export'=>self::synthesisMeasuredExportable($selected['job'],$selected['item']),
            'can_refine'=>self::synthesisMeasuredRefinable($selected)];
    }
    private function synthesisMeasuredReport(string $id,int $round,?NfqwsStrategyPickerState $source=null):array
    {
        $source??=$this->store;$job=$source->read('state.json',$pin);
        if(($job['id']??null)!==$id||!in_array($job['state']??null,self::MEASURED_TERMINAL_STATES,true))
            throw new RuntimeException('stale_state');
        if($round>NfqwsStrategyPickerRequest::rounds((string)($job['rounds']??1)))throw new RuntimeException('invalid_request');
        $catalog=$job['measured_results']??[];
        if(!is_array($catalog)||!array_is_list($catalog))throw new RuntimeException('source_changed');
        $cards=[];$sealed=[];
        foreach($catalog as $item){
            if(($item['round']??null)!==$round)continue;
            if(!is_string($item['id']??null))throw new RuntimeException('source_changed');
            $view=$this->synthesisMeasuredView($id,$item['id'],$job,$source);
            $profile=$view['profile'];$profileId=$profile['id']??null;$recipe=$profile['recipe']??null;
            if(!is_string($profileId)||($recipe!==null&&!is_string($recipe)))throw new RuntimeException('source_changed');
            $key=json_encode([$profileId,$recipe],JSON_THROW_ON_ERROR);
            $hasDocument=is_array($item['document']??null);
            // Keep the first card position and prefer its most recent sealed measurement.
            if(($sealed[$key]??false)&&!$hasDocument)continue;
            $number=$cards[$key]['number']??(count($cards)+1);
            $cards[$key]=['id'=>$view['id'],'number'=>$number,'profile'=>$profile,'can_export'=>$view['can_export'],'can_refine'=>$view['can_refine']];
            $sealed[$key]=$hasDocument;
        }
        if($source->read('state.json',$after)!==$job||$after!==$pin)throw new RuntimeException('source_changed');
        return ['id'=>$id,'round'=>$round,'cards'=>array_values($cards)];
    }
    private function synthesisMeasuredExport(string $id,string $result):array
    {
        // Only immutable journal artifacts are read. The existing engine
        // lock rules out racing a different Start or Apply.
        $lock=$this->store->lock();
        try{
            $selected=$this->synthesisMeasuredSelection($id,$result);
            if(!self::synthesisMeasuredExportable($selected['job'],$selected['item']))
                throw new RuntimeException('synthesis_unverified');
            $raw=$this->store->measuredDocument($selected['item']['document'],$id);
            AsusImportDocument::read([$raw]);
            if($this->store->read()!==$selected['job'])throw new RuntimeException('source_changed');
            return ['filename'=>'NFQWS2_MEASURED_'.$result.'.json','raw'=>$raw,'sha256'=>hash('sha256',$raw)];
        }finally{
            flock($lock,LOCK_UN);fclose($lock);
        }
    }
    private function synthesisExport(string $id,bool $torrentSites=false):array
    {
        $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();$lock=$this->store->lock();
        try{return (new AsusImportTransaction())->writer(function()use($id,$torrentSites){
            $j=$this->store->read();$seed=$this->store->read('generated-auto.json');
            if(($j['id']??null)!==$id||$j['state']!=='completed'||!($j['restored']??false)||!($j['generation']['verified']??false)||($seed['id']??null)!==$id||($seed['generated']??null)!==($j['generated']??null)||!is_array($seed['files']??null))throw new RuntimeException('synthesis_unverified');
            $selected=$this->synthesisVerifiedProfile($j['generated']);
            if(!$selected||($selected['sample_type']??null)!=='repeated'||count($selected['runs'])!==2)throw new RuntimeException('synthesis_unverified');
            $entry=$this->library()->entry($selected['id']);$entry['config']=$selected['variant'];
            $entry['synthesis_recipe']=$selected['components'];
            $files=$this->synthesisSavedAuto($j,$selected,$entry,$seed['files']);
            $source=$this->store->profileRoot($id).'/'.$entry['id'];$owner=$this->store->owner();
            // Legacy kits keep the existing strict export. For bound kits,
            // authenticate the current mutable files before using saved bytes.
            $bound=($entry['resource_binding_version']??null)===1;
            $live=$bound?$this->synthesisFinalistSeed($entry,$j):null;
            $bundle=NfqwsStrategySynthesisExport::bundle($entry,$source,$files,$owner,$torrentSites,$j,currentAuto:$live);
            if($bound&&$this->synthesisFinalistSeed($entry,$j)!==$live)throw new RuntimeException('source_changed');
            return $bundle;
        });}finally{foreach([$lock,$lease]as $f){flock($f,LOCK_UN);fclose($f);}}
    }
}
