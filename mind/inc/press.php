<?php
/**
 * 出版社（レーベル）の紹介ページ（/mind/<press.json の slug>）。MIND_IMPRINT が空のサイトでは出さない。
 * 中身は inc/press.json（本番の X-Direct Kurage Mind では Kurage 出版・/mind/kurage-press。2026-12-24）。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

/** press.json を読む。MIND_IMPRINT が空・ファイルが無いときは null */
function mind_press(): ?array
{
    static $c = false;
    if ($c !== false) { return $c; }
    $c = null;
    if (MIND_IMPRINT === '' || !is_file(__DIR__ . '/press.json')) { return $c; }
    $d = json_decode((string)file_get_contents(__DIR__ . '/press.json'), true);
    if (is_array($d) && preg_match('#^[a-z0-9][a-z0-9-]{1,60}$#', (string)($d['slug'] ?? ''))) { $c = $d; }
    return $c;
}

/** リンク先: http で始まればそのまま、ほかは Mind の中のパス */
function mind_press_href(string $u): string
{
    return preg_match('#^https?://#', $u) ? $u : mind_url($u) . '#ref=kurage-press';
}

function mind_page_press(): void
{
    $p = mind_press();
    if (!$p) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    $canon = mind_abs($p['slug']);
    $img = mind_public_file('_press', 'ogp.png') ? mind_abs('pub/_press/ogp.png') : '';
    $faqLd = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], $p['faq'] ?? [])];
    $imprintLd = ['@type' => 'Organization', '@id' => $canon . '#imprint', 'name' => MIND_IMPRINT, 'alternateName' => (string)($p['reading'] ?? ''),
                  'url' => $canon, 'description' => (string)$p['desc'], 'parentOrganization' => ['@id' => MIND_PUBLISHER_URL . '#org']];
    $opt = ['desc' => $p['desc'], 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(), $imprintLd, $faqLd, mind_crumb_ld([[MIND_NAME, mind_abs('')], [MIND_IMPRINT, $canon]])]]];
    if ($img !== '') { $opt['image'] = $img; }
    mind_head($p['title'], $opt);
    echo '<style>' . MIND_HELP_CSS . '.pr-hero{display:flex;gap:20px;align-items:flex-start}.pr-hero img{width:120px;height:120px;border-radius:50%;flex:0 0 auto;border:3px solid #fff;box-shadow:0 4px 14px rgba(11,60,120,.18)}'
        . '.pr-yomi{font-size:15px;color:#4a5b6b;font-weight:700;margin-left:6px}@media (max-width:640px){.pr-hero{flex-direction:column}.pr-hero img{width:88px;height:88px}}</style>';
    echo '<div class="wrap" style="max-width:1000px">';
    echo '<p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ' . h(MIND_IMPRINT) . '</p>';
    $shareT = '【' . MIND_IMPRINT . '】AI を独占させない。AI は公共のもの。AI の力は分かち合うもの。' . "\n" . MIND_NAME . ' のすべての本の出版社です。';
    echo '<section class="hp-hero"><span class="hp-k">' . h((string)$p['kicker']) . '</span>'
        . '<div class="pr-hero"><img src="https://kurage.exbridge.jp/images/bittensorman.webp" width="400" height="400" alt="' . h(MIND_IMPRINT) . 'のマスコット"><div>'
        . '<h1>' . h((string)$p['h1']) . ((string)($p['reading'] ?? '') !== '' ? '<span class="pr-yomi">（' . h($p['reading']) . '）</span>' : '') . '</h1>'
        . '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($shareT) . '&amp;url=' . rawurlencode($canon) . '">X で共有</a>'
        . '<button type="button" class="mdcopy" data-t="' . h($shareT . "\n" . $canon) . '">紹介文とリンクをコピー</button></div>';
    foreach ($p['lead'] ?? [] as $l) { echo '<p class="lead">' . h($l) . '</p>'; }
    echo '</div></div></section>';

    echo '<h2>' . h(MIND_IMPRINT) . ' の考え方</h2><div class="hp-3">';
    foreach ($p['principles'] ?? [] as [$t, $d]) { echo '<div class="hp-card"><h3>' . h($t) . '</h3><p>' . h($d) . '</p></div>'; }
    echo '</div>';

    foreach ($p['sections'] ?? [] as [$t, $ps]) {
        echo '<h2>' . h($t) . '</h2><div class="panel">';
        $n = count($ps);
        foreach ($ps as $i => $x) { echo '<p style="margin:0 0 ' . ($i + 1 < $n ? '10' : '0') . 'px">' . h($x) . '</p>'; }
        echo '</div>';
    }

    echo '<h2>' . h(MIND_IMPRINT) . ' に参加する</h2><div class="hp-3">';
    foreach ($p['join'] ?? [] as [$t, $d, $lt, $lu]) {
        echo '<div class="hp-card"><h3>' . h($t) . '</h3><p>' . h($d) . '</p><p style="margin:8px 0 0"><a href="' . h(mind_press_href($lu)) . '"><b>' . h($lt) . ' →</b></a></p></div>';
    }
    echo '</div>';

    $books = mind_books(true);
    if ($books) {
        echo '<h2>' . h(MIND_IMPRINT) . ' の本</h2><div class="hp-books">';
        foreach ($books as $b) {
            $v = mind_latest($b['slug']);
            $cv = mind_public_file($b['slug'], 'cover.jpg') ? mind_url('pub/' . $b['slug'] . '/cover.jpg') : '';
            echo '<a class="hp-book" href="' . h(mind_url($b['slug'])) . '">' . ($cv !== '' ? '<img src="' . h($cv) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙">' : '')
                . '<span><b>' . h($b['title']) . '</b>' . ((string)($b['subtitle'] ?? '') !== '' ? '<span class="src">' . h($b['subtitle']) . '</span><br>' : '')
                . ($v ? '<span class="ver" style="margin-top:4px">' . h($v['label']) . '</span>' : '') . '</span></a>';
        }
        echo '</div>';
    }

    if (!empty($p['faq'])) {
        echo '<h2>よくある質問</h2><div class="hp-faq">';
        foreach ($p['faq'] as [$q, $a]) { echo '<details><summary>' . h($q) . '</summary><p>' . h($a) . '</p></details>'; }
        echo '</div>';
    }
    echo '<p class="src" style="margin:18px 0 0">発行: ' . h(mind_publisher_label()) . '</p></div>';
    mind_foot();
}
