<?php
/**
 * 電子書籍の分類のページ（/mind/category と /mind/category/<slug>・2027-01-02 ユーザー「浜田聡議員の4冊だけを紹介するカテゴリページ…AI関連とかOSS関連とか、他にもカテゴライズして」）。
 * 中身は inc/categories.json。公開している本だけを出すので、非公開にした本は自動で外れる。冊数（{n}）も自動。
 * categories.json が無い・公開した本が1冊も無いサイトでは、ページもリンクも出さない。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_CAT_CSS = '.ct-ix{list-style:none;margin:18px 0 0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,300px),1fr));gap:14px}.ct-ix li{display:flex}'
    . '.ct-ix a{flex:1;background:#fff;border:1px solid #dde6ec;border-radius:12px;padding:16px 18px;text-decoration:none;color:#12202f}.ct-ix a:hover{border-color:#0a726b;box-shadow:0 3px 14px rgba(10,60,70,.1)}'
    . '.ct-ix b{display:block;font-size:19px;line-height:1.45;color:#0a5f59}.ct-ix b small{font-size:13.5px;font-weight:700;color:#4a5a67;white-space:nowrap}.ct-ix span{display:block;font-size:14px;line-height:1.7;color:#4a5a67;margin-top:4px}'
    . '.sr-g .gp{margin:-4px 0 12px;font-size:15.5px;line-height:1.8;color:#2d4152}.sr .sr-c .ti{display:block;font-size:17px;font-weight:900;line-height:1.5;color:#0a5f59}';
/** 分類への入口（トップ・本のページ・分類のページの下）で使う */
const MIND_CATNAV_CSS = '.ctn{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 0;padding:0;list-style:none}.ctn li{margin:0}.ctn a{display:block;font-size:14.5px;font-weight:700;line-height:1.4;text-decoration:none;color:#12202f;background:#fff;border:1px solid #c9d5dd;border-radius:999px;padding:8px 14px}.ctn a:hover{border-color:#0a726b;color:#0a726b}.ctn small{font-weight:500;color:#5b6b78}';

/** categories.json を読み、公開中の本だけに絞る。出すものが無ければ null */
function mind_cats(): ?array
{
    static $c = false;
    if ($c !== false) { return $c; }
    $c = null;
    $f = __DIR__ . '/categories.json';
    $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($d)) { return $c; }
    $pub = [];
    foreach (mind_books(true) as $b) { $pub[(string)$b['slug']] = $b; }
    $cats = []; $d['by'] = [];
    foreach ($d['categories'] ?? [] as $k) {
        if (!preg_match('#^[a-z0-9][a-z0-9-]{1,40}$#', (string)($k['slug'] ?? ''))) { continue; }
        $gs = []; $n = 0;
        foreach ($k['groups'] ?? [] as $g) {
            $it = array_values(array_filter(array_map(fn($s) => $pub[$s] ?? null, $g['items'] ?? [])));
            if ($it) { $gs[] = ['books' => $it] + $g; $n += count($it); }
        }
        if (!$gs) { continue; }
        $k['groups'] = $gs; $k['n'] = $n;
        foreach (['title', 'desc'] as $x) { $k[$x] = str_replace('{n}', (string)$n, (string)$k[$x]); }
        $cats[$k['slug']] = $k;
        foreach ($gs as $g) { foreach ($g['books'] as $b) { $d['by'][$b['slug']][] = $k['slug']; } }
    }
    if (!$cats) { return $c; }
    $d['cats'] = $cats;
    return $c = $d;
}
function mind_cat_url(string $slug = ''): string { return mind_url('category' . ($slug !== '' ? '/' . $slug : '')); }

