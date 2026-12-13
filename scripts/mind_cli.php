<?php
/**
 * X-Direct Kurage Mind — 手元の DB を道具から触る（scripts/invite.py --local・scripts/put_version.py --local が呼ぶ）。
 * 本番の /mind/admin/api と同じ中身（mind_api_dispatch）を、手元の data/ に対して動かす。
 *
 *   php scripts/mind_cli.php <data の場所> <公開の場所 例 https://www.exdirect.net> '<JSON>'
 *   JSON の例: {"action":"invite","book":"ai-kiban","name":"…","company":"…","email":"…","days":30}
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc < 4) { fwrite(STDERR, "使い方: php mind_cli.php <data> <site> '<json>'\n"); exit(2); }
define('MIND_BOOT', 1);
define('MIND_DATA', rtrim($argv[1], '/'));
define('MIND_SITE', rtrim($argv[2], '/'));
require dirname(__DIR__) . '/mind/inc/lib.php';
require dirname(__DIR__) . '/mind/inc/admin.php';
$in = json_decode($argv[3], true);
if (!is_array($in)) { fwrite(STDERR, "JSON が読めない\n"); exit(2); }
try {
    $res = mind_api_dispatch($in);
} catch (InvalidArgumentException $e) {
    $res = ['ok' => false, 'error' => $e->getMessage()];
}
echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
exit($res['ok'] ? 0 : 1);
