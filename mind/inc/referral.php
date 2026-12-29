<?php
/**
 * X-Direct Kurage Mind — 紹介（2026-12-22 ユーザー「アフィリエイトは本で渡す形で」）。
 *
 *   - 購入した人の読むページに、その人専用の紹介リンク（/mind/<slug>?by=<紹介番号>）と、X に貼れる文（#PR 入り）を出す
 *   - そのリンクから来た人が購入すると（クッキー mind_by・30日・最後に踏んだリンク）、Checkout の metadata に紹介番号が入る
 *   - 支払いを確かめて購入を記録したときに、紹介した人へ「売れた本の1口の価格以下の本から1冊」を選べる権利（referral_rewards）を作り、メールで知らせる
 *     （ユーザーの決まり: 1冊売れたら1冊・売れた本以下の価格から1冊）
 *   - 紹介した人と買った人のメールアドレスが同じなら数えない
 *   - 2026-12-27 ユーザー「やっぱmindのアフィリエイトかな」「５割」: お礼は、本を1冊か、売れた本の1口の税別価格の5割の現金（cash_yen。同日 ユーザー「税別価格の５割じゃないの？」で税込から税別に直した）の、どちらかを選ぶ。
 *     現金を選べるのは、審査に通った紹介パートナー（ref_partners・まず10人まで）だけ（同日 ユーザー「多くなると振込面倒なので、審査制でまず１０人募集しようか」）。
 *     パートナーでない人のお礼は、これまでどおり本を1冊（cash_yen=0）。パートナーは /mind/admin/api の ref_partner で足す・外す。
 *     現金を選んだ分は、管理画面の「まだ払っていない分」に出る。払ったら /mind/admin/api の ref_paid で記録する。
 *     この日より前のお礼（cash_yen=0）は、本だけ（さかのぼって現金にしない）
 *   - /mind/gift/<鍵> で本を選ぶと、その本の読む権利（kind=purchase）を作る。purchases には入れない（売上・先行応援価格の本数に数えない）
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_REF_RE = '/^[a-f0-9]{12}$/';
const MIND_REF_COOKIE = 'mind_by';
const MIND_REF_PAY_TEXT = '現金のお礼は、月末にしめて、選んだ分の合計が3,000円以上になった月の翌月に、銀行振込でお支払いします。振込先は、お支払いの前にメールでお伺いします。';
const MIND_REF_PARTNER_MAX = 10;    // 紹介パートナーの人数の上限（審査制・まず10人）
const MIND_REF_CASH_PERCENT = 50;   // 現金のお礼の率（売れた本の1口の税別価格に対して）

function mind_ref_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS ref_codes (
      reader_id INTEGER PRIMARY KEY,        -- 紹介する人の読む権利（購入）
      code TEXT NOT NULL UNIQUE,            -- 紹介リンクの ?by=
      created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS referral_rewards (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      session_id TEXT NOT NULL UNIQUE,      -- 紹介で売れた購入（purchases.session_id）。1つの購入で1冊だけ
      referrer_id INTEGER NOT NULL,         -- 紹介した人の読む権利
      email TEXT NOT NULL,                  -- 紹介した人のメール（本を贈る宛先）
      sold_slug TEXT NOT NULL,              -- 売れた本
      max_price INTEGER NOT NULL,           -- 選べる本の価格の上限（売れた本の1口の価格・税込）
      token TEXT NOT NULL UNIQUE,           -- 本を選ぶページの鍵（/mind/gift/<token>）
      mail_ok INTEGER NOT NULL DEFAULT 0,
      claimed_slug TEXT NOT NULL DEFAULT '',
      claimed_reader_id INTEGER,
      created_at TEXT NOT NULL,
      claimed_at TEXT
    )");
    mind_db()->exec("CREATE TABLE IF NOT EXISTS ref_partners (
      email TEXT PRIMARY KEY,               -- 審査に通った紹介パートナー（小文字のメール。本を購入したときのメールと同じもの）
      note TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL
    )");
    $have = array_column(mind_db()->query('PRAGMA table_info(referral_rewards)')->fetchAll(), 'name');
    foreach (['cash_yen' => 'INTEGER NOT NULL DEFAULT 0',   // 現金で受け取るときの額（0 は本だけ）
              'choice' => "TEXT NOT NULL DEFAULT ''",       // book・cash（選ぶ前は空）
              'paid_at' => 'TEXT',                           // 現金を払った日時
              'pay_note' => "TEXT NOT NULL DEFAULT ''"] as $c => $t) {
        if (!in_array($c, $have, true)) { mind_db()->exec("ALTER TABLE referral_rewards ADD COLUMN $c $t"); }
    }
    $done = true;
}

/** 購入した人の紹介番号（無ければ作る）。購入でない人には出さない */
function mind_ref_code(array $r): string
{
    if ($r['kind'] !== 'purchase' || (int)$r['revoked'] === 1) { return ''; }
    mind_ref_tables();
    $st = mind_db()->prepare('SELECT code FROM ref_codes WHERE reader_id=?');
    $st->execute([(int)$r['id']]);
    if (($c = $st->fetchColumn()) !== false) { return (string)$c; }
    for ($i = 0; $i < 5; $i++) {
        $c = bin2hex(random_bytes(6));
        try {
            mind_db()->prepare('INSERT INTO ref_codes (reader_id,code,created_at) VALUES (?,?,?)')->execute([(int)$r['id'], $c, mind_now()]);
            return $c;
        } catch (PDOException $e) {
            $st->execute([(int)$r['id']]);
            if (($c2 = $st->fetchColumn()) !== false) { return (string)$c2; }
        }
    }
    return '';
}

