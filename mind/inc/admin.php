<?php
/**
 * X-Direct Kurage Mind — 管理画面（/mind/admin）と、道具から呼ぶ入口（/mind/admin/api）。
 *
 *   - パスワードは config.php の MIND_ADMIN_HASH（password_hash() の値）と password_verify で照合する。空なら入れない。
 *   - /mind/admin/api は、ヘッダー X-Mind-Token が config.php の MIND_API_TOKEN と同じときだけ動く（空なら閉じる）。
 *     scripts/invite.py --api と scripts/put_version.py --register が使う。
 *     （heteml は FastCGI で Authorization ヘッダーが落ちるので、自前のヘッダーにしている）
 *   - メールは送らない（招待の URL を出すだけ。送るのは人が確かめてから別にやる）。
 */
declare(strict_types=1);

if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

function mind_admin_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    $dir = MIND_DATA . '/sessions';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    if (is_dir($dir) && is_writable($dir)) { session_save_path($dir); }
    session_name('MINDADM');
    session_set_cookie_params(['lifetime' => 0, 'path' => MIND_BASE . '/admin',
        'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off'), 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
}

function mind_csrf_ok(): bool
{
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals((string)$_SESSION['csrf'], (string)$_POST['csrf']);
}

function mind_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h((string)$_SESSION['csrf']) . '">';
}

/* ------------------------------------------------------------------
 * /mind/admin/api
 * ------------------------------------------------------------------ */

function mind_admin_api(): void
{
    mind_nocache();
    header('Content-Type: application/json; charset=utf-8');
    $out = function (int $code, array $j): void {
        http_response_code($code);
        echo json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    };
    $tok = (string)($_SERVER['HTTP_X_MIND_TOKEN'] ?? '');
    if (MIND_API_TOKEN === '' || strlen(MIND_API_TOKEN) < 24 || !hash_equals(MIND_API_TOKEN, $tok)) {
        usleep(300000);
        $out(403, ['ok' => false, 'error' => 'forbidden']);
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, ['ok' => false, 'error' => 'POST で']); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, ['ok' => false, 'error' => 'JSON で送ってください']); return; }
    try {
        $res = mind_api_dispatch($in);
        $out($res['ok'] ? 200 : 400, $res);
    } catch (InvalidArgumentException $e) {
        $out(400, ['ok' => false, 'error' => $e->getMessage()]);
    }
}

