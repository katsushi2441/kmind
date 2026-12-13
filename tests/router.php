<?php
/**
 * 試験用: php -S の振り分け（本番の mind/.htaccess と同じ動き）。
 *   php -S 127.0.0.1:<port> -t outputs/testroot tests/router.php
 * - /mind/data/・/mind/inc/・/mind/config.php は 403
 * - 実在するファイル（index.php 以外）はそのまま、それ以外の /mind/… は mind/index.php へ
 * - /img/brand/… は試験の写しの画像（本番は kvcart の public/img/brand/）
 */
$root = $_SERVER['DOCUMENT_ROOT'];
$p = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/mind/(data|inc)(/|$)#', $p) || $p === '/mind/config.php' || preg_match('#\.(sqlite|bak|example)$#', $p)) {
    http_response_code(403); echo 'Forbidden'; return true;
}
if ($p === '/mind') { header('Location: /mind/', true, 301); return true; }
if (strpos($p, '/mind/') === 0) {
    $f = $root . $p;
    if ($p !== '/mind/' && substr($p, -4) !== '.php' && is_file($f)) { return false; }
    $_SERVER['SCRIPT_NAME'] = '/mind/index.php';
    chdir($root . '/mind');
    require $root . '/mind/index.php';
    return true;
}
return false;
