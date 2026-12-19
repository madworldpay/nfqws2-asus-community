<?php
/** Bounded, correlated DNS queries for native and Entware routers. */
final class NfqwsOpenWrtDnsProbe
{
    private static function failure(string $reason,int $rcode=-1,bool $truncated=false,bool $withTtl=false):array
    {
        $result=['ok'=>false,'rcode'=>$rcode,'truncated'=>$truncated,'answers'=>[],'reason'=>$reason];
        if($withTtl)$result['answer_ttl_s']=[];
        return $result;
    }
    private static function name(string $packet,int &$offset):string
    {
        $name=[];$at=$offset;$end=null;$seen=[];
        for($n=0;$n<128;$n++){
            if($at>=strlen($packet)||isset($seen[$at]))throw new RuntimeException('invalid_response');$seen[$at]=true;$size=ord($packet[$at++]);
            if(($size&0xc0)===0xc0){
                if($at>=strlen($packet))throw new RuntimeException('invalid_response');$next=(($size&0x3f)<<8)|ord($packet[$at++]);
                $end??=$at;if($next>=$at-2)throw new RuntimeException('invalid_response');$at=$next;continue;
            }
            if($size>63||$at+$size>strlen($packet))throw new RuntimeException('invalid_response');
            if($size===0){$offset=$end??$at;$value=strtolower(implode('.',$name));if(strlen($value)>253)throw new RuntimeException('invalid_response');return $value;}
            $name[]=substr($packet,$at,$size);$at+=$size;
        }
        throw new RuntimeException('invalid_response');
    }
    private static function parse(string $packet,int $id,string $name,int $type,bool $withTtl):array
    {
        if(strlen($packet)<12||strlen($packet)>4096)throw new RuntimeException('invalid_response');
        $h=unpack('nid/nflags/nqd/nan/nns/nar',substr($packet,0,12));$rcode=$h['flags']&15;$tc=(bool)($h['flags']&0x200);
        if($h['id']!==$id||($h['flags']&0xf800)!==0x8000||$h['qd']!==1||$h['an']>64||$h['an']+$h['ns']+$h['ar']>192)throw new RuntimeException('invalid_response');
        $at=12;$question=self::name($packet,$at);
        if($at+4>strlen($packet)||$question!==$name||substr($packet,$at,4)!==pack('nn',$type,1))throw new RuntimeException('invalid_response');$at+=4;
        if($tc)return self::failure('truncated',$rcode,true,$withTtl);
        if($rcode!==0)return self::failure('rcode',$rcode,false,$withTtl);
        $addresses=[];$aliases=[];$directOwners=[];
        for($i=0;$i<$h['an']+$h['ns']+$h['ar'];$i++){
            $owner=self::name($packet,$at);if($at+10>strlen($packet))throw new RuntimeException('invalid_response');
            $rr=unpack('ntype/nclass/Nttl/nsize',substr($packet,$at,10));
            // RFC 2181: bit 31 is treated as TTL zero, including on 32-bit PHP.
            $ttl=(ord($packet[$at+4])&128)!==0?0:$rr['ttl'];
            $at+=10;$end=$at+$rr['size'];if($end>strlen($packet))throw new RuntimeException('invalid_response');
            if($i<$h['an']&&$rr['class']===1){
                if($rr['type']===5){
                    $cursor=$at;$target=self::name($packet,$cursor);
                    if($cursor!==$end)throw new RuntimeException('invalid_response');
                    $aliases[$owner][]=[$target,$ttl];
                } elseif(in_array($rr['type'],[1,28],true)) {
                    $directOwners[$owner]=true;
                    if($rr['type']===$type){
                        if($rr['size']!==($type===1?4:16))throw new RuntimeException('invalid_response');
                        $addresses[]=[$owner,inet_ntop(substr($packet,$at,$rr['size'])),$ttl];
                    }
                }
            }
            $at=$end;
        }
        if($at!==strlen($packet))throw new RuntimeException('invalid_response');
        if($withTtl)return self::answersWithTtl($name,$aliases,$directOwners,$addresses);
        // Existing guard and diagnostics retain their original answer contract.
        $allowed=[$name=>true];$next=$name;
        for($i=0;isset($aliases[$next]);$i++){
            $next=end($aliases[$next])[0];
            if($i>=16||isset($allowed[$next]))throw new RuntimeException('invalid_response');
            $allowed[$next]=true;
        }
        $answers=[];foreach($addresses as [$owner,$ip])if(isset($allowed[$owner]))$answers[]=$ip;
        $answers=array_values(array_unique($answers));
        return $answers?['ok'=>true,'rcode'=>0,'truncated'=>false,'answers'=>$answers,'reason'=>'ready']:self::failure('no_address',0);
    }

