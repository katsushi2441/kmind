<?php
/**
 * 限定◯冊と、デジタル所有証明書（2026-12-29 ユーザー「全ての本 限定100冊にしたい。しばらくは、デジタル所有証明書で」）
 *
 *   - 本ごとに MIND_EDITION 冊（既定 100）まで売る。1口＝1冊。1冊ごとに番号（1〜100）を付け、copies に残す
 *   - 番号は支払いが済んだ順。まとめて買った人には冊数分の番号を出す。一度付けた番号は変えない・使い回さない
 *   - 紙の本・献本・紹介のお礼の本・招待は数えない（番号も証明書も出さない）
 *   - 売り切れたら、その本は売らない。上限はあとから増やさない
 *   - 決済の画面を開いている人の分は edition_holds に押さえ、上限を超えて売らない（画面は30分で閉じる）
 *   - この証明書の「所有」は、その番号の1冊を読む権利を持っていること。著作権・株式・お金の権利は含まない
 *   - MIND_EDITION を 0 にすると、この機能は働かない（上限なし・前の応援証明書のまま）
 */
if (!defined('MIND_EDITION')) { define('MIND_EDITION', 100); }
const MIND_EDITION_HOLD_AT = 10;      // 残りがこの冊数以下になったら、購入の画面の口数の上限を残りの冊数に合わせる
const MIND_EDITION_HOLD_SEC = 1860;   // 決済の画面を開いておく時間（Stripe の下限は30分）

function mind_edition(): int { return max(0, (int)MIND_EDITION); }

