<?php
/**
 * vibeblog の「おすすめ書籍」の欄に出す本を、記事ごとに書き出す（2026-12-22 利用者「おすすめ書籍の欄、その形で替えて」）。
 * kpayload/scripts/build-vibeblog.ts が呼ぶ。
 *
 *   php scripts/vibeblog_books.php
 *
 * 本ごとの「この本のもとになった記事」（mind_related_of）にある exbridge.jp/vibeblog/ の記事 → その本。
 * 出力は {"記事の slug": {"slug","feature"}} の JSON。題名と公開かどうかは呼ぶ側が /mind/llms.txt で確かめる（公開の本だけ出す）。
 * 同じ話題だが本のもとではない記事は、本ごとの JSON の "blog"（記事の URL の配列）に書く。本のページには出ない（2026-12-30）。
 *   php scripts/vibeblog_books.php --books   → {"本の slug": {"feature","seo"}}（seo は検索に出す題名。無ければ ''）
 * 1つの記事が2冊以上に載るときは、ai-kiban（欄の既定の本）より、その記事だけの話題の本を先にする。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('MIND_BOOT', 1);
define('MIND_DATA', sys_get_temp_dir() . '/kmind-vibeblog-books');
define('MIND_SITE', 'https://www.exdirect.net');
require dirname(__DIR__) . '/mind/inc/lib.php';

$slugs = array_map(fn($f) => basename($f, '.json'), glob(dirname(__DIR__) . '/mind/inc/books/*.json'));
$slugs = array_values(array_unique(array_merge($slugs, array_keys(MIND_RELATED))));
sort($slugs);
$out = [];
if (($argv[1] ?? '') === '--books') {
    foreach ($slugs as $s) { $out[$s] = ['feature' => (string)(mind_feature_of($s)['title'] ?? ''), 'seo' => (string)(mind_bookmeta($s)['seo']['title'] ?? '')]; }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit;
}
foreach ($slugs as $s) {
    foreach (array_merge(mind_related_of($s), array_map(fn($u) => ['', (string)$u], (array)(mind_bookmeta($s)['blog'] ?? []))) as $r) {
        if (!preg_match('~^https://exbridge\.jp/vibeblog/([^/#?]+)\.html~', (string)($r[1] ?? ''), $m)) { continue; }
        $a = $m[1];
        if (isset($out[$a]) && $out[$a]['slug'] !== 'ai-kiban') { continue; }   // 先に決まった話題の本を残す
        if (isset($out[$a]) && $s === 'ai-kiban') { continue; }
        $out[$a] = ['slug' => $s, 'feature' => (string)(mind_feature_of($s)['title'] ?? '')];
    }
}
ksort($out);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