    /** Use the same bounded CNAME and lease semantics as the ASUS DNS helper. */
    private static function answersWithTtl(string $name,array $aliases,array $directOwners,array $addresses):array
    {
        $terminal=$name;
        $visited=[$name=>true];
        $chainTtl=2147483647;
        while(isset($aliases[$terminal])){
            $targets=$aliases[$terminal];
            $next=$targets[0][0];
            if(isset($directOwners[$terminal])||$next==='')$chainTtl=0;
            foreach($targets as [$target,$ttl]){
                $chainTtl=min($chainTtl,$ttl);
                if($target!==$next)$chainTtl=0;
            }
            if(isset($visited[$next])||count($visited)>64)throw new RuntimeException('invalid_response');
            $visited[$next]=true;
            $terminal=$next;
        }
        $answers=[];$ttlsByAddress=[];
        foreach($addresses as [$owner,$ip,$ttl]){
            if($owner!==$name&&$owner!==$terminal)continue;
            $answers[]=$ip;
            $ttlsByAddress[$ip]=min($ttlsByAddress[$ip]??$chainTtl,$chainTtl,$ttl);
        }
        if(!$answers)return self::failure('no_address',0,false,true);
        $ttls=array_map(static fn(string $ip):int=>$ttlsByAddress[$ip],$answers);
        return ['ok'=>true,'rcode'=>0,'truncated'=>false,'answers'=>$answers,'reason'=>'ready','answer_ttl_s'=>$ttls];
    }
    private static function read($stream,int $length,float $deadline):string
    {
        $raw='';while(strlen($raw)<$length){$remaining=$deadline-microtime(true);if($remaining<=0)throw new RuntimeException('timed_out');
            stream_set_timeout($stream,(int)$remaining,(int)(($remaining-(int)$remaining)*1e6));$part=@fread($stream,$length-strlen($raw));
            if(!is_string($part)||$part==='')throw new RuntimeException('timed_out');$raw.=$part;
        }return $raw;
    }
    private static function question(string $name,string $type,int $id):string
    {
        $question='';
        foreach(explode('.',$name)as $label)$question.=chr(strlen($label)).$label;
        return pack('nnnnnn',$id,0x100,1,0,0,0).$question."\0".pack('nn',$type==='A'?1:28,1);
    }

    private static function validQuestion(string $name,string $type):bool
    {
        return in_array($type,['A','AAAA'],true)&&strlen($name)<=253&&
            preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D',$name)===1;
    }

    private static function clock():float
    {
        $time=hrtime();
        return $time[0]+$time[1]/1e9;
    }