/** 分類の丸いボタンの並び。$only があればその分類だけ、$self はその分類を除く */
function mind_cat_nav(string $ref, ?array $only = null, string $self = ''): string
{
    $d = mind_cats();
    if (!$d) { return ''; }
    $o = '';
    foreach ($only ?? array_keys($d['cats']) as $s) {
        if ($s === $self || !isset($d['cats'][$s])) { continue; }
        $k = $d['cats'][$s];
        $o .= '<li><a href="' . h(mind_cat_url($s)) . '#ref=' . h($ref) . '">' . h($k['name']) . ' <small>' . $k['n'] . '冊</small></a></li>';
    }
    if ($only === null && ($sr = mind_series())) {
        $o .= '<li><a href="' . h(mind_url($sr['slug'])) . '#ref=' . h($ref) . '">業種別の新規事業 <small>' . count($sr['by']) . '冊</small></a></li>';
    }
    return $o === '' ? '' : '<style>' . MIND_CATNAV_CSS . '</style><ul class="ctn">' . $o . '</ul>';
}
/** 本のページの上に出す、その本の分類への1行。どの分類にも無ければ '' */
function mind_cat_line(string $slug): string
{
    $d = mind_cats();
    if (!$d || empty($d['by'][$slug])) { return ''; }
    $l = array_map(fn($s) => '<a href="' . h(mind_cat_url($s)) . '#ref=mind-book">' . h($d['cats'][$s]['name']) . '</a>', $d['by'][$slug]);
    return '<p class="bk-cat" style="margin:0 0 10px;font-size:14px;line-height:1.9">分類：' . implode('、', $l) . '</p>';
}
/** トップに棚を出す分類（categories.json の top がある分類）。$cards は本の slug → カードの <li>（2027-01-02 利用者「トップページ、小嶋のページを作って」） */
function mind_cat_top_html(array $cards): string
{
    $d = mind_cats(); $o = '';
    foreach ($d['cats'] ?? [] as $s => $k) {
        if (empty($k['top'])) { continue; }
        $l = '';
        foreach ($k['groups'] as $g) { foreach ($g['books'] as $b) { $l .= $cards[$b['slug']] ?? ''; } }
        if ($l === '') { continue; }
        $u = h(mind_cat_url($s)) . '#ref=mind-top-shelf';
        $o .= '<style>.mst.six{grid-template-columns:repeat(6,minmax(0,1fr))}@media(max-width:1000px){.mst.six{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:620px){.mst.six{grid-template-columns:repeat(2,minmax(0,1fr))}}</style>'
            . '<section style="margin:30px 0 0"><h2 class="mst-all" style="margin-top:0"><a href="' . $u . '" style="color:inherit;text-decoration:none">' . h($k['top']['h']) . '</a></h2>'
            . '<p class="src" style="margin:0 0 12px">' . h($k['top']['p']) . '</p><ul class="mst six">' . $l . '</ul>'
            . '<p style="margin:14px 0 0;font-weight:800"><a href="' . $u . '">' . h($k['top']['more']) . ' →</a></p></section>';
    }
    return $o;
}
/** フッターの「読む」の先頭に足す行 */
function mind_cat_foot(): string
{
    $d = mind_cats();
    if (!$d) { return ''; }
    $o = '<li><a href="' . h(mind_cat_url()) . '#ref=mind-foot"><b>電子書籍を分類から探す</b></a></li>';
    foreach ($d['cats'] as $k) { $o .= '<li><a href="' . h(mind_cat_url($k['slug'])) . '#ref=mind-foot">' . h($k['h1']) . '</a></li>'; }
    return $o;
}
/** llms.txt の「分類」の節 */
function mind_cat_llms(): string
{
    $d = mind_cats();
    if (!$d) { return ''; }
    $o = "## 電子書籍の分類\n\n- [" . $d['index']['h1'] . '](' . mind_abs('category') . ")\n";
    foreach ($d['cats'] as $k) { $o .= '- [' . $k['h1'] . '](' . mind_abs('category/' . $k['slug']) . ')（' . $k['n'] . '冊）: ' . $k['desc'] . "\n"; }
    return $o . "\n";
}
/** カードに出す1文。分類に書いた文 → 副題 → 紹介文の1文目（「この本を…に読ませると、」は外す） */
function mind_cat_note(array $k, array $b): string
{
    $n = trim((string)($k['notes'][$b['slug']] ?? ''));
    if ($n !== '') { return $n; }
    $d = trim((string)preg_replace('/\s+/u', ' ', (string)$b['description']));
    $d = (string)preg_replace('/^この本を[^、。]{1,40}に読ませると、/u', '', $d);
    $p = mb_strpos($d, '。');
    $d = $p !== false ? mb_substr($d, 0, $p + 1) : $d;
    return mb_strlen($d) > 120 ? mb_substr($d, 0, 118) . '…' : $d;
}
function mind_cat_share(string $t, string $s, string $u): string
{
    return '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($t) . '&amp;url=' . rawurlencode($u) . '">X で共有</a>'
        . '<button type="button" class="mdcopy" data-t="' . h($t . "\n" . $s . "\n" . $u) . '">紹介文と URL をコピー</button></div>';
}
/** 見出し画像（mind/img/category/<名前>.png）。無ければサイト共通の画像 */
function mind_cat_image(string $name): array
{
    $p = 'img/category/' . $name . '.png'; $f = dirname(__DIR__) . '/' . $p;
    return is_file($f) ? ['image' => mind_abs($p) . '?v=' . filemtime($f)] : [];
}