/** 現金のお礼の額（1口の税込価格 → 税別価格（消費税10%・円未満は四捨五入）の MIND_REF_CASH_PERCENT %・円未満は切り捨て） */
function mind_ref_cash(int $unitIncl, int $percent = MIND_REF_CASH_PERCENT): int
{
    return intdiv(intdiv($unitIncl * 100 + 55, 110) * $percent, 100);
}

/**
 * その本の現金のお礼の率。Kurage Mind On Demand の本は、応募した人と分け合うので半分（2026-12-30 ユーザー
 * 「アフィリエイトの人が売ったら、25%づつにしようか」。応募した人の分は inc/ondemand.php の mind_od_credit が同じ額を引く）
 */
function mind_ref_percent(string $slug): int
{
    return mind_od_request_of_book($slug) ? MIND_OD_REF_PERCENT : MIND_REF_CASH_PERCENT;
}

/** 審査に通った紹介パートナーか（現金のお礼を選べる人） */
function mind_ref_is_partner(string $email): bool
{
    mind_ref_tables();
    $st = mind_db()->prepare('SELECT 1 FROM ref_partners WHERE email=?');
    $st->execute([strtolower(trim($email))]);
    return $st->fetchColumn() !== false;
}

function mind_ref_reader(string $code): ?array
{
    if (!preg_match(MIND_REF_RE, $code)) { return null; }
    mind_ref_tables();
    $st = mind_db()->prepare('SELECT reader_id FROM ref_codes WHERE code=?');
    $st->execute([$code]);
    $id = $st->fetchColumn();
    if ($id === false) { return null; }
    $r = mind_reader_by_id((int)$id);
    return ($r && $r['kind'] === 'purchase' && (int)$r['revoked'] === 0) ? $r : null;
}

/** 紹介リンクで来たら、紹介番号をクッキーに覚える（紹介ページはだれが開いても同じ HTML を返し、サーバーではクッキーを書かないので、ブラウザ側で書く） */
function mind_ref_js(): string
{
    return '<script>(function(){var m=location.search.match(/[?&]by=([a-f0-9]{12})(?:&|$)/);if(m){document.cookie="' . MIND_REF_COOKIE . '="+m[1]+";path=' . MIND_BASE . '/;max-age=2592000;SameSite=Lax"+(location.protocol==="https:"?";Secure":"");}})();</script>';
}

function mind_ref_from_cookie(): string
{
    $c = (string)($_COOKIE[MIND_REF_COOKIE] ?? '');
    return preg_match(MIND_REF_RE, $c) ? $c : '';
}

