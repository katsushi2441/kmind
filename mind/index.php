<?php
/**
 * X-Direct Kurage Mind — 入口（https://www.exdirect.net/mind/）。
 *
 *   /mind/                         本の一覧とよくある質問（本が1冊でも一覧）。検索に出してよい・本文は出さない
 *   /mind/<slug>                   本の紹介
 *   /mind/read/<slug>?k=<token>    読む（noindex・透かし付き）。k はクッキーに覚えるので、次からは k なしでも読める
 *   /mind/read/<slug>/img/<file>   本の画像（読む条件を確かめてから、番号を焼き込んで出す）
 *   /mind/buy/<slug>               応援購入（Stripe Checkout へ）
 *   /mind/buy/<slug>/done          Checkout から戻る（支払い済みを確かめて読む権利を作る）
 *   /mind/gift/<鍵>                紹介で売れたときのお礼の本を選ぶ（inc/referral.php）
 *   /mind/giftcard                 ギフト券（買う・残高を見る・inc/giftcard.php）
 *   /mind/ondemand                 Kurage Mind On Demand（作って欲しい本の依頼・inc/ondemand.php）
 *   /mind/ondemand/me/<鍵>         依頼した人のページ（依頼の状態・お礼の残高と受け取り）
 *   /mind/shinjigyou               シリーズの本を業種から探す一覧（inc/series.php・slug は series.json）
 *   /mind/category                 電子書籍の分類の一覧・/mind/category/<slug> 分類ごとの本（inc/category.php・categories.json）
 *   /mind/kurage-press             出版社（Kurage 出版）の紹介（inc/press.php・slug は press.json）
 *   /mind/epub/<slug>              購入した人に電子書籍のファイル（EPUB）を渡す
 *   /mind/help                     ご利用案内（検索に出す）
 *   /mind/llms.txt                 AI 検索向けの要約（本の一覧・AI が読めるとは・ページの案内）
 *   /mind/review/<slug>            購入した人の評価を受ける（POST）
 *   /mind/mcp/<鍵>                 購入した人の AI の入口（MCP）
 *   /mind/mcp                      鍵の要らない AI の入口（本を選ぶ・買い方・カードの決済画面を作る）（inc/agent.php）
 *   /mind/x402/<slug>              AI が JPYC（Polygon）で払う口（x402）（inc/agent.php）
 *   /mind/admin                    管理画面
 *   /mind/admin/api                道具（scripts/invite.py --api など）の入口
 */
declare(strict_types=1);

define('MIND_BOOT', 1);
if (is_file(__DIR__ . '/config.php')) { require __DIR__ . '/config.php'; }
require __DIR__ . '/inc/lib.php';

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$base = MIND_BASE;
if (strpos($path, $base) === 0) { $path = substr($path, strlen($base)); }
$path = '/' . ltrim($path, '/');
$S = '[a-z0-9][a-z0-9-]{0,59}';