/** 道具の入口の中身（/mind/admin/api と scripts/mind_cli.php が同じものを使う）。 */
function mind_api_dispatch(array $in): array
{
    switch ((string)($in['action'] ?? '')) {
        case 'invite':
            $days = isset($in['days']) && $in['days'] !== '' && $in['days'] !== null ? (int)$in['days'] : null;
            $r = mind_reader_create((string)($in['book'] ?? ''), 'invite', (string)($in['name'] ?? ''), (string)($in['company'] ?? ''),
                (string)($in['email'] ?? ''), $days, (string)($in['note'] ?? ''));
            return ['ok' => true, 'id' => (int)$r['id'], 'no' => mind_reader_no($r), 'url' => mind_reader_url($r), 'expires_at' => $r['expires_at']];
        case 'owner': // 管理API認証済みの場合だけ、購入・招待と別に所有者の閲覧権を発行する
            $r = mind_reader_create((string)($in['book'] ?? ''), 'owner', (string)($in['name'] ?? ''),
                (string)($in['company'] ?? ''), '', null, '所有者確認用');
            return ['ok' => true, 'id' => (int)$r['id'], 'no' => mind_reader_no($r), 'url' => mind_reader_url($r)];
        case 'comp': // 献本（2026-12-25 ユーザー「岡部さんが読めるリンクはっとく？」）。紹介のお礼で贈る本と同じ、売上に数えない読む権利（kind=purchase・purchases に入れない）
            $r = mind_reader_create((string)($in['book'] ?? ''), 'purchase', (string)($in['name'] ?? ''), (string)($in['company'] ?? ''),
                (string)($in['email'] ?? ''), null, (string)($in['note'] ?? '献本'));
            return ['ok' => true, 'id' => (int)$r['id'], 'no' => mind_reader_no($r), 'url' => mind_reader_url($r)];
        case 'book':
            $b = mind_book_save((string)($in['slug'] ?? ''), (string)($in['title'] ?? ''), (int)($in['price_yen'] ?? 0),
                (string)($in['status'] ?? 'public'), isset($in['description']) ? (string)$in['description'] : null,
                isset($in['subtitle']) ? (string)$in['subtitle'] : null, isset($in['author']) ? (string)$in['author'] : null,
                isset($in['price_limit']) && $in['price_limit'] !== '' ? (int)$in['price_limit'] : null,
                isset($in['invite_open']) && $in['invite_open'] !== '' ? (bool)$in['invite_open'] : null);
            return ['ok' => true, 'book' => $b];
        case 'status':   // 本の状態（public・preparing・hidden）だけを変える。book アクションは題名と価格も上書きするため（2026-12-26 準備中で題名を短く上書きした）
            $b = mind_book((string)($in['book'] ?? ''));
            if (!$b) { throw new InvalidArgumentException('本がありません'); }
            $st = (string)($in['status'] ?? '');
            if (!in_array($st, ['public', 'preparing', 'hidden'], true)) { throw new InvalidArgumentException('status は public・preparing・hidden のどれか'); }
            mind_db()->prepare('UPDATE books SET status=? WHERE slug=?')->execute([$st, $b['slug']]);
            $b = mind_book($b['slug']);
            return ['ok' => true, 'book' => $b['slug'], 'title' => $b['title'], 'price_yen' => (int)$b['price_yen'], 'status' => $b['status']];
        case 'mcp':   // 招待の人に AI の入口を許す・止める（token か id）。返すのは AI 用の URL
            mind_mcp_tables();
            $st = mind_db()->prepare('SELECT * FROM readers WHERE token=? OR id=?');
            $st->execute([(string)($in['token'] ?? ''), (int)($in['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) { throw new InvalidArgumentException('その読者はいません'); }
            $on = !isset($in['on']) || !empty($in['on']);
            mind_db()->prepare('UPDATE readers SET mcp_ok=? WHERE id=?')->execute([$on ? 1 : 0, (int)$r['id']]);
            $k = mind_mcp_key($r);
            return ['ok' => true, 'no' => mind_reader_no($r), 'kind' => $r['kind'], 'mcp_ok' => $on, 'mcp_url' => $k ? mind_mcp_url($k) : null];
        case 'epub':   // 招待の人に EPUB を許す・止める（token か id）
            mind_epub_tables();
            $st = mind_db()->prepare('SELECT * FROM readers WHERE token=? OR id=?');
            $st->execute([(string)($in['token'] ?? ''), (int)($in['id'] ?? 0)]);
            $r = $st->fetch();
            if (!$r) { throw new InvalidArgumentException('その読者はいません'); }
            $on = !isset($in['on']) || !empty($in['on']);
            mind_db()->prepare('UPDATE readers SET epub_ok=? WHERE id=?')->execute([$on ? 1 : 0, (int)$r['id']]);
            return ['ok' => true, 'no' => mind_reader_no($r), 'kind' => $r['kind'], 'epub_ok' => $on, 'epub_url' => $on || $r['kind'] === 'purchase' ? mind_abs('epub/' . $r['book_slug']) . '?k=' . $r['token'] : null];
        case 'ref_partner':   // 紹介パートナー（現金のお礼を選べる人）を足す・外す・並べる。足せるのは、そのメールで本を購入した人だけ・上限 MIND_REF_PARTNER_MAX 人（2026-12-27）
            mind_ref_tables();
            $list = fn() => mind_db()->query('SELECT email, note, created_at FROM ref_partners ORDER BY created_at')->fetchAll();
            $em = strtolower(trim((string)($in['email'] ?? '')));
            if ($em === '') { return ['ok' => true, 'partners' => $list(), 'max' => MIND_REF_PARTNER_MAX]; }
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('email が正しくありません'); }
            if (isset($in['on']) && !$in['on']) {
                mind_db()->prepare('DELETE FROM ref_partners WHERE email=?')->execute([$em]);
                return ['ok' => true, 'partners' => $list(), 'max' => MIND_REF_PARTNER_MAX];
            }
            $q = mind_db()->prepare("SELECT COUNT(*) FROM readers WHERE kind='purchase' AND revoked=0 AND lower(email)=?");
            $q->execute([$em]);
            if ((int)$q->fetchColumn() === 0) { throw new InvalidArgumentException('このメールで購入した本がありません（紹介リンクは購入した本の読むページに出ます）'); }
            if (!mind_ref_is_partner($em) && count($list()) >= MIND_REF_PARTNER_MAX) { throw new InvalidArgumentException('紹介パートナーは ' . MIND_REF_PARTNER_MAX . ' 人までです'); }
            mind_db()->prepare('INSERT OR IGNORE INTO ref_partners (email,note,created_at) VALUES (?,?,?)')->execute([$em, mb_substr((string)($in['note'] ?? ''), 0, 200), mind_now()]);
            return ['ok' => true, 'partners' => $list(), 'max' => MIND_REF_PARTNER_MAX];
        case 'ref_paid':   // 紹介の現金のお礼を払った記録（email の、現金を選んでまだ払っていない分をまとめて払い済みにする・2026-12-27）
            mind_ref_tables();
            $em = strtolower(trim((string)($in['email'] ?? '')));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('email を指定してください'); }
            $q = mind_db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(cash_yen),0) AS yen FROM referral_rewards WHERE email=? AND choice='cash' AND paid_at IS NULL");
            $q->execute([$em]);
            $t = $q->fetch();
            if (empty($in['go'])) { return ['ok' => true, 'email' => $em, 'unpaid' => (int)$t['n'], 'yen' => (int)$t['yen'], 'paid' => 0]; }   // go が無ければ数えるだけ
            mind_db()->prepare("UPDATE referral_rewards SET paid_at=?, pay_note=? WHERE email=? AND choice='cash' AND paid_at IS NULL")
                ->execute([mind_now(), mb_substr((string)($in['note'] ?? ''), 0, 200), $em]);
            return ['ok' => true, 'email' => $em, 'paid' => (int)$t['n'], 'yen' => (int)$t['yen']];
        case 'sold':     // 売れた件数（put_version.py が、買われていない本の版を上げないために見る）
            $b = mind_book((string)($in['book'] ?? ''));
            $st = mind_db()->prepare('SELECT COUNT(*) FROM purchases WHERE book_slug=?');
            $st->execute([(string)($in['book'] ?? '')]);
            return ['ok' => true, 'exists' => $b !== null, 'sold' => (int)$st->fetchColumn()];
        case 'version':
            $v = mind_version_add((string)($in['book'] ?? ''), (string)($in['version'] ?? ''), (string)($in['label'] ?? ''),
                !empty($in['is_draft']), (string)($in['published_at'] ?? ''));
            return ['ok' => true, 'version' => $v];
        case 'left':     // 先行応援価格の残りの本数だけを変える（price_limit＝いまの価格で売れた本数＋残り。2026-12-17 ユーザー「残り1本にして」）
            $b = mind_book((string)($in['book'] ?? ''));
            if (!$b) { throw new InvalidArgumentException('本がありません'); }
            $left = (int)($in['left'] ?? -1);
            if ($left < 0 || $left > 100000) { throw new InvalidArgumentException('left は 0 以上'); }
            $limit = mind_sold_at_price($b) + $left;
            mind_db()->prepare('UPDATE books SET price_limit=? WHERE slug=?')->execute([$limit, $b['slug']]);
            $b = mind_book($b['slug']);
            return ['ok' => true, 'book' => $b['slug'], 'price_limit' => $limit, 'left' => mind_left_at_price($b)];
        case 'next':     // 売り切れたら切り替える次の価格（税込）と本数。price=0 で取り消し
            $b = mind_book((string)($in['book'] ?? ''));
            if (!$b) { throw new InvalidArgumentException('本がありません'); }
            $np = (int)($in['price'] ?? 0); $nl = (int)($in['limit'] ?? 0);
            if ($np < 0 || $np > 10000000 || $nl < 0 || $nl > 100000 || ($np > 0 && $nl <= 0)) { throw new InvalidArgumentException('price（税込）と limit（本数）を正しく'); }
            mind_db()->prepare('UPDATE books SET next_price_yen=?, next_price_limit=? WHERE slug=?')->execute([$np, $np > 0 ? $nl : 0, $b['slug']]);
            mind_price_step($b['slug']);
            $b = mind_book($b['slug']);
            return ['ok' => true, 'book' => $b['slug'], 'price_yen' => (int)$b['price_yen'], 'left' => mind_left_at_price($b), 'next_price_yen' => (int)$b['next_price_yen'], 'next_price_limit' => (int)$b['next_price_limit']];
        case 'notes':    // 改訂の履歴に出す「変わったところ」だけを残す（メールは送らない）
            mind_version_set_notes((string)($in['book'] ?? ''), (string)($in['version'] ?? ''), (string)($in['notes'] ?? ''));
            return ['ok' => true, 'history' => mind_abs((string)($in['book'] ?? '') . '/history')];
        case 'notify':   // 版が上がったことを知らせる。send が無ければ宛先と文面を返すだけ
            $mark = isset($in['mark']) && is_array($in['mark']) ? $in['mark'] : [];
            return mind_version_notify((string)($in['book'] ?? ''), (string)($in['version'] ?? ''), (string)($in['notes'] ?? ''),
                (string)($in['who'] ?? 'purchase'), !empty($in['send']), $mark, (int)($in['limit'] ?? 20));
        case 'od_list':   // On Demand の応募の一覧（inc/ondemand.php）
            mind_od_tables();
            return ['ok' => true, 'requests' => mind_db()->query('SELECT id,email,title,detail,status,book_slug,reply,created_at,decided_at FROM od_requests ORDER BY id DESC LIMIT 500')->fetchAll()];
        case 'od_set':    // 応募の状態を変える（status・公開なら book に slug・reply・mail が真で応募した人に知らせる）
            return mind_od_set((int)($in['id'] ?? 0), (string)($in['status'] ?? ''), (string)($in['book'] ?? ''), (string)($in['reply'] ?? ''), !empty($in['mail']));
    }
    return ['ok' => false, 'error' => 'action は invite・book・status・sold・version・mcp・epub・notes・notify・od_list・od_set のどれか'];
}

/* ------------------------------------------------------------------
 * /mind/admin
 * ------------------------------------------------------------------ */

function mind_admin(): void
{
    mind_nocache();
    mind_admin_session();
    $msg = ''; $err = ''; $notice = null;   // $notice: お知らせの宛先と文面（確かめる画面）
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

    if (empty($_SESSION['mind_admin'])) {
        if ($post && isset($_POST['password'])) {
            if (MIND_ADMIN_HASH !== '' && mind_csrf_ok() && password_verify((string)$_POST['password'], MIND_ADMIN_HASH)) {
                session_regenerate_id(true);
                $_SESSION['mind_admin'] = 1;
                header('Location: ' . mind_url('admin'), true, 303);
                return;
            }
            usleep(800000);
            $err = MIND_ADMIN_HASH === '' ? 'config.php に MIND_ADMIN_HASH がありません。' : 'パスワードが違います。';
        }
        http_response_code($err !== '' ? 403 : 200);
        mind_head('管理画面｜' . MIND_NAME, ['noindex' => true]);
        echo '<div class="wrap" style="max-width:480px"><h1>管理画面</h1>' . ($err !== '' ? '<div class="alert">' . h($err) . '</div>' : '')
            . '<form class="f panel" method="post" action="' . h(mind_url('admin')) . '">' . mind_csrf_field()
            . '<label>パスワード<input type="password" name="password" required autocomplete="current-password"></label>'
            . '<p style="margin:14px 0 0"><button class="btn" type="submit">入る</button></p></form></div>';
        mind_foot();
        return;
    }

    if ($post) {
        if (!mind_csrf_ok()) {
            $err = '画面が古くなりました。開き直してからもう一度お試しください。';
        } else {
            try {
                $a = (string)($_POST['do'] ?? '');
                if ($a === 'logout') {
                    $_SESSION = [];
                    session_destroy();
                    header('Location: ' . mind_url('admin'), true, 303);
                    return;
                } elseif ($a === 'book') {
                    mind_book_save(strtolower(trim((string)$_POST['slug'])), (string)$_POST['title'], (int)$_POST['price_yen'],
                        (string)($_POST['status'] ?? 'public'), (string)($_POST['description'] ?? ''), null, null, (int)($_POST['price_limit'] ?? 0), !empty($_POST['invite_open']));
                    $msg = '本を保存しました。';
                } elseif ($a === 'version') {
                    $pub = trim(str_replace('T', ' ', (string)($_POST['published_at'] ?? '')));
                    mind_version_add((string)$_POST['book'], trim((string)$_POST['version']), (string)$_POST['label'], !empty($_POST['is_draft']), $pub);
                    $msg = '版を保存しました。';
                } elseif ($a === 'invite') {
                    $days = trim((string)($_POST['days'] ?? ''));
                    $r = mind_reader_create((string)$_POST['book'], 'invite', (string)$_POST['name'], (string)($_POST['company'] ?? ''),
                        (string)($_POST['email'] ?? ''), $days === '' ? null : (int)$days, (string)($_POST['note'] ?? ''));
                    $msg = '招待を作りました（' . mind_reader_no($r) . '）。URL: ' . mind_reader_url($r) . '　※メールは送っていません。';
                } elseif (($odMsg = mind_od_admin_post($a)) !== null) {
                    $msg = $odMsg;
                } elseif (mind_gc_admin_post($a)) {
                    $msg = 'ギフト券 #' . (int)($_POST['id'] ?? 0) . ' を' . ($a === 'gc_revoke' ? '止めました' : '使えるようにしました') . '。';
                } elseif ($a === 'rv_approve' || $a === 'rv_hide' || $a === 'rv_pending') {
                    mind_review_tables();
                    $to = ['rv_approve' => 'approved', 'rv_hide' => 'hidden', 'rv_pending' => 'pending'][$a];
                    mind_db()->prepare('UPDATE reviews SET status=? WHERE id=?')->execute([$to, (int)$_POST['id']]);
                    $msg = '評価 #' . (int)$_POST['id'] . ' を' . ['approved' => '公開しました', 'hidden' => '載せないようにしました', 'pending' => '確認待ちに戻しました'][$to] . '。';
                } elseif ($a === 'epub_on' || $a === 'epub_off') {
                    mind_epub_tables();
                    mind_db()->prepare('UPDATE readers SET epub_ok=? WHERE id=?')->execute([$a === 'epub_on' ? 1 : 0, (int)$_POST['id']]);
                    $msg = mind_reader_no(['id' => (int)$_POST['id']]) . ($a === 'epub_on' ? ' に EPUB を許しました。' : ' の EPUB を止めました。');
                } elseif ($a === 'mcp_on' || $a === 'mcp_off') {
                    mind_mcp_tables();
                    mind_db()->prepare('UPDATE readers SET mcp_ok=? WHERE id=?')->execute([$a === 'mcp_on' ? 1 : 0, (int)$_POST['id']]);
                    $msg = mind_reader_no(['id' => (int)$_POST['id']]) . ($a === 'mcp_on' ? ' に AI の入口を許しました。' : ' の AI の入口を止めました。');
                } elseif ($a === 'notify_preview' || $a === 'notify_send') {
                    // 版が上がったことのお知らせ: まず宛先と文面を見せ（preview）、同じ中身のときだけ送る（send）
                    $nb = (string)($_POST['book'] ?? ''); $nw = (string)($_POST['who'] ?? 'purchase'); $nn = (string)($_POST['notes'] ?? '');
                    $pv = mind_version_notify($nb, '', $nn, $nw, false);
                    $chk = hash('sha256', implode("\n", [$nb, $pv['version'], $nw, trim(str_replace("\r", '', $nn)), (string)($_SESSION['csrf'] ?? '')]));
                    if ($a === 'notify_send') {
                        if (!hash_equals($chk, (string)($_POST['check'] ?? ''))) { throw new InvalidArgumentException('確かめたあとで、版か文面が変わりました。もう一度「宛先と文面を見る」からやり直してください。'); }
                        $res = mind_version_notify($nb, $pv['version'], $nn, $nw, true);
                        $msg = '『' . (mind_book($nb)['title'] ?? $nb) . '』' . $res['label'] . 'のお知らせ: ' . count($res['sent']) . ' 通送りました。' . (MIND_DEMO ? '（見本のため、メールは送っていません。送った記録だけ残しました）' : '')
                            . ($res['failed'] ? '送れなかった ' . count($res['failed']) . ' 通（' . implode('・', array_column($res['failed'], 'email')) . '）。' : '')
                            . ((int)$res['remaining'] > 0 ? 'まだ ' . (int)$res['remaining'] . ' 通残っています。もう一度「宛先と文面を見る」から送ってください。' : '');
                    } else {
                        $notice = $pv + ['check' => $chk, 'notes' => $nn];
                    }
                } elseif ($a === 'revoke' || $a === 'unrevoke') {
                    mind_db()->prepare('UPDATE readers SET revoked=? WHERE id=?')->execute([$a === 'revoke' ? 1 : 0, (int)$_POST['id']]);
                    $msg = mind_reader_no(['id' => (int)$_POST['id']]) . ($a === 'revoke' ? ' を取り消しました。' : ' を元に戻しました。');
                }
            } catch (InvalidArgumentException $e) {
                $err = $e->getMessage();
            }
        }
    }

    $books = mind_books();
    mind_mcp_tables(); mind_epub_tables();   // 一覧に mcp_ok・epub_ok の列を出すため
    $since = date('Y-m-d H:i:s', time() - MIND_IP_DAYS * 86400);
    $st = mind_db()->prepare('SELECT r.*, COUNT(v.id) n, MAX(v.viewed_at) last_at,
                                     COUNT(DISTINCT CASE WHEN v.viewed_at>=? THEN v.ip END) ip7, COUNT(DISTINCT v.ip) ip_all
                              FROM readers r LEFT JOIN views v ON v.reader_id=r.id GROUP BY r.id ORDER BY r.id DESC LIMIT 2000');
    $st->execute([$since]);
    $readers = $st->fetchAll();
    $purchases = mind_db()->query('SELECT p.*, r.name, r.company FROM purchases p LEFT JOIN readers r ON r.id=p.reader_id ORDER BY p.id DESC LIMIT 500')->fetchAll();
    $latest = [];
    foreach ($books as $b) { $latest[$b['slug']] = mind_latest($b['slug']); }

    mind_head('管理画面｜' . MIND_NAME, ['noindex' => true]);
    echo '<div class="wrap" style="max-width:1200px"><div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">管理画面</h1>'
        . '<form method="post" action="' . h(mind_url('admin')) . '">' . mind_csrf_field() . '<button class="btn gray" name="do" value="logout">出る</button></form></div>'
        . '<p class="src"><a href="#books">本と版</a>｜<a href="#readers">読む権利</a>｜<a href="#purchases">購入</a>｜<a href="#giftcards">ギフト券</a>｜<a href="#ondemand">On Demand</a></p>';
    if ($msg !== '') { echo '<div class="note" style="overflow-wrap:anywhere">' . h($msg) . '</div>'; }
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    if ($notice) {   // お知らせ: 宛先と文面を確かめる（ここではまだ送っていない）
        $ppl = fn(array $rows): string => $rows ? implode('<br>', array_map(fn($r) => h($r['no'] . ' ' . ($r['kind'] === 'purchase' ? '購入' : '招待') . ' ' . $r['who'] . ' <' . $r['email'] . '>'), $rows)) : '<span class="src">いません</span>';
        echo '<div class="panel" id="notify-check" style="margin:12px 0"><b>お知らせを確かめる（まだ送っていません）</b>'
            . '<p style="margin:8px 0 0">本: ' . h($notice['book']) . '／知らせる版: ' . h($notice['label']) . '／宛先: ' . ($notice['who'] === 'all' ? '購入した人と招待の人' : '購入した人') . '</p>'
            . '<p style="margin:8px 0 0"><b>これから送る人（' . count($notice['targets']) . '）</b><br>' . $ppl($notice['targets']) . '</p>'
            . '<p style="margin:8px 0 0"><b>もう知らせた人（' . count($notice['already']) . '）</b><br>' . $ppl($notice['already']) . '</p>';
        if ($notice['targets']) {
            echo '<p style="margin:8px 0 0"><b>件名</b><br>' . h($notice['subject']) . '</p>'
                . '<p style="margin:8px 0 0"><b>本文</b>（1人目の文面。リンクはその人のものが入ります）</p>'
                . '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;border:1px solid #d8e3e2;border-radius:8px;padding:12px;margin:4px 0 0;font-size:14px">' . h($notice['body']) . '</pre>'
                . '<form method="post" action="' . h(mind_url('admin')) . '#books" style="margin:12px 0 0">' . mind_csrf_field()
                . '<input type="hidden" name="do" value="notify_send"><input type="hidden" name="book" value="' . h($notice['book']) . '">'
                . '<input type="hidden" name="who" value="' . h($notice['who']) . '"><input type="hidden" name="check" value="' . h($notice['check']) . '">'
                . '<textarea name="notes" hidden>' . h($notice['notes']) . '</textarea>'
                . '<button class="btn" type="submit">この文面で ' . count($notice['targets']) . ' 人に送る</button> <a href="' . h(mind_url('admin')) . '#notify">やめる</a></form>';
        }
        echo '</div>';
    }

    // ---- 本と版 ----
    echo '<h2 id="books">本と版</h2><div class="scroll"><table class="t"><tr><th>slug</th><th>書名</th><th>価格（税込）</th><th>状態</th><th>版（新しい順）</th><th>いま読まれる版</th></tr>';
    if (!$books) { echo '<tr><td colspan="6" class="src">まだありません。</td></tr>'; }
    foreach ($books as $b) {
        $vs = [];
        foreach (mind_versions($b['slug']) as $v) {
            $has = is_file(mind_version_dir($v) . '/index.html');
            $vs[] = h($v['version']) . '「' . h($v['label']) . '」' . ((int)$v['is_draft'] ? '下書き' : '<b>完全版</b>') . ' 公開 ' . h(substr((string)$v['published_at'], 0, 16))
                . ($has ? '' : ' <span class="warn">本文がない</span>');
        }
        $lv = $latest[$b['slug']];
        echo '<tr><td><a href="' . h(mind_url($b['slug'])) . '">' . h($b['slug']) . '</a></td><td>' . h($b['title']) . '</td><td>' . number_format((int)$b['price_yen']) . '円' . (mind_limit_applies($b) ? '<br><span class="src">先行応援価格 ' . (int)$b['price_limit'] . '本・残り ' . (int)mind_left_at_price($b) . '本</span>' : '') . '</td>'
            . '<td>' . (['public' => '公開', 'preparing' => '準備中（紹介だけ）'][$b['status']] ?? '紹介を出さない') . '</td><td style="font-size:13px">' . ($vs ? implode('<br>', $vs) : '<span class="src">まだ無い</span>') . '</td>'
            . '<td>' . ($lv ? h($lv['label']) . ((int)$lv['is_draft'] ? '（招待も読める）' : '（購入の人だけ）') : '—') . '</td></tr>';
    }
    echo '</table></div>';
    $bookOpts = '';
    foreach ($books as $b) { $bookOpts .= '<option value="' . h($b['slug']) . '">' . h($b['slug'] . '：' . $b['title']) . '</option>'; }
    $first = $books[0] ?? ['slug' => '', 'title' => '', 'price_yen' => 3000, 'status' => 'public', 'description' => '', 'price_limit' => 0, 'invite_open' => 1];
    echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px">'
        . '<form class="f panel" method="post" action="' . h(mind_url('admin')) . '#books">' . mind_csrf_field() . '<input type="hidden" name="do" value="book">'
        . '<b>本を作る・直す（同じ slug は上書き）</b>'
        . '<label>slug<input name="slug" required pattern="[a-z0-9][a-z0-9\-]{0,59}" value="' . h($first['slug']) . '"></label>'
        . '<label>書名<input name="title" required value="' . h($first['title']) . '"></label>'
        . '<label>価格（円・税込）<input type="number" name="price_yen" min="0" step="1" required value="' . (int)$first['price_yen'] . '"></label>'
        . '<label>先行応援価格の本数（この価格で売る本数・1口で1本。0 は上限なし）<input type="number" name="price_limit" min="0" step="1" value="' . (int)($first['price_limit'] ?? 0) . '"></label>'
        . '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="invite_open" value="1" style="width:auto"' . ((int)($first['invite_open'] ?? 1) === 1 ? ' checked' : '') . '>招待（下書きを無料で読む）を受け付ける。外すと購入した人だけが読める</label>'
        . '<label>状態<select name="status"><option value="public"' . ($first['status'] === 'public' ? ' selected' : '') . '>公開（紹介と購入を出す）</option>'
        . '<option value="preparing"' . ($first['status'] === 'preparing' ? ' selected' : '') . '>準備中（紹介は出す・購入はまだ）</option>'
        . '<option value="hidden"' . ($first['status'] === 'hidden' ? ' selected' : '') . '>紹介を出さない（読む権利は生きる）</option></select></label>'
        . '<label>説明（紹介ページに出す・本文は出さない）<textarea name="description" rows="4">' . h($first['description']) . '</textarea></label>'
        . '<p style="margin:12px 0 0"><button class="btn" type="submit">保存する</button></p></form>'
        . '<form class="f panel" method="post" action="' . h(mind_url('admin')) . '#books">' . mind_csrf_field() . '<input type="hidden" name="do" value="version">'
        . '<b>版を足す・直す</b><p class="src" style="margin:4px 0 0">本文は先に scripts/put_version.py で data/books/&lt;slug&gt;/&lt;版&gt;/ に置きます。</p>'
        . '<label>本<select name="book">' . $bookOpts . '</select></label>'
        . '<label>版（例 0.2・1.0）<input name="version" required pattern="[0-9]{1,3}(\.[0-9]{1,3}){0,3}"></label>'
        . '<label>版の表示（例 下書き 0.2版・1.0版）<input name="label" required></label>'
        . '<label style="font-weight:400"><input type="checkbox" name="is_draft" value="1" checked> 下書き（招待の人も読める）。外すと購入の人だけ</label>'
        . '<label>公開日時（空なら今）<input name="published_at" placeholder="2026-12-20 09:00"></label>'
        . '<p style="margin:12px 0 0"><button class="btn" type="submit">保存する</button></p></form>'
        . '<form class="f panel" method="post" action="' . h(mind_url('admin')) . '#readers">' . mind_csrf_field() . '<input type="hidden" name="do" value="invite">'
        . '<b>招待を作る（メールは送らない）</b>'
        . '<label>本<select name="book">' . $bookOpts . '</select></label>'
        . '<label>お名前<input name="name" required maxlength="80"></label>'
        . '<label>会社名<input name="company" maxlength="120"></label>'
        . '<label>メール<input type="email" name="email" maxlength="200"></label>'
        . '<label>期限（日数・空なら期限なし）<input type="number" name="days" min="1" step="1"></label>'
        . '<label>メモ<input name="note" maxlength="500"></label>'
        . '<p style="margin:12px 0 0"><button class="btn" type="submit">招待を作る</button></p></form>'
        . '<form class="f panel" id="notify" method="post" action="' . h(mind_url('admin')) . '#notify-check">' . mind_csrf_field() . '<input type="hidden" name="do" value="notify_preview">'
        . '<b>版が上がったことを知らせる</b><p class="src" style="margin:4px 0 0">いま読む人に出ている版を、メールで知らせます。同じ版は、同じ人に1回だけ送ります。次の画面で宛先と文面を確かめてから送ります。</p>'
        . '<label>本<select name="book">' . $bookOpts . '</select></label>'
        . '<label>宛先<select name="who"><option value="purchase">購入した人</option><option value="all">購入した人と、招待の人（下書きの版のあいだ）</option></select></label>'
        . '<label>変わったところ（そのままメールに入ります）<textarea name="notes" rows="6" required maxlength="4000" placeholder="1. 第13章に、守りの節を足しました。&#10;2. 付録Eに、3つのシステムを足しました。">' . h($notice['notes'] ?? '') . '</textarea></label>'
        . '<p style="margin:12px 0 0"><button class="btn" type="submit">宛先と文面を見る</button></p></form></div>';

    // ---- 読む権利 ----
    $now = mind_now();
    echo '<h2 id="readers">読む権利</h2><p class="src">' . MIND_IP_DAYS . '日の間に ' . MIND_IP_WARN . 'つ以上の IP から読まれたものに「IPが多い」の印を付けます（社外に共有されているかもしれません）。</p>'
        . '<div class="scroll"><table class="t" style="min-width:1500px"><tr><th>番号</th><th>種類</th><th>本</th><th>お名前・会社</th><th>メール</th><th>作った日</th><th>期限</th><th>最後に読んだ日</th><th>閲覧数</th><th>IP（' . MIND_IP_DAYS . '日／全期間）</th><th>状態</th><th>URL</th><th></th></tr>';
    if (!$readers) { echo '<tr><td colspan="13" class="src">まだありません。</td></tr>'; }
    foreach ($readers as $r) {
        $warn = (int)$r['ip7'] >= MIND_IP_WARN;
        $lv = $latest[$r['book_slug']] ?? null;
        $state = (int)$r['revoked'] ? '<span style="color:#b3261e">取り消し</span>'
            : ((!empty($r['expires_at']) && $r['expires_at'] < $now) ? '<span style="color:#b3261e">期限切れ</span>'
            : (($r['kind'] === 'invite' && $lv && !(int)$lv['is_draft']) ? '<span style="color:#8a5a00">完全版は読めない</span>' : '読める'));
        echo '<tr' . ($warn ? ' style="background:#fde8e7"' : '') . '><td style="white-space:nowrap">' . h(mind_reader_no($r)) . ($warn ? ' <span class="warn">IPが多い</span>' : '') . '</td>'
            . '<td>' . ($r['kind'] === 'purchase' ? '<b>購入</b>' : ($r['kind'] === 'owner' ? '所有者' : '招待')) . '</td><td>' . h($r['book_slug']) . '</td>'
            . '<td>' . h($r['name']) . '<br><span class="src">' . h($r['company']) . '</span></td><td style="font-size:12.5px;white-space:nowrap">' . h($r['email']) . '</td>'
            . '<td class="src" style="white-space:nowrap">' . h(substr((string)$r['created_at'], 0, 16)) . '</td>'
            . '<td class="src" style="white-space:nowrap">' . h($r['expires_at'] ? substr((string)$r['expires_at'], 0, 10) : 'なし') . '</td>'
            . '<td class="src" style="white-space:nowrap">' . h($r['last_at'] ? substr((string)$r['last_at'], 0, 16) : '—') . '</td>'
            . '<td>' . (int)$r['n'] . '</td><td><b>' . (int)$r['ip7'] . '</b>／' . (int)$r['ip_all'] . '</td><td style="white-space:nowrap">' . $state . '</td>'
            . '<td><input readonly onfocus="this.select()" value="' . h(mind_reader_url($r)) . '" style="width:300px;font-size:12px;padding:4px 6px;border:1px solid #cfdae4;border-radius:6px">'
            . ($r['note'] !== '' ? '<br><span class="src" style="font-size:12px">' . h($r['note']) . '</span>' : '') . '</td>'
            . '<td style="white-space:nowrap"><form method="post" action="' . h(mind_url('admin')) . '#readers">' . mind_csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . ((int)$r['revoked'] ? '<button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="unrevoke">戻す</button>'
                                   : '<button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="revoke" onclick="return confirm(\'取り消しますか？\')">取り消す</button>')
            . ($r['kind'] === 'invite' ? (!empty($r['mcp_ok']) ? ' <button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="mcp_off">AI を止める</button>'
                                                               : ' <button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="mcp_on">AI を許す</button>')
                                         . (!empty($r['epub_ok']) ? ' <button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="epub_off">EPUB を止める</button>'
                                                                  : ' <button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="epub_on">EPUB を許す</button>') : '')
            . '</form></td></tr>';
    }
    echo '</table></div>';

    // ---- 購入 ----
    echo '<h2 id="purchases">購入</h2><div class="scroll"><table class="t"><tr><th>日時</th><th>本</th><th>番号</th><th>お名前・会社</th><th>メール</th><th>金額</th><th>メール送信</th><th>Stripe</th></tr>';
    if (!$purchases) { echo '<tr><td colspan="8" class="src">まだありません。</td></tr>'; }
    foreach ($purchases as $p) {
        echo '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$p['created_at'], 0, 16)) . '</td><td>' . h($p['book_slug']) . '</td>'
            . '<td style="white-space:nowrap">' . h(mind_reader_no(['id' => (int)$p['reader_id']])) . '</td>'
            . '<td>' . h((string)$p['name']) . '<br><span class="src">' . h((string)$p['company']) . '</span></td><td style="font-size:12.5px">' . h($p['email']) . '</td>'
            . '<td style="white-space:nowrap">' . number_format((int)$p['amount']) . '円・' . (int)($p['qty'] ?? 1) . '口' . ((string)($p['version_label'] ?? '') !== '' ? '<br><span class="src">' . h($p['version_label']) . '</span>' : '') . ((string)($p['cert_token'] ?? '') !== '' ? '<br><a href="' . h(mind_url('cert/' . $p['cert_token'])) . '">証明書</a>' : '') . '</td><td>' . ((int)$p['mail_ok'] ? '送った' : '<span style="color:#b3261e">送れていない</span>') . '</td>'
            . '<td style="font-size:11.5px;overflow-wrap:anywhere;word-break:break-all;max-width:220px">' . h($p['session_id']) . '</td></tr>';
    }
    echo '</table></div>';

    echo mind_ref_admin_html();
    echo mind_gc_admin_html(mind_csrf_field());
    echo mind_od_admin_html(mind_csrf_field());

    // ---- 評価（購入した人の星とレビュー）----
    mind_review_tables();
    $rvs = mind_db()->query("SELECT * FROM reviews ORDER BY CASE status WHEN 'pending' THEN 0 ELSE 1 END, updated_at DESC LIMIT 500")->fetchAll();
    $stName = ['pending' => '<span class="warn" style="background:#e07a00">確認待ち</span>', 'approved' => '<b style="color:#0a7d75">公開中</b>', 'hidden' => '<span class="src">載せない</span>'];
    echo '<h2 id="reviews">評価</h2><div class="scroll"><table class="t"><tr><th>更新</th><th>本</th><th>読者</th><th>星・題・本文</th><th>状態</th><th></th></tr>';
    if (!$rvs) { echo '<tr><td colspan="6" class="src">まだありません。</td></tr>'; }
    foreach ($rvs as $x) {
        $btn = fn(string $do, string $t) => '<button class="btn gray" style="padding:4px 10px;font-size:13px" name="do" value="' . $do . '">' . $t . '</button> ';
        echo '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$x['updated_at'], 0, 16)) . '</td><td>' . h($x['book_slug']) . '<br><span class="src">' . h($x['version_label']) . '</span></td>'
            . '<td style="white-space:nowrap">' . h(mind_reader_no(['id' => (int)$x['reader_id']])) . '<br><span class="src">' . h(mind_review_name($x)) . '</span></td>'
            . '<td style="min-width:260px"><span style="color:#e0a100">' . mind_stars((int)$x['rating']) . '</span> <b>' . h($x['title']) . '</b><div style="white-space:pre-wrap;font-size:13px">' . h($x['body']) . '</div></td>'
            . '<td style="white-space:nowrap">' . ($stName[$x['status']] ?? h($x['status'])) . '</td>'
            . '<td style="white-space:nowrap"><form method="post" action="' . h(mind_url('admin')) . '#reviews">' . mind_csrf_field() . '<input type="hidden" name="id" value="' . (int)$x['id'] . '">'
            . ($x['status'] !== 'approved' ? $btn('rv_approve', '公開する') : '') . ($x['status'] !== 'hidden' ? $btn('rv_hide', '載せない') : '') . ($x['status'] !== 'pending' ? $btn('rv_pending', '確認待ちに戻す') : '')
            . '</form></td></tr>';
    }
    echo '</table></div></div>';
    mind_foot();
}
