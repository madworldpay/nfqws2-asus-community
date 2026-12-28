<?php
declare(strict_types=1);
require_once '/opt/share/nfqws-asus-web/platform.php';
if (NfqwsPlatform::current() !== 'keenetic-entware') {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error'=>'platform_profile_unavailable','platform'=>'keenetic-entware']);
    exit();
}
require '/opt/share/nfqws-asus-web/index.php';