/**
 * 購入を記録したあとに呼ぶ。紹介番号があり、紹介した人と買った人が別なら、本を1冊選べる権利を作ってメールで知らせる。
 * $p は purchases の行。戻り値は作った referral_rewards の行か null
 */
function mind_ref_credit(array $p, string $code, string $buyerEmail): ?array
{
    if ($code === '') { return null; }
    $ref = mind_ref_reader($code);
    if (!$ref) { return null; }
    $em = strtolower(trim((string)$ref['email']));
    if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { return null; }
    if ($em === strtolower(trim($buyerEmail))) { return null; }   // 自分で買った分は数えない
    $qty = max(1, (int)($p['qty'] ?? 1));
    $unit = intdiv((int)$p['amount'], $qty);
    if ($unit <= 0) { return null; }
    mind_ref_tables();
    $tok = mind_new_token();
    try {
        mind_db()->prepare('INSERT INTO referral_rewards (session_id,referrer_id,email,sold_slug,max_price,cash_yen,token,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([(string)$p['session_id'], (int)$ref['id'], $em, (string)$p['book_slug'], $unit, mind_ref_is_partner($em) ? mind_ref_cash($unit, mind_ref_percent((string)$p['book_slug'])) : 0, $tok, mind_now()]);
    } catch (PDOException $e) {
        return null;   // 同じ購入ではもう作ってある
    }
    $st = mind_db()->prepare('SELECT * FROM referral_rewards WHERE token=?');
    $st->execute([$tok]);
    $w = $st->fetch() ?: null;
    if ($w) {
        $ok = mind_ref_reward_mail($ref, $w);
        mind_db()->prepare('UPDATE referral_rewards SET mail_ok=? WHERE id=?')->execute([$ok ? 1 : 0, (int)$w['id']]);
    }
    return $w;
}

/** 現金のお礼の払い方の説明（メール・選ぶページ・紹介の欄で同じ文を使う） */
function mind_ref_pay_text(): string
{
    return MIND_REF_PAY_TEXT;
}

function mind_ref_reward_mail(array $ref, array $w): bool
{
    $b = mind_book((string)$w['sold_slug']);
    $cash = (int)($w['cash_yen'] ?? 0);
    $subj = '【紹介のお礼】' . ($cash > 0 ? 'お礼をお選びください' : '本を1冊お選びください') . '（' . MIND_NAME . '）';
    $body = h2t(mind_reader_who($ref)) . "\n\n"
        . "あなたの紹介リンクから、『" . ($b['title'] ?? $w['sold_slug']) . "』が購入されました。ご紹介いただき、ありがとうございます。\n\n"
        . ($cash > 0
            ? "お礼は、次のどちらかをお選びいただけます。下のページからお選びください。\n"
              . "・現金 " . number_format($cash) . "円（売れた本の税別価格の" . mind_ref_percent((string)$w['sold_slug']) . "%）\n"
              . "・" . MIND_NAME . " の本を1冊（" . number_format((int)$w['max_price']) . "円（税込）以下の本から）\n\n"
              . mind_ref_pay_text() . "\n\n"
            : "お礼に、" . MIND_NAME . " の本を1冊お贈りします。下のページから、" . number_format((int)$w['max_price']) . "円（税込）以下の本を1冊お選びください。選んだ本は、購入した方と同じく、ずっと読めます。\n\n")
        . mind_abs('gift/' . $w['token']) . "\n\n"
        . "このページは、あなたお一人のためのものです。\n\n"
        . "--\n" . MIND_NAME . "（" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
    return mind_send_mail((string)$w['email'], $subj, $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
}

/** 選べる本（公開中・読める版がある・上限の価格以下・そのメールでまだ持っていない） */
function mind_ref_choices(array $w): array
{
    $st = mind_db()->prepare("SELECT book_slug FROM readers WHERE kind='purchase' AND revoked=0 AND lower(email)=lower(?)");
    $st->execute([(string)$w['email']]);
    $own = array_flip(array_column($st->fetchAll(), 'book_slug'));
    $out = [];
    foreach (mind_sort_books(mind_books(true)) as $b) {
        if (isset($own[$b['slug']]) || (int)$b['price_yen'] > (int)$w['max_price'] || !mind_latest((string)$b['slug'])) { continue; }
        $out[] = $b;
    }
    return $out;
}

/** /mind/gift/<鍵>（GET: 本を選ぶ・POST: 選んだ本の読む権利を作る） */
function mind_page_gift(string $tok): void
{
    mind_nocache();
    mind_ref_tables();
    $st = mind_db()->prepare('SELECT * FROM referral_rewards WHERE token=?');
    $st->execute([$tok]);
    $w = $st->fetch() ?: null;
    if (!$w || !hash_equals((string)$w['token'], $tok)) { mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    $ref = mind_reader_by_id((int)$w['referrer_id']);
    $err = '';
    $cash = (int)($w['cash_yen'] ?? 0);
    if (!mind_ref_done($w) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $ref && (string)($_POST['take'] ?? '') === 'cash') {
        if ($cash <= 0) {
            $err = 'このお礼は、本でお受け取りください。';
        } else {   // 選ぶ前の行だけを書き換える（2回押しても1回）
            mind_db()->prepare("UPDATE referral_rewards SET choice='cash', claimed_at=? WHERE id=? AND choice='' AND claimed_slug=''")->execute([mind_now(), (int)$w['id']]);
            $st->execute([$tok]);
            $w = $st->fetch();
        }
    } elseif (!mind_ref_done($w) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $ref) {
        $pick = (string)($_POST['book'] ?? '');
        $ok = false;
        foreach (mind_ref_choices($w) as $b) { if ($b['slug'] === $pick) { $ok = true; } }
        if (!$ok) {
            $err = 'その本は選べません。下の一覧から選んでください。';
        } else {
            $db = mind_db();
            $db->exec('BEGIN IMMEDIATE');
            try {
                $st->execute([$tok]);
                $w = $st->fetch();
                if (!mind_ref_done($w)) {
                    $r = mind_reader_create($pick, 'purchase', (string)$ref['name'], (string)$ref['company'], (string)$w['email'], null, '紹介のお礼 #' . (int)$w['id']);
                    $db->prepare("UPDATE referral_rewards SET choice='book', claimed_slug=?, claimed_reader_id=?, claimed_at=? WHERE id=?")
                       ->execute([$pick, (int)$r['id'], mind_now(), (int)$w['id']]);
                    $db->exec('COMMIT');
                    mind_purchase_mail_gift($r);
                } else {
                    $db->exec('COMMIT');
                }
            } catch (Throwable $e) {
                $db->exec('ROLLBACK');
                throw $e;
            }
            $st->execute([$tok]);
            $w = $st->fetch();
        }
    }
    mind_head('紹介のお礼を選ぶ｜' . MIND_NAME, ['noindex' => true]);
    echo '<div class="wrap" style="max-width:760px"><h1>' . ($cash > 0 ? '紹介のお礼をお選びください' : '紹介のお礼に、本を1冊お選びください') . '</h1>';
    $sold = mind_book((string)$w['sold_slug']);
    if ((string)$w['choice'] === 'cash') {
        echo '<div class="panel"><p style="margin:0 0 10px">お礼は、現金 ' . h(number_format($cash)) . '円でお受けしました。'
            . ((string)($w['paid_at'] ?? '') !== '' ? h(mind_date_ja((string)$w['paid_at'])) . 'にお支払いしました。' : '') . '</p>'
            . '<p class="src" style="margin:0">' . h(mind_ref_pay_text()) . '</p></div></div>';
        mind_foot();
        return;
    }
    if ((string)$w['claimed_slug'] !== '') {
        $b = mind_book((string)$w['claimed_slug']);
        $r = mind_reader_by_id((int)$w['claimed_reader_id']);
        if ($r && $b) { mind_remember((string)$b['slug'], (string)$r['token']); }
        echo '<div class="panel"><p style="margin:0 0 10px">『' . h($b['title'] ?? '') . '』をお贈りしました。購入した方と同じく、完全版が出たあとも、そのあとの改訂版も、このリンクでずっと読めます。</p>'
            . ($r ? '<p style="margin:0 0 10px"><a class="btn" href="' . h(mind_reader_url($r)) . '">いま読む</a></p>'
                . '<p style="margin:0;padding:8px 10px;background:#f1f5f8;border-radius:8px;font-size:13.5px;overflow-wrap:anywhere;word-break:break-all"><a href="' . h(mind_reader_url($r)) . '">' . h(mind_reader_url($r)) . '</a></p>' : '')
            . '</div></div>';
        mind_foot();
        return;
    }
    echo '<div class="panel"><p style="margin:0">あなたの紹介リンクから『' . h($sold['title'] ?? '') . '』が購入されました。ありがとうございます。'
        . ($cash > 0 ? 'お礼は、現金 ' . h(number_format($cash)) . '円か、' . h(number_format((int)$w['max_price'])) . '円（税込）以下の本を1冊の、どちらかをお選びいただけます。'
                     : 'お礼に、' . h(number_format((int)$w['max_price'])) . '円（税込）以下の本から1冊をお贈りします。選んだ本は、購入した方と同じく、ずっと読めます。') . '</p></div>';
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    if ($cash > 0 && $ref) {
        echo '<h2>現金で受け取る</h2><form method="post" action="' . h(mind_url('gift/' . $w['token'])) . '"><div class="panel">'
            . '<p style="margin:0 0 8px"><b>' . h(number_format($cash)) . '円</b>（売れた本の税別価格の' . mind_ref_percent((string)$w['sold_slug']) . '%）</p>'
            . '<p class="src" style="margin:0 0 10px">' . h(mind_ref_pay_text()) . '</p>'
            . '<input type="hidden" name="take" value="cash"><button class="btn buy" type="submit">現金で受け取る</button>'
            . '<p class="src" style="margin:8px 0 0">選んだあとは変えられません。</p></div></form><h2>本で受け取る</h2>';
    }
    $ch = $ref ? mind_ref_choices($w) : [];
    if (!$ch) {
        echo '<div class="panel"><p style="margin:0">いま選べる本がありません（お持ちの本を除いています）。新しい本が出たら、このページから選べます。</p></div></div>';
        mind_foot();
        return;
    }
    echo '<form method="post" action="' . h(mind_url('gift/' . $w['token'])) . '"><div class="hp-books" style="display:grid;gap:10px">';
    foreach ($ch as $b) {
        $cv = mind_public_image_url((string)$b['slug'], 'cover.jpg');
        echo '<label class="panel" style="display:flex;gap:12px;align-items:flex-start;margin:0;cursor:pointer">'
            . '<input type="radio" name="book" value="' . h($b['slug']) . '" required style="margin-top:6px;width:auto">'
            . ($cv !== '' ? '<img src="' . h($cv) . '" alt="" width="64" style="height:auto;border-radius:4px;flex:0 0 auto">' : '')
            . '<span><b>' . h($b['title']) . '</b>' . ((string)($b['subtitle'] ?? '') !== '' ? '<br><span class="src">' . h($b['subtitle']) . '</span>' : '')
            . '<br><a href="' . h(mind_url($b['slug'])) . '" target="_blank" rel="noopener">紹介ページを見る</a></span></label>';
    }
    echo '</div><p style="margin:16px 0 0"><button class="btn buy" type="submit">この本を受け取る</button></p>'
        . '<p class="src" style="margin:8px 0 0">選べるのは1冊です。選んだあとは変えられません。</p></form></div>';
    mind_foot();
}

/** お礼をもう選んだか（本を選んだ・現金を選んだ） */
function mind_ref_done(array $w): bool
{
    return (string)$w['claimed_slug'] !== '' || (string)($w['choice'] ?? '') === 'cash';
}

function mind_purchase_mail_gift(array $r): bool
{
    $to = (string)$r['email'];
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
    $b = mind_book((string)$r['book_slug']);
    $subj = '【紹介のお礼】『' . $b['title'] . '』を読むリンク（' . MIND_NAME . '）';
    $body = h2t(mind_reader_who($r)) . "\n\n"
        . "紹介のお礼に、『" . $b['title'] . "』をお贈りしました。下のリンクから、サイト上でお読みいただけます。\n\n"
        . mind_reader_url($r) . "\n\n"
        . "購入した方と同じく、完全版が出たあとも、そのあとの改訂版も、この URL でずっと読めます。\n"
        . "読むページの下から、電子書籍のファイル（EPUB）もダウンロードできます。\n\n"
        . "--\n" . MIND_NAME . "（" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
    return mind_send_mail($to, $subj, $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
}

/** 読むページ（購入した人）と購入のあとの画面に出す「この本を紹介する」欄（script なし） */
function mind_ref_panel_html(array $b, ?array $v, array $r): string
{
    if ($b['status'] !== 'public') { return ''; }
    $code = mind_ref_code($r);
    if ($code === '') { return ''; }
    $url = mind_abs((string)$b['slug']) . '?by=' . $code;
    $t = mind_share_text($b, $v, '#PR ');
    mind_ref_tables();
    $st = mind_db()->prepare('SELECT * FROM referral_rewards WHERE email=lower(?) ORDER BY id DESC');
    $st->execute([(string)$r['email']]);
    $ws = $st->fetchAll();
    $o = (mind_ref_is_partner((string)$r['email'])
        ? '<div class="panel mhub-ref"><p style="margin:0 0 6px;font-weight:800">この本を紹介する（紹介パートナー：売れたら、税別価格の' . MIND_REF_CASH_PERCENT . '%か、本を1冊）</p>'
        . '<p style="margin:0 0 8px">あなた専用の紹介リンクから誰かがこの本を購入すると、お礼として、売れた本の税別価格の' . MIND_REF_CASH_PERCENT . '%の現金か、売れた本の価格以下の ' . h(MIND_NAME) . ' の本を1冊の、どちらかをお選びいただけます。お知らせはメールで届きます。</p>'
        . (MIND_OD_ON ? '<p class="src" style="margin:0 0 8px">' . h(MIND_OD_NAME) . ' の本（読みたい方の応募から作った本）は、応募した方と分け合うため、現金のお礼は税別価格の' . MIND_OD_REF_PERCENT . '%です。</p>' : '')
        . '<p class="src" style="margin:0 0 8px">' . h(mind_ref_pay_text()) . '</p>'
        : '<div class="panel mhub-ref"><p style="margin:0 0 6px;font-weight:800">この本を紹介する（紹介で売れたら、本を1冊お贈りします）</p>'
        . '<p style="margin:0 0 8px">あなた専用の紹介リンクから誰かがこの本を購入すると、売れた本の価格以下の ' . h(MIND_NAME) . ' の本から、好きな1冊をお贈りします。お知らせはメールで届きます。</p>')
        . '<p style="margin:0 0 4px" class="src">X に貼る文（そのまま使えます）</p>'
        . '<textarea readonly rows="6" style="width:100%;box-sizing:border-box;font:inherit;font-size:14px;padding:8px 10px;border:1px solid #cfdbe3;border-radius:8px">' . h($t . "\n" . $url) . '</textarea>'
        . '<p style="margin:8px 0 0"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($t) . '&amp;url=' . rawurlencode($url) . '">X で紹介する</a></p>'
        . '<p class="src" style="margin:8px 0 0">当社からお礼をお贈りする紹介なので、投稿には「#PR」を付けてください（上の文には入っています）。ご自分で購入した分は数えません。</p>';
    if ($ws) {
        $o .= '<p style="margin:10px 0 4px;font-weight:700">紹介で売れた本（' . count($ws) . '冊）</p><ul style="margin:0;padding-left:1.2em">';
        foreach ($ws as $w) {
            $o .= '<li>' . h(mind_date_ja((string)$w['created_at'])) . '　' . ((string)$w['claimed_slug'] !== ''
                ? 'お贈りした本: ' . h(mind_book((string)$w['claimed_slug'])['title'] ?? '')
                : ((string)$w['choice'] === 'cash'
                    ? '現金 ' . h(number_format((int)$w['cash_yen'])) . '円（' . ((string)($w['paid_at'] ?? '') !== '' ? 'お支払い済み' : 'お支払い前') . '）'
                    : '<a href="' . h(mind_url('gift/' . $w['token'])) . '">お礼を選ぶ</a>')) . '</li>';
        }
        $o .= '</ul>';
    }
    return $o . '</div>';
}

/** 管理画面の一覧 */
function mind_ref_admin_html(): string
{
    mind_ref_tables();
    $ws = mind_db()->query('SELECT * FROM referral_rewards ORDER BY id DESC LIMIT 500')->fetchAll();
    $o = '<h2 id="referrals">紹介（売れた本とお礼）</h2>';
    $ps = mind_db()->query('SELECT * FROM ref_partners ORDER BY created_at')->fetchAll();
    $o .= '<p style="margin:0 0 6px;font-weight:700">紹介パートナー（' . count($ps) . '人・上限 ' . MIND_REF_PARTNER_MAX . '人）</p><ul style="margin:0 0 12px;padding-left:1.2em">';
    foreach ($ps as $pp) { $o .= '<li>' . h($pp['email']) . '　<span class="src">' . h(substr((string)$pp['created_at'], 0, 10)) . ' ' . h($pp['note']) . '</span></li>'; }
    $o .= ($ps ? '' : '<li class="src">まだいません。</li>') . '</ul>';
    $un = mind_db()->query("SELECT email, COUNT(*) AS n, SUM(cash_yen) AS yen, MIN(claimed_at) AS first FROM referral_rewards WHERE choice='cash' AND paid_at IS NULL GROUP BY email ORDER BY yen DESC")->fetchAll();
    $o .= '<p style="margin:0 0 6px;font-weight:700">現金のお礼で、まだ払っていない分</p><div class="scroll"><table class="t"><tr><th>紹介した人</th><th>件数</th><th>合計</th><th>いちばん古い日</th></tr>';
    if (!$un) { $o .= '<tr><td colspan="4" class="src">ありません。</td></tr>'; }
    foreach ($un as $u) {
        $o .= '<tr><td>' . h($u['email']) . '</td><td>' . (int)$u['n'] . '</td><td style="white-space:nowrap">' . number_format((int)$u['yen']) . '円</td><td class="src">' . h(substr((string)$u['first'], 0, 10)) . '</td></tr>';
    }
    $o .= '</table></div><p class="src" style="margin:4px 0 12px">払ったら、/mind/admin/api に {"action":"ref_paid","email":"…","note":"振込の日など"} を送ると、その人の分が払い済みになります。</p>'
        . '<div class="scroll"><table class="t"><tr><th>日時</th><th>売れた本</th><th>紹介した人</th><th>上限</th><th>お礼</th><th>メール送信</th></tr>';
    if (!$ws) { $o .= '<tr><td colspan="6" class="src">まだありません。</td></tr>'; }
    foreach ($ws as $w) {
        $o .= '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$w['created_at'], 0, 16)) . '</td><td>' . h($w['sold_slug']) . '</td>'
            . '<td>' . h(mind_reader_no(['id' => (int)$w['referrer_id']])) . '<br><span style="font-size:12.5px">' . h($w['email']) . '</span></td>'
            . '<td style="white-space:nowrap">' . number_format((int)$w['max_price']) . '円</td>'
            . '<td>' . ((string)$w['claimed_slug'] !== '' ? h($w['claimed_slug']) . '<br><span class="src">' . h(substr((string)$w['claimed_at'], 0, 16)) . '</span>'
                : ((string)$w['choice'] === 'cash' ? '現金 ' . number_format((int)$w['cash_yen']) . '円<br><span class="src">' . ((string)($w['paid_at'] ?? '') !== '' ? '払った ' . h(substr((string)$w['paid_at'], 0, 10)) . ' ' . h($w['pay_note']) : '<span class="warn">まだ払っていない</span>') . '</span>'
                : '<span class="src">まだ選んでいない</span>')) . '</td>'
            . '<td>' . ((int)$w['mail_ok'] === 1 ? '送った' : '<span class="warn">送れていない</span>') . '</td></tr>';
    }
    return $o . '</table></div>';
}
