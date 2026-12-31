<?php

ini_set('memory_limit', '32M');
require_once __DIR__ . '/asus.php';
require_once __DIR__ . '/ark.php';
require_once __DIR__ . '/strategy-picker-feature.php';

define('NFQWS2', true);
define('ROOT_DIR', NfqwsPlatform::settings()['root']);
const SCRIPT_NAME = 'S51nfqws2';
const CONF_DIR = NFQWS2 ? '/etc/nfqws2' : '/etc/nfqws';
const LISTS_DIR = NFQWS2 ? '/etc/nfqws2/lists' : '/etc/nfqws';
const LOGS_DIR = '/var/log';
const LUA_DIR = '/etc/nfqws2/lua';

/** Same writer boundary as JSON imports; errors never expose private paths. */
function asusPanelWrite(callable $fn): mixed
{
  require_once __DIR__.'/import-transaction.php';
  try {$tx=new AsusImportTransaction();return $tx->writer(function()use($tx,$fn){$tx->recover();return $fn();});}
  catch(Throwable $e){$code=in_array($e->getMessage(),['busy','restore_required','source_changed'],true)?$e->getMessage():'invalid_state';header('Content-Type: application/json; charset=utf-8');http_response_code($code==='invalid_state'?503:409);echo json_encode(['error'=>$code]);exit();}
}

function normalizeString(string $s): string
{
  // Convert all line-endings to UNIX format.
  $s = str_replace(array("\r\n", "\r", "\n"), "\n", $s);

  // Don't allow out-of-control blank lines.
  $s = preg_replace("/\n{3,}/", "\n\n", $s);

  $lastChar = substr($s, -1);
  if ($lastChar !== "\n" && !empty($s)) {
    $s .= "\n";
  }

  return $s;
}

function baseFileName(string $filename): string
{
  $filename = basename($filename);
  if (str_ends_with($filename, '.gz')) {
    $filename = substr($filename, 0, -3);
  }
  return $filename;
}

function getFilePath(string $filename): string
{
  $filename = baseFileName($filename);
  if (preg_match('/\.(list|list-opkg|list-old)$/i', $filename)) {
    $path = ROOT_DIR . LISTS_DIR . '/' . basename($filename);
  } else if (preg_match('/\.log$/i', $filename)) {
    $path = ROOT_DIR . LOGS_DIR . '/' . basename($filename);
  } else if (preg_match('/\.lua$/i', $filename)) {
    $path = ROOT_DIR . LUA_DIR . '/' . basename($filename);
  } else {
    $path = ROOT_DIR . CONF_DIR . '/' . basename($filename);
  }
  if(NfqwsPlatform::native())$path=NfqwsPlatform::guardFile(dirname($path),basename($path));
  return $path;
}

function getFiles(?string $type = null): array
{
  function getSortPriority(string $filename): int
  {
    $priority = [
      'nfqws2.conf' => -81,
      'nfqws.conf' => -80,
      'user.list' => -64,
      'exclude.list' => -63,
      'auto.list' => -62,
      'ipset.list' => -61,
      'ipset_exclude.list' => -60,
      'nfqws2.log' => -11,
      'nfqws.log' => -10,
      'nfqws2-debug.log' => -9,
      'nfqws-debug.log' => -8,
    ];

    if (array_key_exists($filename, $priority)) {
      return $priority[$filename];
    }
    if (str_ends_with($filename, '.conf')) {
      return -70;
    }
    if (str_ends_with($filename, '.list')) {
      return -50;
    }
    if (str_ends_with($filename, '.lua')) {
      return -30;
    }
    if (str_ends_with($filename, '.log')) {
      return 0;
    }
    return 10;
  }

  $result = [];

  if (empty($type) || $type == 'conf') {
    // GLOB_BRACE is unsupported in openwrt
    $confs = array_filter(glob(ROOT_DIR . CONF_DIR . '/*'), function ($file) {
      return is_file($file) && preg_match('/\.(conf|conf-opkg|conf-old|apk-new)$/i', $file);
    });
    $baseConfs = array_map(fn($file) => baseFileName($file), $confs);
    $result = array_merge($result, $baseConfs);
  }

  if (empty($type) || $type == 'list') {
    // GLOB_BRACE is unsupported in openwrt
    $lists = array_filter(glob(ROOT_DIR . LISTS_DIR . '/*'), function ($file) {
      return is_file($file) && preg_match('/\.(list|list\.gz|list-opkg|list-old)$/i', $file);
    });
    $baseLists = array_map(fn($file) => baseFileName($file), $lists);
    $result = array_merge($result, $baseLists);
  }

  if (empty($type) || $type == 'log') {
    // GLOB_BRACE is unsupported in openwrt
    $logs = array_filter(glob(ROOT_DIR . LOGS_DIR . '/nfqws*'), function ($file) {
      return is_file($file) && preg_match('/\.log$/i', $file);
    });
    $baseLogs = array_map(fn($file) => baseFileName($file), $logs);
    $result = array_merge($result, $baseLogs);
  }

  if (NFQWS2 && empty($type) || $type == 'lua') {
    // GLOB_BRACE is unsupported in openwrt
    $luas = array_filter(glob(ROOT_DIR . LUA_DIR . '/*'), function ($file) {
      return is_file($file) && preg_match('/\.(lua|lua\.gz)$/i', $file);
    });
    $baseLuas = array_map(fn($file) => baseFileName($file), $luas);
    $result = array_merge($result, $baseLuas);
  }

  usort($result, fn($a, $b) => getSortPriority($a) - getSortPriority($b));

  return $result;
}

function getFileContent(string $filename): string
{
  if(NfqwsPlatform::native()&&$filename==='nfqws2.conf.notactive'){
    $path=NfqwsPlatform::guardFile('/usr/share/nfqws2/defaults','nfqws2.conf');
    $raw=@file_get_contents($path,false,null,0,262145);
    if(!is_string($raw)||strlen($raw)>262144)throw new RuntimeException('invalid_state');return $raw;
  }
  $path = getFilePath($filename);

  if (file_exists($path)) {
    return file_get_contents($path);
  } else if (file_exists($path . '.gz')) {
    if(NfqwsPlatform::native())NfqwsPlatform::guardFile(dirname($path),basename($path).'.gz');
    return file_get_contents('compress.zlib://' . $path . '.gz');
  }
  return '';
}

function getLogContent(string $filename): string
{
  $filename = baseFileName($filename);
  $path=ROOT_DIR . LOGS_DIR . '/' . $filename;
  if(NfqwsPlatform::native())$path=NfqwsPlatform::guardFile(dirname($path),$filename);
  $file = file($path);
  $file = array_reverse($file);
  return implode("", $file);
}

