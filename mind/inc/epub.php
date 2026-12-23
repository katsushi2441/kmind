<?php
/**
 * X-Direct Kurage Mind — 購入した人に渡す電子書籍のファイル（EPUB 3）。
 *
 *   GET /mind/epub/<slug>?k=<購入のトークン>（クッキーでも可）
 *
 *   - 渡すのは、購入した人（readers.kind=purchase）と、管理で印（readers.epub_ok）を付けた招待の人だけ。
 *     ほかの招待の人には渡さない（ファイルが手元に残るため）。招待の人は、下書きの版が読めるあいだだけ。
 *   - いまの版の本文（data/books/<slug>/<ver>/index.html と images/）から作る。章ごとの XHTML と目次（nav・ncx）。
 *   - 一人ずつ違う中身にする: 奥付にお名前・番号・版、各章の終わりに「◯◯様（ご購入・No.）の閲覧用」、dc:rights。
 *   - 人によらない部分（章の XHTML・画像の一覧）は版ごとに epub_parts.json に取っておく。
 *   - zip は自前で組む（本番の PHP に zip の拡張が無くても動くように）。mimetype を先頭に無圧縮で置く。
 *   - 24時間に MIND_EPUB_DAY 回まで。ダウンロードは epub_downloads に記録する。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_EPUB_BUILD = 3;   // 作り方を変えたら上げる（取っておいた部品を作り直す）
const MIND_EPUB_DAY = 20;

function mind_epub_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS epub_downloads (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      reader_id INTEGER NOT NULL,
      book_slug TEXT NOT NULL,
      version TEXT NOT NULL,
      bytes INTEGER NOT NULL DEFAULT 0,
      ip TEXT, ua TEXT,
      downloaded_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_epub_reader ON epub_downloads(reader_id, downloaded_at);");
    $cols = array_column(mind_db()->query('PRAGMA table_info(readers)')->fetchAll(), 'name');
    if (!in_array('epub_ok', $cols, true)) { mind_db()->exec('ALTER TABLE readers ADD COLUMN epub_ok INTEGER NOT NULL DEFAULT 0'); }
    $done = true;
}
/** EPUB を渡せるか: 購入した人と、管理で印（epub_ok）を付けた招待の人 */
function mind_epub_allowed(array $r): bool
{
    mind_epub_tables();
    if ((int)$r['revoked'] === 1) { return false; }
    if ($r['kind'] === 'purchase') { return true; }
    $st = mind_db()->prepare('SELECT epub_ok FROM readers WHERE id=?');
    $st->execute([(int)$r['id']]);
    return $r['kind'] === 'invite' && (int)$st->fetchColumn() === 1;
}
function mind_reader_kind_ja(array $r): string
{
    return $r['kind'] === 'purchase' ? 'ご購入' : '招待';
}

/* ------------------------------------------------------------------
 * zip（EPUB の入れ物）
 * ------------------------------------------------------------------ */

/** $files: [[名前, 中身, 圧縮する?], ...]。先頭は mimetype（無圧縮）にすること */
function mind_zip(array $files): string
{
    $t = getdate();
    $dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
    $dosDate = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    $out = ''; $cd = ''; $n = 0;
    foreach ($files as [$name, $data, $deflate]) {
        $crc = crc32($data);
        $comp = $deflate ? gzdeflate($data, 6) : $data;
        $method = $deflate ? 8 : 0;
        $off = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $dosTime, $dosDate, $crc, strlen($comp), strlen($data), strlen($name), 0) . $name . $comp;
        $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $dosTime, $dosDate, $crc, strlen($comp), strlen($data), strlen($name), 0, 0, 0, 0, 0, $off) . $name;
        $n++;
    }
    return $out . $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($cd), strlen($out), 0);
}

