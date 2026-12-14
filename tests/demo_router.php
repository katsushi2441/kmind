<?php
// 試験用: 見本（outputs/demo/kmind）を php -S で /kmind/ として動かす（本番の .htaccess と同じ振り分け）
$root = $_SERVER['DOCUMENT_ROOT'];
$p = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/kmind/(data|inc)(/|$)#', $p) || $p === '/kmind/config.php' || preg_match('#\.(sqlite|bak|example)$#', $p)) {
    http_response_code(403); echo 'Forbidden'; return true;
}
if (strpos($p, '/kmind/') === 0) {
    $f = $root . $p;
    if ($p !== '/kmind/' && substr($p, -4) !== '.php' && is_file($f)) { return false; }
    $_SERVER['SCRIPT_NAME'] = '/kmind/index.php';
    chdir($root . '/kmind');
    require $root . '/kmind/index.php';
    return true;
}
return false;
