<?php
declare(strict_types=1);
require_once __DIR__.'/support-mail.php';
require_once __DIR__.'/share-source.php';

/** Only the local package manager determines which installed release receives the vote. */
final class BuildFeedback
{
    private const TOPICS=['','update','install','remove','rollback','engine','panel','config','lists','import','blobs','devices','generator','picker','orchestrator','automation','video','dns','mtproto','ark','dpi','sites','ip_health','restart','logs','share','diagnostics','other'];

    public static function build(string $version, string $platform): int
    {
        $pattern=match($platform){
            'asus-entware'=>'/^[0-9]+\.[0-9]+\.[0-9]+-asus[1-9][0-9]*\+b([1-9][0-9]{0,8})$/D',
            'keenetic-entware'=>'/^[0-9]+\.[0-9]+\.[0-9]+\+b([1-9][0-9]{0,8})-[1-9][0-9]*$/D',
            'openwrt'=>'/^[0-9]+\.[0-9]+\.[0-9]+-r?([1-9][0-9]{0,8})$/D',
            default=>throw new RuntimeException('unsupported_platform')
        };
        if(!preg_match($pattern,$version,$m))throw new RuntimeException('version_changed');
        if($platform!=='openwrt')return (int)$m[1];
        $profile=json_decode((string)@file_get_contents('/usr/share/nfqws2/platform.json',false,null,0,4096),true);
        $build=$profile['application_build']??null;
        if(($profile['version']??null)!==$version||!is_int($build)||$build<1||$build>999999999)
            throw new RuntimeException('version_changed');
        return $build;
    }

    public static function device(string $platform): array
    {
        $model=$firmware=null;
        try {
            if($platform==='keenetic-entware'){
                require_once __DIR__.'/keenetic-stock.php';
                $board=NfqwsKeeneticStock::board();
                $model=$board['model'];
                $firmware=$board['firmware'];
            }elseif($platform==='openwrt'){
                require_once __DIR__.'/openwrt-web.php';
                $board=NfqwsOpenWrtWeb::board();
                $model=$board['model']??null;
                $firmware=$board['release']['version']??null;
            }else{
                $nv=(new AsusReportPlatform(new AsusReportIO(),new AsusReportValues()))->readNvram()['values'];
                $board=AsusShareSource::platform($nv,'',[]);
                $model=$board['model'];
                $fields=$board['firmware'];
                if($fields['firmver']&&$fields['buildno'])$firmware=implode('.',array_filter($fields,'is_string'));
            }
        } catch(Throwable $e) { /* Missing board data never prevents voting. */ }
        if(!is_string($model)||!preg_match('~^[A-Za-z0-9][A-Za-z0-9 ._()/+-]{0,79}$~D',$model))$model=null;
        if(!is_string($firmware)||!preg_match('/^[0-9][0-9A-Za-z._+-]{0,63}$/D',$firmware))$firmware=null;
        return compact('platform','model','firmware');
    }

    public static function ballot(array $post,array $facts,string $seed): array
    {
        $vote=$post['vote']??null;
        $topic=$post['topic']??null;
        $comment=$post['comment']??null;
        if(!in_array($vote,['up','down'],true)||!in_array($topic,self::TOPICS,true)||
           !is_string($comment)||strlen($comment)>2000||!preg_match('/^.{0,500}$/usD',$comment)||
           preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$comment)||($vote==='up'&&($topic!==''||$comment!=='')))
            throw new RuntimeException('invalid_request');
        if(!preg_match('/^[a-f0-9]{32}$/D',$seed))throw new RuntimeException('identity_unavailable');
        $key=hash_hmac('sha256','build-feedback-v1:'.$facts['build'],$seed);
        return ['schema'=>1,'key'=>$key,'vote'=>$vote,'topic'=>$topic,'comment'=>trim($comment)]+
            array_intersect_key($facts,array_flip(['build','platform','model','firmware']));
    }
}

function handleBuildFeedback(string $version,array $post,AsusSupportMail $mail):array
{
    $send=$post['cmd']==='buildfeedbacksend';
    $expected=['cmd','csrf_token','installed'];
    if($send)$expected=array_merge($expected,['build','vote','topic','comment']);
    if(count($post)!==count($expected)||array_diff(array_keys($post),$expected)||count(array_filter($post,'is_string'))!==count($post))
        throw new RuntimeException('invalid_request');
    if($version===''||$version!==$post['installed'])throw new RuntimeException('version_changed');
    $platform=NfqwsPlatform::current();
    $build=BuildFeedback::build($version,$platform);
    if($send&&(string)$build!==$post['build'])throw new RuntimeException('version_changed');
    $facts=['build'=>$build]+BuildFeedback::device($platform);
    if(!$send)return $facts+['available'=>$mail->availability()['configured']];
    if(!$mail->availability()['configured'])throw new RuntimeException('unavailable');
    $root=AsusDpiStore::optPath('/etc/nfqws-asus-web/feedback-identity');
    $seed=(new AsusShareSource($root))->identity(true);
    $report=BuildFeedback::ballot($post,$facts,$seed);
    if(nfqwsInstalledVersion()!==$version)throw new RuntimeException('version_changed');
    if(!$mail->sendFeedback(json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)))
        throw new RuntimeException('delivery_unknown');
    return ['accepted'=>true,'build'=>$build,'vote'=>$report['vote']];
}