function mind_x(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/* ------------------------------------------------------------------
 * 人によらない部品（版ごとに取っておく）
 * ------------------------------------------------------------------ */

function mind_epub_parts(array $v): array
{
    $dir = mind_version_dir($v);
    $src = $dir . '/index.html';
    $cache = $dir . '/epub_parts.json';
    if (is_file($cache) && is_file($src) && filemtime($cache) >= filemtime($src)) {
        $j = json_decode((string)file_get_contents($cache), true);
        if (is_array($j) && ($j['build'] ?? 0) === MIND_EPUB_BUILD) { return $j; }
    }
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><div id="mdroot">' . (is_file($src) ? (string)file_get_contents($src) : '') . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);
    $secs = iterator_to_array($xp->query('//section[contains(concat(" ", normalize-space(@class), " "), " chapter ")]'));
    // id → ファイル（章をまたぐリンクを直すため）
    $where = []; $chap = [];
    foreach ($secs as $i => $sec) {
        $file = sprintf('c%03d.xhtml', $i + 1);
        foreach ($xp->query('.//*[@id]', $sec) as $el) { $where[$el->getAttribute('id')] = $file; }
        $chap[$i] = $file;
    }
    $images = [];
    $out = [];
    foreach ($secs as $i => $sec) {
        foreach (iterator_to_array($xp->query('.//a[contains(concat(" ", normalize-space(@class), " "), " totop ")]', $sec)) as $a) { $a->parentNode->removeChild($a); }
        foreach (iterator_to_array($xp->query('.//script|.//style|.//iframe|.//form|.//input|.//button', $sec)) as $x) { $x->parentNode->removeChild($x); }
        foreach (iterator_to_array($xp->query('.//*[@loading or @onclick or @onload or @onerror or @style or @target]', $sec)) as $el) {
            foreach (['loading', 'onclick', 'onload', 'onerror', 'style', 'target'] as $at) { $el->removeAttribute($at); }
        }
        foreach ($xp->query('.//a[@href]', $sec) as $a) {
            $hr = $a->getAttribute('href');
            if ($hr !== '' && $hr[0] === '#') {
                $id = substr($hr, 1);
                if (isset($where[$id])) { $a->setAttribute('href', ($where[$id] === $chap[$i] ? '' : $where[$id]) . '#' . $id); }
                else { $a->removeAttribute('href'); }
            } elseif (!preg_match('#^https?://#i', $hr)) {
                $a->removeAttribute('href');   // 読むページの中だけの相対リンクは EPUB では開けない
            }
        }
        foreach (iterator_to_array($xp->query('.//img', $sec)) as $img) {
            $s = $img->getAttribute('src');
            if (preg_match('#^images/([A-Za-z0-9_-][A-Za-z0-9._-]{0,99})$#', $s, $m) && is_file($dir . '/images/' . $m[1])) {
                $img->setAttribute('src', '../images/' . $m[1]);
                if (!$img->hasAttribute('alt')) { $img->setAttribute('alt', ''); }
                $images[$m[1]] = true;
            } else {
                $img->parentNode->removeChild($img);
            }
        }
        $title = ''; $subs = [];
        foreach ($xp->query('./h1', $sec) as $h) { $title = trim(preg_replace('/\s+/u', ' ', $h->textContent)); break; }
        foreach ($xp->query('./h2[@id]', $sec) as $h) { $subs[] = [$h->getAttribute('id'), trim(preg_replace('/\s+/u', ' ', $h->textContent))]; }
        $h1 = $xp->query('./h1', $sec)->item(0);
        $body = '';
        foreach ($sec->childNodes as $c) { $body .= $dom->saveXML($c); }
        $out[] = ['file' => $chap[$i], 'title' => $title !== '' ? $title : '第' . ($i + 1) . '章', 'id' => $h1 instanceof DOMElement ? $h1->getAttribute('id') : '', 'subs' => $subs, 'body' => $body];
    }
    $j = ['build' => MIND_EPUB_BUILD, 'chapters' => $out, 'images' => array_keys($images)];
    $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($j, JSON_UNESCAPED_UNICODE)) !== false) { @rename($tmp, $cache); }
    return $j;
}

const MIND_EPUB_CSS = 'body{font-family:serif;line-height:1.9;margin:0 3%}'
    . 'h1{font-size:1.5em;line-height:1.45;margin:0.6em 0 0.8em}h2{font-size:1.25em;line-height:1.5;margin:1.6em 0 0.6em;border-bottom:1px solid #ccc}'
    . 'h3{font-size:1.1em;margin:1.4em 0 0.5em}h4{font-size:1em;margin:1.2em 0 0.4em}p{margin:0 0 0.9em}'
    . 'figure{margin:1.2em 0;text-align:center}img{max-width:100%;height:auto}figcaption{font-size:0.85em;color:#555;margin-top:0.4em}'
    . 'table{border-collapse:collapse;width:100%;font-size:0.9em;margin:1em 0}th,td{border:1px solid #bbb;padding:0.3em 0.5em;vertical-align:top;text-align:left}th{background:#f0f0f0}'
    . 'pre{white-space:pre-wrap;font-size:0.85em;background:#f5f5f5;padding:0.6em;border:1px solid #ddd}code{font-family:monospace}'
    . 'blockquote{margin:1em 0;padding:0 0 0 1em;border-left:3px solid #ccc;color:#333}'
    . '.wm{margin:2.5em 0 0;padding-top:0.6em;border-top:1px solid #ddd;font-size:0.75em;color:#777;text-align:center}'
    . '.cover{text-align:center;margin:0;padding:0}.cover img{max-width:100%;max-height:95vh}'
    . '.colophon{margin-top:3em}.colophon table{font-size:0.9em}.colophon th{width:8em;white-space:nowrap}';

