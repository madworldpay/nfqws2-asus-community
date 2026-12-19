<?php
/** Fixed service-side planner; never exposed as an HTTP endpoint. */
require_once '/opt/share/nfqws-asus-web/orchestrator-runtime.php';
if(PHP_SAPI!=='cgi-fcgi'||isset($_SERVER['REQUEST_METHOD'])||count($argv??[])!==3||($argv[1]??'')!=='plan'||$argv[2]!=='/tmp/nfqws2-asus/runtime.conf')exit(2);
try{$r=(new AsusLiveOrchestrator())->plan($argv[2]);if($r['base']!=='')echo $r['base']."\n".$r['profiles']."\n".$r['reference']."\n";}
catch(Throwable $e){$code=$e->getMessage();if(!preg_match('/^[a-z_]{1,60}$/D',$code))$code='invalid_state';file_put_contents('php://stderr',"Live strategy plan unavailable: ".$code."\n");exit(1);}
