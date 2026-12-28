<?php
/**
 * X-Direct Kurage Mind — ギフト券（2026-12-22 ユーザー「Amazonギフト券と同様の機能」「6か月でいい」）。
 *
 *   /mind/giftcard                 ギフト券の案内と購入（金額を選ぶ → Stripe Checkout）。残高を確かめる入口もここ
 *   /mind/giftcard/done            Checkout から戻る（支払い済みを確かめてコードを作り、メールで届ける）
 *   /mind/giftcard/<コード>        残高・有効期限・使った記録（コードを知っている人だけ・noindex）
 *   /mind/giftcard/cancel/<鍵>     本の購入をカードの画面でやめたとき（押さえていた残高を戻す）
 *
 *   - 残高はコードに付く（会員登録が無いので）。使い切るまで、何冊にでも使える
 *   - 本の購入ページでコードを入れると、残高を先に使い、足りない分だけカードで払う。残高で足りればカードの画面は開かない
 *   - ギフト券で買った本は、ふつうの購入と同じ（purchases に本の価格で入る・応援証明書・先行応援価格の本数に数える）。
 *     お金を受け取るのはギフト券を売ったときで、本の売上になるのは使われたとき
 *   - **有効期限は発行の日から6か月以内**（MIND_GC_MONTHS）。資金決済法の前払式支払手段は、発行の日から6か月以内に限り
 *     使えるものが対象外。6か月を超える設定にすると、未使用の残高が基準日（3月末・9月末）に
 *     1,000万円を超えたときに届出が要る。変える前に必ず確かめること
 *   - 払い戻しはしない。ギフト券でギフト券は買えない
 *   - カードと合わせて払うとき: 残高を「押さえ」（giftcard_uses.state=held）てから Checkout を開く。Checkout は31分で切れる。
 *     押さえが残ったままのときは、次にそのコードを使う・見るときに Stripe に聞いて、払われていれば購入にし、切れていれば戻す
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

if (!defined('MIND_GC_ON')) { define('MIND_GC_ON', true); }                        // false でギフト券を出さない
if (!defined('MIND_GC_AMOUNTS')) { define('MIND_GC_AMOUNTS', [3300, 6600, 11000]); } // 選べる金額（税込）
if (!defined('MIND_GC_MIN')) { define('MIND_GC_MIN', 1100); }                      // 自由な金額の下限
if (!defined('MIND_GC_MAX')) { define('MIND_GC_MAX', 110000); }                    // 自由な金額の上限
if (!defined('MIND_GC_MONTHS')) { define('MIND_GC_MONTHS', 6); }                   // 有効期限（月）。6 を超えると資金決済法の対象になる（上の説明）

const MIND_GC_ALPHA = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // 見間違えやすい I・O・0・1 を使わない（32字）
const MIND_GC_CODE_RE = '/^[A-HJ-NP-Z2-9]{16}$/';
const MIND_GC_COOKIE = 'mind_gc';
const MIND_GC_HOLD_SEC = 1860;   // Checkout を開いておく時間（Stripe の下限は30分）。この時間のあいだ、押さえた残高は確かめずに数える

function mind_gc_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS giftcards (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      code TEXT NOT NULL UNIQUE,            -- 16字（表示は4字ずつ - で区切る）
      session_id TEXT NOT NULL UNIQUE,      -- 買ったときの Stripe の Checkout Session（同じ支払いで2枚作らない）
      amount INTEGER NOT NULL,              -- 発行した金額（税込）
      from_name TEXT NOT NULL DEFAULT '',
      from_email TEXT NOT NULL DEFAULT '',
      to_name TEXT NOT NULL DEFAULT '',
      to_email TEXT NOT NULL DEFAULT '',    -- 空なら買った人に届ける
      message TEXT NOT NULL DEFAULT '',
      payment_intent TEXT NOT NULL DEFAULT '',
      mail_ok INTEGER NOT NULL DEFAULT 0,
      revoked INTEGER NOT NULL DEFAULT 0,   -- 1 で使えなくする（カードの支払いが取り消されたときなど）
      created_at TEXT NOT NULL,
      expires_at TEXT NOT NULL              -- この日時まで使える
    );
    CREATE TABLE IF NOT EXISTS giftcard_uses (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      card_id INTEGER NOT NULL,
      token TEXT NOT NULL UNIQUE,           -- やめたときに戻すための鍵
      book_slug TEXT NOT NULL,
      amount INTEGER NOT NULL,              -- 使った（押さえた）金額
      state TEXT NOT NULL,                  -- held（カードの支払い待ち）／used（購入になった）／released（戻した）
      session_id TEXT NOT NULL DEFAULT '',  -- 購入の purchases.session_id（カードと合わせたときは Stripe の cs_…、残高だけなら cs_gift_…）
      created_at TEXT NOT NULL,
      settled_at TEXT
    );
    CREATE INDEX IF NOT EXISTS ix_gcu_card ON giftcard_uses(card_id, state);");
    $done = true;
}

/** 入力されたコードを16字にそろえる（小文字・ハイフン・空白を許す）。形が違えば '' */
function mind_gc_norm(string $s): string
{
    $s = strtoupper(preg_replace('/[\s\-‐－ー—–]+/u', '', mb_convert_kana($s, 'a')));
    return preg_match(MIND_GC_CODE_RE, $s) ? $s : '';
}

function mind_gc_fmt(string $code): string
{
    return implode('-', str_split($code, 4));
}

function mind_gc_new_code(): string
{
    $c = '';
    for ($i = 0; $i < 16; $i++) { $c .= MIND_GC_ALPHA[random_int(0, 31)]; }
    return $c;
}