function mind_epub_page(string $title, string $body, string $type = ''): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE html>' . "\n"
        . '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="ja" lang="ja"><head><meta charset="UTF-8"/>'
        . '<title>' . mind_x($title) . '</title><link rel="stylesheet" type="text/css" href="../style.css"/></head>'
        . '<body' . ($type !== '' ? ' epub:type="' . $type . '"' : '') . '>' . $body . '</body></html>';
}

/** 一人ずつの EPUB を組む */
function mind_epub_build(array $b, array $v, array $r): string
{
    $parts = mind_epub_parts($v);
    $dir = mind_version_dir($v);
    $who = mind_reader_who($r);
    $no = mind_reader_no($r);
    $mark = $who . '（' . mind_reader_kind_ja($r) . '・' . $no . '）の閲覧用・' . $v['label'];
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $uuid = substr(hash('sha256', 'kmind|' . $b['slug'] . '|' . $v['version'] . '|' . $r['id']), 0, 32);
    $uuid = sprintf('%s-%s-5%s-a%s-%s', substr($uuid, 0, 8), substr($uuid, 8, 4), substr($uuid, 13, 3), substr($uuid, 17, 3), substr($uuid, 20, 12));
    $sub = (string)($b['subtitle'] ?? '');
    $author = (string)($b['author'] ?? '');
    $hasCover = in_array('cover.jpg', $parts['images'], true) || is_file($dir . '/images/cover.jpg');
    $imgs = $parts['images'];
    if ($hasCover && !in_array('cover.jpg', $imgs, true)) { $imgs[] = 'cover.jpg'; }

    $files = [['mimetype', 'application/epub+zip', false]];
    $files[] = ['META-INF/container.xml', '<?xml version="1.0" encoding="UTF-8"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>', true];
    $files[] = ['OEBPS/style.css', MIND_EPUB_CSS, true];

    $man = []; $spine = [];
    if ($hasCover) {
        $files[] = ['OEBPS/text/cover.xhtml', mind_epub_page($b['title'], '<div class="cover"><img src="../images/cover.jpg" alt="' . mind_x('『' . $b['title'] . '』の表紙') . '"/></div>', 'cover'), true];
        $man[] = '<item id="cover" href="text/cover.xhtml" media-type="application/xhtml+xml"/>';
        $spine[] = '<itemref idref="cover" linear="yes"/>';
    }
    // 奥付（一人ずつ）
    $rows = [['書名', $b['title']]];
    if ($sub !== '') { $rows[] = ['副題', $sub]; }
    if ($author !== '') { $rows[] = ['著者', $author]; }
    $rows[] = ['発行', mind_publisher_label() . '（' . MIND_NAME . '）'];
    $rows[] = ['版', $v['label'] . '（' . mind_date_ja((string)$v['published_at']) . '）'];
    $rows[] = ['このファイル', mind_date_ja(mind_now()) . 'に、' . $who . '（' . mind_reader_kind_ja($r) . '・' . $no . '）のために作りました。'];
    $rows[] = ['本の紹介ページ', mind_abs((string)$b['slug'])];
    $tr = '';
    foreach ($rows as [$k, $val]) { $tr .= '<tr><th>' . mind_x($k) . '</th><td>' . mind_x($val) . '</td></tr>'; }
    $colo = '<section class="colophon"><h1>奥付</h1><table>' . $tr . '</table>'
        . '<p>この電子書籍は、' . ($r['kind'] === 'purchase' ? '応援（購入）してくださった ' : '') . mind_x($who) . ' お一人の読書のためのものです。ファイルの共有や、長い引用の転載はしないでください。</p>'
        . '<p>新しい版が出たら、読むページの下から、新しい版のファイルをダウンロードし直してください。読むページと AI と一緒に読む入口は、いつも最新の版です。</p></section>';
    $files[] = ['OEBPS/text/colophon.xhtml', mind_epub_page('奥付', $colo, 'backmatter'), true];

    $navOl = ''; $ncx = ''; $po = 1;
    foreach ($parts['chapters'] as $c) {
        $body = $c['body'] . '<p class="wm">' . mind_x($mark) . '</p>';
        $files[] = ['OEBPS/text/' . $c['file'], mind_epub_page($c['title'], $body, 'chapter'), true];
        $id = 'x' . pathinfo($c['file'], PATHINFO_FILENAME);
        $man[] = '<item id="' . $id . '" href="text/' . $c['file'] . '" media-type="application/xhtml+xml"/>';
        $spine[] = '<itemref idref="' . $id . '"/>';
        $href = 'text/' . $c['file'];
        $navOl .= '<li><a href="' . mind_x($href) . '">' . mind_x($c['title']) . '</a>';
        $ncx .= '<navPoint id="n' . $po . '" playOrder="' . $po . '"><navLabel><text>' . mind_x($c['title']) . '</text></navLabel><content src="' . mind_x($href) . '"/>';
        $po++;
        if ($c['subs']) {
            $navOl .= '<ol>';
            foreach ($c['subs'] as [$sid, $st]) {
                $navOl .= '<li><a href="' . mind_x($href . '#' . $sid) . '">' . mind_x($st) . '</a></li>';
                $ncx .= '<navPoint id="n' . $po . '" playOrder="' . $po . '"><navLabel><text>' . mind_x($st) . '</text></navLabel><content src="' . mind_x($href . '#' . $sid) . '"/></navPoint>';
                $po++;
            }
            $navOl .= '</ol>';
        }
        $navOl .= '</li>';
        $ncx .= '</navPoint>';
    }
    $man[] = '<item id="colophon" href="text/colophon.xhtml" media-type="application/xhtml+xml"/>';
    $spine[] = '<itemref idref="colophon"/>';
    $files[] = ['OEBPS/nav.xhtml', '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE html>' . "\n"
        . '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="ja" lang="ja"><head><meta charset="UTF-8"/><title>目次</title><link rel="stylesheet" type="text/css" href="style.css"/></head><body>'
        . '<nav epub:type="toc" id="toc"><h1>目次</h1><ol>' . $navOl . '<li><a href="text/colophon.xhtml">奥付</a></li></ol></nav>'
        . '<nav epub:type="landmarks" hidden="hidden"><ol>' . ($hasCover ? '<li><a epub:type="cover" href="text/cover.xhtml">表紙</a></li>' : '')
        . '<li><a epub:type="bodymatter" href="text/' . mind_x($parts['chapters'][0]['file'] ?? 'colophon.xhtml') . '">本文</a></li></ol></nav></body></html>', true];
    $files[] = ['OEBPS/toc.ncx', '<?xml version="1.0" encoding="UTF-8"?><ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1" xml:lang="ja"><head><meta name="dtb:uid" content="urn:uuid:' . $uuid . '"/></head>'
        . '<docTitle><text>' . mind_x($b['title']) . '</text></docTitle><navMap>' . $ncx . '<navPoint id="n' . $po . '" playOrder="' . $po . '"><navLabel><text>奥付</text></navLabel><content src="text/colophon.xhtml"/></navPoint></navMap></ncx>', true];
    foreach ($imgs as $im) {
        $ext = strtolower(pathinfo($im, PATHINFO_EXTENSION));
        $mt = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'][$ext] ?? '';
        if ($mt === '' || !is_file($dir . '/images/' . $im)) { continue; }
        $files[] = ['OEBPS/images/' . $im, (string)file_get_contents($dir . '/images/' . $im), $ext === 'svg'];
        $man[] = '<item id="i' . substr(md5($im), 0, 10) . '" href="images/' . mind_x($im) . '" media-type="' . $mt . '"' . ($im === 'cover.jpg' ? ' properties="cover-image"' : '') . '/>';
    }
    $man[] = '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>';
    $man[] = '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>';
    $man[] = '<item id="css" href="style.css" media-type="text/css"/>';
    $opf = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid" xml:lang="ja">'
        . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
        . '<dc:identifier id="bookid">urn:uuid:' . $uuid . '</dc:identifier>'
        . '<dc:title>' . mind_x($b['title']) . '</dc:title>'
        . ($author !== '' ? '<dc:creator>' . mind_x($author) . '</dc:creator>' : '')
        . '<dc:language>ja</dc:language>'
        . '<dc:publisher>' . mind_x(mind_publisher_label() . '（' . MIND_NAME . '）') . '</dc:publisher>'
        . '<dc:rights>' . mind_x($mark . '。共有・転載はしないでください。') . '</dc:rights>'
        . ($sub !== '' ? '<dc:description>' . mind_x($sub) . '</dc:description>' : '')
        . '<meta property="dcterms:modified">' . $now . '</meta>'
        . ($hasCover ? '<meta name="cover" content="i' . substr(md5('cover.jpg'), 0, 10) . '"/>' : '')
        . '</metadata><manifest>' . implode('', $man) . '</manifest>'
        . '<spine toc="ncx" page-progression-direction="ltr">' . implode('', $spine) . '</spine></package>';
    $files[] = ['OEBPS/content.opf', $opf, true];
    return mind_zip($files);
}