/** 表を作り、この機能より前の購入に、買った順の番号を付ける（mind_db から1回） */
function mind_edition_init(PDO $db): void
{
    if (mind_edition() <= 0) { return; }
    $db->exec("CREATE TABLE IF NOT EXISTS copies (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      book_slug TEXT NOT NULL,
      no INTEGER NOT NULL,                  -- その本の中の番号（1〜edition）
      edition INTEGER NOT NULL,             -- 発行したときの上限
      purchase_id INTEGER NOT NULL,
      reader_id INTEGER NOT NULL,           -- いまの持ち主の読む権利
      issued_at TEXT NOT NULL,
      UNIQUE(book_slug, no)
    );
    CREATE INDEX IF NOT EXISTS ix_copies_purchase ON copies(purchase_id);
    CREATE INDEX IF NOT EXISTS ix_copies_reader ON copies(reader_id);
    CREATE TABLE IF NOT EXISTS edition_holds (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      book_slug TEXT NOT NULL,
      qty INTEGER NOT NULL,
      email TEXT NOT NULL DEFAULT '',
      session_id TEXT NOT NULL DEFAULT '',  -- Stripe の Checkout Session（空は JPYC か、作る途中）
      expires_at INTEGER NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_edition_holds ON edition_holds(book_slug);");
    if ($db->query('SELECT 1 FROM copies LIMIT 1')->fetchColumn() || !$db->query('SELECT 1 FROM purchases LIMIT 1')->fetchColumn()) { return; }
    $db->exec('BEGIN IMMEDIATE');
    try {
        if (!$db->query('SELECT 1 FROM copies LIMIT 1')->fetchColumn()) {
            foreach ($db->query('SELECT * FROM purchases ORDER BY id')->fetchAll() as $p) { mind_edition_issue($db, $p); }
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

/** 1つの購入に、続きの番号を冊数分付ける（呼ぶ側のトランザクションの中で） */
function mind_edition_issue(PDO $db, array $p): void
{
    $max = mind_edition();
    if ($max <= 0) { return; }
    $st = $db->prepare('SELECT COALESCE(MAX(no),0) FROM copies WHERE book_slug=?');
    $st->execute([(string)$p['book_slug']]);
    $no = (int)$st->fetchColumn();
    $ins = $db->prepare('INSERT INTO copies (book_slug,no,edition,purchase_id,reader_id,issued_at) VALUES (?,?,?,?,?,?)');
    for ($i = 0; $i < max(1, (int)$p['qty']); $i++) {
        if (++$no > $max) {   // 押さえがあるので、ふつうは起きない。支払いは取り消さず、番号を付けずに人へ知らせる
            error_log('mind edition: 上限を超えた購入 book=' . $p['book_slug'] . ' purchase=' . $p['id']);
            return;
        }
        $ins->execute([(string)$p['book_slug'], $no, $max, (int)$p['id'], (int)$p['reader_id'], (string)$p['created_at']]);
    }
}

/** あと何冊売れるか（支払いが済んだ分だけを引く）。上限なしなら null */
function mind_edition_left(array $b): ?int
{
    if (mind_edition() <= 0) { return null; }
    $st = mind_db()->prepare('SELECT COALESCE(SUM(qty),0) FROM purchases WHERE book_slug=?');
    $st->execute([(string)$b['slug']]);
    return max(0, mind_edition() - (int)$st->fetchColumn());
}
function mind_edition_sold_out(array $b): bool { return mind_edition_left($b) === 0; }

function mind_edition_held(string $slug): int
{
    $st = mind_db()->prepare('SELECT COALESCE(SUM(qty),0) FROM edition_holds WHERE book_slug=?');
    $st->execute([$slug]);
    return (int)$st->fetchColumn();
}
function mind_edition_release(int $id): void { if ($id <= 0) { return; } mind_db()->prepare('DELETE FROM edition_holds WHERE id=?')->execute([$id]); }

/** 時間の過ぎた押さえ（$email があれば、その人の前の押さえも）を片付ける。払われていたら購入にする */
function mind_edition_settle(string $slug, string $email = '', int $max = 200): void
{
    $st = mind_db()->prepare("SELECT * FROM edition_holds WHERE book_slug=? AND (expires_at < CAST(? AS INTEGER) OR (?<>'' AND session_id<>'' AND lower(email)=lower(?))) ORDER BY id LIMIT " . $max);
    $st->execute([$slug, time() - 60, $email, $email]);
    foreach ($st->fetchAll() as $x) {
        $sid = (string)$x['session_id'];
        if ($sid === '') { mind_edition_release((int)$x['id']); continue; }
        try {
            $s = mind_stripe_call('GET', '/checkout/sessions/' . rawurlencode($sid));
            if (($s['status'] ?? '') === 'open') { $s = mind_stripe_call('POST', '/checkout/sessions/' . rawurlencode($sid) . '/expire'); }
        } catch (Throwable $e) {
            error_log('mind edition settle: ' . $e->getMessage());
            continue;   // 分からないうちは押さえたまま
        }
        if (($s['payment_status'] ?? '') === 'paid') {
            if (!mind_purchase_from_session($slug, $sid)['ok']) { continue; }
            mind_edition_release((int)$x['id']);
        } elseif (($s['status'] ?? '') === 'expired') {
            mind_edition_release((int)$x['id']);
        }
    }
}

/** これから払う分を押さえる。戻り値は押さえの番号（上限なしの店は 0）。足りなければ DomainException */
function mind_edition_hold(array $b, int $qty, string $email, int $sec = MIND_EDITION_HOLD_SEC): int
{
    $slug = (string)$b['slug'];
    $left = mind_edition_left($b);
    if ($left === null) { return 0; }
    if ($left - mind_edition_held($slug) < $qty) { mind_edition_settle($slug, $email); } else { mind_edition_settle($slug, '', 3); }
    $db = mind_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $left = (int)mind_edition_left($b);
        if ($left < $qty) { throw new DomainException(mind_edition_error($left)); }
        if ($left - mind_edition_held($slug) < $qty) { throw new DomainException('残りの本は、いまほかの方がお支払いの手続き中です。30分ほどたってから、もう一度お試しください。'); }
        $db->prepare('INSERT INTO edition_holds (book_slug,qty,email,expires_at) VALUES (?,?,?,?)')->execute([$slug, $qty, $email, time() + $sec]);
        $id = (int)$db->lastInsertId();
        $db->exec('COMMIT');
        return $id;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}
function mind_edition_hold_session(int $id, string $sid): void
{
    if ($id > 0) { mind_db()->prepare('UPDATE edition_holds SET session_id=? WHERE id=?')->execute([$sid, $id]); }
}
function mind_edition_error(int $left): string
{
    return $left <= 0 ? '限定' . mind_edition() . '冊は、すべて売り切れました。' : '限定' . mind_edition() . '冊のうち、残りは' . $left . '冊です。口数を' . $left . '口までにしてください。';
}

/** 「限定100冊・残り95冊」（2026-12-29 ユーザー「売れた分引いた残りも表示しようよ」）。上限なしの店・無料の本は空 */
function mind_edition_text(array $b): string
{
    $left = mind_edition_left($b);
    if ($left === null || (int)$b['price_yen'] <= 0) { return ''; }
    if ($left >= mind_edition()) { return '限定' . mind_edition() . '冊'; }   // まだ1冊も売れていない本は、残りを出さない（2026-12-29 ユーザー「売れてなければ、限定１００冊だけにしよ」）
    return '限定' . mind_edition() . '冊・' . ($left > 0 ? '残り' . $left . '冊' : '完売');
}

/** 値段の横に出す印 */
function mind_edition_html(array $b): string
{
    $left = mind_edition_left($b);
    if ($left === null || (int)$b['price_yen'] <= 0) { return ''; }
    if ($left === 0) { return '<span class="mlimit end">' . mind_edition_text($b) . '<small>この本の電子書籍の販売は終わりました。</small></span>'; }
    return '<span class="mlimit ed">' . mind_edition_text($b) . '</span>';
}

/* ---- 番号 ---- */
function mind_copy_no(int $no): string { return 'No.' . sprintf('%03d', $no); }
function mind_purchase_copies(int $purchaseId): array
{
    if (mind_edition() <= 0) { return []; }
    $st = mind_db()->prepare('SELECT * FROM copies WHERE purchase_id=? ORDER BY no');
    $st->execute([$purchaseId]);
    return $st->fetchAll();
}
/** 「No.003」「No.003〜No.005」（続きの番号）。付いていなければ空 */
function mind_copies_label(array $cs): string
{
    if (!$cs) { return ''; }
    $a = (int)$cs[0]['no']; $z = (int)$cs[count($cs) - 1]['no'];
    return mind_copy_no($a) . ($z > $a ? '〜' . mind_copy_no($z) : '');
}
function mind_reader_first_copy(int $readerId): string
{
    $st = mind_db()->prepare('SELECT MIN(no) FROM copies WHERE reader_id=?');
    $st->execute([$readerId]);
    $n = $st->fetchColumn();
    return $n ? mind_copy_no((int)$n) : '';
}

/** 持ち主の呼び方: 「所有者 No.003」。番号の無い人・上限なしの店は、前の「応援者 No.0001」 */
function mind_owner_tag(int $readerId): string
{
    $n = mind_edition() > 0 ? mind_reader_first_copy($readerId) : '';
    if ($n !== '') { return '所有者 ' . $n; }
    $s = mind_supporter_no($readerId);
    return $s !== '' ? '応援者 ' . $s : '';
}
/** この購入の番号: 「No.003〜No.005（限定100冊）」 */
function mind_purchase_tag(array $p): string
{
    $cs = mind_purchase_copies((int)$p['id']);
    return $cs ? mind_copies_label($cs) . '（限定' . (int)$cs[0]['edition'] . '冊）' : '応援者 ' . mind_supporter_no((int)$p['reader_id']);
}

/* ---- 言葉（MIND_EDITION が 0 の店は、前の応援証明書のまま） ---- */
function mind_cert_word(): string { return mind_edition() > 0 ? 'デジタル所有証明書' : '応援証明書'; }
function mind_edition_note(): string
{
    return 'この証明書は、限定' . mind_edition() . '冊の電子書籍のうち、その番号の1冊を読む権利をお持ちであることを示すものです。著作権は移りません。株式や、お金を受け取る権利もありません。';
}

/* ---- 証明書のページと画像 ---- */
function mind_page_own(array $p, array $cs, ?int $no): void
{
    if ($no !== null) { $cs = array_values(array_filter($cs, fn($c) => (int)$c['no'] === $no)); }
    if (!$cs) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'この証明書は見つかりません。'); return; }
    $i = mind_cert_info($p);
    $ed = (int)$cs[0]['edition'];
    $base = mind_abs('cert/' . $p['cert_token']);
    $u = $no === null ? $base : $base . '/' . $no;
    $lab = mind_copies_label($cs);
    $desc = $i['name'] . ' 様は、『' . $i['title'] . '』（限定' . $ed . '冊）の ' . $lab . ' をお持ちです。';
    $share = '【' . MIND_NAME . '】『' . $i['title'] . '』限定' . $ed . '冊のうち ' . $lab . ' を持っています（' . $i['label'] . 'のときに応援）';
    header('Cache-Control: public, max-age=300');
    mind_head('『' . $i['title'] . '』デジタル所有証明書（' . $lab . '）｜' . MIND_NAME, ['noindex' => true, 'desc' => $desc, 'canonical' => $u, 'image' => $base . '/' . (int)$cs[0]['no'] . '.png']);
    echo '<div class="wrap" style="max-width:860px"><p class="src" style="margin:0"><a href="' . h(mind_url((string)$p['book_slug'])) . '">' . h($i['title']) . '</a> ＞ デジタル所有証明書</p>'
        . '<h1>デジタル所有証明書</h1>';
    foreach ($cs as $c) {
        $cu = $base . '/' . (int)$c['no'];
        echo '<div class="panel" style="padding:10px"><img src="' . h($cu . '.png') . '" width="1200" height="630"' . ($c === $cs[0] ? '' : ' loading="lazy"') . ' alt="' . h($i['name'] . ' 様・' . mind_copy_no((int)$c['no']) . '／' . $ed) . '" style="display:block;width:100%;height:auto;border-radius:6px">'
            . (count($cs) > 1 ? '<p class="src" style="margin:8px 4px 0"><a href="' . h($cu) . '">' . mind_copy_no((int)$c['no']) . ' だけのページ</a></p>' : '') . '</div>';
    }
    echo '<div class="panel"><p style="margin:0 0 6px">' . h($i['name']) . ' 様は、『' . h($i['title']) . '』（限定' . $ed . '冊）の <b>' . h($lab) . '</b> をお持ちです。</p>'
        . (($fl = mind_full_price_line($p, $i['name'] . ' 様')) !== '' ? '<p style="margin:0 0 8px;font-weight:700">' . h($fl) . '</p>' : '')
        . '<p style="margin:0 0 6px" class="src">応援した版 ' . h($i['label']) . '・応援した日 ' . h($i['date']) . '・証明書番号 ' . h($i['cert_no']) . '</p>'
        . '<p style="margin:0" class="src">' . h(mind_edition_note()) . '</p></div>'
        . '<div class="panel"><p style="margin:0 0 10px;font-weight:800">共有する</p>'
        . '<p style="margin:0;display:flex;gap:10px;flex-wrap:wrap">'
        . '<a class="btn" target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($share) . '&amp;url=' . rawurlencode($u) . '">X で共有</a>'
        . '<button class="btn gray" type="button" id="mdcopy" data-t="' . h($share . "\n" . $u) . '">文とリンクをコピー</button></p></div>'
        . '<p class="src">この証明書は、' . h(MIND_NAME) . '（' . h(MIND_PUBLISHER) . '）が、購入の記録から出しています。</p></div>'
        . '<script>(function(){var b=document.getElementById(\'mdcopy\');if(!b)return;b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});})();</script>';
    mind_foot();
}
/** 1200×630 の PNG（1冊に1枚） */
function mind_own_png(array $p, array $c): string
{
    $i = mind_cert_info($p);
    $W = 1200; $H = 630;
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true);
    $k = fn(string $x) => imagecolorallocate($im, hexdec(substr($x, 0, 2)), hexdec(substr($x, 2, 2)), hexdec(substr($x, 4, 2)));
    $bg = $k('fbfaf5'); $green = $k('0f7a6c'); $navy = $k('13233a'); $gray = $k('5b6b77'); $gold = $k('a8791f'); $pale = $k('e9f4f1'); $line = $k('cfe3de');
    imagefilledrectangle($im, 0, 0, $W, $H, $bg);
    imagefilledrectangle($im, 0, 0, $W, 12, $green);
    imagefilledrectangle($im, 0, $H - 12, $W, $H, $green);
    imagesetthickness($im, 2);
    imagerectangle($im, 28, 32, $W - 29, $H - 33, $line);
    mind_cert_text($im, MIND_NAME, 22, 60, 86, $green, true);
    $m = dirname(__DIR__, 2) . MIND_MASCOT;
    if (is_file($m) && function_exists('imagecreatefromwebp') && ($mi = @imagecreatefromwebp($m))) {
        $mw = imagesx($mi); $mh = imagesy($mi); $th = 130; $tw = (int)round($mw * $th / max(1, $mh));   // 縦横比はそのまま
        imagecopyresampled($im, $mi, $W - 70 - $tw, 56, 0, 0, $tw, $th, $mw, $mh);
        imagedestroy($mi);
    }
    mind_cert_text($im, 'デジタル所有証明書', 46, 60, 158, $navy, true);
    mind_cert_text($im, '『' . $i['title'] . '』', 32, 60, 224, $navy, true, 740);
    mind_cert_text($im, $i['name'] . ' 様', 42, 60, 310, $navy, true, 720, 'left', 22);
    mind_cert_text($im, 'この番号の1冊をお持ちであることを証明します。', 22, 60, 356, $gray, false, 720);
    $y = 424;
    foreach ([['番号', mind_copy_no((int)$c['no']) . '（限定' . (int)$c['edition'] . '冊）'], ['応援した版', $i['label']], ['応援した日', $i['date']]] as [$a, $v]) {
        mind_cert_text($im, $a, 21, 60, $y, $green, true);
        mind_cert_text($im, $v, 24, 210, $y, $navy, false, 560);
        $y += 46;
    }
    $bx = 840; $by = 250; $bw = 300; $bh = 250; $cx = $bx + intdiv($bw, 2);
    imagefilledrectangle($im, $bx, $by, $bx + $bw, $by + $bh, $pale);
    imagesetthickness($im, 3);
    imagerectangle($im, $bx, $by, $bx + $bw, $by + $bh, $green);
    mind_cert_text($im, '限定' . (int)$c['edition'] . '冊', 26, $cx, $by + 58, $green, true, 0, 'center');
    mind_cert_text($im, mind_copy_no((int)$c['no']), 60, $cx, $by + 148, $gold, true, $bw - 30, 'center');
    mind_cert_text($im, '／ ' . (int)$c['edition'], 28, $cx, $by + 206, $navy, true, $bw - 30, 'center');
    mind_cert_text($im, '証明書番号 ' . $i['cert_no'], 16, 60, $H - 52, $gray, false);
    mind_cert_text($im, MIND_PUBLISHER . '　' . preg_replace('#^https?://#', '', MIND_SITE) . MIND_BASE . '/', 16, $W - 60, $H - 52, $gray, false, 0, 'right');
    ob_start(); imagepng($im, null, 6); $bin = (string)ob_get_clean();
    imagedestroy($im);
    return $bin;
}
