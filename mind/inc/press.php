<?php
/**
 * 出版社（レーベル）の紹介ページ（/mind/<press.json の slug>）。MIND_IMPRINT が空のサイトでは出さない。
 * 中身は inc/press.json（本番の X-Direct Kurage Mind では Kurage 出版・/mind/kurage-press。2026-12-24）。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_PRESS_CSS = '.pr{max-width:880px;margin:0 auto;padding:0 18px 30px;color:#1b2333}'
    . '.pr h1,.pr h2,.pr h3,.pr-deck,.pr-quote,.pr-no{font-family:"Noto Serif JP","Hiragino Mincho ProN","Yu Mincho",serif}'
    . '.pr-bar{display:flex;justify-content:space-between;align-items:center;background:#14213d;color:#f5f1e8;font-size:12.5px;font-weight:700;letter-spacing:.14em;padding:8px 14px;margin:14px 0 6px;border-bottom:4px solid #c8102e}'
    . '.pr-bar-l{font-family:Georgia,"Times New Roman",serif;font-size:15px;letter-spacing:.22em}'
    . '.pr-crumb{margin:0 0 6px}'
    . '.pr-head{border-bottom:1px solid #14213d;padding:18px 0 16px;margin:0 0 16px}'
    . '.pr-eyebrow{margin:0 0 6px;color:#c8102e;font-weight:800;font-size:13px;letter-spacing:.12em}'
    . '.pr h1{margin:0 0 10px;font-size:50px;font-weight:900;line-height:1.15;letter-spacing:.02em;color:#14213d}'
    . '.pr-yomi{display:block;font-size:15px;font-weight:600;letter-spacing:.3em;color:#5a6577;margin-top:6px}'
    . '.pr-deck{margin:0 0 12px;font-size:22px;font-weight:600;line-height:1.7;color:#14213d}'
    . '.pr-define{margin:0 0 14px;font-size:15.5px;line-height:1.9;background:#fff;border-left:4px solid #0a8f85;padding:10px 14px}'
    . '.pr-fig{margin:0 0 18px}.pr-fig img{display:block;width:100%;height:auto;border-radius:2px}'
    . '.pr-fig figcaption{font-size:13px;color:#5a6577;margin-top:6px;padding-left:10px;border-left:3px solid #c8102e}'
    . '.pr-lead p{font-size:17px;line-height:2;margin:0 0 12px}.pr-lead p:first-child:first-letter{font-family:"Noto Serif JP",serif;font-size:44px;float:left;line-height:1;margin:6px 8px 0 0;color:#14213d;font-weight:900}'
    . '.pr-sec{margin:34px 0 0;padding-top:18px;border-top:3px double #14213d}'
    . '.pr-kick{margin:0 0 2px;font-family:Georgia,serif;font-size:13px;letter-spacing:.24em;color:#c8102e;font-weight:700}'
    . '.pr h2{margin:0 0 14px;font-size:30px;font-weight:900;line-height:1.4;color:#14213d}'
    . '.pr-3{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:18px}'
    . '.pr-pr{border-top:2px solid #14213d;padding-top:10px}.pr-no{display:block;font-size:34px;font-weight:900;color:#c8102e;line-height:1}'
    . '.pr-pr h3{margin:6px 0 6px;font-size:20px;color:#14213d}.pr-pr p{margin:0;font-size:15.5px;line-height:1.9}'
    . '.pr-gi{font-size:16.5px;line-height:2;margin:0 0 14px}.pr-gen{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,380px),1fr));gap:0;border-top:2px solid #14213d}'
    . '.pr-g{padding:14px 16px 16px 0;border-bottom:1px solid #c9ccd3}.pr-g h3{margin:4px 0 6px;font-size:20px;color:#14213d}.pr-g p{margin:0;font-size:15.5px;line-height:1.9}.pr-g .pr-no{font-size:26px}'
    . '.pr-effort{background:#14213d;color:#f5f1e8;padding:20px 22px;border-left:8px solid #c8102e}.pr-effort p{margin:0;font-size:17.5px;line-height:2;font-weight:600}'
    . '.pr-vis h2{font-size:34px}.pr-vl{list-style:none;margin:0 0 14px;padding:0;counter-reset:v}'
    . '.pr-vl li{counter-increment:v;position:relative;padding:12px 0 12px 54px;border-bottom:1px solid #d9d3c4;font-family:"Noto Serif JP","Hiragino Mincho ProN","Yu Mincho",serif;font-size:19px;font-weight:600;line-height:1.75;color:#14213d}'
    . '.pr-vl li:before{content:counter(v,decimal-leading-zero);position:absolute;left:0;top:10px;font-family:Georgia,serif;font-size:26px;font-weight:700;color:#c8102e}'
    . '.pr-vb{margin:0;font-size:16.5px;line-height:2;background:#f5f1e8;padding:14px 18px}'
    . '.pr-wy{display:flex;gap:20px;align-items:flex-start}.pr-wy img{width:180px;height:auto;flex:0 0 auto;border-radius:50%;background:#eaf4f3}.pr-wy p{margin:0 0 12px;font-size:16.5px;line-height:2}'
    . '@media (max-width:640px){.pr-wy{flex-direction:column;align-items:center}.pr-wy img{width:140px}}'
    . '.pr-real{display:flex;gap:22px;align-items:flex-start}.pr-real .pr-body{flex:1}.pr-rb{flex:0 0 190px;display:block;text-decoration:none;color:#14213d;background:#f5f1e8;border-top:4px solid #c8102e;padding:12px}'
    . '.pr-rb img{display:block;width:100%;height:auto;box-shadow:0 6px 16px rgba(20,33,61,.25);margin:0 0 8px}.pr-rb b{display:block;font-size:15px;line-height:1.5}.pr-rb span{display:block;margin-top:6px;font-weight:800;font-size:14px}'
    . '@media (max-width:640px){.pr-real{flex-direction:column}.pr-rb{flex:none;width:200px}}'
    . '.pr-body p{font-size:16.5px;line-height:2;margin:0 0 12px}'
    . '.pr-quote{margin:34px 0 0;padding:26px 24px;background:#14213d;color:#f5f1e8;font-size:25px;font-weight:900;line-height:1.7;text-align:center}'
    . '.pr-quote cite{display:block;margin-top:10px;font-size:14px;font-style:normal;letter-spacing:.2em;color:#e9b4bc}'
    . '.pr-join{background:#f5f1e8;border-top:4px solid #c8102e;padding:14px 16px}.pr-join h3{margin:0 0 6px;font-size:18px;color:#14213d}.pr-join p{margin:0 0 10px;font-size:15px;line-height:1.85}.pr-join a{font-weight:800;color:#14213d}'
    . '.pr-colophon{margin:30px 0 0;padding-top:12px;border-top:1px solid #14213d;font-size:13.5px;letter-spacing:.08em;color:#5a6577}'
    . '@media (max-width:640px){.pr h1{font-size:36px}.pr-deck{font-size:18px}.pr h2{font-size:23px}.pr-quote{font-size:19px;padding:20px 16px}.pr-lead p:first-child:first-letter{font-size:36px}}';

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
    $og = (string)($p['ogp'] ?? '');
    $img = $og !== '' && is_file(dirname(__DIR__) . '/' . $og) ? mind_abs($og) . '?v=' . filemtime(dirname(__DIR__) . '/' . $og) : '';
    $faqLd = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], $p['faq'] ?? [])];
    // SEO・AEO・GEO（2026-12-24）: 出版社（Organization）＋このページ（AboutPage）。分野は knowsAbout、考え方は publishingPrinciples
    $imprintLd = ['@type' => 'Organization', '@id' => $canon . '#imprint', 'name' => MIND_IMPRINT, 'alternateName' => array_values(array_filter([(string)($p['reading'] ?? ''), 'Kurage Press'])),
                  'url' => $canon, 'description' => (string)($p['define'] ?? $p['desc']), 'parentOrganization' => ['@id' => MIND_PUBLISHER_URL . '#org'],
                  'publishingPrinciples' => $canon, 'knowsAbout' => array_map(fn($g) => $g[0], $p['genres']['items'] ?? []),
                  'slogan' => (string)($p['quote'] ?? '')] + ($img !== '' ? ['image' => $img] : []);
    $pageLd = ['@type' => 'AboutPage', '@id' => $canon . '#page', 'url' => $canon, 'name' => (string)$p['title'], 'description' => (string)$p['desc'], 'inLanguage' => 'ja',
               'isPartOf' => ['@id' => mind_abs('') . '#site'], 'about' => ['@id' => $canon . '#imprint'], 'mainEntity' => ['@id' => $canon . '#imprint'],
               'dateModified' => date('c', (int)filemtime(__DIR__ . '/press.json'))] + ($img !== '' ? ['primaryImageOfPage' => $img] : []);
    $opt = ['desc' => $p['desc'], 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(), $imprintLd, $pageLd, $faqLd, mind_crumb_ld([[MIND_NAME, mind_abs('')], [MIND_IMPRINT, $canon]])]]];
    if ($img !== '') { $opt['image'] = $img; }
    mind_head($p['title'], $opt);
    // 2026-12-24 ユーザー「週刊ダイヤモンドとか、経営に関するメディアっぽいデザインにして」: 経営誌の誌面（明朝の見出し・紺と朱・章番号・引用・挿絵）
    echo '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
        . '<link href="https://fonts.googleapis.com/css2?family=Noto+Serif+JP:wght@600;900&display=swap" rel="stylesheet">'
        . '<style>' . MIND_HELP_CSS . MIND_PRESS_CSS . '</style>';
    $im = fn(string $u): string => preg_match('#^https?://#', $u) ? $u : mind_url($u);
    $has = fn(string $u): bool => $u !== '' && (preg_match('#^https?://#', $u) || is_file(dirname(__DIR__) . '/' . $u));   // 挿絵のファイルが無ければ図を出さない
    echo '<div class="pr">';
    echo '<div class="pr-bar"><span class="pr-bar-l">KURAGE PRESS</span><span>' . h((string)$p['kicker']) . '</span></div>';
    echo '<p class="src pr-crumb"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ' . h(MIND_IMPRINT) . '</p>';
    $shareT = '【' . MIND_IMPRINT . '】AI を独占させない。AI は公共のもの。AI の力は分かち合うもの。' . "\n" . MIND_NAME . ' のすべての本の出版社です。';
    echo '<header class="pr-head"><p class="pr-eyebrow">出版社のご紹介</p>'
        . '<h1>' . h((string)$p['h1']) . ((string)($p['reading'] ?? '') !== '' ? '<span class="pr-yomi">' . h($p['reading']) . '</span>' : '') . '</h1>'
        . '<p class="pr-deck">' . h((string)($p['quote'] ?? '')) . '</p>'
        . ((string)($p['define'] ?? '') !== '' ? '<p class="pr-define">' . h((string)$p['define']) . '</p>' : '')
        . '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($shareT) . '&amp;url=' . rawurlencode($canon) . '">X で共有</a>'
        . '<button type="button" class="mdcopy" data-t="' . h($shareT . "\n" . $canon) . '">紹介文と URL をコピー</button></div></header>';
    if ($has((string)($p['hero']['img'] ?? ''))) {
        echo '<figure class="pr-fig pr-hero-fig"><img src="' . h($im($p['hero']['img'])) . '" width="1200" height="800" alt="' . h((string)$p['hero']['cap']) . '"><figcaption>' . h((string)$p['hero']['cap']) . '</figcaption></figure>';
    }
    echo '<div class="pr-lead">';
    foreach ($p['lead'] ?? [] as $l) { echo '<p>' . h($l) . '</p>'; }
    echo '</div>';

    if (!empty($p['vision']['lines'])) {   // 2026-12-24 利用者「Brain は AI に任せて、経営者は Mind を売る。こういう言葉、ビジョンをもっと」
        $vv = $p['vision'];
        echo '<section class="pr-sec pr-vis"><p class="pr-kick">' . h((string)$vv['kick']) . '</p><h2>' . h((string)$vv['title']) . '</h2><ol class="pr-vl">';
        foreach ($vv['lines'] as $l) { echo '<li>' . h($l) . '</li>'; }
        echo '</ol>' . ((string)($vv['body'] ?? '') !== '' ? '<p class="pr-vb">' . h((string)$vv['body']) . '</p>' : '') . '</section>';
    }
    if (!empty($p['why']['paras'])) {   // 2026-12-24 利用者「Kurage には脳がないって話、名称、キャラクターが Kurage の理由…Kurage 出版のページにも書いて」（『AIで経営する』第12章と同じ話）
        $wy = $p['why'];
        echo '<section class="pr-sec pr-why"><p class="pr-kick">' . h((string)$wy['kick']) . '</p><h2>' . h((string)$wy['title']) . '</h2><div class="pr-wy">'
            . ($has((string)($wy['img'] ?? '')) ? '<img src="' . h($im((string)$wy['img'])) . '" width="320" height="320" loading="lazy" alt="Kurage のキャラクター（クラゲ）">' : '') . '<div>';
        foreach ($wy['paras'] as $x) { echo '<p>' . h($x) . '</p>'; }
        echo '</div></div></section>';
    }
    echo '<section class="pr-sec"><p class="pr-kick">PHILOSOPHY</p><h2>' . h(MIND_IMPRINT) . ' の考え方</h2><div class="pr-3">';
    foreach (array_values($p['principles'] ?? []) as $i => [$t, $d]) {
        echo '<div class="pr-pr"><span class="pr-no">' . sprintf('%02d', $i + 1) . '</span><h3>' . h($t) . '</h3><p>' . h($d) . '</p></div>';
    }
    echo '</div></section>';

    if (!empty($p['effort']['body'])) {   // 2026-12-24 利用者の言葉「AIを独占させない取り組みとして…」
        echo '<section class="pr-sec"><p class="pr-kick">' . h((string)$p['effort']['kick']) . '</p><h2>' . h((string)$p['effort']['title']) . '</h2><div class="pr-effort"><p>' . h((string)$p['effort']['body']) . '</p></div></section>';
    }
    if (!empty($p['real']['paras'])) {   // 2026-12-24 利用者「AIシステム基盤の作り方は、本当に価値ある書籍…本物の価値を社会に届けたい」
        $rl = $p['real']; $rb = mind_book((string)($rl['book'] ?? ''));
        echo '<section class="pr-sec"><p class="pr-kick">' . h((string)$rl['kick']) . '</p><h2>' . h((string)$rl['title']) . '</h2><div class="pr-real"><div class="pr-body">';
        foreach ($rl['paras'] as $x) { echo '<p>' . h($x) . '</p>'; }
        echo '</div>';
        if ($rb) {
            $cv = mind_public_file($rb['slug'], 'cover.jpg') ? mind_url('pub/' . $rb['slug'] . '/cover.jpg') : '';
            echo '<a class="pr-rb" href="' . h(mind_url($rb['slug'])) . '#ref=kurage-press">' . ($cv !== '' ? '<img src="' . h($cv) . '" width="960" height="1536" loading="lazy" alt="『' . h($rb['title']) . '』の表紙">' : '')
                . '<b>' . h($rb['title']) . '</b><span>この本を見る →</span></a>';
        }
        echo '</div></section>';
    }
    if (!empty($p['genres']['items'])) {   // 2026-12-24 ユーザー「経営者・OSS・AI-IT・企業の事業とサービスを紹介する書籍を出版していくと書いて」
        echo '<section class="pr-sec"><p class="pr-kick">BOOKS WE PUBLISH</p><h2>' . h((string)$p['genres']['title']) . '</h2><p class="pr-gi">' . h((string)($p['genres']['intro'] ?? '')) . '</p><div class="pr-gen">';
        foreach (array_values($p['genres']['items']) as $i => [$t, $d]) { echo '<div class="pr-g"><span class="pr-no">' . sprintf('%02d', $i + 1) . '</span><h3>' . h($t) . '</h3><p>' . h($d) . '</p></div>'; }
        echo '</div></section>';
    }
    foreach (array_values($p['sections'] ?? []) as $i => $sec) {
        [$t, $ps] = $sec; $img = (string)($sec[2] ?? ''); $cap = (string)($sec[3] ?? '');
        echo '<section class="pr-sec pr-art"><p class="pr-kick">CHAPTER ' . ($i + 1) . '</p><h2>' . h($t) . '</h2>';
        if ($has($img)) { echo '<figure class="pr-fig"><img src="' . h($im($img)) . '" width="1200" height="800" loading="lazy" alt="' . h($cap !== '' ? $cap : $t) . '">' . ($cap !== '' ? '<figcaption>' . h($cap) . '</figcaption>' : '') . '</figure>'; }
        echo '<div class="pr-body">';
        foreach ($ps as $x) { echo '<p>' . h($x) . '</p>'; }
        echo '</div></section>';
        if ($i === 1 && !empty($p['quote'])) { echo '<blockquote class="pr-quote">' . h((string)$p['quote']) . '<cite>' . h(MIND_IMPRINT) . '</cite></blockquote>'; }
    }

    echo '<section class="pr-sec"><p class="pr-kick">JOIN</p><h2>' . h(MIND_IMPRINT) . ' に参加する</h2><div class="pr-3">';
    foreach ($p['join'] ?? [] as [$t, $d, $lt, $lu]) {
        echo '<div class="pr-join"><h3>' . h($t) . '</h3><p>' . h($d) . '</p><a href="' . h(mind_press_href($lu)) . '">' . h($lt) . ' →</a></div>';
    }
    echo '</div></section>';

    $books = mind_books(true);
    if ($books) {
        echo '<section class="pr-sec"><p class="pr-kick">BOOKS</p><h2>' . h(MIND_IMPRINT) . ' の本</h2><div class="hp-books">';
        foreach ($books as $b) {
            $v = mind_latest($b['slug']);
            $cv = mind_public_file($b['slug'], 'cover.jpg') ? mind_url('pub/' . $b['slug'] . '/cover.jpg') : '';
            echo '<a class="hp-book" href="' . h(mind_url($b['slug'])) . '">' . ($cv !== '' ? '<img src="' . h($cv) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙">' : '')
                . '<span><b>' . h($b['title']) . '</b>' . ((string)($b['subtitle'] ?? '') !== '' ? '<span class="src">' . h($b['subtitle']) . '</span><br>' : '')
                . ($v ? '<span class="ver" style="margin-top:4px">' . h($v['label']) . '</span>' : '') . '</span></a>';
        }
        echo '</div></section>';
    }

    if (!empty($p['faq'])) {
        echo '<section class="pr-sec">' . mind_subject_policy_html() . '</section>';
        echo '<section class="pr-sec"><p class="pr-kick">Q&amp;A</p><h2>よくある質問</h2><div class="hp-faq">';
        foreach ($p['faq'] as [$q, $a]) { echo '<details><summary>' . h($q) . '</summary><p>' . h($a) . '</p></details>'; }
        echo '</div></section>';
    }
    echo '<p class="pr-colophon">発行　' . h(mind_publisher_label()) . '</p></div>';
    mind_foot();
}