/**
 * 有効期限（この日時まで使える）。発行の日から MIND_GC_MONTHS か月後の同じ日の前日の終わり。
 * 例: 12/22 に発行 → 6/21 23:59:59。月末は短い月に合わせる（8/31 → 2月の末日の前日）。
 */
function mind_gc_expiry(string $createdAt): string
{
    $d = new DateTimeImmutable(substr($createdAt, 0, 10));
    $day = (int)$d->format('j');
    $m = $d->modify('first day of this month')->modify('+' . max(1, (int)MIND_GC_MONTHS) . ' months');
    $m = $m->setDate((int)$m->format('Y'), (int)$m->format('n'), min($day, (int)$m->format('t')));
    return $m->modify('-1 day')->format('Y-m-d') . ' 23:59:59';
}

function mind_gc_by_code(string $code): ?array
{
    if (!preg_match(MIND_GC_CODE_RE, $code)) { return null; }
    mind_gc_tables();
    $st = mind_db()->prepare('SELECT * FROM giftcards WHERE code=?');
    $st->execute([$code]);
    $c = $st->fetch() ?: null;
    return ($c && hash_equals((string)$c['code'], $code)) ? $c : null;
}

function mind_gc_expired(array $c): bool
{
    return (string)$c['expires_at'] < mind_now();
}

/** いま使える残高（押さえている分と使った分を引く）。取り消し・期限切れは 0 */
function mind_gc_balance(array $c): int
{
    if ((int)$c['revoked'] === 1 || mind_gc_expired($c)) { return 0; }
    return mind_gc_remaining($c);
}

/** 期限に関わらず、残っている金額（管理画面と残高のページで使う） */
function mind_gc_remaining(array $c): int
{
    $st = mind_db()->prepare("SELECT COALESCE(SUM(amount),0) FROM giftcard_uses WHERE card_id=? AND state IN ('held','used')");
    $st->execute([(int)$c['id']]);
    return max(0, (int)$c['amount'] - (int)$st->fetchColumn());
}

/**
 * 押さえたままの残高を片づける。Checkout を開いておく時間を過ぎた押さえについて Stripe に聞き、
 * 払われていれば購入にし（読む権利とメールもここで出る）、切れていれば戻す。聞けなかったときは押さえたままにする。
 */
function mind_gc_settle(array $c): void
{
    $st = mind_db()->prepare("SELECT * FROM giftcard_uses WHERE card_id=? AND state='held' AND created_at < ?");
    $st->execute([(int)$c['id'], date('Y-m-d H:i:s', time() - MIND_GC_HOLD_SEC - 60)]);
    foreach ($st->fetchAll() as $u) {
        $sid = (string)$u['session_id'];
        if ($sid === '') { mind_gc_use_state((int)$u['id'], 'released'); continue; }   // Checkout を作る前に止まったもの
        try {
            $s = mind_stripe_call('GET', '/checkout/sessions/' . rawurlencode($sid));
        } catch (Throwable $e) {
            error_log('mind giftcard settle: ' . $e->getMessage());
            continue;
        }
        if (($s['payment_status'] ?? '') === 'paid' && ($s['status'] ?? '') === 'complete') {
            mind_purchase_from_session((string)$u['book_slug'], $sid);
        } elseif (($s['status'] ?? '') === 'expired') {
            mind_gc_use_state((int)$u['id'], 'released');
        }
    }
}

function mind_gc_use_state(int $id, string $state, string $onlyFrom = 'held'): bool
{
    $st = mind_db()->prepare('UPDATE giftcard_uses SET state=?, settled_at=? WHERE id=? AND state=?');
    $st->execute([$state, mind_now(), $id, $onlyFrom]);
    return $st->rowCount() === 1;
}