function mind_page_category(string $slug = ''): void
{
    $d = mind_cats();
    if (!$d || ($slug !== '' && !isset($d['cats'][$slug]))) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    if ($slug === '') { mind_page_category_index($d); return; }
    $k = $d['cats'][$slug];
    $canon = mind_abs('category/' . $slug);
    $items = []; $subj = false;
    foreach ($k['groups'] as $g) {
        foreach ($g['books'] as $b) {
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'url' => mind_abs($b['slug']), 'name' => $b['title']];
            $s = mind_subject_of((string)$b['slug']);
            if ($s && empty($s['consent'])) { $subj = true; }
        }
    }
    $img = mind_cat_image($slug);
    mind_head($k['title'] . '｜' . MIND_NAME, ['og_title' => $k['title'], 'desc' => $k['desc'], 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(),
        ['@type' => 'CollectionPage', '@id' => $canon . '#page', 'url' => $canon, 'name' => $k['title'], 'description' => $k['desc'], 'inLanguage' => 'ja', 'isPartOf' => ['@id' => mind_abs('') . '#site'], 'mainEntity' => ['@id' => $canon . '#books']]
            + ($img ? ['primaryImageOfPage' => $img['image']] : []),
        ['@type' => 'ItemList', '@id' => $canon . '#books', 'name' => $k['h1'], 'numberOfItems' => $k['n'], 'itemListElement' => $items],
        ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $k['faq'])],
        mind_crumb_ld([[MIND_NAME, mind_abs('')], [$d['index']['name'], mind_abs('category')], [$k['h1'], $canon]])]]] + $img);
    echo '<style>' . MIND_HELP_CSS . MIND_SERIES_CSS . MIND_CAT_CSS . '</style><div class="sr">'
        . '<p class="src" style="margin:12px 0 0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ <a href="' . h(mind_cat_url()) . '">' . h($d['index']['name']) . '</a> ＞ ' . h($k['name']) . '</p>'
        . '<h1>' . h($k['h1']) . '</h1>' . mind_cat_share($k['title'], $k['desc'], $canon) . '<div class="sr-lead">';
    foreach ($k['lead'] as $l) { echo '<p>' . h($l) . '</p>'; }
    echo '</div>';
    if (count($k['groups']) > 2) {
        echo '<nav class="sr-nav" aria-label="このページの見出し">';
        foreach ($k['groups'] as $i => $g) { echo '<a href="#g' . ($i + 1) . '">' . h($g['h']) . '</a>'; }
        echo '</nav>';
    }
    foreach ($k['groups'] as $i => $g) {
        echo '<section class="sr-g" id="g' . ($i + 1) . '" style="scroll-margin-top:16px"><h2>' . h($g['h']) . '</h2><p class="gp">' . h($g['p']) . '</p><ul class="sr-l">';
        foreach ($g['books'] as $b) {
            $cv = mind_public_image_url($b['slug'], 'cover.jpg'); $left = mind_left_at_price($b); $sub = trim((string)($b['subtitle'] ?? ''));
            $ed = mind_edition_text($b);
            echo '<li><a class="sr-c" href="' . h(mind_url($b['slug'])) . '#ref=mind-category">'
                . ($cv !== '' ? '<img src="' . h($cv) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙">' : '')
                . '<div><span class="ti">' . h($b['title']) . '</span>' . ($sub !== '' ? '<span class="sr-s" style="font-size:14px">' . h($sub) . '</span>' : '')
                . '<span class="sr-t">' . h(mind_cat_note($k, $b)) . '</span>'
                . '<span class="sr-p"><b>' . number_format((int)$b['price_yen']) . '円</b>（税込）' . (mind_book_preparing($b) ? '・準備中' : ($left !== null && $left > 0 ? '・<span style="white-space:nowrap">残り' . $left . '本</span>' : ''))
                . ($ed !== '' ? '・<span style="white-space:nowrap">' . $ed . '</span>' : '') . '</span></div></a></li>';
        }
        echo '</ul></section>';
    }
    echo '<section style="margin:34px 0 0"><h2>よくある質問</h2><div class="hp-faq">';
    foreach ($k['faq'] as [$fq, $fa]) { echo '<details><summary>' . h($fq) . '</summary><p>' . h($fa) . '</p></details>'; }
    echo '</div></section>';
    if ($subj) { echo mind_subject_policy_html(); }
    $rel = mind_cat_nav('mind-category', $k['related']);
    if ($rel !== '') { echo '<section style="margin:30px 0 0"><h2 style="font-size:20px;margin:0">近い分類</h2>' . $rel . '</section>'; }
    echo '<p style="margin:26px 0 0"><a href="' . h(mind_cat_url()) . '#ref=mind-category">すべての分類を見る →</a>　<a href="' . h(mind_url('')) . '#ref=mind-category">すべての本を見る →</a></p></div>';
    mind_foot();
}