function createFile(string $filename): bool
{
  $base = baseFileName($filename);
  $stem = pathinfo($base, PATHINFO_FILENAME);
  if ($base === '' || $base === '.' || $base === '..' || trim($stem) === '') {
    return false;
  }
  if (!preg_match('/^[a-zA-Z0-9_-]+$/', $stem)) {
    return false;
  }
  $path = getFilePath($filename);
  if (file_exists($path)) {
    return false;
  }
  return file_put_contents($path, '') !== false;
}

function saveFile(string $filename, string $content): bool
{
  $path = getFilePath($filename);
  return file_put_contents($path, normalizeString($content)) !== false;
}

function removeFile(string $filename): bool
{
  $path = getFilePath($filename);
  if (file_exists($path)) {
    return unlink($path);
  } else {
    return false;
  }
}

/** Cheap runtime check only; polling status must not dump NVRAM. */
function nfqwsArkLoaded(): ?bool
{
  if (is_dir('/sys/module/ark')) return true;
  if (!is_readable('/sys/module') || !is_executable('/sys/module')) return null;
  $modules = @file_get_contents('/proc/modules', false, null, 0, 262145);
  if ($modules === false || strlen($modules) > 262144) return null;
  return preg_match('/^ark[ \t]/m', $modules) === 1;
}

function nfqwsServiceStatus(): array
{
  return NfqwsPlatform::serviceStatus();
}

function nfqwsServiceAction(string $action): array
{
  return NfqwsPlatform::run(NfqwsPlatform::serviceCommand($action));
}

function nfqwsInstalledVersion(): string
{
  if(NfqwsPlatform::native()){require_once __DIR__.'/openwrt-web.php';return NfqwsOpenWrtWeb::version();}
  if (NfqwsPlatform::current() === 'keenetic-entware') {
    require_once __DIR__ . '/entware-package.php';
    return (NfqwsEntwarePackage::installed('nfqws2-keenetic-community') ?? NfqwsEntwarePackage::installed('nfqws2-keenetic'))['version'] ?? '';
  }
  $output = [];
  exec("opkg status nfqws2-asus | awk -F': ' '/^Version:/ {print $2}'", $output);
  return $output[0] ?? '';
}

function upgradeAction(): array
{
  return asusUpgradeResponse();
}