    /**
     * Poll at most four loopback TCP connections, with a single bounded window.
     * Keeping these queries in one PHP process is important on 128 MiB routers.
     */
    public static function queryLocalBatch(int $port,array $queries,int $timeout=350):array
    {
        if(!array_is_list($queries)||count($queries)>4||$port<1||$port>65535||
            $timeout<1||$timeout>2500)throw new RuntimeException('invalid_arguments');
        $results=array_fill(0,count($queries),null);
        $pending=[];
        $deadline=self::clock()+$timeout/1000;
        try {
            foreach($queries as $index=>$query){
                if(!is_array($query)||!array_is_list($query)||count($query)!==2||
                    !is_string($query[0])||!is_string($query[1])||
                    !self::validQuestion($query[0],$query[1]))continue;
                [$name,$type]=$query;
                $id=random_int(0,65535);
                $wire=self::question($name,$type,$id);
                $started=self::clock();
                $stream=@stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,0,
                    STREAM_CLIENT_CONNECT|STREAM_CLIENT_ASYNC_CONNECT);
                if(!is_resource($stream))continue;
                stream_set_blocking($stream,false);
                $pending[$index]=['stream'=>$stream,'name'=>$name,'type'=>$type,'id'=>$id,
                    'started'=>$started,'request'=>pack('n',strlen($wire)).$wire,'sent'=>0,'reply'=>''];
            }
            while($pending&&($remaining=$deadline-self::clock())>0){
                $reads=[];$writes=[];
                foreach($pending as $index=>$state){
                    if($state['sent']<strlen($state['request']))$writes[$index]=$state['stream'];
                    else $reads[$index]=$state['stream'];
                }
                $except=null;
                $seconds=(int)$remaining;
                $ready=@stream_select($reads,$writes,$except,$seconds,(int)(($remaining-$seconds)*1e6));
                if($ready===false||$ready===0)break;
                foreach($writes as $index=>$stream){
                    $state=&$pending[$index];
                    $written=@fwrite($stream,substr($state['request'],$state['sent']));
                    if($written===false||feof($stream)){
                        fclose($stream);unset($pending[$index]);
                    }else $state['sent']+=$written;
                    unset($state);
                }
                foreach($reads as $index=>$stream){
                    $state=&$pending[$index];
                    $data=@fread($stream,4098-strlen($state['reply']));
                    if(is_string($data))$state['reply'].=$data;
                    $complete=false;
                    $invalid=$data===false;
                    if(strlen($state['reply'])>=2){
                        $length=unpack('n',substr($state['reply'],0,2))[1];
                        $invalid=$invalid||$length<12||$length>4096;
                        $complete=!$invalid&&strlen($state['reply'])>=2+$length;
                        if($complete){
                            try {
                                $answer=self::parse(substr($state['reply'],2,$length),$state['id'],$state['name'],
                                    $state['type']==='A'?1:28,true);
                                $results[$index]=['answer'=>$answer,'started'=>$state['started']];
                            } catch(RuntimeException $e) { /* Unusable packet, no new lease. */ }
                        }
                    }
                    if($complete||$invalid||feof($stream)){
                        fclose($stream);unset($pending[$index]);
                    }
                    unset($state);
                }
            }
        } finally {
            foreach($pending as $state)fclose($state['stream']);
        }
        return $results;
    }

    public static function query(string $address,int $port,string $name,string $type='A',string $transport='udp',int $timeout=2500,bool $withTtl=false):array
    {
        if(@inet_pton($address)===false||$port<1||$port>65535||!self::validQuestion($name,$type)||!in_array($transport,['udp','tcp'],true)||$timeout<1||$timeout>2500)return self::failure('invalid_arguments',-1,false,$withTtl);
        $id=random_int(0,65535);$query=self::question($name,$type,$id);
        $deadline=microtime(true)+$timeout/1000;$target=str_contains($address,':')?'['.$address.']':$address;$stream=null;
        try{
            $stream=@stream_socket_client($transport.'://'.$target.':'.$port,$errno,$error,$timeout/1000,STREAM_CLIENT_CONNECT);
            if(!is_resource($stream))return self::failure('timed_out',-1,false,$withTtl);$request=$transport==='tcp'?pack('n',strlen($query)).$query:$query;
            stream_set_timeout($stream,intdiv($timeout,1000),($timeout%1000)*1000);
            if(@fwrite($stream,$request)!==strlen($request))throw new RuntimeException('timed_out');
            if($transport==='tcp'){$length=unpack('n',self::read($stream,2,$deadline))[1];if($length<12||$length>4096)throw new RuntimeException('invalid_response');$packet=self::read($stream,$length,$deadline);}
            else{$packet=@fread($stream,4097);if(!is_string($packet)||$packet==='')throw new RuntimeException('timed_out');}
            return self::parse($packet,$id,$name,$type==='A'?1:28,$withTtl);
        }catch(Throwable $e){return self::failure($e->getMessage()==='timed_out'?'timed_out':'invalid_response',-1,false,$withTtl);}
        finally{if(is_resource($stream))fclose($stream);}
    }
}