function mind_page_category_index(array $d): void
{
    $x = $d['index']; $canon = mind_abs('category');
    $l = [];
    foreach ($d['cats'] as $k) { $l[] = [$k['h1'], $k['n'], implode('、', array_map(fn($g) => $g['h'], array_slice($k['groups'], 0, 4))), mind_cat_url($k['slug']), mind_abs('category/' . $k['slug'])]; }
    if ($sr = mind_series()) { $l[] = [$sr['h1'], count($sr['by']), implode('、', array_map(fn($g) => $g['name'], array_slice($sr['groups'], 0, 4))), mind_url($sr['slug']), mind_abs($sr['slug'])]; }
    $items = [];
    foreach ($l as $i => $r) { $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $r[4], 'name' => $r[0]]; }
    mind_head($x['title'] . '｜' . MIND_NAME, ['og_title' => $x['title'], 'desc' => $x['desc'], 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(),
        ['@type' => 'CollectionPage', '@id' => $canon . '#page', 'url' => $canon, 'name' => $x['title'], 'description' => $x['desc'], 'inLanguage' => 'ja', 'isPartOf' => ['@id' => mind_abs('') . '#site'], 'mainEntity' => ['@id' => $canon . '#list']],
        ['@type' => 'ItemList', '@id' => $canon . '#list', 'name' => $x['h1'], 'numberOfItems' => count($items), 'itemListElement' => $items],
        mind_crumb_ld([[MIND_NAME, mind_abs('')], [$x['name'], $canon]])]]] + mind_cat_image('index'));
    echo '<style>' . MIND_SERIES_CSS . MIND_CAT_CSS . '</style><div class="sr"><p class="src" style="margin:12px 0 0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ' . h($x['name']) . '</p>'
        . '<h1>' . h($x['h1']) . '</h1>' . mind_cat_share($x['title'], $x['desc'], $canon) . '<div class="sr-lead">';
    foreach ($x['lead'] as $p) { echo '<p>' . h($p) . '</p>'; }
    echo '</div><ul class="ct-ix">';
    foreach ($l as $r) { echo '<li><a href="' . h($r[3]) . '#ref=mind-category"><b>' . h($r[0]) . ' <small>' . $r[1] . '冊</small></b><span>' . h($r[2]) . '</span></a></li>'; }
    echo '</ul><p style="margin:26px 0 0"><a href="' . h(mind_url('')) . '#ref=mind-category">すべての本を見る →</a></p></div>';
    mind_foot();
}