function main(): void
{
  $method = $_SERVER['REQUEST_METHOD'] ?? '';
  $pickerPage = $method === 'GET' && array_key_exists('strategy-picker', $_GET);
  $command = $_POST['cmd'] ?? null;
  $pickerCommand = $method === 'POST' && is_string($command) &&
    (str_starts_with($command, 'picker') || in_array($command, ['importsupplementstate','importsupplementpreview'], true));
  if (($pickerPage || $pickerCommand) && !nfqwsStrategyPickerAvailable()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code(404);
    echo json_encode(['error'=>'not_found']);
    exit();
  }
  $orchestratorPage=$method==='GET'&&array_key_exists('orchestrator',$_GET);
  if($orchestratorPage){
    header('Cache-Control: no-store');
    if($_GET['orchestrator']!=='1'||!is_file(__DIR__.'/orchestrator-runtime.php')){http_response_code(404);exit();}
    require_once __DIR__.'/orchestrator-runtime.php';
    if(!AsusLiveOrchestrator::available()){http_response_code(404);exit();}
    $dir=NfqwsPlatform::strategyAssets().'/orchestrator';
    $path=$dir.'/index.html';$html=(string)file_get_contents($path);
    foreach(['orchestrator.css','orchestrator.js']as $asset)$html=str_replace('orchestrator/'.$asset,'orchestrator/'.$asset.'?v='.hash_file('sha256',$dir.'/'.$asset),$html);
    header('Content-Type: text/html; charset=utf-8');echo $html;exit();
  }
  if ($pickerPage) {
    // Serve the picker through the same uncached PHP entry as the native shell.
    // Static package timestamps alone cannot invalidate an older uhttpd cache.
    header('Cache-Control: no-store');
    if ($_GET['strategy-picker']!=='1') {
      header('Content-Type: application/json; charset=utf-8');
      http_response_code(400);echo json_encode(['error'=>'invalid_request']);exit();
    }
    $dir=NfqwsPlatform::strategyAssets().'/strategy-picker';$d=@lstat($dir);
    if (!$d || is_link($dir) || !is_dir($dir) || $d['uid']!==0 || ($d['mode']&0022)!==0) {
      throw new RuntimeException('invalid_picker_assets');
    }
    $assets=[];
    foreach (['index.html','picker.js','picker.css'] as $name) {
      $path=$dir.'/'.$name;$s=@lstat($path);
      if (!$s || is_link($path) || !is_file($path) || $s['uid']!==0 || $s['nlink']!==1 || ($s['mode']&0022)!==0) {
        throw new RuntimeException('invalid_picker_assets');
      }
      $assets[$name]=$path;
    }
    $html=file_get_contents($assets['index.html']);
    $base=NfqwsPlatform::webBase();
    $html=str_replace(['href="picker.css"','src="picker.js"','href="../"'],
      ['href="'.$base.'strategy-picker/picker.css?v='.hash_file('sha256',$assets['picker.css']).'"',
       'src="'.$base.'strategy-picker/picker.js?v='.hash_file('sha256',$assets['picker.js']).'"',
       'href="'.$base.'"'],$html);
    header('Content-Type: text/html; charset=utf-8');echo $html;exit();
  }
  if(NfqwsPlatform::native()&&($_SERVER['REQUEST_METHOD']??'')==='GET'){
    // Native packages normalize timestamps; uhttpd's static HTML validators can
    // otherwise retain the previous bundle across an in-place upgrade.
    header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-store');
    $html=__DIR__.'/index.html';$s=@lstat($html);
    if(!$s||is_link($html)||$s['uid']!==0||($s['mode']&0022)!==0){http_response_code(503);exit();}
    readfile($html);exit();
  }
  if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(302);
    header('Location: index.html');
    exit();
  }

  if (!is_string($_POST['cmd'] ?? null)) {
    http_response_code(400);
    exit();
  }

  $auth = asusWebReadAuth();
  if ($auth === null) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    $problem = ['error'=>'auth_unconfigured'];
    if (!NfqwsPlatform::native()) $problem['platform'] = NfqwsPlatform::current();
    echo json_encode($problem);
    exit();
  }
  $authEnabled = $auth['mode'] === 'system' || $auth['password_hash'] !== '';

  ini_set('session.use_strict_mode', '1');
  session_name('nfqws_asus_session');
  session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
  session_start();
  $sessionValid = ($_SESSION['auth'] ?? false) &&
    hash_equals($auth['revision'], $_SESSION['auth_revision'] ?? '');
  if ($authEnabled && !$sessionValid) {
    if ($_POST['cmd'] !== 'login' || !is_string($_POST['user'] ?? null) ||
        !is_string($_POST['password'] ?? null) || !asusWebAuthenticate($_POST['user'], $_POST['password'], $auth)) {
      // The first status call precedes platform discovery. Keep 401 empty and
      // expose only the credential source needed to explain sign-in.
      $source = $auth['mode'] === 'password' ? 'panel' : match (NfqwsPlatform::current()) {
          'keenetic-entware' => 'entware',
          'openwrt' => 'openwrt',
          default => 'asus',
      };
      header('Cache-Control: no-store');
      header('X-NFQWS-Account: '.$source);
      http_response_code(401);
      exit();
    } else {
      session_regenerate_id(true);
      $_SESSION['auth'] = true;
      $_SESSION['auth_revision'] = $auth['revision'];
      $_SESSION['auth_username'] = $_POST['user'];
    }
  }
  if (!isset($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

  // These components administer ASUS or OpenWrt firmware or their package
  // channels. The companion uses the existing KeeneticOS service and web server.
  if (NfqwsPlatform::current() === 'keenetic-entware' &&
      !in_array($_POST['cmd'], ['mtprotoinstall','mtprotoinstallupdate','mtprotoinstallrollback','mtprotoinstallstatus','mtprotoinstalllink','smartdnsconfigstatus','smartdnsdraft','smartdnslayout','smartdnsipv6status','smartdnslinkstatus','smartdnslinksave','smartdnsstatus','smartdnsinstall','smartdnskeeneticstart','smartdnskeeneticstop'], true) &&
      preg_match('/^(?:ark|smartdns|restartschedule|technical|iphealth|mtprotoinstall|routercheckup|wanaddresses|deviceprofiles)/D', $_POST['cmd'])) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    echo json_encode(['error'=>'unsupported_runtime']);
    exit();
  }

  if (in_array($_POST['cmd'],['automationstatus','automationsave','automationcheck','automationcancel'],true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    $lease=null;
    try {
      if(!is_file(__DIR__.'/strategy-automation.php')||!is_file(__DIR__.'/orchestrator-runtime.php'))
        throw new RuntimeException('unsupported_runtime');
      require_once __DIR__.'/strategy-automation.php';require_once __DIR__.'/support-report.php';
      if(!AsusStrategyAutomation::available())throw new RuntimeException('unsupported_runtime');
      $cmd=$_POST['cmd'];$keys=array_keys($_POST);sort($keys);
      $expected=$cmd==='automationsave'?['auto_apply','cmd','csrf_token','monthly','revision','vpn']:['cmd','csrf_token'];
      if($cmd==='automationsave'&&array_key_exists('interval_days',$_POST)){$expected[]='interval_days';sort($expected);}
      if($keys!==$expected||!is_string($_POST['csrf_token']??null))throw new RuntimeException('invalid_request');
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){
        http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();
      }
      if($cmd==='automationsave'&&(!is_string($_POST['revision'])||!preg_match('/^[a-f0-9]{32}$/D',$_POST['revision'])||
        !in_array($_POST['monthly'],['0','1'],true)||!in_array($_POST['auto_apply'],['0','1'],true)||
        (array_key_exists('interval_days',$_POST)&&(!is_string($_POST['interval_days'])||!preg_match('/^[1-9][0-9]{0,3}$/D',$_POST['interval_days'])))||
        !is_string($_POST['vpn'])||strlen($_POST['vpn'])>64))throw new RuntimeException('invalid_request');
      session_write_close();
      if($cmd!=='automationstatus'){
        ignore_user_abort(true);
        $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
      }
      $runtime=new AsusStrategyAutomation();
      $value=match($cmd){
        'automationstatus'=>$runtime->status(),
        'automationsave'=>$runtime->save($_POST['revision'],$_POST['monthly']==='1',$_POST['auto_apply']==='1',$_POST['vpn']===''?null:$_POST['vpn'],isset($_POST['interval_days'])?(int)$_POST['interval_days']:null),
        'automationcheck'=>$runtime->request(),
        'automationcancel'=>$runtime->cancel(),
      };
      echo json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
      $code=$e->getMessage();$known=['unsupported_runtime','invalid_request','invalid_state','busy','source_changed','vpn_unavailable','vpn_recovery_required','storage_unavailable','unsupported_scheduler'];
      if(!in_array($code,$known,true))$code='invalid_state';
      http_response_code(in_array($code,['busy','source_changed'],true)?409:($code==='invalid_request'?400:503));
      echo json_encode(['error'=>$code]);
    } finally {if(is_resource($lease)){flock($lease,LOCK_UN);fclose($lease);}}
    exit();
  }

  if (is_file(__DIR__.'/strategy-picker-api.php')) {
    require_once __DIR__.'/strategy-picker-api.php';
    nfqwsStrategyPickerDispatch($_POST,$_SESSION['csrf_token']);
  } elseif (is_file(NfqwsPlatform::settings()['web_config'].'/strategy-picker/state.json')) {
    header('Content-Type: application/json; charset=utf-8');http_response_code(503);
    echo json_encode(['error'=>'recovery_required']);exit();
  }

  if(in_array($_POST['cmd'],['orchestratorcatalog','orchestratorstatus','orchestratorstart','orchestratorstop'],true)){
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if(!is_file(__DIR__.'/orchestrator-runtime.php')){http_response_code(404);echo json_encode(['error'=>'unsupported_runtime']);exit();}
    require_once __DIR__.'/orchestrator-runtime.php';require_once __DIR__.'/support-report.php';
    try{
      $cmd=$_POST['cmd'];$fields=array_keys($_POST);sort($fields);$expected=$cmd==='orchestratorstart'?['cmd','csrf_token','selection']:['cmd','csrf_token'];
      if($fields!==$expected||!is_string($_POST['csrf_token']??null))throw new RuntimeException('invalid_request');
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$runtime=new AsusLiveOrchestrator();
      if($cmd==='orchestratorcatalog'){
        $value=$runtime->catalog();$value['default_selection']=$runtime->defaults($value);$value['reference']=$runtime->reference();unset($value['stock']);
        foreach($value['pools']as &$rows)foreach($rows as &$row)$row=array_intersect_key($row,array_flip(['id','title','author','source_url','pass']));unset($rows,$row);
      }elseif($cmd==='orchestratorstatus')$value=$runtime->status();
      else{
        ignore_user_abort(true);set_time_limit(300);
        $selection=[];
        if($cmd==='orchestratorstart'){
          if(!is_string($_POST['selection'])||strlen($_POST['selection'])>16384)throw new RuntimeException('invalid_request');
          $selection=json_decode($_POST['selection'],true,16,JSON_THROW_ON_ERROR);
          if(!is_array($selection)||!in_array(array_keys($selection),[['domains','choices'],['domains','choices','reference']],true))throw new RuntimeException('invalid_request');
        }
        $value=$runtime->change($cmd==='orchestratorstart',$selection);
      }
      echo json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }catch(Throwable $e){
      $code=$e->getMessage();$known=['busy','unsupported_runtime','invalid_domain','invalid_request','invalid_state','source_changed','catalog_invalid','incompatible_config','incompatible_lua','port_not_intercepted','service_failed','restore_required'];
      if(!in_array($code,$known,true))$code='invalid_state';http_response_code(in_array($code,['busy','source_changed','restore_required'],true)?409:400);echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if ($_POST['cmd'] === 'dpisitecheck') {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    require_once __DIR__.'/dpi-site-check.php';require_once __DIR__.'/support-report.php';
    $siteLease=null;
    try {
      AsusDpiSiteCheck::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();
      require_once __DIR__.'/update-guard.php';$siteLease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
      $siteValue=(new AsusDpiSiteCheck())->check($_POST['target'],$_POST['dns_scope']??'system_resolver');$siteRaw=json_encode($siteValue,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
      if(strlen($siteRaw)>16384)throw new RuntimeException('invalid_state');
      http_response_code(200);echo $siteRaw;
    }catch(Throwable $e){
      $siteCode=in_array($e->getMessage(),['invalid_request','busy','invalid_state','unsupported_runtime','insufficient_space'],true)?$e->getMessage():'probe_failed';
      http_response_code($siteCode==='invalid_request'?400:($siteCode==='busy'?409:503));echo json_encode(['error'=>$siteCode]);
    }finally{if(is_resource($siteLease)){flock($siteLease,LOCK_UN);fclose($siteLease);}}
    exit();
  }

  if (in_array($_POST['cmd'], ['dpiterminalinfo','dpiterminalstart','dpiterminalpoll','dpiterminalinput','dpiterminalresize','dpiterminalstop','dpiterminalremove'], true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    require_once __DIR__.'/dpi-terminal.php';require_once __DIR__.'/support-report.php';
    $terminalLease=null;
    try {
      AsusDpiTerminal::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      $terminalBrowser=hash('sha256',session_id());session_write_close();
      if(in_array($_POST['cmd'],['dpiterminalstart','dpiterminalremove'],true)){
        require_once __DIR__.'/update-guard.php';$terminalLease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        require_once __DIR__.'/dpi-jobs.php';
        if((new AsusDpiJobs())->status()['active']!==null)throw new RuntimeException('busy');
      }
      $terminalValue=(new AsusDpiTerminal($terminalBrowser))->handle($_POST);
      http_response_code(200);echo json_encode($terminalValue,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    }catch(Throwable $e){$terminalCode=AsusDpiTerminal::error($e);http_response_code($terminalCode==='invalid_request'?400:(in_array($terminalCode,['busy','missing_terminal'],true)?409:503));echo json_encode(['error'=>$terminalCode]);}
    finally{if(is_resource($terminalLease)){flock($terminalLease,LOCK_UN);fclose($terminalLease);}}
    exit();
  }

  if (in_array($_POST['cmd'], ['iphealthstatus','iphealthconfigure','iphealthremove','iphealthclear','iphealthrecheck'], true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if($authEnabled&&!$sessionValid){http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();}
    require_once __DIR__.'/ip-health-api.php';require_once __DIR__.'/support-report.php';
    try {
      NfqwsIpHealthApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();if(NfqwsPlatform::native())throw new RuntimeException('unsupported_runtime');
      $value=(new NfqwsIpHealthApi())->handle($_POST);$raw=json_encode($value,JSON_THROW_ON_ERROR);
      if(strlen($raw)>524288)throw new RuntimeException('output_limit');http_response_code(200);echo $raw;
    }catch(Throwable $e){$code=NfqwsIpHealthApi::error($e);http_response_code($code==='invalid_request'?400:(in_array($code,['busy','stale_revision','not_found'],true)?409:503));echo json_encode(['error'=>$code]);}
    exit();
  }

  if (in_array($_POST['cmd'], ['restartschedule','restartschedulesave'], true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    require_once __DIR__.'/restart-schedule.php';require_once __DIR__.'/support-report.php';
    try {
      NfqwsRestartSchedule::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$schedule=new NfqwsRestartSchedule();
      if($_POST['cmd']==='restartschedulesave'){
        require_once __DIR__.'/update-guard.php';$scheduleLease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        require_once __DIR__.'/import-store.php';$value=(new AsusImportStore())->locked(fn()=>$schedule->save($_POST['enabled']==='1',(int)$_POST['interval_hours'],$_POST['watchdog_enabled']==='1'));
      }else $value=$schedule->read();
      http_response_code(200);echo json_encode($value,JSON_THROW_ON_ERROR);
    }catch(Throwable $e){$code=in_array($e->getMessage(),['invalid_request','busy','unsupported_scheduler'],true)?$e->getMessage():'invalid_state';http_response_code($code==='invalid_request'?400:($code==='busy'?409:503));echo json_encode(['error'=>$code]);}
    exit();
  }

  if (in_array($_POST['cmd'], ['technicalstart','technicalstatus','technicalstop'], true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if (!$authEnabled || !$sessionValid) {http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();}
    require_once __DIR__.'/technical-channel.php';require_once __DIR__.'/support-report.php';
    try {
      AsusTechnicalApi::validate($_POST);
      if (!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token']) || !asusReportSameOrigin()) {http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();
      if ($_POST['cmd']==='technicalstart') {require_once __DIR__.'/update-guard.php';$technicalLease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();}
      $channel=new AsusTechnicalChannel();
      $value=$_POST['cmd']==='technicalstart'?$channel->start($_POST['invitation']):($_POST['cmd']==='technicalstop'?$channel->stop():$channel->status());
      http_response_code(200);echo json_encode($value,JSON_THROW_ON_ERROR);
    } catch(Throwable $e) {
      $code=AsusTechnicalApi::error($e);http_response_code($code==='invalid_request'?400:($code==='busy'?409:503));echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if (in_array($_POST['cmd'], ['packagerollbackstatus','packagerollbackapply'], true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if (!$authEnabled || !$sessionValid) {http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();}
    require_once __DIR__.'/update-manual-rollback-api.php';require_once __DIR__.'/support-report.php';
    try {
      AsusManualRollbackApi::validate($_POST);
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || !asusReportSameOrigin()) {http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$value=AsusManualRollbackApi::dispatch($_POST);
      http_response_code(200);echo json_encode($value,JSON_THROW_ON_ERROR);
    }catch(Throwable $e){
      $allowed=['invalid_request','consent_required','busy','request_conflict','stale_revision','rollback_unavailable',
        'recovery_required','insufficient_space','launch_failed'];
      $code=in_array($e->getMessage(),$allowed,true)?$e->getMessage():'invalid_state';
      http_response_code(in_array($code,['invalid_request','consent_required'],true)?400:
        (in_array($code,['busy','request_conflict','stale_revision'],true)?409:503));echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if (in_array($_POST['cmd'],['buildfeedbackinfo','buildfeedbacksend'],true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    require_once __DIR__.'/support-report.php';
    // Feedback follows the panel's configured sign-in mode. Keep session CSRF and same-origin checks in both modes.
    if (($authEnabled && !$sessionValid) || !is_string($_POST['csrf_token']??null) ||
        !hash_equals($_SESSION['csrf_token'],$_POST['csrf_token']) || !asusReportSameOrigin()) {
      http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();
    }
    session_write_close();
    try {
      require_once __DIR__.'/build-feedback.php';
      $result=handleBuildFeedback(nfqwsInstalledVersion(),$_POST,AsusSupportMail::forFeedback());
      echo json_encode($result,JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
      $reason=$e->getMessage();
      $code=in_array($reason,['invalid_request','version_changed','delivery_unknown'],true)?$reason:'unavailable';
      http_response_code(match($code){'invalid_request'=>400,'version_changed'=>409,default=>503});
      echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if ($_POST['cmd'] === 'updateplatform') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$authEnabled || !$sessionValid) { http_response_code(403); echo json_encode(['error'=>'auth_required']); exit(); }
    require_once __DIR__.'/support-report.php';
    if (!is_string($_POST['csrf_token']??null) || !hash_equals($_SESSION['csrf_token'],$_POST['csrf_token']) || !asusReportSameOrigin()) {
      http_response_code(403); echo json_encode(['error'=>'csrf_failed']); exit();
    }
    session_write_close();
    $model = $firmware = null;
    try {
      if (NfqwsPlatform::native()) {
        require_once __DIR__.'/openwrt-report.php';
        $board = NfqwsOpenWrtReport::platform();
        $model = $board['model'];
        $firmware = $board['release'];
      } elseif (NfqwsPlatform::current() === 'keenetic-entware') {
        require_once __DIR__.'/keenetic-stock.php';
        $board = NfqwsKeeneticStock::board();
        $model = $board['model'];
        $firmware = $board['firmware'];
      } else {
        require_once __DIR__.'/share-source.php';
        $board = (new AsusShareSource())->capture(false,[]);
        $model = $board['model'];
        $firmware = implode('.',array_filter($board['firmware'],'is_string'));
      }
    } catch (Throwable $ignored) {}
    echo json_encode(['model'=>$model, 'firmware'=>$firmware]);
    exit();
  }

  if (in_array($_POST['cmd'], ['packageupdatecheck','packageupdateprepare','packageupdateapply','packageupdatestatus'], true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if (($authEnabled && !$sessionValid) ||
        (NfqwsPlatform::current() === 'keenetic-entware' && (!$authEnabled || !$sessionValid))) {
      http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();
    }
    require_once __DIR__.'/update-api.php';require_once __DIR__.'/support-report.php';
    try {
      AsusUpdateApi::validate($_POST);
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || !asusReportSameOrigin()) {http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$value=AsusUpdateApi::dispatch($_POST);$raw=json_encode($value,JSON_THROW_ON_ERROR);
      if (strlen($raw)>32768) throw new RuntimeException('output_limit');http_response_code(200);echo $raw;
    } catch (Throwable $e) {
      $code=AsusUpdatePrepare::code($e);http_response_code(in_array($code,['invalid_request','consent_required'],true)?400:(in_array($code,['busy','request_conflict','stale_revision'],true)?409:503));echo json_encode(['error'=>$code]);
    }
    exit();
  }

  $requiredParams = array(
    'filecontent' => array('filename'),
    'filecreate' => array('filename'),
    'filesave' => array('filename', 'content'),
    'fileremove' => array('filename'),
    'password' => array('password', 'confirmation', 'csrf_token'),
    'arkprepare' => array('csrf_token', 'revision'),
    'arkrestore' => array('csrf_token', 'revision'),
    'supportreport' => array('csrf_token'),
    'supportmailstatus' => array('csrf_token'),
    'supportsend' => array('csrf_token', 'consent', 'filename', 'report', 'report_proof', 'submission_id'),
  );
  foreach ($requiredParams[$_POST['cmd']] ?? array() as $param) {
    if (!is_string($_POST[$param] ?? null)) {
      http_response_code(400);
      exit();
    }
  }

  $mutationLease = null;
  $updaterMutations = ['filecreate','filesave','fileremove','password','arkprepare','arkrestore','start','stop','restart','upgrade','dpiinstall','dpistart','dpistop','dpidelete','sharesavedrefresh','sharesaveddelete','sharechannelconnect','smartdnsinstall'];
  if (in_array($_POST['cmd'], $updaterMutations, true) || ($_POST['cmd']==='dpipreferences' && ($_POST['action']??null)!=='read')) {
    require_once __DIR__.'/update-guard.php';
    try {$mutationLease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();}
    catch (Throwable $e) {
      $code=$e->getMessage()==='busy'?'busy':'invalid_state';header('Content-Type: application/json; charset=utf-8');http_response_code($code==='busy'?409:503);echo json_encode(['error'=>$code]);exit();
    }
  }

  if (in_array($_POST['cmd'], ['blobinventory','blobupload'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/blob-api.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try {
      AsusBlobApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$result=(new AsusBlobApi())->handle($_POST);
      $raw=json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($raw)>262144)throw new RuntimeException('output_limit');http_response_code(200);echo $raw;
    }catch(Throwable $e){$code=AsusBlobApi::error($e);http_response_code(in_array($code,['busy','source_changed','restore_required'],true)?409:(in_array($code,['invalid_request','invalid_blob','file_too_large','hash_mismatch'],true)?400:503));echo json_encode(['error'=>$code]);}
    exit();
  }

  if (in_array($_POST['cmd'],['mtprotoinstall','mtprotoinstallupdate','mtprotoinstallrollback','mtprotoinstallstatus','mtprotoinstalllink'],true)) {
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    if(!$authEnabled||!$sessionValid){http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();}
    require_once __DIR__.'/mtproto-install-api.php';require_once __DIR__.'/support-report.php';
    try {
      AsusMtprotoInstall::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){
        http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();
      }
      session_write_close();
      echo json_encode((new AsusMtprotoInstall())->dispatch($_POST),JSON_THROW_ON_ERROR);
    } catch(Throwable $e) {
      $code=in_array($e->getMessage(),['invalid_request','busy','request_conflict','unsupported_runtime','already_installed','link_unavailable'],true)?$e->getMessage():'install_failed';
      http_response_code($code==='invalid_request'?400:(in_array($code,['busy','request_conflict','already_installed'],true)?409:503));
      echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if ($_POST['cmd']==='mtprotoaddresses') {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/mtproto-addresses.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try {
      AsusMtprotoAddresses::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$result=AsusMtprotoAddresses::collect();http_response_code(200);echo json_encode($result,JSON_THROW_ON_ERROR);
    }catch(Throwable $e){http_response_code(400);echo json_encode(['error'=>'invalid_request']);}
    exit();
  }

  if (in_array($_POST['cmd'], ['importcatalog','importcatalogload'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/profile-catalog-api.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try {
      AsusProfileCatalogApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$result=(new AsusProfileCatalogApi())->handle($_POST);
      $raw=json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
      if(strlen($raw)>AsusProfileCatalog::DOCUMENT_LIMIT*2+64)throw new RuntimeException('catalog_limit');
      http_response_code(200);echo $raw;
    }catch(Throwable $e){$code=AsusProfileCatalogApi::error($e);http_response_code($code==='invalid_request'?400:($code==='catalog_changed'?409:503));echo json_encode(['error'=>$code]);}
    exit();
  }

  if (in_array($_POST['cmd'], ['importlocalpack','importlocalentry','importaddoncatalog','importconvert','importinspect','importprepare','importapply','importstatus','importundo','importsupplementstate','importsupplementpreview'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/import-api.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try {
      AsusImportApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      if(!isset($_SESSION['import_key']))$_SESSION['import_key']=bin2hex(random_bytes(32));
      $key=$_SESSION['import_key'];session_write_close();$result=(new AsusImportApi())->handle($_POST,$key,time());
      $raw=json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($raw)>4194304)throw new RuntimeException('output_limit');http_response_code(200);echo $raw;
    }catch(Throwable $e){$code=AsusImportApi::error($e);http_response_code($code==='invalid_proof'?403:(in_array($code,['import_dns_check','import_dns_apply','import_dns_confirm','import_dns_rollback','import_dns_conflict','import_update','import_dns_lock','busy','source_changed','stale_preview','stale_state','stale_draft','request_conflict','restore_required'],true)?409:400));echo json_encode(['error'=>$code]);}
    exit();
  }

  if (in_array($_POST['cmd'], ['routercheckup','wanaddresses','smartdnsconfigstatus','smartdnsipv6status','smartdnslinkstatus','smartdnslinksave','smartdnsdraft','smartdnslayout','smartdnscachewarmup','smartdnskeeneticstart','smartdnskeeneticstop','smartdnsvalidate','smartdnspreview','smartdnsapply','smartdnslivevalidate','smartdnslivepreview','smartdnsliveapply','smartdnsliveretry','smartdnsconfirm','smartdnsrollback','smartdnsrepairhook'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/smartdns-config-api.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try {
      AsusSmartDnsConfigApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();$result=AsusSmartDnsConfigApi::dispatch($_POST);
      $raw=json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($raw)>524288)throw new RuntimeException('output_limit');
      http_response_code(200);echo $raw;
    }catch(Throwable $e){
      $error=AsusSmartDnsConfigApi::error($e);$code=$error['error'];
      http_response_code(in_array($code,['invalid_request','invalid_profile'],true)?400:(in_array($code,['busy','stale_draft','stale_preview','stale_baseline','stale_state','request_conflict','restore_required'],true)?409:503));
      echo json_encode($error);
    }
    exit();
  }

  if (in_array($_POST['cmd'], ['smartdnsstatus','smartdnsinstall','smartdnsengineupgrade','smartdnsenginerollback'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/smartdns-api.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    $engineMutation=in_array($_POST['cmd'],['smartdnsengineupgrade','smartdnsenginerollback'],true);
    if ($engineMutation && (!$authEnabled || !$sessionValid)) {http_response_code(403);echo json_encode(['error'=>'auth_required']);exit();}
    try {
      AsusSmartDnsApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      session_write_close();
      if ($engineMutation) {
        require_once __DIR__.'/update-guard.php';
        $mutationLease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
      }
      $result=AsusSmartDnsApi::dispatch($_POST,$authEnabled && $sessionValid);
      http_response_code(200);echo json_encode($result,JSON_THROW_ON_ERROR);
    }catch(Throwable $e){
      $code=AsusSmartDnsInstaller::code($e->getMessage());
      http_response_code(in_array($code,['busy','request_conflict','engine_requires_stopped','engine_changed'],true)?409:
        (in_array($code,['invalid_request','consent_required'],true)?400:503));echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if (in_array($_POST['cmd'], ['sharestates','sharesavedrefresh','sharesavedread','sharesaveddelete','strategyexport','strategyexportinfo','sharestrategydraft','shareinventory','sharednssources','shareresourceread','shareanalyze','shareprepare','sharesend','sharelocation','sharechannelconnect'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/share-api.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    try {
      AsusShareApi::validate($_POST);
      if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);echo json_encode(['error'=>'csrf_failed']);exit();}
      if(!isset($_SESSION['support_report_key']))$_SESSION['support_report_key']=bin2hex(random_bytes(32));
      $key=$_SESSION['support_report_key'];session_write_close();
      $result=(new AsusShareApi())->handle($_POST,$key,time());
      if($_POST['cmd']==='sharesend'){$statuses=['accepted'=>200,'failed_safe'=>503,'unknown'=>503,'busy'=>409,'limited'=>429,'invalid'=>422];http_response_code(($result['code']??'')==='id_conflict'?409:($statuses[$result['state']]??503));}else http_response_code(200);
      $raw=json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);if(strlen($raw)>($_POST['cmd']==='sharesavedread'?8388608:($_POST['cmd']==='shareprepare'?4194304:2097152)))throw new RuntimeException('output_limit');echo $raw;
    }catch(Throwable $e){
      $code=in_array($e->getMessage(),['invalid_request','invalid_proof','invalid_strategy','unsafe_strategy','unsupported_config','strategy_unavailable','invalid_share','unsupported_report','result_unavailable','source_changed','invalid_state','output_limit','insufficient_space','invalid_resource','invalid_dns_resource','private_dns_url','incomplete_reason_required','file_too_large','resource_unavailable','strategy_scope_incomplete'],true)?$e->getMessage():'unavailable';
      http_response_code($code==='invalid_proof'?403:(in_array($code,['source_changed'],true)?409:(in_array($code,['invalid_request','invalid_strategy','unsafe_strategy','unsupported_config','invalid_share','invalid_resource','invalid_dns_resource','private_dns_url','incomplete_reason_required','file_too_large'],true)?400:503)));echo json_encode(['error'=>$code]);
    }
    exit();
  }

  if (in_array($_POST['cmd'], ['supportbundleprepare','supportbundlesend'], true)) {
    require_once __DIR__.'/support-report.php';require_once __DIR__.'/support-bundle.php';require_once __DIR__.'/support-mail.php';
    header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    $isSending=$_POST['cmd']==='supportbundlesend';
    $expected=$isSending?['cmd','csrf_token','envelope','proof','submission_id','consent']:['cmd','csrf_token','report','filename','report_proof','job_id'];sort($expected);$keys=array_keys($_POST);sort($keys);
    if($keys!==$expected){http_response_code(400);exit();}
    foreach($_POST as $v)if(!is_string($v)){http_response_code(400);exit();}
    if(!hash_equals($_SESSION['csrf_token'],$_POST['csrf_token'])||!asusReportSameOrigin()){http_response_code(403);exit();}
    $key=$_SESSION['support_report_key']??'';session_write_close();
    try {
      if($isSending){
        if($_POST['consent']!=='send')throw new RuntimeException('invalid_request');
        $envelope=AsusSupportBundle::envelope($_POST['envelope'],$_POST['submission_id']);
        if(!AsusSupportBundle::verify($_POST['proof'],$envelope['files'],$key,time())){http_response_code(403);exit();}
        $result=(new AsusSupportMail())->sendBundle($_POST['envelope'],$_POST['submission_id']);
        $codes=['accepted'=>200,'failed_safe'=>503,'unknown'=>503,'busy'=>409,'limited'=>429,'invalid'=>422];http_response_code($result['code']==='id_conflict'?409:($codes[$result['state']]??503));echo json_encode($result);
      }else{
        $result=(new AsusSupportBundle())->prepare($_POST['report'],$_POST['filename'],$_POST['report_proof'],$_POST['job_id'],$key,time());
        http_response_code(200);echo json_encode($result,JSON_THROW_ON_ERROR);
      }
    }catch(Throwable $e){http_response_code($e->getMessage()==='invalid_proof'?403:400);echo json_encode(['error'=>'invalid_bundle']);}
    exit();
  }

  if (in_array($_POST['cmd'], ['dpistatus','dpiinstall','dpistart','dpistop','dpiresult','dpidelete','dpimetadata','dpinative','dpipreferences'], true)) {
    require_once __DIR__.'/support-report.php';
    require_once __DIR__.'/dpi-api.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
      AsusDpiApi::validate($_POST);
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || !asusReportSameOrigin()) {http_response_code(403);exit();}
      session_write_close();
      $dpiResponse=AsusDpiApi::dispatch($_POST);
      if (is_string($dpiResponse)) {
        $dpiValue=json_decode($dpiResponse,true,32,JSON_THROW_ON_ERROR);
        $dpiTime=strtotime($dpiValue['started_at']);
        header('Content-Disposition: attachment; filename="'.($_POST['cmd']==='dpinative'?'NFQWS2_DPI_NATIVE_':'NFQWS2_DPI_').gmdate('Y-m-d_H-i-s',$dpiTime).'Z.json"');
        http_response_code(200);echo $dpiResponse;
      } else {
        $dpiJson=json_encode($dpiResponse,JSON_THROW_ON_ERROR);
        if(strlen($dpiJson)>($_POST['cmd']==='dpimetadata'||$_POST['cmd']==='dpipreferences'?131072:16384))throw new RuntimeException('invalid_state');
        http_response_code(200);echo $dpiJson;
      }
    } catch(Throwable $e) {
      $dpiField=null;if(str_starts_with($e->getMessage(),'invalid_options:')){$dpiCode='invalid_options';$field=substr($e->getMessage(),16);$dpiField=preg_match('/^[a-zA-Z0-9_.]{1,100}$/D',$field)?$field:'settings';}else $dpiCode=$e->getMessage()==='workflow_changed'?'workflow_changed':AsusDpiJobs::code($e->getMessage());
      http_response_code($dpiCode==='workflow_changed'?410:(in_array($dpiCode,['invalid_request','consent_required','invalid_options'],true)?400:(in_array($dpiCode,['busy','request_conflict'],true)?409:503)));
      echo json_encode(['error'=>$dpiCode,'field'=>$dpiField]);
    }
    exit();
  }

  switch ($_POST['cmd']) {
    case 'supportmailstatus':
    case 'supportsend':
      require_once __DIR__ . '/support-report.php';
      require_once __DIR__ . '/support-mail-proof.php';
      require_once __DIR__ . '/support-mail.php';
      $keys = array_keys($_POST); sort($keys);
      $mailSending = $_POST['cmd'] === 'supportsend';
      $expected = $mailSending ? ['cmd','consent','csrf_token','filename','report','report_proof','submission_id'] : ['cmd','csrf_token'];
      if ($keys !== $expected) { http_response_code(400); exit(); }
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || !asusReportSameOrigin()) {
        http_response_code(403); exit();
      }
      if ($mailSending) {
        if ($_POST['consent'] !== 'send' || strlen($_POST['report']) === 0 || strlen($_POST['report']) > 1048576 ||
            !preg_match('/^NFQWS2_[A-Za-z0-9_-]{1,64}_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}Z\.json$/D', $_POST['filename']) ||
            !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $_POST['submission_id'])) {
          http_response_code(400); exit();
        }
        if (!AsusReportProof::verify($_POST['report_proof'], $_POST['report'], $_POST['filename'], $_SESSION['support_report_key'] ?? '', time())) {
          http_response_code(403); exit();
        }
      }
      session_write_close();
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
      if (!$mailSending) {
        http_response_code(200);
        echo json_encode((new AsusSupportMail())->availability());
      } else {
        try {
          $result = (new AsusSupportMail())->send($_POST['report'], $_POST['filename'], $_POST['submission_id']);
        } catch (Throwable $e) {
          $result = ['state'=>'unknown','submission_id'=>$_POST['submission_id'],'code'=>'delivery_unknown'];
        }
        $codes = ['accepted'=>200,'failed_safe'=>503,'unknown'=>503,'busy'=>409,'limited'=>429,'invalid'=>422];
        http_response_code($result['code'] === 'id_conflict' ? 409 : ($codes[$result['state']] ?? 503));
        echo json_encode($result);
      }
      exit();

    case 'supportreport':
      require_once __DIR__ . '/support-report.php';
      require_once __DIR__ . '/support-mail-proof.php';
      $keys = array_keys($_POST); sort($keys);
      if ($keys !== ['cmd', 'csrf_token']) { http_response_code(400); exit(); }
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']) || !asusReportSameOrigin()) {
        http_response_code(403); exit();
      }
      if (!isset($_SESSION['support_report_key'])) $_SESSION['support_report_key'] = bin2hex(random_bytes(32));
      $reportKey = $_SESSION['support_report_key'];
      session_write_close();
      $reportLock = new AsusReportLock();
      try {
        $reportLock->acquire();
        if(NfqwsPlatform::native()){require_once __DIR__.'/openwrt-report.php';$report=(new NfqwsOpenWrtReport())->collect();}
        else $report = (new AsusSupportReport(new AsusReportIO(), new AsusReportValues()))->collect();
        $json = AsusSupportReport::encode($report);
        $reportFilename = AsusSupportReport::filename($report);
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $reportFilename . '"');
        header('X-NFQWS2-Report-Proof: ' . AsusReportProof::issue($json, $reportFilename, $reportKey, time()));
        http_response_code(200);
        echo $json;
      } catch (Throwable $e) {
        http_response_code($e->getMessage() === 'busy' ? 409 : 503);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => $e->getMessage() === 'busy' ? 'busy' : 'unavailable']);
      } finally {
        $reportLock->release();
      }
      exit();

    case 'arkstatus':
      if(NfqwsPlatform::native()){require_once __DIR__.'/openwrt-web.php';$response=NfqwsOpenWrtWeb::arkStatus();}
      else $response = (new AsusArkSettings(new AsusArkPlatform()))->status();
      break;

    case 'arkprepare':
    case 'arkrestore':
      if(NfqwsPlatform::native()){$response=['status'=>1,'error'=>'unsupported_runtime'];break;}
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(403);
        exit();
      }
      $response = (new AsusArkSettings(new AsusArkPlatform()))->action(
        $_POST['cmd'] === 'arkprepare' ? 'prepare' : 'restore', $_POST['revision']);
      break;

    case 'status':
      $status = nfqwsServiceStatus();
      $response = array('status' => $status['status'], 'service' => $status['service'], 'ark_loaded' => nfqwsArkLoaded(), 'nfqws2' => NFQWS2, 'platform'=>NfqwsPlatform::current(), 'version' => nfqwsInstalledVersion(), 'anonym' => !$authEnabled, 'authenticated' => $authEnabled && $sessionValid, 'csrf_token' => $_SESSION['csrf_token'], 'username' => $sessionValid ? $_SESSION['auth_username'] : $auth['username']);
      $response['strategy_picker'] = nfqwsStrategyPickerAvailable();
      $response['strategy_automation'] = nfqwsStrategyAutomationAvailable();
      if ($status['service'] && (!$authEnabled || $sessionValid)) {
        try {
          require_once __DIR__.'/import-transaction.php';
          $strategy=(new AsusImportTransaction())->activeStrategy();
          if ($strategy!==null) {
            $response['strategy_title']=$strategy['title'];
            if (isset($strategy['ref'])) $response['strategy_ref']=$strategy['ref'];
          }
        } catch (Throwable) { /* Keep basic service status available. */ }
      }
      break;

    case 'filenames':
      $files = getFiles($_POST['type'] ?? null);
      $response = array('status' => 0, 'files' => $files);
      break;

    case 'filecontent':
      if (str_ends_with($_POST['filename'], '.log')) {
        $content = getLogContent($_POST['filename']);
      } else {
        $content = getFileContent($_POST['filename']);
      }
      $response = array('status' => 0, 'content' => $content, 'filename' => $_POST['filename']);
      break;

    case 'filecreate':
      $result=asusPanelWrite(fn()=>createFile($_POST['filename']));
      $response = array('status' => $result ? 0 : 1, 'filename' => $_POST['filename']);
      break;

    case 'filesave':
      $result=asusPanelWrite(fn()=>saveFile($_POST['filename'],$_POST['content']));
      $response = array('status' => $result ? 0 : 1, 'filename' => $_POST['filename']);
      break;

    case 'fileremove':
      $result=asusPanelWrite(fn()=>removeFile($_POST['filename']));
      $response = array('status' => $result ? 0 : 1, 'filename' => $_POST['filename']);
      break;

    case 'restart':
    case 'stop':
    case 'start':
      $response = nfqwsServiceAction($_POST['cmd']);
      break;

    case 'upgrade':
      $response = upgradeAction();
      break;

    case 'login':
      $response = array('status' => 0, 'csrf_token' => $_SESSION['csrf_token']);
      break;

    case 'password':
      if (NfqwsPlatform::current() === 'keenetic-entware') { http_response_code(403); exit(); }
      if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(403);
        exit();
      }
      if ($_POST['password'] === '' && (!$authEnabled || !$sessionValid || ($_POST['disable_password'] ?? null) !== 'confirm')) {
        http_response_code(400);
        echo json_encode(['error'=>'password_disable_confirmation_required']);
        exit();
      }
      if ($_POST['password'] !== $_POST['confirmation'] || strlen($_POST['password']) > 72 || str_contains($_POST['password'], "\0")) {
        http_response_code(400);
        exit();
      }
      if ($_POST['password']==='' && is_dir('/tmp/nfqws2-technical-channel') && is_file(__DIR__.'/technical-channel.php')) {require_once __DIR__.'/technical-channel.php';(new AsusTechnicalChannel())->stop();}
      $username = $sessionValid ? $_SESSION['auth_username'] : $auth['username'];
      $saved = asusWebSavePassword($username, $_POST['password']);
      $newAuth = $saved ? asusWebReadAuth() : null;
      if ($newAuth !== null) {
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['auth_revision'] = $newAuth['revision'];
        $_SESSION['auth_username'] = $username;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
      }
      $response = array('status' => $newAuth !== null ? 0 : 1);
      break;

    case 'logout':
      $_SESSION['auth'] = false;
      unset($_SESSION['auth_revision'], $_SESSION['auth_username']);
      $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
      $response = array('status' => 0);
      break;

    default:
      http_response_code(405);
      exit();
  }

  header('Content-Type: application/json; charset=utf-8');
  http_response_code(200);
  echo json_encode($response);
  exit();
}

try{main();}catch(Throwable $e){
  header('Content-Type: application/json; charset=utf-8');
  $unsafe=$e->getMessage()==='unsafe_panel_file';http_response_code($unsafe?400:503);
  echo json_encode(['error'=>$unsafe?'invalid_request':'invalid_state']);
}
