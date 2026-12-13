<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (!is_string($path) || ($_SERVER['PATH_INFO'] ?? '') !== '') {
    http_response_code(404);
    exit;
}

// CGI keeps the original URI even when Lighttpd normalized or rewrote it.
$segments = [];
foreach (explode('/', rawurldecode($path)) as $segment) {
    if ($segment === '..') {
        array_pop($segments);
    } elseif ($segment !== '' && $segment !== '.') {
        $segments[] = $segment;
    }
}
if (($segments[0] ?? '') === '_nfqws_panel_entry.php') {
    http_response_code(404);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

try {
    @require_once '/opt/lib/nfqws-asus-web/panel-static.php';
    $body = AsusStaticPanel::installed()->index();
} catch (Throwable) {
    http_response_code(503);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Content-Length: '.strlen($body));
if ($method === 'GET') {
    echo $body;
}