/** EPUB のダウンロードへのリンク（購入した人だけ） */
function mind_epub_url(array $r): string
{
    return mind_url('epub/' . $r['book_slug']) . '?k=' . $r['token'];
}
/** 読むページのハブ・購入のあとの画面に出す欄（購入した人だけ・script なし） */
function mind_epub_panel_html(array $r, ?array $v): string
{
    if (!$v || !mind_epub_allowed($r)) { return ''; }
    return '<div class="panel"><p style="margin:0 0 6px;font-weight:800">電子書籍のアプリで読む（EPUB）</p>'
        . '<p style="margin:0 0 10px">いまの版（' . h($v['label']) . '）を、電子書籍のファイル（EPUB）でダウンロードできます。Kindle や iPhone の「ブック」、Google Play ブックスなどの読書アプリで、電波の無いところでも読めます。奥付と各章の終わりに、お名前が入ります。</p>'
        . '<p style="margin:0 0 10px"><a class="btn" href="' . h(mind_epub_url($r)) . '">EPUB をダウンロード</a></p>'
        . '<p class="src" style="margin:0">Kindle：Amazon の「Send to Kindle」でファイルを送ると、Kindle のアプリと端末で読めます。iPhone・iPad：ファイルを開いて「ブック」で開きます。Android：Google Play ブックスにファイルを追加します。新しい版が出たら、ここからダウンロードし直してください。ファイルはお一人のためのものです。共有しないでください。</p></div>';
}

