<?php
/**
 * シリーズの本を業種から探す一覧（/mind/<series.json の slug>・2026-12-26 ユーザー「既刊を業種から探せる一覧ページも作って」）。
 * 中身は inc/series.json。公開している本だけを出すので、まだ公開していない巻が書いてあってもよい（公開した時点で自動で載る）。
 * series.json が無い・公開した本が1冊も無いサイトでは、ページもリンクも出さない。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_SERIES_CSS = '.sr{max-width:1080px;margin:0 auto;padding:0 18px 30px}.sr h1{font-size:32px;line-height:1.4;margin:10px 0 8px}.sr-k{margin:14px 0 0;font-weight:800;color:#0a726b;font-size:15px}'
    . '.sr-lead p{margin:0 0 8px;font-size:16.5px;line-height:1.9;max-width:44em}'
    . '.sr-tools{position:sticky;top:0;z-index:5;background:#f6f9fb;padding:10px 0;margin:14px 0 4px;border-bottom:1px solid #dde6ec}'
    . '.sr-tools label{display:block;font-weight:800;font-size:14.5px;margin:0 0 4px}.sr-q{display:flex;gap:10px;align-items:center}.sr-q input{flex:1;min-width:0;max-width:460px;font-size:17px;padding:10px 12px;border:2px solid #0a726b;border-radius:10px;background:#fff}'
    . '.sr-nav{display:flex;flex-wrap:wrap;gap:6px 8px;margin:10px 0 0}.sr-nav a{font-size:14px;font-weight:700;text-decoration:none;color:#12202f;background:#fff;border:1px solid #c9d5dd;border-radius:999px;padding:5px 12px}.sr-nav a:hover{border-color:#0a726b;color:#0a726b}'
    . '.sr-g{margin:26px 0 0;scroll-margin-top:150px}.sr-g h2{font-size:22px;margin:0 0 10px;padding-left:12px;border-left:6px solid #0a726b;line-height:1.4}'
    . '.sr-l{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,320px),1fr));gap:12px}.sr-l li{margin:0;display:flex}'
    . '.sr-l li[hidden],.sr-g[hidden]{display:none}'
    . '.sr-c{flex:1;display:flex;gap:14px;background:#fff;border:1px solid #dde6ec;border-radius:12px;padding:12px;text-decoration:none;color:#12202f}.sr-c:hover{border-color:#0a726b;box-shadow:0 3px 14px rgba(10,60,70,.1)}'
    . '.sr-c img{flex:0 0 84px;width:84px;height:auto;align-self:flex-start;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.15)}.sr-c div{flex:1;min-width:0}'
    . '.sr-i{display:block;font-size:20px;font-weight:900;line-height:1.35;color:#0a5f59}.sr-s{display:block;font-size:15.5px;font-weight:700;line-height:1.55;margin:3px 0 6px}.sr-t{display:block;font-size:13.5px;line-height:1.6;color:#4a5a67}.sr-p{display:block;font-size:13.5px;margin-top:6px;color:#4a5a67}.sr-p b{color:#b4232a;font-size:15px}'
    . '.sr-none{background:#fff;border:1px solid #dde6ec;border-radius:12px;padding:14px 16px;margin:16px 0}'
    . '.sr-bk{margin:0 0 10px;font-size:14px;line-height:1.7;background:#eef7f6;border-radius:8px;padding:8px 12px}'
    . '@media (max-width:640px){.sr h1{font-size:25px}.sr-tools{position:static}.sr-g{scroll-margin-top:10px}.sr-i{font-size:18.5px}}';

/** series.json を読み、公開中の本だけに絞る。出すものが無ければ null */
function mind_series(): ?array
{
    static $c = false;
    if ($c !== false) { return $c; }
    $c = null;
    if (!is_file(__DIR__ . '/series.json')) { return $c; }
    $d = json_decode((string)file_get_contents(__DIR__ . '/series.json'), true);
    if (!is_array($d) || !preg_match('#^[a-z0-9][a-z0-9-]{1,60}$#', (string)($d['slug'] ?? ''))) { return $c; }
    $pub = [];
    foreach (mind_books(true) as $b) { $pub[(string)$b['slug']] = $b; }
    $d['by'] = []; $gs = [];
    foreach ($d['groups'] ?? [] as $g) {
        $it = [];
        foreach ($g['items'] ?? [] as $x) {
            if (!isset($pub[$x['slug']])) { continue; }
            $x['book'] = $pub[$x['slug']]; $it[] = $x; $d['by'][$x['slug']] = $x;
        }
        if ($it) { usort($it, fn($a, $b) => (int)$a['no'] <=> (int)$b['no']); $gs[] = ['items' => $it] + $g; }
    }
    if (!$gs) { return $c; }
    $d['groups'] = $gs;
    return $c = $d;
}
/** 本のページの上に出す、シリーズの一覧への1行。シリーズの本でなければ '' */
function mind_series_line(string $slug): string
{
    $s = mind_series();
    if (!$s || !isset($s['by'][$slug])) { return ''; }
    return '<p class="sr-bk" style="margin:0 0 10px;font-size:14px;line-height:1.7;background:#eef7f6;border-radius:8px;padding:8px 12px">シリーズ「' . h((string)$s['series']) . '」' . (int)$s['by'][$slug]['no'] . '冊目　<a href="' . h(mind_url($s['slug'])) . '#ref=mind-book"><b>ほかの業種の本を探す →</b></a></p>';
}