try {
    if ($path === '/' || $path === '/index.php') {
        mind_page_home();
    } elseif ($path === '/admin' || $path === '/admin/') {
        require __DIR__ . '/inc/admin.php';
        mind_admin();
    } elseif ($path === '/admin/api') {
        require __DIR__ . '/inc/admin.php';
        mind_admin_api();
    } elseif (preg_match('#^/read/(' . $S . ')/?$#', $path, $m)) {
        mind_page_read($m[1]);
    } elseif (preg_match('#^/read/(' . $S . ')/img/([^/]+)$#', $path, $m)) {
        mind_page_img($m[1], $m[2]);
    } elseif (preg_match('#^/invite/(' . $S . ')/?$#', $path, $m)) {
        mind_page_invite($m[1]);
    } elseif (preg_match('#^/epub/(' . $S . ')/?$#', $path, $m)) {
        mind_page_epub($m[1]);
    } elseif (preg_match('#^/demo-pay/(cs_demo_[a-f0-9]{40})$#', $path, $m)) {
        mind_page_demo_pay($m[1]);
    } elseif ($path === '/gfeed.xml') {
        mind_page_gfeed();
    } elseif ($path === '/llms.txt') {
        mind_page_llms();
    } elseif ($path === '/help' || $path === '/help/') {
        mind_page_help();
    } elseif (preg_match('#^/review/(' . $S . ')/?$#', $path, $m)) {
        mind_page_review_post($m[1]);
    } elseif ($path === '/mcp' || $path === '/mcp/') {
        require_once __DIR__ . '/inc/mcp.php';
        require_once __DIR__ . '/inc/agent.php';
        mind_page_agent_mcp();
    } elseif (preg_match('#^/x402/(' . $S . ')/?$#', $path, $m)) {
        require_once __DIR__ . '/inc/mcp.php';
        require_once __DIR__ . '/inc/agent.php';
        mind_page_x402($m[1]);
    } elseif (preg_match('#^/mcp/([a-f0-9]{40})/?$#', $path, $m)) {
        mind_page_mcp($m[1]);
    } elseif (preg_match('#^/pub/(' . $S . ')/([a-z0-9][a-z0-9._-]{0,80})$#', $path, $m)) {
        mind_page_public_img($m[1], $m[2]);
    } elseif (preg_match('#^/cert/([a-f0-9]{32})\.png$#', $path, $m)) {
        mind_page_cert_png($m[1]);
    } elseif (preg_match('#^/cert/([a-f0-9]{32})/([1-9][0-9]{0,4})\.png$#', $path, $m)) {
        mind_page_cert_png($m[1], (int)$m[2]);   // 1冊ごとの番号（inc/edition.php）
    } elseif (preg_match('#^/cert/([a-f0-9]{32})/([1-9][0-9]{0,4})/?$#', $path, $m)) {
        mind_page_cert($m[1], (int)$m[2]);
    } elseif (preg_match('#^/cert/([a-f0-9]{32})/?$#', $path, $m)) {
        mind_page_cert($m[1]);
    } elseif (preg_match('#^/gift/([a-f0-9]{40})/?$#', $path, $m)) {
        mind_page_gift($m[1]);
    } elseif (($pr = mind_press()) && ($path === '/' . $pr['slug'] || $path === '/' . $pr['slug'] . '/')) {
        mind_page_press();   // 出版社の紹介（inc/press.php・2026-12-24）
    } elseif (preg_match('#^/category(?:/([a-z0-9][a-z0-9-]{0,40}))?/?$#', $path, $m)) {
        mind_page_category($m[1] ?? '');   // 電子書籍の分類（inc/category.php・2027-01-02）
    } elseif (($sr = mind_series()) && ($path === '/' . $sr['slug'] || $path === '/' . $sr['slug'] . '/')) {
        mind_page_series();   // シリーズの本を業種から探す一覧（inc/series.php・2026-12-26）
    } elseif ($path === '/ondemand' || $path === '/ondemand/') {
        mind_page_ondemand();
    } elseif (preg_match('#^/ondemand/me/([a-f0-9]{40})/?$#', $path, $m)) {
        mind_page_ondemand_me($m[1]);
    } elseif ($path === '/giftcard' || $path === '/giftcard/') {
        mind_page_giftcard();
    } elseif ($path === '/giftcard/done') {
        mind_page_giftcard_done();
    } elseif (preg_match('#^/giftcard/cancel/([a-f0-9]{40})$#', $path, $m)) {
        mind_page_giftcard_cancel($m[1]);
    } elseif (preg_match('#^/giftcard/([A-Za-z0-9-]{16,24})/?$#', $path, $m)) {
        mind_page_giftcard_show($m[1]);
    } elseif (preg_match('#^/buy/(' . $S . ')/?$#', $path, $m)) {
        mind_page_buy($m[1]);
    } elseif (preg_match('#^/buy/(' . $S . ')/done$#', $path, $m)) {
        mind_page_done($m[1]);
    } elseif (preg_match('#^/(' . $S . ')/history/?$#', $path, $m)) {
        mind_page_history($m[1]);
    } elseif (preg_match('#^/(' . $S . ')/?$#', $path, $m) && !in_array($m[1], ['read', 'buy', 'invite', 'cert', 'pub', 'mcp', 'help', 'review', 'epub', 'demo-pay', 'admin', 'data', 'inc', 'x402', 'gift', 'giftcard', 'ondemand'], true)) {
        mind_page_book($m[1]);
    } else {
        mind_nocache();
        mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。');
    }
} catch (Throwable $e) {
    error_log('mind: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/plain; charset=utf-8'); }
    echo 'ただいま表示できません。時間をおいてお試しください。';
}
