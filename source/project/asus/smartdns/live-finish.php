<?php
// Private CLI target of live-finish.sh. It cannot authorize or stage an edit.
if (!in_array(PHP_SAPI,['cli','cgi-fcgi'],true) || isset($_SERVER['REQUEST_METHOD']) ||
    function_exists('posix_geteuid') && posix_geteuid()!==0) exit(2);
$args=array_slice($argv??[],1);
if (($args[0]??null)==='--') array_shift($args);
if (count($args)!==2 || !preg_match('/^[a-f0-9]{32}$/D',$args[0]) ||
    !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$args[1])) exit(2);
[$guard,$boot]=$args;
umask(0077);

require_once '/opt/share/nfqws-asus-web/smartdns-lifecycle.php';
require_once __DIR__.'/live-worker.php';
try {
    if (NfqwsPlatform::current()!=='asus-entware') exit(2);
    $store=new AsusSmartDnsStore();
    $installer=new AsusSmartDnsInstaller();
    $backend=new AsusSmartDnsNativeBackend($store,$installer);
    $lifecycle=new AsusSmartDnsLifecycle($store,$backend,$installer);
    $results=new AsusSmartDnsLiveResult();
    $acks=new AsusSmartDnsLiveAck();
    $commit=new AsusSmartDnsLiveCommit($store,new AsusSmartDnsLiveStage($store),$results,
        $lifecycle,fn()=>$installer->installedArtifact());
    $readNative=static function()use($backend,$guard,$boot):?array {
        $state=$backend->state();
        return ($state['request_id']??null)===$guard && ($state['boot_id']??null)===$boot ? $state : null;
    };
    (new AsusSmartDnsLiveWorker($store,$results,$commit,$acks,$readNative))->finish();
} catch (Throwable $error) {exit(2);}