/** GET /mind/epub/<slug> */
function mind_page_epub(string $slug): void
{
    mind_nocache();
    $b = mind_book($slug);
    if (!$b) { mind_deny(404, 'ページが見つかりません', 'この本は見つかりません。'); return; }
    $tok = mind_token_of($slug);
    $r = $tok !== '' && preg_match(MIND_TOKEN_RE, $tok) ? mind_reader_by_token($slug, $tok) : null;
    $v = mind_latest($slug);
    $acc = mind_access($r, $v);
    if (!$r || !mind_epub_allowed($r) || !$acc['ok'] || !is_file(mind_version_dir($v) . '/index.html')) {
        mind_deny(403, '電子書籍のファイル（EPUB）', '電子書籍のファイルは、この本を購入（応援）した方がダウンロードできます。',
            $b['status'] === 'public' ? '<p style="margin:12px 0 0">' . mind_buy_button($b) . '</p>' : '');
        return;
    }
    mind_epub_tables();
    $st = mind_db()->prepare('SELECT COUNT(*) FROM epub_downloads WHERE reader_id=? AND downloaded_at >= ?');
    $st->execute([(int)$r['id'], date('Y-m-d H:i:s', time() - 86400)]);
    if ((int)$st->fetchColumn() >= MIND_EPUB_DAY) {
        mind_deny(429, '電子書籍のファイル（EPUB）', '今日はダウンロードできる回数（24時間で' . MIND_EPUB_DAY . '回）に達しました。時間をおいてお試しください。');
        return;
    }
    $bin = mind_epub_build($b, $v, $r);
    mind_db()->prepare('INSERT INTO epub_downloads (reader_id,book_slug,version,bytes,ip,ua,downloaded_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([(int)$r['id'], $slug, (string)$v['version'], strlen($bin), mind_client_ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), mind_now()]);
    $ascii = $slug . '-' . preg_replace('/[^0-9.]/', '', (string)$v['version']) . '-' . preg_replace('/[^A-Za-z0-9]/', '', mind_reader_no($r)) . '.epub';
    $utf = $b['title'] . '（' . $v['label'] . '）.epub';
    header('Content-Type: application/epub+zip');
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($utf));
    header('Content-Length: ' . strlen($bin));
    echo $bin;
}