function mind_page_series(): void
{
    $s = mind_series();
    if (!$s) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    $canon = mind_abs($s['slug']);
    $n = count($s['by']);
    $og = (string)($s['ogp'] ?? ''); $f = dirname(__DIR__) . '/' . $og;
    $items = []; $i = 0;
    foreach ($s['groups'] as $g) { foreach ($g['items'] as $x) { $items[] = ['@type' => 'ListItem', 'position' => ++$i, 'url' => mind_abs($x['slug']), 'name' => $x['book']['title']]; } }
    $opt = ['desc' => $s['desc'], 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(),
        ['@type' => 'CollectionPage', '@id' => $canon . '#page', 'url' => $canon, 'name' => $s['title'], 'description' => $s['desc'], 'inLanguage' => 'ja', 'isPartOf' => ['@id' => mind_abs('') . '#site'], 'mainEntity' => ['@id' => $canon . '#books']],
        ['@type' => 'ItemList', '@id' => $canon . '#books', 'name' => 'シリーズ「' . $s['series'] . '」', 'numberOfItems' => $n, 'itemListElement' => $items],
        ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $s['faq'] ?? [])],
        mind_crumb_ld([[MIND_NAME, mind_abs('')], [$s['h1'], $canon]])]]];
    if ($og !== '' && is_file($f)) { $opt['image'] = mind_abs($og) . '?v=' . filemtime($f); }
    mind_head($s['title'], $opt);
    $share = $s['h1'] . '｜シリーズ「' . $s['series'] . '」' . "\n" . '業種ごとに、だれに何を売るか、体制、システムの入れ方までを1冊にまとめた電子書籍です。';
    echo '<style>' . MIND_HELP_CSS . MIND_SERIES_CSS . '</style><div class="sr">'
        . '<p class="src" style="margin:12px 0 0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ' . h($s['h1']) . '</p>'
        . '<p class="sr-k">シリーズ「' . h($s['series']) . '」</p><h1>' . h($s['h1']) . '</h1>'
        . '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($share) . '&amp;url=' . rawurlencode($canon) . '">X で共有</a>'
        . '<button type="button" class="mdcopy" data-t="' . h($share . "\n" . $canon) . '">紹介文と URL をコピー</button></div><div class="sr-lead">';
    foreach ($s['lead'] ?? [] as $l) { echo '<p>' . h($l) . '</p>'; }
    echo '</div><div class="sr-tools"><label for="srq">自社の業種や、お客様の業種を入れてください</label><div class="sr-q"><input type="search" id="srq" placeholder="例：印刷、工務店、飲食店" autocomplete="off"><span id="srn" aria-live="polite">' . $n . '冊</span></div><nav class="sr-nav" aria-label="業種の分類">';
    foreach ($s['groups'] as $g) { echo '<a href="#' . h($g['id']) . '">' . h($g['name']) . '</a>'; }
    echo '</nav></div>';
    foreach ($s['groups'] as $g) {
        echo '<section class="sr-g" id="' . h($g['id']) . '"><h2>' . h($g['name']) . '</h2><ul class="sr-l">';
        foreach ($g['items'] as $x) {
            $b = $x['book']; $cv = mind_public_image_url($x['slug'], 'cover.jpg'); $left = mind_left_at_price($b);
            $q = mb_strtolower($g['name'] . ' ' . $x['industry'] . ' ' . $x['service'] . ' ' . $x['to'] . ' ' . ($x['words'] ?? ''));
            echo '<li data-q="' . h($q) . '"><a class="sr-c" href="' . h(mind_url($x['slug'])) . '#ref=mind-series">'
                . ($cv !== '' ? '<img src="' . h($cv) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙">' : '')
                . '<div><span class="sr-i">' . h($x['industry']) . '</span><span class="sr-s">' . h($x['service']) . '</span>'
                . '<span class="sr-t">お客様：' . h($x['to']) . '</span>'
                . '<span class="sr-p">' . (int)$x['no'] . '冊目・<b>' . number_format((int)$b['price_yen']) . '円</b>（税込）' . ($left !== null && $left > 0 ? '・<span style="white-space:nowrap">残り' . $left . '本</span>' : '')
                . (($edt = mind_edition_text($b)) !== '' ? '・<span style="white-space:nowrap">' . $edt . '</span>' : '') . '</span></div></a></li>';
        }
        echo '</ul></section>';
    }
    echo '<p class="sr-none" id="sr0" hidden>当てはまる本が見つかりませんでした。短いことば（例：「建設」「医院」）で探すか、上の分類から近い業種を見てください。</p>'
        . '<script>(function(){var q=document.getElementById("srq"),c=document.getElementById("srn"),z=document.getElementById("sr0"),g=[].slice.call(document.querySelectorAll(".sr-g"));'
        . 'function run(){var w=q.value.toLowerCase().split(/[\s\u3000]+/).filter(Boolean),k=0;g.forEach(function(s){var m=0;[].forEach.call(s.querySelectorAll("li"),function(e){var ok=w.every(function(t){return e.dataset.q.indexOf(t)>=0;});e.hidden=!ok;if(ok)m++;});s.hidden=!m;k+=m;});c.textContent=k+"冊";z.hidden=k>0;}'
        . 'q.addEventListener("input",run);run();})();</script>';
    if (!empty($s['faq'])) {
        echo '<section style="margin:34px 0 0"><h2>よくある質問</h2><div class="hp-faq">';
        foreach ($s['faq'] as [$fq, $fa]) { echo '<details><summary>' . h($fq) . '</summary><p>' . h($fa) . '</p></details>'; }
        echo '</div></section>';
    }
    echo '<p style="margin:26px 0 0"><a href="' . h(mind_url('')) . '#ref=mind-series">' . h(MIND_NAME) . ' のすべての本を見る →</a></p></div>';
    mind_foot();
}