function mind_gc_use_by_id(int $id): ?array
{
    mind_gc_tables();
    $st = mind_db()->prepare('SELECT * FROM giftcard_uses WHERE id=?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * 本の購入でギフト券を使う。mind_order_error で点検を済ませてから呼ぶ。
 * 戻り値: ['url' => 次に開く URL] か ['err' => 画面に出す文]
 */
function mind_gc_checkout(array $b, array $f, int $qty, ?array $r, string $codeIn): array
{
    if (!MIND_GC_ON) { return ['err' => 'ギフト券は使えません。']; }
    $code = mind_gc_norm($codeIn);
    $c = $code !== '' ? mind_gc_by_code($code) : null;
    if (!$c) { return ['err' => 'ギフト券のコードを確かめられませんでした。16字のコードをもう一度お確かめください。']; }
    if ((int)$c['revoked'] === 1) { return ['err' => 'このギフト券は使えません。']; }
    if (mind_gc_expired($c)) { return ['err' => 'このギフト券は有効期限（' . mind_date_ja((string)$c['expires_at']) . '）を過ぎています。']; }
    mind_gc_settle($c);
    $slug = (string)$b['slug'];
    $total = (int)$b['price_yen'] * $qty;
    $db = mind_db();
    $tok = mind_new_token();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $bal = mind_gc_balance($c);
        if ($bal <= 0) { $db->exec('COMMIT'); return ['err' => 'このギフト券の残高はありません。']; }
        $apply = min($bal, $total);
        $rest = $total - $apply;
        if ($rest > 0 && $rest < 50) { $apply = $total - 50; $rest = 50; }   // カードで払える最低額（50円）に合わせる
        if ($apply <= 0) { $db->exec('COMMIT'); return ['err' => 'この金額にはギフト券を使えません。']; }
        $sid = $rest === 0 ? 'cs_gift_' . $tok : '';
        $db->prepare('INSERT INTO giftcard_uses (card_id,token,book_slug,amount,state,session_id,created_at,settled_at) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([(int)$c['id'], $tok, $slug, $apply, $rest === 0 ? 'used' : 'held', $sid, mind_now(), $rest === 0 ? mind_now() : null]);
        $useId = (int)$db->lastInsertId();
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    if ($rest === 0) {   // 残高だけで買える: カードの画面は開かない
        $hold = 0;
        try {
            $hold = mind_edition_hold($b, $qty, (string)$f['email'], 120);   // 残りの冊数を押さえる（inc/edition.php）
            mind_purchase_record($slug, $sid, [
                'amount' => $total, 'email' => $f['email'], 'name' => $f['name'], 'company' => $f['company'], 'qty' => $qty,
                'version' => (string)(mind_latest($slug)['version'] ?? ''), 'cert_name' => $f['cert_name'],
                'payment_ref' => 'giftcard:' . (int)$c['id'], 'by' => mind_ref_from_cookie(),
                'note' => 'ギフト券 #' . (int)$c['id'] . ($r ? '（招待 No.' . sprintf('%05d', (int)$r['id']) . ' から）' : ''),
            ]);
        } catch (Throwable $e) {
            mind_gc_use_state($useId, 'released', 'used');
            throw $e;
        } finally {
            mind_edition_release($hold);
        }
        return ['url' => mind_abs('buy/' . $slug . '/done') . '?session_id=' . $sid];
    }
    try {
        $s = mind_card_checkout_session($b, $f, $qty, $r, '', ['use_id' => $useId, 'token' => $tok, 'apply' => $apply, 'rest' => $rest]);
        $db->prepare('UPDATE giftcard_uses SET session_id=? WHERE id=?')->execute([(string)$s['id'], $useId]);
    } catch (Throwable $e) {
        mind_gc_use_state($useId, 'released');
        throw $e;
    }
    return ['url' => (string)$s['url']];
}

/**
 * カードと合わせた購入が払われたとき（mind_purchase_from_session から）。Checkout の metadata にある押さえを確かめ、
 * 使った金額を返す（0 ならギフト券なし）。押さえがこの支払いのものでなければ 0。
 */
function mind_gc_paid_amount(array $md, string $sid, string $slug): int
{
    $id = (int)($md['mind_gc_use'] ?? 0);
    if ($id <= 0) { return 0; }
    $u = mind_gc_use_by_id($id);
    if (!$u || (string)$u['session_id'] !== $sid || (string)$u['book_slug'] !== $slug || (int)$u['amount'] !== (int)($md['mind_gc_amount'] ?? -1)) {
        error_log('mind giftcard: 押さえが合わない use=' . $id . ' session=' . $sid);
        return 0;
    }
    if ((string)$u['state'] === 'released') {   // 切れた Checkout は払えないので、ふつうは起きない
        error_log('mind giftcard: 戻した押さえの支払いが来た use=' . $id . ' session=' . $sid);
        mind_gc_use_state($id, 'used', 'released');
    } else {
        mind_gc_use_state($id, 'used');
    }
    return (int)$u['amount'];
}

/** /mind/giftcard/cancel/<鍵>: カードの画面でやめた。Checkout を閉じられたときだけ、押さえた残高を戻す */
function mind_page_giftcard_cancel(string $tok): void
{
    mind_nocache();
    mind_gc_tables();
    $st = mind_db()->prepare('SELECT * FROM giftcard_uses WHERE token=?');
    $st->execute([$tok]);
    $u = $st->fetch() ?: null;
    if (!$u) { mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    if ((string)$u['state'] === 'held') {
        $sid = (string)$u['session_id'];
        try {
            // 先に Checkout を閉じる（払い終えていたら閉じられない＝戻さない）
            if ($sid !== '') { mind_stripe_call('POST', '/checkout/sessions/' . rawurlencode($sid) . '/expire'); }
            mind_gc_use_state((int)$u['id'], 'released');
        } catch (Throwable $e) {
            error_log('mind giftcard cancel: ' . $e->getMessage());
        }
    }
    header('Location: ' . mind_abs((string)$u['book_slug']) . '?canceled=1', true, 303);
}

/** 本の購入ページに出す、コードの欄 */
function mind_gc_buy_field(string $value): string
{
    if (!MIND_GC_ON) { return ''; }
    if ($value === '') {
        $ck = mind_gc_norm((string)($_COOKIE[MIND_GC_COOKIE] ?? ''));
        if ($ck !== '' && ($c = mind_gc_by_code($ck)) && mind_gc_balance($c) > 0) { $value = mind_gc_fmt($ck); }
    }
    return '<label>ギフト券のコード（お持ちの方だけ）<input type="text" name="giftcard" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXX-XXXX-XXXX-XXXX" value="' . h($value) . '"></label>'
        . '<p class="src" style="margin:4px 0 0">ギフト券の残高を先に使い、足りない分だけカードで支払います。残高で足りるときは、カードの画面は開かず、そのまま購入になります。'
        . '<a href="' . h(mind_url('giftcard')) . '">ギフト券について</a></p>';
}

function mind_gc_amount_error(int $amt): string
{
    if ($amt < (int)MIND_GC_MIN || $amt > (int)MIND_GC_MAX) {
        return '金額は' . number_format((int)MIND_GC_MIN) . '円から' . number_format((int)MIND_GC_MAX) . '円までで入れてください。';
    }
    return '';
}

/** /mind/giftcard（GET: 案内と申し込み・POST: Checkout へ／残高を確かめる） */
function mind_page_giftcard(): void
{
    if (!MIND_GC_ON) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    $f = ['from_name' => '', 'from_email' => '', 'to_name' => '', 'to_email' => '', 'message' => ''];
    $amounts = array_values(array_map('intval', MIND_GC_AMOUNTS));
    $pick = (string)($amounts[0] ?? 'other');
    $other = '';
    $err = $cerr = '';
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($post) { header('Cache-Control: private, no-store'); }
    if ($post && isset($_POST['check'])) {
        $code = mind_gc_norm((string)$_POST['check']);
        if ($code !== '' && mind_gc_by_code($code)) {
            header('Location: ' . mind_abs('giftcard/' . $code), true, 303);
            return;
        }
        $cerr = 'ギフト券のコードを確かめられませんでした。16字のコードをもう一度お確かめください。';
    } elseif ($post) {
        foreach ($f as $k => $_) {
            $v = (string)($_POST[$k] ?? '');
            $f[$k] = trim($k === 'message' ? preg_replace('/\r\n?/', "\n", $v) : str_replace(["\r", "\n"], ' ', $v));
        }
        $pick = (string)($_POST['amount'] ?? '');
        $other = trim((string)($_POST['amount_other'] ?? ''));
        $amt = $pick === 'other' ? (int)preg_replace('/[^0-9]/', '', mb_convert_kana($other, 'n')) : (int)$pick;
        if ($pick !== 'other' && !in_array($amt, $amounts, true)) { $err = '金額を選んでください。'; }
        if ($err === '') { $err = mind_gc_amount_error($amt); }
        if ($err === '' && ($f['from_name'] === '' || mb_strlen($f['from_name']) > 80)) { $err = 'お名前を入れてください（80字まで）。'; }
        if ($err === '' && (!filter_var($f['from_email'], FILTER_VALIDATE_EMAIL) || strlen($f['from_email']) > 200)) { $err = 'メールアドレスを正しく入れてください。'; }
        if ($err === '' && mb_strlen($f['to_name']) > 80) { $err = '贈る相手のお名前は80字までにしてください。'; }
        if ($err === '' && $f['to_email'] !== '' && (!filter_var($f['to_email'], FILTER_VALIDATE_EMAIL) || strlen($f['to_email']) > 200)) { $err = '贈る相手のメールアドレスを正しく入れてください。'; }
        if ($err === '' && mb_strlen($f['message']) > 200) { $err = 'メッセージは200字までにしてください。'; }
        if ($err === '') {
            try {
                $s = mind_stripe_call('POST', '/checkout/sessions', [
                    'mode' => 'payment',
                    'line_items' => [['price_data' => ['currency' => 'jpy', 'unit_amount' => $amt,
                                      'product_data' => ['name' => MIND_NAME . ' ギフト券 ' . number_format($amt) . '円分（有効期限 ' . (int)MIND_GC_MONTHS . 'か月）']], 'quantity' => 1]],
                    'customer_email' => $f['from_email'],
                    'client_reference_id' => 'mind-giftcard',
                    'metadata' => ['mind_gc' => 'buy', 'mind_gc_amount' => (string)$amt, 'mind_gc_from_name' => $f['from_name'], 'mind_gc_from_email' => $f['from_email'],
                                   'mind_gc_to_name' => $f['to_name'], 'mind_gc_to_email' => $f['to_email'], 'mind_gc_message' => $f['message']],
                    'payment_intent_data' => ['description' => MIND_NAME . ' ギフト券', 'metadata' => ['mind_gc' => 'buy']],
                    'locale' => 'ja',
                    'success_url' => mind_abs('giftcard/done') . '?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => mind_abs('giftcard') . '?canceled=1',
                ], 'mind-gc-' . bin2hex(random_bytes(8)));
                $u = (string)($s['url'] ?? '');
                if ($u === '' || !preg_match('#^https?://#', $u)) { throw new RuntimeException('決済の画面の URL がありません'); }
                header('Location: ' . $u, true, 303);
                return;
            } catch (Throwable $e) {
                error_log('mind giftcard buy: ' . $e->getMessage());
                $err = '決済の画面を開けませんでした。時間をおいてもう一度お試しください。';
            }
        }
    }
    $months = (int)MIND_GC_MONTHS;
    $desc = MIND_NAME . ' ギフト券は、' . MIND_NAME . ' の電子書籍に使えるギフト券です。金額を選んでカードで支払うと、コードがメールで届きます。贈った相手は、好きな本を選んで購入できます。有効期限は発行の日から' . $months . 'か月です。';
    $faq = mind_gc_faq();
    mind_head(MIND_NAME . ' ギフト券｜電子書籍を贈る', ['desc' => $desc, 'canonical' => mind_abs('giftcard'),
        'jsonld' => ['@context' => 'https://schema.org', '@graph' => [mind_org_ld(), mind_site_ld(),
            mind_crumb_ld([[MIND_NAME, mind_abs('')], ['ギフト券', mind_abs('giftcard')]]),
            ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($x) => ['@type' => 'Question', 'name' => $x[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $x[1]]], $faq)]]]]);
    echo '<div class="wrap" style="max-width:760px"><p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ギフト券</p>'
        . '<h1>' . h(MIND_NAME) . ' ギフト券</h1>'
        . '<div class="panel"><p style="margin:0 0 8px">' . h(MIND_NAME) . ' の本に使えるギフト券です。金額を選んでカードで支払うと、16字のコードがメールで届きます。</p>'
        . '<ul style="margin:0;padding-left:1.2em"><li>贈った相手は、好きな本を選んで、購入の画面でコードを入れるだけです</li>'
        . '<li>残高は使い切るまでコードに残り、何冊にでも使えます。足りない分はカードで支払えます</li>'
        . '<li>ギフト券で購入した本も、ずっと読めて、AI と一緒に読めて、' . mind_cert_word() . 'が出ます</li>'
        . '<li>有効期限は、発行の日から' . $months . 'か月です。払い戻しはできません</li></ul></div>';
    if (isset($_GET['canceled'])) { echo '<div class="note">お支払いをやめました。ギフト券は発行されていません。</div>'; }
    echo '<h2 id="buy">ギフト券を購入する</h2>';
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    echo '<form class="f panel" method="post" action="' . h(mind_url('giftcard')) . '#buy">'
        . '<fieldset style="border:0;margin:0;padding:0"><legend style="font-weight:700;padding:0;margin:0 0 6px">金額（税込）</legend>';
    foreach ($amounts as $a) {
        echo '<label style="display:flex;gap:8px;align-items:center;font-weight:400;margin:0 0 6px"><input type="radio" name="amount" value="' . $a . '" style="width:auto"' . ($pick === (string)$a ? ' checked' : '') . '>' . number_format($a) . '円</label>';
    }
    echo '<label style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-weight:400;margin:0"><input type="radio" name="amount" value="other" style="width:auto"' . ($pick === 'other' ? ' checked' : '') . '>ほかの金額'
        . '<input type="text" inputmode="numeric" name="amount_other" maxlength="9" value="' . h($other) . '" style="max-width:9em" aria-label="ほかの金額（円）">円'
        . '<span class="src">（' . number_format((int)MIND_GC_MIN) . '円〜' . number_format((int)MIND_GC_MAX) . '円）</span></label></fieldset>'
        . '<label>あなたのお名前（必須）<input type="text" name="from_name" required maxlength="80" autocomplete="name" value="' . h($f['from_name']) . '"></label>'
        . '<label>あなたのメールアドレス（必須）<input type="email" name="from_email" required maxlength="200" autocomplete="email" value="' . h($f['from_email']) . '"></label>'
        . '<label>贈る相手のお名前（任意）<input type="text" name="to_name" maxlength="80" value="' . h($f['to_name']) . '"></label>'
        . '<label>贈る相手のメールアドレス（任意）<input type="email" name="to_email" maxlength="200" value="' . h($f['to_email']) . '"></label>'
        . '<p class="src" style="margin:4px 0 0">入れると、相手にコードとメッセージをメールで届けます。空のときは、あなたにだけ届くので、ご自分でお渡しください。</p>'
        . '<label>メッセージ（任意・200字まで）<textarea name="message" rows="3" maxlength="200">' . h($f['message']) . '</textarea></label>'
        . '<p style="margin:14px 0 0"><button class="btn buy" type="submit">カードで支払う</button></p>'
        . '<p class="src" style="margin:10px 0 0">コードは、お支払いのあとの画面とメールでお知らせします。購入後の返品・払い戻しはできません。ギフト券でギフト券は購入できません。</p>'
        . '<p class="src" style="margin:4px 0 0"><a href="' . h(MIND_LEGAL_URL) . '">特定商取引法に基づく表示</a></p>'
        . '</form>';
    echo '<h2 id="check">残高を確かめる</h2>';
    if ($cerr !== '') { echo '<div class="alert">' . h($cerr) . '</div>'; }
    echo '<form class="f panel" method="post" action="' . h(mind_url('giftcard')) . '#check">'
        . '<label>ギフト券のコード<input type="text" name="check" required maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="XXXX-XXXX-XXXX-XXXX"></label>'
        . '<p style="margin:14px 0 0"><button class="btn" type="submit">残高と有効期限を見る</button></p></form>';
    echo '<h2>ギフト券の使い方</h2><div class="panel"><ol style="margin:0;padding-left:1.4em">'
        . '<li><a href="' . h(mind_url('')) . '">本の一覧</a>から、読みたい本を選びます</li>'
        . '<li>「この本を応援して購入する」を押し、お名前とメールアドレスを入れます</li>'
        . '<li>「ギフト券のコード」に16字のコードを入れて進みます</li>'
        . '<li>残高で足りれば、そのまま購入になります。足りない分は、カードで支払います</li></ol></div>';
    echo '<h2>よくある質問</h2><div class="hp-faq">';
    foreach ($faq as [$q, $a]) { echo '<details style="margin:0 0 8px"><summary style="font-weight:700;cursor:pointer">' . h($q) . '</summary><p style="margin:6px 0 0">' . h($a) . '</p></details>'; }
    echo '</div></div>';
    mind_foot();
}

function mind_gc_faq(): array
{
    $m = (int)MIND_GC_MONTHS;
    return [
        ['ギフト券の有効期限はいつまでですか。', '発行の日から' . $m . 'か月です。期限の日は、コードをお知らせするメールと、残高を確かめるページに出ます。期限を過ぎると、残高は使えなくなります。'],
        ['残高が本の価格より少ないときは、どうなりますか。', '残高を先に使い、足りない分をカードで支払えます。'],
        ['残高が余ったら、どうなりますか。', '余った残高はコードに残ります。有効期限まで、ほかの本の購入に使えます。'],
        ['ギフト券で購入した本は、ふつうに購入した本と違いますか。', '同じです。完全版や改訂版までずっと読め、電子書籍のファイル（EPUB）を受け取れ、AI と一緒に読め、' . mind_cert_word() . 'が出ます。'],
        ['払い戻しはできますか。', 'できません。購入後の返品・払い戻し・換金はお受けしていません。'],
        ['コードをなくしたときは、どうすればよいですか。', 'コードは、購入した方と、贈る相手（メールアドレスを入れたとき）にメールでお送りしています。見つからないときは、購入したときのメールアドレスを添えて ' . MIND_MAIL_FROM . ' までお問い合わせください。'],
    ];
}

/** Checkout から戻ってきた session_id で、支払い済みならギフト券を作る（同じセッションでは1枚だけ） */
function mind_gc_from_session(string $sid): array
{
    if (!preg_match(MIND_SESSION_RE, $sid)) { return ['ok' => false, 'card' => null, 'msg' => 'お支払いの情報が正しくありません。']; }
    mind_gc_tables();
    $find = function () use ($sid): ?array {
        $st = mind_db()->prepare('SELECT * FROM giftcards WHERE session_id=?');
        $st->execute([$sid]);
        return $st->fetch() ?: null;
    };
    if ($c = $find()) { return ['ok' => true, 'card' => $c, 'msg' => '']; }
    try {
        $s = mind_stripe_call('GET', '/checkout/sessions/' . rawurlencode($sid));
    } catch (Throwable $e) {
        error_log('mind giftcard done: ' . $e->getMessage());
        return ['ok' => false, 'card' => null, 'msg' => 'お支払いの確認ができませんでした。少し時間をおいて、このページを開き直してください。'];
    }
    $md = is_array($s['metadata'] ?? null) ? $s['metadata'] : [];
    $amt = (int)($md['mind_gc_amount'] ?? 0);
    if (($s['id'] ?? '') !== $sid || ($md['mind_gc'] ?? '') !== 'buy' || ($s['mode'] ?? '') !== 'payment' || strtolower((string)($s['currency'] ?? '')) !== 'jpy'
        || $amt <= 0 || (int)($s['amount_total'] ?? 0) !== $amt) {
        return ['ok' => false, 'card' => null, 'msg' => 'ギフト券のお支払いではありません。'];
    }
    if (($s['payment_status'] ?? '') !== 'paid' || ($s['status'] ?? '') !== 'complete') {
        return ['ok' => false, 'card' => null, 'msg' => 'お支払いがまだ完了していません。完了したら、このページを開き直すとコードが出ます。'];
    }
    $db = mind_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($c = $find()) { $db->exec('COMMIT'); return ['ok' => true, 'card' => $c, 'msg' => '']; }
        $now = mind_now();
        $toEmail = (string)($md['mind_gc_to_email'] ?? '');
        $db->prepare('INSERT INTO giftcards (code,session_id,amount,from_name,from_email,to_name,to_email,message,payment_intent,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([mind_gc_new_code(), $sid, $amt, mb_substr((string)($md['mind_gc_from_name'] ?? ''), 0, 80), (string)($md['mind_gc_from_email'] ?? ''),
                      mb_substr((string)($md['mind_gc_to_name'] ?? ''), 0, 80), filter_var($toEmail, FILTER_VALIDATE_EMAIL) ? $toEmail : '',
                      mb_substr((string)($md['mind_gc_message'] ?? ''), 0, 200), (string)(is_string($s['payment_intent'] ?? null) ? $s['payment_intent'] : ''),
                      $now, mind_gc_expiry($now)]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        if ($c = $find()) { return ['ok' => true, 'card' => $c, 'msg' => '']; }
        throw $e;
    }
    $c = $find();
    $ok = mind_gc_mails($c);
    $db->prepare('UPDATE giftcards SET mail_ok=? WHERE id=?')->execute([$ok ? 1 : 0, (int)$c['id']]);
    return ['ok' => true, 'card' => $find(), 'msg' => ''];
}

function mind_gc_how_text(array $c): string
{
    return "コード: " . mind_gc_fmt((string)$c['code']) . "\n"
        . "金額: " . number_format((int)$c['amount']) . "円（税込）\n"
        . "有効期限: " . mind_date_ja((string)$c['expires_at']) . " まで\n\n"
        . "■ 使い方\n"
        . "1. 本の一覧から、読みたい本を選びます\n   " . mind_abs('') . "\n"
        . "2. 「この本を応援して購入する」を押し、お名前とメールアドレスを入れます\n"
        . "3. 「ギフト券のコード」に上のコードを入れて進みます\n\n"
        . "残高は使い切るまでコードに残り、何冊にでも使えます。足りない分はカードで支払えます。\n"
        . "残高と有効期限は、こちらで確かめられます。\n" . mind_abs('giftcard/' . $c['code']) . "\n\n"
        . "有効期限を過ぎると使えなくなります。払い戻し・換金はできません。\n";
}

/** 買った人にコードの控えを、相手のメールアドレスがあれば相手にコードとメッセージを送る。両方送れたら true */
function mind_gc_mails(array $c): bool
{
    $sign = "--\n" . MIND_NAME . "（" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
    $from = (string)$c['from_name'];
    $toEmail = (string)$c['to_email'];
    $other = $toEmail !== '' && strtolower($toEmail) !== strtolower((string)$c['from_email']);
    $ok = true;
    if ($other) {
        $body = ((string)$c['to_name'] !== '' ? h2t((string)$c['to_name']) . ' 様' : 'ギフト券を受け取った方へ') . "\n\n"
            . $from . " 様から、" . MIND_NAME . " のギフト券が届きました。\n" . MIND_NAME . " の電子書籍の購入に使えます。\n\n"
            . ((string)$c['message'] !== '' ? "■ " . $from . " 様からのメッセージ\n" . (string)$c['message'] . "\n\n" : '')
            . mind_gc_how_text($c) . "\n" . $sign;
        $ok = mind_send_mail($toEmail, '【ギフト券】' . $from . ' 様から ' . MIND_NAME . ' のギフト券が届きました', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
    }
    $body = h2t($from) . " 様\n\n"
        . MIND_NAME . " のギフト券をご購入いただき、ありがとうございます。\n"
        . ($other ? "贈る相手（" . ((string)$c['to_name'] !== '' ? (string)$c['to_name'] . ' 様・' : '') . $toEmail . "）にも、コードとメッセージをメールでお送りしました。\n\n"
                  : "下のコードを、贈る相手にお渡しください。ご自分でも使えます。\n\n")
        . mind_gc_how_text($c) . "\n" . $sign;
    $ok2 = mind_send_mail((string)$c['from_email'], '【ご購入】' . MIND_NAME . ' ギフト券 ' . number_format((int)$c['amount']) . '円分のコード', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
    return $ok && $ok2;
}

/** コードを大きく見せる箱（購入のあとの画面と残高のページ） */
function mind_gc_code_html(array $c): string
{
    return '<p style="margin:0;padding:14px 10px;background:#f1f5f8;border-radius:10px;text-align:center;font:800 clamp(17px,5.4vw,26px)/1.4 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:.04em;overflow-wrap:anywhere">'
        . h(mind_gc_fmt((string)$c['code'])) . '</p>';
}

/** /mind/giftcard/done */
function mind_page_giftcard_done(): void
{
    mind_nocache();
    if (!MIND_GC_ON) { mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    $res = mind_gc_from_session((string)($_GET['session_id'] ?? ''));
    if (!$res['ok'] || !$res['card']) {
        mind_deny(402, 'お支払いを確かめています', $res['msg'] !== '' ? $res['msg'] : 'お支払いを確かめられませんでした。',
            '<p style="margin:10px 0 0" class="src">ご不明な点は ' . h(MIND_MAIL_FROM) . ' までお問い合わせください。</p>');
        return;
    }
    $c = $res['card'];
    header('Referrer-Policy: no-referrer');
    $sent = (string)$c['to_email'] !== '' && strtolower((string)$c['to_email']) !== strtolower((string)$c['from_email']);
    mind_head(MIND_NAME . ' ギフト券をご購入ありがとうございます', ['noindex' => true]);
    echo '<div class="wrap" style="max-width:760px"><h1>ギフト券をご購入ありがとうございます</h1>'
        . '<div class="panel"><p style="margin:0 0 8px">' . number_format((int)$c['amount']) . '円分（税込）のギフト券のコードです。<b>有効期限は ' . h(mind_date_ja((string)$c['expires_at'])) . ' まで</b>です。</p>'
        . mind_gc_code_html($c)
        . '<p class="src" style="margin:10px 0 0">' . (MIND_DEMO ? '見本のため、メールは送っていません。'
            : ($sent ? '同じコードを、あなたと、贈る相手（' . h((string)$c['to_email']) . '）にメールでお送りしました。' : '同じコードをメールでもお送りしました。贈る相手にお渡しください。ご自分でも使えます。')) . '</p>'
        . '<p style="margin:12px 0 0"><a class="btn" href="' . h(mind_url('giftcard/' . $c['code'])) . '">残高と使い方のページを開く</a></p></div>'
        . '<p class="src" style="margin:14px 0 0">コードを知っている人が使えます。贈る相手のほかには知らせないでください。払い戻し・換金はできません。</p></div>';
    mind_foot();
}

/** /mind/giftcard/<コード>: 残高・有効期限・使った記録 */
function mind_page_giftcard_show(string $raw): void
{
    mind_nocache();
    $code = mind_gc_norm($raw);
    $c = (MIND_GC_ON && $code !== '') ? mind_gc_by_code($code) : null;
    if (!$c) { mind_deny(404, 'ページが見つかりません', 'このギフト券は見つかりません。コードをもう一度お確かめください。'); return; }
    mind_gc_settle($c);
    header('Referrer-Policy: no-referrer');
    $expired = mind_gc_expired($c);
    $bal = mind_gc_balance($c);
    if ($bal > 0) {   // 本の購入ページで、コードを入れ直さなくてよいように覚える
        setcookie(MIND_GC_COOKIE, $code, ['expires' => strtotime((string)$c['expires_at']), 'path' => MIND_BASE . '/', 'httponly' => true, 'samesite' => 'Lax',
                                          'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')]);
    }
    $st = mind_db()->prepare("SELECT * FROM giftcard_uses WHERE card_id=? AND state IN ('held','used') ORDER BY id");
    $st->execute([(int)$c['id']]);
    $uses = $st->fetchAll();
    mind_head(MIND_NAME . ' ギフト券の残高', ['noindex' => true]);
    echo '<div class="wrap" style="max-width:760px"><p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ <a href="' . h(mind_url('giftcard')) . '">ギフト券</a> ＞ 残高</p>'
        . '<h1>' . h(MIND_NAME) . ' ギフト券の残高</h1><div class="panel">' . mind_gc_code_html($c);
    if ((int)$c['revoked'] === 1) {
        echo '<p style="margin:12px 0 0;font-weight:800">このギフト券は使えません。</p><p class="src" style="margin:4px 0 0">ご不明な点は ' . h(MIND_MAIL_FROM) . ' までお問い合わせください。</p>';
    } elseif ($expired) {
        echo '<p style="margin:12px 0 0;font-weight:800">有効期限（' . h(mind_date_ja((string)$c['expires_at'])) . '）を過ぎたため、使えません。</p>';
    } else {
        echo '<p style="margin:12px 0 0;font-size:20px;font-weight:800">残高 ' . number_format($bal) . '円<span style="font-size:14px;font-weight:400">（税込・発行 ' . number_format((int)$c['amount']) . '円）</span></p>'
            . '<p style="margin:4px 0 0"><b>有効期限: ' . h(mind_date_ja((string)$c['expires_at'])) . ' まで</b></p>';
        if ($bal > 0) { echo '<p style="margin:14px 0 0"><a class="btn buy" href="' . h(mind_url('')) . '">本を選ぶ</a></p>'; }
    }
    echo '</div>';
    if ($bal > 0) {
        echo '<h2>使い方</h2><div class="panel"><ol style="margin:0;padding-left:1.4em"><li><a href="' . h(mind_url('')) . '">本の一覧</a>から、読みたい本を選びます</li>'
            . '<li>「この本を応援して購入する」を押し、お名前とメールアドレスを入れます</li>'
            . '<li>「ギフト券のコード」に上のコードを入れて進みます（このページを開いたブラウザでは、コードが入った状態で出ます）</li></ol>'
            . '<p class="src" style="margin:10px 0 0">残高で足りれば、そのまま購入になります。足りない分は、カードで支払えます。払い戻し・換金はできません。</p></div>';
    }
    echo '<h2>使った記録</h2><div class="panel">';
    if (!$uses) { echo '<p style="margin:0" class="src">まだ使っていません。</p>'; }
    else {
        echo '<ul style="margin:0;padding-left:1.2em">';
        foreach ($uses as $u) {
            $b = mind_book((string)$u['book_slug']);
            echo '<li>' . h(mind_date_ja((string)$u['created_at'])) . '　『' . h($b['title'] ?? (string)$u['book_slug']) . '』　' . number_format((int)$u['amount']) . '円'
                . ((string)$u['state'] === 'held' ? '（お支払いの手続き中）' : '') . '</li>';
        }
        echo '</ul>';
    }
    echo '</div><p class="src" style="margin:14px 0 0">このページは、コードを知っている人だけが開けます。</p></div>';
    mind_foot();
}

/** ご利用案内（/mind/help）に出す節 */
function mind_gc_help_html(): string
{
    if (!MIND_GC_ON) { return ''; }
    return '<h2 id="giftcard">' . h(MIND_NAME) . ' ギフト券で贈る</h2><div class="panel">'
        . '<p style="margin:0 0 6px">' . h(MIND_NAME) . ' の本に使えるギフト券を、金額を選んで購入できます。16字のコードがメールで届き、贈った相手は、好きな本の購入の画面でコードを入れて使います。</p>'
        . '<p style="margin:0 0 10px">残高は使い切るまでコードに残り、足りない分はカードで支払えます。有効期限は発行の日から' . (int)MIND_GC_MONTHS . 'か月で、払い戻しはできません。</p>'
        . '<p style="margin:0"><a class="btn" href="' . h(mind_url('giftcard')) . '">ギフト券を見る</a></p></div>';
}

/** 管理画面の POST（do=gc_revoke／gc_restore・id）。扱ったら true */
function mind_gc_admin_post(string $do): bool
{
    if ($do !== 'gc_revoke' && $do !== 'gc_restore') { return false; }
    mind_gc_tables();
    mind_db()->prepare('UPDATE giftcards SET revoked=? WHERE id=?')->execute([$do === 'gc_revoke' ? 1 : 0, (int)($_POST['id'] ?? 0)]);
    return true;
}

/** 管理画面の一覧（発行・残高・未使用の残高の合計） */
function mind_gc_admin_html(string $csrfField): string
{
    if (!MIND_GC_ON) { return ''; }
    mind_gc_tables();
    $cs = mind_db()->query('SELECT * FROM giftcards ORDER BY id DESC LIMIT 500')->fetchAll();
    $sumAll = (int)mind_db()->query('SELECT COALESCE(SUM(amount),0) FROM giftcards')->fetchColumn();
    $live = 0;
    foreach (mind_db()->query('SELECT * FROM giftcards WHERE revoked=0 AND expires_at >= ' . mind_db()->quote(mind_now()))->fetchAll() as $c) { $live += mind_gc_remaining($c); }
    $o = '<h2 id="giftcards">ギフト券</h2>'
        . '<p style="margin:0 0 8px">発行した金額の合計 <b>' . number_format($sumAll) . '円</b>　／　いま使える未使用の残高の合計 <b>' . number_format($live) . '円</b></p>'
        . '<p class="src" style="margin:0 0 8px">有効期限は発行の日から' . (int)MIND_GC_MONTHS . 'か月（資金決済法の対象外にするため、6か月を超えないこと）。本の売上は、ギフト券が使われたときに「購入」に入ります。</p>'
        . '<div class="scroll"><table class="t"><tr><th>発行</th><th>コード</th><th>金額</th><th>残り</th><th>期限</th><th>買った人</th><th>贈る相手</th><th>メール送信</th><th></th></tr>';
    if (!$cs) { $o .= '<tr><td colspan="9" class="src">まだありません。</td></tr>'; }
    foreach ($cs as $c) {
        $state = (int)$c['revoked'] === 1 ? '<br><span style="color:#b3261e">止めている</span>' : (mind_gc_expired($c) ? '<br><span class="src">期限切れ</span>' : '');
        $o .= '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$c['created_at'], 0, 16)) . '</td>'
            . '<td style="white-space:nowrap"><a href="' . h(mind_url('giftcard/' . $c['code'])) . '">' . h(mind_gc_fmt((string)$c['code'])) . '</a>' . $state . '</td>'
            . '<td style="white-space:nowrap">' . number_format((int)$c['amount']) . '円</td><td style="white-space:nowrap">' . number_format(mind_gc_remaining($c)) . '円</td>'
            . '<td class="src" style="white-space:nowrap">' . h(substr((string)$c['expires_at'], 0, 10)) . '</td>'
            . '<td>' . h($c['from_name']) . '<br><span style="font-size:12.5px">' . h($c['from_email']) . '</span></td>'
            . '<td>' . h($c['to_name']) . ((string)$c['to_email'] !== '' ? '<br><span style="font-size:12.5px">' . h($c['to_email']) . '</span>' : '') . '</td>'
            . '<td>' . ((int)$c['mail_ok'] === 1 ? '送った' : '<span style="color:#b3261e">送れていない</span>') . '</td>'
            . '<td style="white-space:nowrap"><form method="post" action="' . h(mind_url('admin')) . '#giftcards">' . $csrfField . '<input type="hidden" name="id" value="' . (int)$c['id'] . '">'
            . ((int)$c['revoked'] === 1 ? '<button class="btn gray" name="do" value="gc_restore">使えるようにする</button>' : '<button class="btn gray" name="do" value="gc_revoke">止める</button>') . '</form></td></tr>';
    }
    return $o . '</table></div>';
}
