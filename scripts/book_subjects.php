<?php
/**
 * 実在の方を取り上げた本の、ブログに出す一文を書き出す（2026-12-26 利用者「ブログから書籍リンクしてるところのすぐ上にも」）。
 * kpayload/scripts/build-vibeblog.ts と kvcart-sales の X-Direct ブログの build.py が呼ぶ。
 *
 *   php scripts/book_subjects.php      → {"本の slug": "※ この本は、…"} の JSON
 *
 * 元は本ごとの JSON（mind/inc/books/<slug>.json）の "subject"。文は mind_subject_short_text。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('MIND_BOOT', 1);
define('MIND_DATA', sys_get_temp_dir() . '/kmind-book-subjects');
define('MIND_SITE', 'https://www.exdirect.net');
if (!defined('MIND_IMPRINT')) { define('MIND_IMPRINT', 'Kurage 出版'); }
require dirname(__DIR__) . '/mind/inc/lib.php';

$out = [];
foreach (glob(dirname(__DIR__) . '/mind/inc/books/*.json') as $f) {
    $s = basename($f, '.json');
    $t = mind_subject_short_text($s);
    if ($t !== '') { $out[$s] = $t; }
}
ksort($out);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
