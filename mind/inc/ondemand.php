<?php
/**
 * Kurage Mind On Demand — 作って欲しい本の依頼と、売れたときのお礼（2026-12-30 ユーザー指示）。
 *
 *   /mind/ondemand                 説明・依頼のフォーム・採用したテーマの一覧・決まり（検索に出す）
 *   /mind/ondemand/me/<鍵>         依頼した人のページ（依頼の状態・売れた冊数・お礼の残高・受け取り）。noindex
 *
 * 決まり（2026-12-30 ユーザー決定）
 *   - 依頼に費用はかからない。作るかどうかは当社が決める（採用・見送り・先の依頼に合流）
 *   - 採用して出した本が売れたら、依頼した人に、売れた本の税別価格の MIND_OD_PERCENT %（1口ごと）をお礼として積む
 *     （依頼した本人が買った分も数える）。積むのは、その本の限定の冊数が売り切れるまで（売り切れたら購入が無いので自然に止まる）
 *   - 本には依頼した人の名前を出さない（「企画: ◯◯さん」の表示はしない）。原稿も著作物も受け取らない。お礼は、本を広めてもらうことへの販売促進のお礼
 *     （同日 ユーザー「ほんとは宣伝してもらって宣伝広告費にしたいくらい」）。依頼した人のページに、公開した本ごとの X に貼る文（#PR 入り）を出す。
 *     宣伝をしなかった人にも、売れればお礼は積む（宣伝したかを確かめる手間を作らない）
 *   - 受け取りは、ギフト券ならいつでも（残高の全額を1枚に）。銀行振込は残高が MIND_OD_BANK_MIN 円以上のとき
 *     （申し込み → 月末にしめて翌月に払う。振込先は払う前にメールで聞く。払ったら管理画面で「払った」にする）
 *   - 価格・値上げは、ほかの本と同じ仕組みのまま（この部品では価格に触らない）。決まりの文は「売れると価格が上がる場合があります」
 *     （同日 ユーザー「全体上げるとは限らない。状況見て設定変える」。「売れると価格が上がります」と言い切らない）
 *   - On Demand の本が、紹介パートナー（現金を選べる審査済みの人）の紹介リンクから売れたときは、依頼した人と紹介した人で分け合う
 *     （2026-12-30 ユーザー「25%づつにしようか」→「それでいいよ」）。紹介した人の現金は税別価格の MIND_OD_REF_PERCENT %（1口分・inc/referral.php）、
 *     依頼した人のお礼は、5割からその額を引いた残り。合計は5割のまま。パートナーでない人の紹介（お礼は本）のときは、依頼した人は5割のまま
 *
 * 表
 *   od_people    依頼した人（メール1つに1行・ページの鍵）
 *   od_requests  依頼（new 受付／accepted 制作中／published 公開／declined 見送り／merged 先の依頼に合流）
 *   od_credits   お礼（購入1件に1行・purchases.session_id で重ねない）
 *   od_payouts   受け取り（gift＝ギフト券・bank＝銀行振込。requested／paid／cancelled）
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

if (!defined('MIND_OD_ON')) { define('MIND_OD_ON', true); }                         // false で On Demand を出さない
if (!defined('MIND_OD_NAME')) { define('MIND_OD_NAME', 'Kurage Mind On Demand'); }
if (!defined('MIND_OD_CATCH')) { define('MIND_OD_CATCH', 'みんなで作る電子書籍、みんなで稼ぐ電子書籍。'); }
if (!defined('MIND_OD_PERCENT')) { define('MIND_OD_PERCENT', 50); }                 // お礼の率（売れた本の1口の税別価格に対して）
if (!defined('MIND_OD_REF_PERCENT')) { define('MIND_OD_REF_PERCENT', 25); }         // 紹介パートナーの紹介リンクから売れたときの、紹介した人の現金の率（依頼した人の分から同じ額を引く）
if (!defined('MIND_OD_BANK_MIN')) { define('MIND_OD_BANK_MIN', 5000); }             // 銀行振込で受け取れる残高の下限
if (!defined('MIND_OD_EXAMPLE_PRICE')) { define('MIND_OD_EXAMPLE_PRICE', 1100); }   // 説明に出す例の価格（税込）

const MIND_OD_STATUS = ['new' => '受付', 'accepted' => '制作中', 'published' => '公開', 'declined' => '見送り', 'merged' => '先の依頼に合流'];
const MIND_OD_DAY_MAX = 5;   // 同じ IP・同じメールからの依頼は1日にここまで

function mind_od_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS od_people (
      email TEXT PRIMARY KEY,               -- 小文字のメール
      token TEXT NOT NULL UNIQUE,           -- /mind/ondemand/me/<token>
      name TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS od_requests (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      email TEXT NOT NULL,                  -- od_people.email
      title TEXT NOT NULL,                  -- 作って欲しい本（ひとことで）
      detail TEXT NOT NULL DEFAULT '',      -- 知りたいこと・だれ向けか
      status TEXT NOT NULL DEFAULT 'new',
      book_slug TEXT NOT NULL DEFAULT '',   -- 公開した本
      reply TEXT NOT NULL DEFAULT '',       -- 依頼した人への一言（見送りの理由など）
      ip TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL,
      decided_at TEXT
    );
    CREATE INDEX IF NOT EXISTS ix_od_req_email ON od_requests(email, id);
    CREATE INDEX IF NOT EXISTS ix_od_req_book ON od_requests(book_slug);
    CREATE TABLE IF NOT EXISTS od_credits (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      session_id TEXT NOT NULL UNIQUE,      -- 売れた購入（purchases.session_id）
      request_id INTEGER NOT NULL,
      email TEXT NOT NULL,
      book_slug TEXT NOT NULL,
      qty INTEGER NOT NULL,
      unit INTEGER NOT NULL,                -- 1口の価格（税込）
      yen INTEGER NOT NULL,                 -- お礼の額
      void INTEGER NOT NULL DEFAULT 0,      -- 1 で数えない（返金になった購入など）
      ref_yen INTEGER NOT NULL DEFAULT 0,   -- 紹介パートナーに回した額（この分を引いて yen に入れてある）
      mail_ok INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_od_credits_email ON od_credits(email, id);
    CREATE TABLE IF NOT EXISTS od_payouts (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      email TEXT NOT NULL,
      kind TEXT NOT NULL,                   -- gift／bank
      yen INTEGER NOT NULL,
      state TEXT NOT NULL,                  -- requested（振込の申し込み）／paid（渡した）／cancelled
      code TEXT NOT NULL DEFAULT '',        -- ギフト券のコード
      note TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL,
      paid_at TEXT
    );
    CREATE INDEX IF NOT EXISTS ix_od_payouts_email ON od_payouts(email, id);");
    if (!in_array('ref_yen', array_column(mind_db()->query('PRAGMA table_info(od_credits)')->fetchAll(), 'name'), true)) {
        mind_db()->exec('ALTER TABLE od_credits ADD COLUMN ref_yen INTEGER NOT NULL DEFAULT 0');
    }
    $done = true;
}

/** お礼の額（1口の税込価格 → 税別価格の MIND_OD_PERCENT %・円未満は切り捨て）× 口数 */
function mind_od_yen(int $unitIncl, int $qty = 1): int
{
    return intdiv(intdiv($unitIncl * 100 + 55, 110) * MIND_OD_PERCENT, 100) * max(1, $qty);
}

/** On Demand の依頼から生まれた本の slug（公開にした依頼の本・新しく公開にした順）。1回の表示で1度だけ引く */
function mind_od_book_slugs(): array
{
    static $c = null;
    if ($c !== null) { return $c; }
    if (!MIND_OD_ON) { return $c = []; }
    mind_od_tables();
    return $c = array_map('strval', mind_db()->query("SELECT book_slug FROM od_requests WHERE status='published' AND book_slug<>'' GROUP BY book_slug ORDER BY MAX(decided_at) DESC, MAX(id) DESC")->fetchAll(PDO::FETCH_COLUMN));
}

// 表紙の「On Demand」の印は、表紙の画像に描き込む（<本>/cover/cover.html の .odmark。2026-12-31 ユーザー指示「表紙の画像にも印を入れて」）。画面では重ねない

/** その本を依頼した人の依頼（公開にした依頼のうち、いちばん先のもの）。On Demand の本でなければ null */
function mind_od_request_of_book(string $slug): ?array
{
    if (!MIND_OD_ON || $slug === '') { return null; }
    mind_od_tables();
    $st = mind_db()->prepare("SELECT * FROM od_requests WHERE book_slug=? AND status='published' ORDER BY id LIMIT 1");
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

function mind_od_person(string $email): ?array
{
    mind_od_tables();
    $st = mind_db()->prepare('SELECT * FROM od_people WHERE email=?');
    $st->execute([strtolower(trim($email))]);
    return $st->fetch() ?: null;
}

function mind_od_person_by_token(string $tok): ?array
{
    if (!preg_match(MIND_TOKEN_RE, $tok)) { return null; }
    mind_od_tables();
    $st = mind_db()->prepare('SELECT * FROM od_people WHERE token=?');
    $st->execute([$tok]);
    return $st->fetch() ?: null;
}

function mind_od_me_url(array $person): string
{
    return mind_abs('ondemand/me/' . $person['token']);
}

/** 残高（積んだお礼 − 受け取った分・申し込み中の分） */
function mind_od_balance(string $email): array
{
    mind_od_tables();
    $em = strtolower(trim($email));
    $st = mind_db()->prepare('SELECT COALESCE(SUM(yen),0) FROM od_credits WHERE email=? AND void=0');
    $st->execute([$em]);
    $earned = (int)$st->fetchColumn();
    $st = mind_db()->prepare("SELECT COALESCE(SUM(yen),0) FROM od_payouts WHERE email=? AND state<>'cancelled'");
    $st->execute([$em]);
    $out = (int)$st->fetchColumn();
    return ['earned' => $earned, 'out' => $out, 'left' => $earned - $out];
}

function mind_od_sign(): string
{
    return "--\n" . MIND_OD_NAME . "（" . MIND_NAME . "・" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
}

/**
 * 購入を記録したあとに呼ぶ（lib.php の mind_purchase_record）。On Demand の本なら、依頼した人にお礼を積んでメールで知らせる。
 * $p は purchases の行。戻り値は作った od_credits の行か null
 */
function mind_od_credit(array $p): ?array
{
    $q = mind_od_request_of_book((string)($p['book_slug'] ?? ''));
    if (!$q) { return null; }
    $qty = max(1, (int)($p['qty'] ?? 1));
    $unit = intdiv((int)$p['amount'], $qty);
    // 紹介パートナーの紹介リンクから売れた購入は、紹介した人の現金の分を引く（紹介のお礼は、この前に作ってある）
    mind_ref_tables();
    $st = mind_db()->prepare('SELECT cash_yen FROM referral_rewards WHERE session_id=?');
    $st->execute([(string)$p['session_id']]);
    $refYen = max(0, (int)$st->fetchColumn());
    $yen = mind_od_yen($unit, $qty) - $refYen;
    if ($yen <= 0) { return null; }
    try {
        mind_db()->prepare('INSERT INTO od_credits (session_id,request_id,email,book_slug,qty,unit,yen,ref_yen,created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([(string)$p['session_id'], (int)$q['id'], (string)$q['email'], (string)$p['book_slug'], $qty, $unit, $yen, $refYen, mind_now()]);
    } catch (PDOException $e) {
        return null;   // 同じ購入ではもう積んである
    }
    $st = mind_db()->prepare('SELECT * FROM od_credits WHERE session_id=?');
    $st->execute([(string)$p['session_id']]);
    $c = $st->fetch() ?: null;
    $person = mind_od_person((string)$q['email']);
    if ($c && $person) {
        $b = mind_book((string)$p['book_slug']);
        $bal = mind_od_balance((string)$q['email']);
        $body = h2t((string)$person['name']) . " 様\n\n"
            . "ご依頼いただいた本『" . ($b['title'] ?? $p['book_slug']) . "』が、" . $qty . "冊 購入されました。\n"
            . ($refYen > 0 ? "紹介パートナーの紹介リンクからの購入のため、お礼は紹介した方と分け合います。\n" : '')
            . "お礼として " . number_format($yen) . "円 を積みました。いまの残高は " . number_format($bal['left']) . "円 です。\n\n"
            . "残高と受け取りは、あなたのページでご覧いただけます。\n" . mind_od_me_url($person) . "\n\n" . mind_od_sign();
        $ok = mind_send_mail((string)$q['email'], '【' . MIND_OD_NAME . '】ご依頼の本が購入されました', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
        mind_db()->prepare('UPDATE od_credits SET mail_ok=? WHERE id=?')->execute([$ok ? 1 : 0, (int)$c['id']]);
    }
    return $c;
}

/** 依頼を受け付ける。戻り値 ['ok'=>bool,'err'=>string,'person'=>?array,'request'=>?array] */
function mind_od_submit(array $f, string $ip): array
{
    mind_od_tables();
    $name = trim(str_replace(["\r", "\n"], ' ', (string)($f['name'] ?? '')));
    $email = strtolower(trim((string)($f['email'] ?? '')));
    $title = trim(preg_replace('/\s+/u', ' ', (string)($f['title'] ?? '')));
    $detail = trim(str_replace("\r", '', (string)($f['detail'] ?? '')));
    if ($title === '' || mb_strlen($title) > 80) { return ['ok' => false, 'err' => '作って欲しい本を、ひとことで入れてください（80字まで）。']; }
    if (mb_strlen($detail) > 1000) { return ['ok' => false, 'err' => '知りたいことは1000字までにしてください。']; }
    if ($name === '' || mb_strlen($name) > 80) { return ['ok' => false, 'err' => 'お名前を入れてください（80字まで）。']; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 200) { return ['ok' => false, 'err' => 'メールアドレスを正しく入れてください。']; }
    if (empty($f['agree'])) { return ['ok' => false, 'err' => '依頼の決まりをお読みのうえ、同意の欄に印を付けてください。']; }
    $db = mind_db();
    $since = date('Y-m-d H:i:s', time() - 86400);
    $st = $db->prepare('SELECT COUNT(*) FROM od_requests WHERE created_at>=? AND (ip=? OR email=?)');
    $st->execute([$since, $ip, $email]);
    if ((int)$st->fetchColumn() >= MIND_OD_DAY_MAX) { return ['ok' => false, 'err' => 'ご依頼が続いたため、いまは受け付けられません。時間をおいてお試しください。']; }
    $person = mind_od_person($email);
    if (!$person) {
        $db->prepare('INSERT OR IGNORE INTO od_people (email,token,name,created_at) VALUES (?,?,?,?)')->execute([$email, mind_new_token(), $name, mind_now()]);
        $person = mind_od_person($email);
    }
    $db->prepare('INSERT INTO od_requests (email,title,detail,ip,created_at) VALUES (?,?,?,?,?)')->execute([$email, $title, $detail, $ip, mind_now()]);
    $st = $db->prepare('SELECT * FROM od_requests WHERE id=?');
    $st->execute([(int)$db->lastInsertId()]);
    $q = $st->fetch();
    $body = h2t((string)$person['name']) . " 様\n\n"
        . MIND_OD_NAME . " にご依頼いただき、ありがとうございます。次の内容で受け付けました。\n\n"
        . "■ 作って欲しい本\n" . $title . "\n" . ($detail !== '' ? "\n■ 知りたいこと\n" . $detail . "\n" : '') . "\n"
        . "作るかどうかは、当社で確かめてからメールでお知らせします。採用した本が売れると、売れた本の税別価格の" . MIND_OD_PERCENT . "%をお礼としてお渡しします。\n\n"
        . "依頼の状態と、お礼の残高は、あなたのページでご覧いただけます（このページは、あなたお一人のためのものです）。\n" . mind_od_me_url($person) . "\n\n" . mind_od_sign();
    mind_send_mail($email, '【' . MIND_OD_NAME . '】ご依頼を受け付けました', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
    return ['ok' => true, 'err' => '', 'person' => $person, 'request' => $q];
}

/**
 * 依頼の状態を変える（管理画面・道具）。published は本の slug が要る。mail が真なら依頼した人に知らせる。
 * 同じ本には、公開の依頼を1つだけ（お礼を2人に積まない）
 */
function mind_od_set(int $id, string $status, string $slug = '', string $reply = '', bool $mail = true): array
{
    mind_od_tables();
    if (!isset(MIND_OD_STATUS[$status])) { throw new InvalidArgumentException('status は ' . implode('・', array_keys(MIND_OD_STATUS)) . ' のどれか'); }
    $st = mind_db()->prepare('SELECT * FROM od_requests WHERE id=?');
    $st->execute([$id]);
    $q = $st->fetch();
    if (!$q) { throw new InvalidArgumentException('依頼 #' . $id . ' がありません'); }
    $slug = strtolower(trim($slug));
    $reply = trim(str_replace("\r", '', $reply));
    $b = null;
    if ($status === 'published') {
        $b = $slug !== '' ? mind_book($slug) : null;
        if (!$b) { throw new InvalidArgumentException('公開にするには、出した本の slug が要ります（' . $slug . ' は本にありません）'); }
        $o = mind_od_request_of_book($slug);
        if ($o && (int)$o['id'] !== $id) { throw new InvalidArgumentException('この本は、依頼 #' . (int)$o['id'] . ' の本としてもう公開になっています'); }
    } else {
        $slug = '';
    }
    mind_db()->prepare('UPDATE od_requests SET status=?, book_slug=?, reply=?, decided_at=? WHERE id=?')->execute([$status, $slug, $reply, mind_now(), $id]);
    $mailOk = null;
    $person = mind_od_person((string)$q['email']);
    if ($mail && $person && $status !== 'new' && $status !== (string)$q['status']) {
        $line = [
            'accepted' => "ご依頼いただいた本を、作ることにしました。公開しましたら、あらためてお知らせします。",
            'published' => "ご依頼いただいた本を公開しました。\n\n『" . ($b['title'] ?? '') . "』\n" . mind_abs($slug) . "\n\nこの本が売れるたびに、税別価格の" . MIND_OD_PERCENT . "%をお礼として積みます（限定の冊数が売り切れるまで）。ご自身で購入された分も数えます。",
            'declined' => "ご依頼いただいた本は、今回は見送らせていただきます。",
            'merged' => "ご依頼いただいた本は、先にいただいた同じテーマの依頼と合わせて進めます（お礼は、先に依頼された方にお渡しします）。",
        ][$status];
        $body = h2t((string)$person['name']) . " 様\n\n" . MIND_OD_NAME . " にご依頼いただいた件のお知らせです。\n\n■ 作って欲しい本\n" . (string)$q['title'] . "\n\n"
            . $line . "\n" . ($reply !== '' ? "\n" . $reply . "\n" : '') . "\n"
            . ($status === 'published' ? "あなたのページに、X に貼れる紹介文（#PR 入り）を用意しました。この本を広めるときにお使いください。\n\n" : '')
            . "あなたのページ\n" . mind_od_me_url($person) . "\n\n" . mind_od_sign();
        $mailOk = mind_send_mail((string)$q['email'], '【' . MIND_OD_NAME . '】ご依頼の本について（' . MIND_OD_STATUS[$status] . '）', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
    }
    $st->execute([$id]);
    return ['ok' => true, 'request' => $st->fetch(), 'mail' => $mailOk];
}

/** ギフト券で受け取る（残高の全額を1枚に）。戻り値 ['ok'=>bool,'err'=>string,'code'=>string,'yen'=>int] */
function mind_od_take_gift(array $person): array
{
    if (!MIND_GC_ON) { return ['ok' => false, 'err' => 'いまはギフト券で受け取れません。', 'code' => '', 'yen' => 0]; }
    mind_od_tables();
    mind_gc_tables();
    $db = mind_db();
    $em = (string)$person['email'];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $yen = mind_od_balance($em)['left'];
        if ($yen <= 0) { $db->exec('ROLLBACK'); return ['ok' => false, 'err' => '受け取れる残高がありません。', 'code' => '', 'yen' => 0]; }
        $now = mind_now();
        $db->prepare("INSERT INTO od_payouts (email,kind,yen,state,created_at,paid_at) VALUES (?,'gift',?,'paid',?,?)")->execute([$em, $yen, $now, $now]);
        $pid = (int)$db->lastInsertId();
        $code = mind_gc_new_code();
        $db->prepare('INSERT INTO giftcards (code,session_id,amount,from_name,from_email,to_name,to_email,message,payment_intent,mail_ok,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([$code, 'od_payout_' . $pid, $yen, MIND_OD_NAME, MIND_MAIL_FROM, mb_substr((string)$person['name'], 0, 80), $em, MIND_OD_NAME . ' のお礼', '', 0, $now, mind_gc_expiry($now)]);
        $db->prepare('UPDATE od_payouts SET code=? WHERE id=?')->execute([$code, $pid]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    $c = mind_gc_by_code($code);
    $body = h2t((string)$person['name']) . " 様\n\n" . MIND_OD_NAME . " のお礼 " . number_format($yen) . "円 を、" . MIND_NAME . " ギフト券でお渡しします。\n\n"
        . ($c ? mind_gc_how_text($c) . "\n" : '') . mind_od_sign();
    $ok = mind_send_mail($em, '【' . MIND_OD_NAME . '】お礼のギフト券 ' . number_format($yen) . '円分', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
    $db->prepare('UPDATE giftcards SET mail_ok=? WHERE code=?')->execute([$ok ? 1 : 0, $code]);
    return ['ok' => true, 'err' => '', 'code' => $code, 'yen' => $yen];
}

/** 銀行振込を申し込む（残高の全額。MIND_OD_BANK_MIN 円以上のとき） */
function mind_od_take_bank(array $person): array
{
    mind_od_tables();
    $db = mind_db();
    $em = (string)$person['email'];
    $db->exec('BEGIN IMMEDIATE');
    try {
        $yen = mind_od_balance($em)['left'];
        if ($yen < MIND_OD_BANK_MIN) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'err' => '銀行振込は、残高が' . number_format(MIND_OD_BANK_MIN) . '円以上になってからお申し込みいただけます。', 'yen' => 0];
        }
        $db->prepare("INSERT INTO od_payouts (email,kind,yen,state,created_at) VALUES (?,'bank',?,'requested',?)")->execute([$em, $yen, mind_now()]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    $body = h2t((string)$person['name']) . " 様\n\n" . MIND_OD_NAME . " のお礼 " . number_format($yen) . "円 について、銀行振込のお申し込みを受け付けました。\n\n"
        . mind_od_bank_text() . "\n\n" . mind_od_sign();
    mind_send_mail($em, '【' . MIND_OD_NAME . '】銀行振込のお申し込みを受け付けました（' . number_format($yen) . '円）', $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
    return ['ok' => true, 'err' => '', 'yen' => $yen];
}

function mind_od_bank_text(): string
{
    return '銀行振込は、月末にしめて、翌月にお支払いします。振込先は、お支払いの前にメールでお伺いします。振込手数料は当社が負担します。';
}

/** 依頼の決まり（説明のページと、依頼した人のページで同じものを出す） */
function mind_od_terms(): array
{
    $ex = (int)MIND_OD_EXAMPLE_PRICE;
    return [
        '依頼に費用はかかりません。お一人で、いくつでも依頼できます。',
        '作るかどうかは、当社が決めます。実際に動かして確かめられるテーマだけを本にします。実在の方についての本、ほかの方の著作物をもとにする本、医療・法律・投資の助言にあたる本は、お受けできません。',
        '同じテーマの依頼が重なったときは、先に依頼された方の依頼として進めます。',
        '本は ' . mind_imprint_name() . ' が書いて出版します。著作権は当社にあり、本に依頼した方のお名前は出しません。',
        '本の価格は当社が決めます。売れると価格が上がる場合があります。',
        'お礼は、売れた本の税別価格の' . MIND_OD_PERCENT . '%です（税込' . number_format($ex) . '円の本なら、1冊につき' . number_format(mind_od_yen($ex)) . '円）。依頼した方がご自身で購入された分も数えます。',
        '当社の紹介パートナーの紹介リンクから売れた分は、紹介した方と分け合うため、お礼は税別価格の' . (MIND_OD_PERCENT - MIND_OD_REF_PERCENT) . '%です。',
        'お礼を積むのは、その本の限定の冊数が売り切れるまでです。返金になった購入は数えません。',
        'お礼は、' . MIND_NAME . ' ギフト券ならいつでも受け取れます（ギフト券の有効期限は発行の日から' . (int)MIND_GC_MONTHS . 'か月）。銀行振込は、残高が' . number_format(MIND_OD_BANK_MIN) . '円以上になってから申し込めます。' . mind_od_bank_text(),
        '公開された本は、あなたのページにある紹介文で広めてください。売れるとお礼を受け取ることが分かるように、投稿には「#PR」を付けます（紹介文には入っています）。',
        'お礼は、本を広めていただくことへの販売促進のお礼です。原稿や著作物をいただくものではありません。収入を約束するものではありません。',
    ];
}

function mind_od_faq(): array
{
    return [
        ['どんな本を頼めますか。', 'AI やソフトの使い方、仕事の進め方など、当社が実際に動かして確かめられるテーマです。たとえば「Claude Code で動画を編集する方法」「Skill で業務を自動で進める方法」のような本です。'],
        ['費用はかかりますか。', '依頼に費用はかかりません。本を読むときは、ほかの方と同じように購入します。'],
        ['お礼はいくらですか。', '売れた本の税別価格の' . MIND_OD_PERCENT . '%です。税込' . number_format((int)MIND_OD_EXAMPLE_PRICE) . '円の本なら、1冊につき' . number_format(mind_od_yen((int)MIND_OD_EXAMPLE_PRICE)) . '円です。当社の紹介パートナーの紹介リンクから売れた分は、紹介した方と分け合うため、税別価格の' . (MIND_OD_PERCENT - MIND_OD_REF_PERCENT) . '%です。'],
        ['自分で買ってもよいですか。', 'はい。応援の気持ち、読みたい気持ちからご自身で購入された分も、お礼に数えます。'],
        ['依頼したら、必ず本になりますか。', '作るかどうかは当社が決めます。結果は、依頼のときのメールアドレスにお知らせします。'],
        ['お礼はどう受け取りますか。', MIND_NAME . ' ギフト券ならいつでも、銀行振込は残高が' . number_format(MIND_OD_BANK_MIN) . '円以上になってから受け取れます。依頼のあとに届く、あなたのページから選びます。'],
    ];
}

/** 採用した依頼（制作中・公開）。一覧に出すのはテーマと状態だけ（依頼した人の名前・メールは出さない） */
function mind_od_public_list(int $limit = 60): array
{
    mind_od_tables();
    return mind_db()->query("SELECT id,title,status,book_slug,decided_at FROM od_requests WHERE status IN ('accepted','published') ORDER BY decided_at DESC, id DESC LIMIT " . (int)$limit)->fetchAll();
}

/** 例として出す本（これまでに「こういう本がほしい」という声にこたえて作った本・2026-12-30 ユーザー指示） */
if (!defined('MIND_OD_SAMPLES')) { define('MIND_OD_SAMPLES', ['claude-code-shigoto', 'copilot-mae', 'qr-system']); }

/** 挿絵（mind/img/ondemand/<名前>.jpg・scripts/ondemand_illust_prompt.txt で作る）。ファイルが無ければ '' */
function mind_od_img(string $name): string
{
    $f = dirname(__DIR__) . '/img/ondemand/' . $name . '.jpg';
    return is_file($f) ? mind_url('img/ondemand/' . $name . '.jpg') . '?v=' . filemtime($f) : '';
}

/** Mind のトップに出す On Demand の紹介（絵・コピー・3つの要点・入口。2026-12-30 ユーザー指示「ページ内でもondemandの紹介を」） */
function mind_od_top_html(string $books = ''): string
{
    $img = mind_od_img('hero');
    $u = h(mind_url('ondemand')) . '#ref=mind-top';
    $book = mind_book('mind-on-demand');
    $bcv = $book ? mind_public_image_url('mind-on-demand', 'cover.jpg') : '';
    return '<style>.odt{margin:0 0 22px;padding:20px 22px;border:1px solid #d9e6e3;border-radius:16px;background:linear-gradient(135deg,#f0fbf8,#fffbf0);display:flex;gap:22px;align-items:center}'
        . '.odt-t{flex:1 1 0;min-width:0}.odt-k{margin:0;font-size:12px;font-weight:800;letter-spacing:.08em;color:#0a8f85}.odt h2{margin:4px 0 8px;font-size:23px;line-height:1.45;color:#17242b;border:0;padding:0}'
        . '.odt-p{margin:0 0 10px;font-size:14.5px;line-height:1.9;color:#3c4a55}.odt ul{margin:0 0 14px;padding:0;list-style:none;display:flex;flex-wrap:wrap;gap:8px}'
        . '.odt li{padding:5px 12px;border-radius:999px;background:#fff;border:1px solid #d9e6e3;font-size:13px;font-weight:700;color:#17242b}'
        . '.odt-b{display:inline-block;padding:11px 20px;border-radius:999px;background:#0a9a8f;color:#fff;font-weight:800;font-size:15px;text-decoration:none}'
        . '.odt-bk{display:flex;gap:14px;align-items:center;margin:16px 0 0;padding:12px 14px;border:1px solid #d9e6e3;border-radius:12px;background:#fff;text-decoration:none;color:#17242b;max-width:560px}.odt-bk img{flex:0 0 78px;width:78px;height:auto;border-radius:3px;box-shadow:0 3px 10px rgba(11,60,120,.2)}.odt-bk>span{display:flex;flex-direction:column;gap:3px;min-width:0}.odt-bk small{font-size:12px;font-weight:800;color:#0a8f85}.odt-bk b{font-size:15.5px;line-height:1.5}.odt-bp{font-size:12.5px;color:#5b6b78;line-height:1.6}.odt-bk u{font-size:13.5px;font-weight:700;color:#0b6bcb}.odt-i{flex:0 0 300px;max-width:38%}.odt-i img{width:100%;height:auto;display:block;border-radius:12px}'
        . '@media (max-width:760px){.odt{flex-direction:column-reverse;align-items:stretch;padding:16px;gap:14px}.odt h2{font-size:19.5px}.odt-i{flex:none;max-width:none}}</style>'
        . '<section class="odt" aria-labelledby="odt-h"><div class="odt-t"><p class="odt-k">' . h(MIND_OD_NAME) . '</p>'
        . '<h2 id="odt-h">みんなで作る電子書籍、みんなで稼ぐ電子書籍。</h2>'
        . '<p class="odt-p">「こういう本を作って欲しい」を送ってください。' . h(mind_imprint_name()) . ' が、実際に動かして確かめたうえで電子書籍にします。その本が売れると、税別価格の' . MIND_OD_PERCENT . '%を、依頼した方にお礼としてお渡しします。</p>'
        . '<ul><li>依頼に費用はかかりません</li><li>売れたら税別価格の' . MIND_OD_PERCENT . '%をお礼に</li><li>書くのも売るのも当社です</li></ul>'
        . '<a class="odt-b" href="' . $u . '">作って欲しい本を依頼する</a>'
        // 2026-12-31 ユーザー指示「このエリアで…の書籍を紹介してよ。しくみをまとめた本を見る の横に、表紙画像表示させて」
        . ($book && ($book['status'] ?? '') === 'public' ? '<a class="odt-bk" href="' . h(mind_url('mind-on-demand')) . '#ref=mind-top">'
            . ($bcv !== '' ? '<img src="' . h($bcv) . '" width="960" height="1536" loading="lazy" alt="『' . h($book['title']) . '』の表紙">' : '')
            . '<span><small>このしくみをまとめた本</small><b>' . h($book['title']) . '</b>'
            . '<span class="odt-bp">' . number_format((int)$book['price_yen']) . '円（税込）・依頼のしかた、お礼の計算、受け取り方まで</span>'
            . '<u>しくみをまとめた本を見る</u></span></a>' : '')
        . '</div>' . ($img !== '' ? '<a class="odt-i" href="' . $u . '"><img src="' . h($img) . '" width="960" height="800" loading="lazy" alt="輪になった人たちが本を手にし、クラゲから光が届いている挿絵"></a>' : '')
        . '</section>'
        // 2026-12-31 ユーザー指示「mindのページに、ondemandのコーナー作って、その下に、今の一覧」: 依頼から生まれた本を、紹介のすぐ下に並べる
        . ($books !== '' ? '<section class="odb" aria-labelledby="odb-h"><style>.odb{margin:0 0 30px}.odb h2,.mst-all{margin:0 0 4px;font-size:21px;border:0;padding:0}.odb>p{margin:0 0 14px;color:#5b6b78;font-size:14px}.mst-all{margin:0 0 14px;padding-top:22px;border-top:1px solid #e3eaef}</style>'
            . '<h2 id="odb-h">' . h(MIND_OD_NAME) . ' から生まれた本</h2><p>読者の方の「作って欲しい本」の依頼から作った本です。表紙に「On Demand」の印があります。</p>'
            . '<ul class="mst">' . $books . '</ul></section>' : '');
}

// 2026-12-30 ユーザー「もっとページデザインのクオリティ上げてほしい」「電子書籍を通じて、AIによる力の恩恵をみんなで分かち合うイメージ」
const MIND_OD_CSS = '.od{max-width:1040px;margin:0 auto;padding:18px 16px 40px}.od h2{font-size:24px;line-height:1.4;margin:0 0 6px;border:0;padding:0}'
    . '.od-kick{margin:0 0 6px;font-size:12.5px;font-weight:800;letter-spacing:.14em;color:#0a9a8f}'
    . '.od-hero{display:grid;grid-template-columns:1.05fr 1fr;gap:28px;align-items:center;margin:10px 0 0;padding:34px 34px;border-radius:22px;background:linear-gradient(135deg,#e9f7f5 0%,#fff 46%,#fff6dc 100%);border:1px solid #d7ebe8;overflow:hidden}'
    . '.od-hero h1{margin:0 0 10px;font-size:19px;font-weight:800;color:#0f2a3a;letter-spacing:.02em}'
    . '.od-catch{margin:0 0 16px;font-size:34px;line-height:1.35;font-weight:900;color:#0f2a3a}.od-catch span{display:block}.od-catch b{background:linear-gradient(transparent 62%,#ffe08a 62%);font-weight:900}'
    . '.od-lead{margin:0 0 18px;font-size:16.5px;line-height:1.9;color:#243847}'
    . '.od-cta{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.od-cta .btn{font-size:17px;padding:14px 26px;border-radius:999px;box-shadow:0 8px 20px rgba(10,154,143,.25)}.od-cta a.sub{font-weight:700}'
    . '.od-hero img{width:100%;height:auto;display:block;border-radius:16px;box-shadow:0 14px 34px rgba(15,42,58,.14)}'
    . '.od-sec{margin:46px 0 0}.od-sub{margin:0 0 18px;color:#45586a;line-height:1.9}'
    . '.od-3{display:grid;grid-template-columns:repeat(3,1fr);gap:14px}'
    . '.od-card{background:#fff;border:1px solid #e0e8ef;border-radius:16px;padding:20px 20px 18px;box-shadow:0 4px 14px rgba(15,42,58,.05)}'
    . '.od-card .no{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:50%;background:#0a9a8f;color:#fff;font-weight:800;font-size:15px;margin:0 0 10px}'
    . '.od-card h3{margin:0 0 6px;font-size:17.5px;line-height:1.5;color:#0f2a3a}.od-card p{margin:0;font-size:14.5px;line-height:1.85;color:#3b4d5c}'
    . '.od-rate{display:grid;grid-template-columns:auto 1fr;gap:26px;align-items:center;background:#0f2a3a;color:#fff;border-radius:22px;padding:30px 34px}'
    . '.od-rate .n{font-size:76px;line-height:1;font-weight:900;color:#ffd35a;white-space:nowrap}.od-rate .n small{font-size:30px}'
    . '.od-rate h2{color:#fff;font-size:22px;margin:0 0 8px}.od-rate p{margin:0 0 4px;line-height:1.85;color:#dbe7ee;font-size:15.5px}.od-rate p b{color:#fff}'
    . '.od-flow{display:grid;grid-template-columns:1fr 1.1fr;gap:28px;align-items:center}.od-flow img,.od-share img{width:100%;height:auto;display:block;border-radius:16px;box-shadow:0 10px 26px rgba(15,42,58,.10)}'
    . '.od-steps{list-style:none;margin:0;padding:0;counter-reset:s}.od-steps li{position:relative;counter-increment:s;padding:0 0 16px 50px;line-height:1.75;font-size:15.5px}'
    . '.od-steps li:before{content:counter(s);position:absolute;left:0;top:-2px;width:34px;height:34px;border-radius:50%;background:#e4f5f3;color:#0a7d75;font-weight:800;display:flex;align-items:center;justify-content:center}'
    . '.od-steps li:after{content:"";position:absolute;left:16px;top:34px;bottom:0;width:2px;background:#d5ebe8}.od-steps li:last-child{padding-bottom:0}.od-steps li:last-child:after{display:none}.od-steps b{color:#0f2a3a}'
    . '.od-books{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}'
    . '.od-book{display:flex;gap:14px;align-items:flex-start;background:#fff;border:1px solid #e0e8ef;border-radius:16px;padding:16px;text-decoration:none;color:inherit;box-shadow:0 4px 14px rgba(15,42,58,.05)}'
    . '.od-book:hover{border-color:#0a9a8f}.od-book img{width:84px;height:auto;flex:0 0 auto;border-radius:6px;box-shadow:0 6px 16px rgba(15,42,58,.18)}'
    . '.od-book .v{display:inline-block;margin:0 0 6px;padding:2px 9px;border-radius:999px;background:#fff3cf;color:#7a5600;font-size:12px;font-weight:800}'
    . '.od-book .t{display:block;font-weight:800;line-height:1.55;font-size:15px;color:#0f2a3a}.od-book .m{display:block;margin-top:6px;font-size:13px;color:#0a7d75;font-weight:700}'
    . '.od-share{display:grid;grid-template-columns:1.1fr 1fr;gap:28px;align-items:center}.od-share p{line-height:1.95;margin:0 0 10px}'
    . '.od-form{background:#fff;border:2px solid #0a9a8f;border-radius:20px;padding:26px 26px 24px;box-shadow:0 12px 30px rgba(10,154,143,.12)}.od-form form.f{margin:0}.od-form .btn{font-size:17px;padding:14px 28px;border-radius:999px}'
    . '.od-terms{background:#fff;border:1px solid #e0e8ef;border-radius:16px;padding:20px 22px}.od-terms ol{margin:0;padding-left:1.4em}.od-terms li{margin:0 0 7px;font-size:14.5px;line-height:1.85;color:#3b4d5c}'
    . '.od-faq details{background:#fff;border:1px solid #e0e8ef;border-radius:14px;padding:14px 18px;margin:0 0 10px}.od-faq summary{font-weight:800;cursor:pointer;color:#0f2a3a;line-height:1.6}.od-faq details p{margin:10px 0 0;line-height:1.9;color:#3b4d5c}'
    . '.od-list{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:8px}.od-list li{background:#fff;border:1px solid #d7ebe8;border-radius:999px;padding:7px 14px;font-size:14.5px}'
    . '.od-list .st{margin-left:8px;font-size:12px;font-weight:800;color:#0a7d75}'
    . '@media (max-width:820px){.od-hero{grid-template-columns:1fr;padding:24px 20px}.od-catch{font-size:26px}.od-3,.od-books{grid-template-columns:1fr}.od-rate{grid-template-columns:1fr;padding:24px 22px;gap:12px}.od-rate .n{font-size:60px}'
    . '.od-flow,.od-share{grid-template-columns:1fr}.od-form{padding:20px 16px}.od h2{font-size:21px}}';

/** /mind/ondemand */
function mind_page_ondemand(): void
{
    if (!MIND_OD_ON) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    header('Cache-Control: private, no-store');
    $f = ['title' => '', 'detail' => '', 'name' => '', 'email' => ''];
    $err = ''; $done = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        foreach ($f as $k => $_) { $f[$k] = (string)($_POST[$k] ?? ''); }
        if ((string)($_POST['website'] ?? '') !== '') {   // 機械の書き込み: 受け付けたことにして何もしない
            $done = ['person' => null];
        } else {
            $res = mind_od_submit($f + ['agree' => !empty($_POST['agree'])], mind_client_ip());
            if ($res['ok']) { $done = $res; } else { $err = $res['err']; }
        }
    }
    $ex = (int)MIND_OD_EXAMPLE_PRICE;
    $faq = mind_od_faq();
    $canon = mind_abs('ondemand');
    $desc = '作って欲しい電子書籍を依頼すると、' . mind_imprint_name() . ' が本にします。依頼に費用はかからず、その本が売れると、税別価格の' . MIND_OD_PERCENT . '%を依頼した方にお渡しします。';
    $hero = mind_od_img('hero');
    $ogp = is_file(dirname(__DIR__) . '/img/ondemand/ogp.jpg') ? mind_abs('img/ondemand/ogp.jpg') . '?v=' . filemtime(dirname(__DIR__) . '/img/ondemand/ogp.jpg') : '';
    $opt = [
        'desc' => $desc,
        'canonical' => $canon,
        'og_title' => MIND_OD_NAME . '｜' . MIND_OD_CATCH,
        'jsonld' => [
            mind_crumb_ld([[MIND_NAME, mind_abs('')], [MIND_OD_NAME, $canon]]),
            ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)],
        ],
    ];
    if ($ogp !== '') { $opt['image'] = $ogp; }
    mind_head(MIND_OD_NAME . '｜' . MIND_OD_CATCH . '｜' . MIND_NAME, $opt);
    $shareT = '【' . MIND_OD_NAME . '】' . MIND_OD_CATCH . "\n" . '作って欲しい本を依頼すると、' . mind_imprint_name() . ' が電子書籍にします。その本が売れると、税別価格の' . MIND_OD_PERCENT . '%を依頼した方へ。';
    $parts = preg_split('/(?<=、)/u', MIND_OD_CATCH, 2);
    echo '<style>' . MIND_OD_CSS . '</style><div class="od">'
        . '<p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ' . h(MIND_OD_NAME) . '</p>';
    if ($done) {
        echo '<div class="note" id="done" style="margin-top:12px">ご依頼を受け付けました。入力されたメールアドレスに、受け付けの内容と、あなたのページのリンクをお送りしました。</div>';
        if (MIND_DEMO && !empty($done['person'])) {   // 見本: メールを送らないので、ページのリンクを画面に出す
            echo '<div class="panel"><p style="margin:0 0 8px">見本のため、メールは送らずに、あなたのページのリンクをここに出します。</p><p style="margin:0"><a class="btn" href="' . h(mind_od_me_url($done['person'])) . '">あなたのページを開く</a></p></div>';
        } else {
            echo '<div class="panel"><p style="margin:0">数分たっても届かない場合は、迷惑メールのフォルダもご確認ください。差出人は ' . h(MIND_MAIL_FROM) . ' です。</p></div>';
        }
        $f = ['title' => '', 'detail' => '', 'name' => '', 'email' => ''];
    }
    echo '<header class="od-hero"><div><p class="od-kick">作って欲しい本を、依頼する</p><h1>' . h(MIND_OD_NAME) . '</h1>'
        . '<p class="od-catch">' . implode('', array_map(fn($x) => '<span>' . h($x) . '</span>', $parts ?: [MIND_OD_CATCH])) . '</p>'
        . '<p class="od-lead">「こんな本がほしい」「こういう本を読みたい」を送ってください。' . h(mind_imprint_name()) . ' が、実際に動かして確かめたうえで電子書籍にします。その本が売れると、税別価格の' . MIND_OD_PERCENT . '%を、依頼した方にお礼としてお渡しします。</p>'
        . '<div class="od-cta"><a class="btn" href="#form">作って欲しい本を依頼する</a><a class="sub" href="#terms">依頼の決まりを見る</a></div>'
        . '<div class="mshare" style="margin-top:16px"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($shareT) . '&amp;url=' . rawurlencode($canon) . '">X で共有</a>'
        . '<button type="button" class="mdcopy" data-t="' . h($shareT . "\n" . $canon) . '">紹介文と URL をコピー</button></div></div>'
        . ($hero !== '' ? '<div><img src="' . h($hero) . '" width="960" height="800" alt="クラゲが開いた本から光が広がり、輪になった人たちが本を手にして、光を隣の人へ渡している挿絵"></div>' : '')
        . '</header>'
        . '<script>(function(){document.querySelectorAll(\'.mdcopy\').forEach(function(b){if(b.dataset.on)return;b.dataset.on=1;b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});});})();</script>';

    echo '<section class="od-sec"><div class="od-3">'
        . '<div class="od-card"><span class="no">1</span><h3>依頼に費用はかかりません</h3><p>作って欲しい本を、ひとことで送るだけです。お一人で、いくつでも依頼できます。</p></div>'
        . '<div class="od-card"><span class="no">2</span><h3>動かして確かめてから書きます</h3><p>' . h(mind_imprint_name()) . ' が、AI やソフトを実際に動かし、確かめたことだけを本にします。</p></div>'
        . '<div class="od-card"><span class="no">3</span><h3>売れたら、お礼をお渡しします</h3><p>その本が売れるたびに、税別価格の' . MIND_OD_PERCENT . '%が、あなたのページに積まれます。</p></div>'
        . '</div></section>';

    echo '<section class="od-sec"><div class="od-rate"><div class="n">' . MIND_OD_PERCENT . '<small>%</small></div><div><h2>売れた本の税別価格の' . MIND_OD_PERCENT . '%を、依頼した方へ</h2>'
        . '<p>税込' . number_format($ex) . '円の本なら、<b>1冊につき' . number_format(mind_od_yen($ex)) . '円</b>です。</p>'
        . '<p>応援の気持ち、読みたい気持ちから、<b>ご自身で購入された分も数えます</b>。</p>'
        . '<p>受け取りは、' . h(MIND_NAME) . ' ギフト券ならいつでも。銀行振込は、残高が' . number_format(MIND_OD_BANK_MIN) . '円以上になってから。</p></div></div></section>';

    $req = mind_od_img('request');
    echo '<section class="od-sec"><p class="od-kick">進み方</p><h2>依頼から、お礼を受け取るまで</h2><p class="od-sub">依頼すると、あなたお一人のためのページのリンクがメールで届きます。依頼の状態、売れた冊数、お礼の残高は、そのページで見られます。</p>'
        . '<div class="od-flow">' . ($req !== '' ? '<div><img src="' . h($req) . '" width="1200" height="800" loading="lazy" alt="読みたい本を書いたカードをポストに入れると、電子書籍になって出てくる挿絵"></div>' : '')
        . '<ol class="od-steps">'
        . '<li><b>依頼する</b><br>下のフォームから、作って欲しい本を依頼します。</li>'
        . '<li><b>結果が届く</b><br>当社が、作るかどうかを確かめて、メールでお知らせします。</li>'
        . '<li><b>本が公開される</b><br>採用した本を、' . h(MIND_NAME) . ' で下書きの版から公開します。</li>'
        . '<li><b>本を広める</b><br>公開されたら、あなたのページにある紹介文で、本を広めます。</li>'
        . '<li><b>お礼が積まれる</b><br>本が売れるたびに、お礼があなたのページに積まれます。</li>'
        . '<li><b>受け取る</b><br>お礼は、ギフト券か銀行振込で受け取ります。</li></ol></div></section>';

    $samples = [];
    foreach (MIND_OD_SAMPLES as $sl) {
        $b = mind_book((string)$sl);
        if ($b && mind_book_shown($b)) { $samples[] = $b; }
    }
    if ($samples) {
        echo '<section class="od-sec"><p class="od-kick">これまでの例</p><h2>「こういう本がほしい」の声から生まれた本</h2>'
            . '<p class="od-sub">' . h(MIND_NAME) . ' には、いただいた声にこたえて作った本が、すでにあります。同じように、あなたの読みたい本を作ります。</p><div class="od-books">';
        foreach ($samples as $b) {
            $cover = mind_public_image_url((string)$b['slug'], 'cover.jpg');
            $v = mind_latest((string)$b['slug']);
            echo '<a class="od-book" href="' . h(mind_url((string)$b['slug'])) . '#ref=ondemand">'
                . ($cover !== '' ? '<img src="' . h($cover) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙">' : '')
                . '<span>' . ($v ? '<span class="v">' . h($v['label']) . '</span>' : '') . '<span class="t">' . h($b['title']) . '</span><span class="m">本の紹介を見る</span></span></a>';
        }
        echo '</div></section>';
    }

    $shareImg = mind_od_img('share');
    echo '<section class="od-sec"><div class="od-share"><div><p class="od-kick">考え方</p><h2>AI の力の恩恵を、みんなで分かち合う</h2>'
        . '<p>AI を使えば、1冊の本を前よりずっと早く作れるようになりました。その力を、本を作る会社だけのものにしておく理由はありません。</p>'
        . '<p>読みたい人がテーマを出し、当社が書き、読んだ人が広める。売れた分は、テーマを出した人と分け合う。電子書籍を通じて、AI の力の恩恵を、関わった人みんなで分かち合います。</p>'
        . (mind_press() ? '<p style="margin:0"><a href="' . h(mind_url(mind_press()['slug'])) . '#ref=ondemand">' . h(MIND_IMPRINT) . ' の考え方を読む</a></p>' : '') . '</div>'
        . ($shareImg !== '' ? '<div><img src="' . h($shareImg) . '" width="1200" height="800" loading="lazy" alt="本が売れると、光とコインが二手に分かれて、テーマを出した人と本を書くクラゲの両方に届く挿絵"></div>' : '')
        . '</div></section>';

    echo '<section class="od-sec" id="form"><p class="od-kick">依頼する</p><h2>作って欲しい本を依頼する</h2><p class="od-sub">テーマはひとことで構いません。だれに向けた本か、どこでつまずいているかを書き添えていただくと、読みたい中身に近づきます。</p>';
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    echo '<div class="od-form"><form class="f" method="post" action="' . h(mind_url('ondemand')) . '#form">'
        . '<div style="position:absolute;left:-9999px" aria-hidden="true"><label>空けておいてください<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
        . '<label style="margin-top:0">作って欲しい本（必須・ひとことで）<input type="text" name="title" required maxlength="80" placeholder="例: Claude Code で動画を編集する方法" value="' . h($f['title']) . '"></label>'
        . '<label>知りたいこと・だれに向けた本か（任意）<textarea name="detail" rows="5" maxlength="1000" placeholder="例: Skill を使って、毎日の業務を自動で進めたい。プログラムは書けない事務の担当者向けに。">' . h($f['detail']) . '</textarea></label>'
        . '<label>お名前（必須）<input type="text" name="name" required maxlength="80" autocomplete="name" value="' . h($f['name']) . '"></label>'
        . '<label>メールアドレス（必須）<input type="email" name="email" required maxlength="200" autocomplete="email" value="' . h($f['email']) . '"></label>'
        . '<p class="src" style="margin:12px 0 0">お名前とメールアドレスは、結果のお知らせとお礼のお渡しに使います。本やこのページには出しません。</p>'
        . '<label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px"><input type="checkbox" name="agree" value="1" required style="width:auto;margin-top:5px"><span><a href="#terms">依頼の決まり</a>を読み、同意します。</span></label>'
        . '<p style="margin:16px 0 0"><button class="btn" type="submit">この内容で依頼する</button></p></form></div></section>';

    $list = mind_od_public_list();
    if ($list) {
        echo '<section class="od-sec" id="list"><p class="od-kick">依頼から</p><h2>採用した本</h2><ul class="od-list">';
        foreach ($list as $q) {
            $b = (string)$q['status'] === 'published' ? mind_book((string)$q['book_slug']) : null;
            echo '<li>' . ($b && mind_book_shown($b) ? '<a href="' . h(mind_url((string)$b['slug'])) . '">' . h($b['title']) . '</a><span class="st">公開中</span>'
                : h($q['title']) . '<span class="st">制作中</span>') . '</li>';
        }
        echo '</ul></section>';
    }

    echo '<section class="od-sec" id="terms"><p class="od-kick">決まり</p><h2>依頼の決まり</h2><div class="od-terms"><ol>';
    foreach (mind_od_terms() as $t) { echo '<li>' . h($t) . '</li>'; }
    echo '</ol></div></section><section class="od-sec od-faq" id="faq"><p class="od-kick">質問</p><h2>よくある質問</h2>';
    foreach ($faq as $q) { echo '<details><summary>' . h($q[0]) . '</summary><p>' . h($q[1]) . '</p></details>'; }
    echo '</section><p style="margin:34px 0 0;text-align:center"><a class="btn" href="#form" style="font-size:17px;padding:14px 28px;border-radius:999px">作って欲しい本を依頼する</a></p>'
        . '<p style="margin:16px 0 0;text-align:center"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . ' の本の一覧を見る</a></p></div>';
    mind_foot();
}

/** /mind/ondemand/me/<鍵>（GET: 依頼とお礼を見る・POST: 受け取る） */
function mind_page_ondemand_me(string $tok): void
{
    mind_nocache();
    $person = MIND_OD_ON ? mind_od_person_by_token($tok) : null;
    if (!$person) { mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    $em = (string)$person['email'];
    $msg = ''; $err = ''; $code = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'gift') {
            $r = mind_od_take_gift($person);
            if ($r['ok']) { $msg = number_format($r['yen']) . '円分のギフト券を発行しました。コードはメールでもお送りしました。'; $code = $r['code']; } else { $err = $r['err']; }
        } elseif ($do === 'bank') {
            $r = mind_od_take_bank($person);
            if ($r['ok']) { $msg = number_format($r['yen']) . '円の銀行振込のお申し込みを受け付けました。'; } else { $err = $r['err']; }
        }
    }
    $bal = mind_od_balance($em);
    $st = mind_db()->prepare('SELECT * FROM od_requests WHERE email=? ORDER BY id DESC');
    $st->execute([$em]);
    $reqs = $st->fetchAll();
    $st = mind_db()->prepare('SELECT * FROM od_credits WHERE email=? ORDER BY id DESC LIMIT 300');
    $st->execute([$em]);
    $credits = $st->fetchAll();
    $st = mind_db()->prepare('SELECT * FROM od_payouts WHERE email=? ORDER BY id DESC LIMIT 100');
    $st->execute([$em]);
    $pays = $st->fetchAll();

    mind_head('あなたのページ｜' . MIND_OD_NAME, ['noindex' => true]);
    echo '<div class="wrap" style="max-width:820px"><p class="src" style="margin:0"><a href="' . h(mind_url('ondemand')) . '">' . h(MIND_OD_NAME) . '</a> ＞ あなたのページ</p>'
        . '<h1>' . h((string)$person['name']) . ' 様のページ</h1>'
        . '<p class="src" style="margin:0 0 12px">このページは、あなたお一人のためのものです。アドレスを人に渡さないでください。</p>';
    if ($msg !== '') { echo '<div class="note">' . h($msg) . '</div>'; }
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    if ($code !== '' && ($c = mind_gc_by_code($code))) { echo mind_gc_code_html($c) . '<p style="margin:8px 0 14px"><a href="' . h(mind_url('giftcard/' . $code)) . '">ギフト券の残高のページを開く</a></p>'; }

    echo '<h2>お礼の残高</h2><div class="panel"><p style="margin:0 0 6px;font-size:22px;font-weight:700">' . number_format($bal['left']) . '円</p>'
        . '<p class="src" style="margin:0 0 12px">これまでに積んだお礼 ' . number_format($bal['earned']) . '円　／　受け取った・申し込んだ分 ' . number_format($bal['out']) . '円</p>';
    if ($bal['left'] > 0) {
        echo '<form method="post" action="' . h(mind_url('ondemand/me/' . $tok)) . '" style="display:flex;gap:10px;flex-wrap:wrap">';
        if (MIND_GC_ON) { echo '<button class="btn" name="do" value="gift" onclick="return confirm(\'残高の全額をギフト券で受け取ります。よろしいですか。\')">ギフト券で受け取る（' . number_format($bal['left']) . '円）</button>'; }
        if ($bal['left'] >= MIND_OD_BANK_MIN) { echo '<button class="btn gray" name="do" value="bank" onclick="return confirm(\'残高の全額の銀行振込を申し込みます。よろしいですか。\')">銀行振込を申し込む（' . number_format($bal['left']) . '円）</button>'; }
        echo '</form>';
    }
    echo '<p class="src" style="margin:12px 0 0">' . h(MIND_NAME) . ' ギフト券ならいつでも受け取れます（有効期限は発行の日から' . (int)MIND_GC_MONTHS . 'か月）。銀行振込は、残高が' . number_format(MIND_OD_BANK_MIN) . '円以上になってから申し込めます。' . h(mind_od_bank_text()) . '</p></div>';

    foreach ($reqs as $q) {   // 公開した本を広めるための文（お礼を受け取る紹介なので #PR を入れる）
        $b = (string)$q['status'] === 'published' ? mind_book((string)$q['book_slug']) : null;
        if (!$b || !mind_book_shown($b)) { continue; }
        $url = mind_abs((string)$b['slug']);
        $t = mind_share_text($b, mind_latest((string)$b['slug']), '#PR ');
        echo '<h2>『' . h($b['title']) . '』を広める</h2><div class="panel">'
            . '<p style="margin:0 0 4px" class="src">X に貼る文（そのまま使えます）</p>'
            . '<textarea readonly rows="6" style="width:100%;box-sizing:border-box;font:inherit;font-size:14px;padding:8px 10px;border:1px solid #cfdbe3;border-radius:8px">' . h($t . "\n" . $url) . '</textarea>'
            . '<p style="margin:8px 0 0;display:flex;gap:10px;flex-wrap:wrap;align-items:center"><a class="btn" target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($t) . '&amp;url=' . rawurlencode($url) . '">X で紹介する</a>'
            . '<button type="button" class="btn gray odcopy" data-t="' . h($t . "\n" . $url) . '">紹介文とリンクをコピー</button></p>'
            . '<p class="src" style="margin:8px 0 0">売れると当社からお礼をお渡しする紹介なので、投稿には「#PR」を付けてください（上の文には入っています）。</p></div>';
    }
    echo '<script>(function(){document.querySelectorAll(\'.odcopy\').forEach(function(b){b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});});})();</script>';
    echo '<h2>依頼した本</h2><div class="scroll"><table class="t"><tr><th>依頼の日</th><th>作って欲しい本</th><th>状態</th><th>売れた冊数</th><th>お礼</th></tr>';
    if (!$reqs) { echo '<tr><td colspan="5" class="src">まだありません。</td></tr>'; }
    foreach ($reqs as $q) {
        $n = 0; $y = 0;
        foreach ($credits as $c) { if ((int)$c['request_id'] === (int)$q['id'] && (int)$c['void'] === 0) { $n += (int)$c['qty']; $y += (int)$c['yen']; } }
        $b = (string)$q['status'] === 'published' ? mind_book((string)$q['book_slug']) : null;
        echo '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$q['created_at'], 0, 10)) . '</td>'
            . '<td>' . h($q['title']) . ($b ? '<br><a href="' . h(mind_url((string)$b['slug'])) . '">『' . h($b['title']) . '』</a>' : '')
            . ((string)$q['reply'] !== '' ? '<br><span class="src">' . nl2br(h($q['reply'])) . '</span>' : '') . '</td>'
            . '<td style="white-space:nowrap">' . h(MIND_OD_STATUS[(string)$q['status']] ?? (string)$q['status']) . '</td>'
            . '<td style="white-space:nowrap">' . ($b ? $n . '冊' : '') . '</td><td style="white-space:nowrap">' . ($b ? number_format($y) . '円' : '') . '</td></tr>';
    }
    echo '</table></div>';

    if ($credits) {
        echo '<h2>積んだお礼</h2><div class="scroll"><table class="t"><tr><th>日時</th><th>本</th><th>冊数</th><th>お礼</th></tr>';
        foreach ($credits as $c) {
            $b = mind_book((string)$c['book_slug']);
            echo '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$c['created_at'], 0, 16)) . '</td><td>' . h($b['title'] ?? $c['book_slug']) . '</td>'
                . '<td>' . (int)$c['qty'] . '冊</td><td style="white-space:nowrap">' . ((int)$c['void'] === 1 ? '<span class="src">数えない（返金など）</span>' : number_format((int)$c['yen']) . '円' . ((int)($c['ref_yen'] ?? 0) > 0 ? '<br><span class="src">紹介パートナーと分け合い</span>' : '')) . '</td></tr>';
        }
        echo '</table></div>';
    }
    if ($pays) {
        echo '<h2>受け取り</h2><div class="scroll"><table class="t"><tr><th>日時</th><th>受け取り方</th><th>金額</th><th>状態</th></tr>';
        foreach ($pays as $p) {
            $state = ['requested' => '申し込み中', 'paid' => (string)$p['kind'] === 'gift' ? '発行した' : '振り込んだ', 'cancelled' => '取り消し'][(string)$p['state']] ?? (string)$p['state'];
            echo '<tr><td class="src" style="white-space:nowrap">' . h(substr((string)$p['created_at'], 0, 16)) . '</td>'
                . '<td>' . ((string)$p['kind'] === 'gift' ? 'ギフト券' . ((string)$p['code'] !== '' ? '　<a href="' . h(mind_url('giftcard/' . $p['code'])) . '">' . h(mind_gc_fmt((string)$p['code'])) . '</a>' : '') : '銀行振込') . '</td>'
                . '<td style="white-space:nowrap">' . number_format((int)$p['yen']) . '円</td><td>' . h($state) . '</td></tr>';
        }
        echo '</table></div>';
    }
    echo '<h2>依頼の決まり</h2><div class="panel"><ol style="margin:0;padding-left:1.3em">';
    foreach (mind_od_terms() as $t) { echo '<li style="margin:0 0 6px">' . h($t) . '</li>'; }
    echo '</ol></div><p style="margin:16px 0 0"><a class="btn gray" href="' . h(mind_url('ondemand')) . '#form">もう1冊、依頼する</a></p></div>';
    mind_foot();
}

/** 管理画面の POST（do=od_set／od_paid／od_cancel／od_void／od_unvoid）。扱ったら結果の文を返す。扱わなければ null */
function mind_od_admin_post(string $do): ?string
{
    if (strncmp($do, 'od_', 3) !== 0) { return null; }
    mind_od_tables();
    $id = (int)($_POST['id'] ?? 0);
    if ($do === 'od_set') {
        $r = mind_od_set($id, (string)($_POST['status'] ?? ''), (string)($_POST['slug'] ?? ''), (string)($_POST['reply'] ?? ''), !empty($_POST['mail']));
        return '依頼 #' . $id . ' を「' . MIND_OD_STATUS[(string)$r['request']['status']] . '」にしました。' . ($r['mail'] === null ? '（メールは送っていません）' : ($r['mail'] ? '依頼した人にメールで知らせました。' : 'メールは送れませんでした。'));
    }
    if ($do === 'od_paid' || $do === 'od_cancel') {
        $st = mind_db()->prepare("UPDATE od_payouts SET state=?, paid_at=?, note=? WHERE id=? AND kind='bank' AND state='requested'");
        $st->execute([$do === 'od_paid' ? 'paid' : 'cancelled', $do === 'od_paid' ? mind_now() : null, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200), $id]);
        if ($st->rowCount() !== 1) { throw new InvalidArgumentException('振込の申し込み #' . $id . ' は、もう扱ってあります'); }
        return '振込の申し込み #' . $id . ' を' . ($do === 'od_paid' ? '「払った」にしました。' : '取り消しました（残高に戻ります）。');
    }
    if ($do === 'od_void' || $do === 'od_unvoid') {
        mind_db()->prepare('UPDATE od_credits SET void=? WHERE id=?')->execute([$do === 'od_void' ? 1 : 0, $id]);
        return 'お礼 #' . $id . ' を' . ($do === 'od_void' ? '数えないようにしました。' : '数えるように戻しました。');
    }
    return null;
}

/** 管理画面: 依頼・振込の申し込み・積んだお礼 */
function mind_od_admin_html(string $csrfField): string
{
    if (!MIND_OD_ON) { return ''; }
    mind_od_tables();
    $act = h(mind_url('admin')) . '#ondemand';
    $rs = mind_db()->query("SELECT q.*, p.name, p.token FROM od_requests q LEFT JOIN od_people p ON p.email=q.email ORDER BY CASE q.status WHEN 'new' THEN 0 WHEN 'accepted' THEN 1 ELSE 2 END, q.id DESC LIMIT 500")->fetchAll();
    $o = '<h2 id="ondemand">' . h(MIND_OD_NAME) . '（依頼とお礼）</h2>'
        . '<p class="src" style="margin:0 0 8px">公開にするときは、出した本の slug を入れます。その本が売れるたびに、税別価格の' . MIND_OD_PERCENT . '%が依頼した人に積まれます。「知らせる」に印があると、状態を変えたときに依頼した人へメールを送ります。</p>'
        . '<div class="scroll"><table class="t"><tr><th>#</th><th>依頼</th><th>依頼した人</th><th>作って欲しい本</th><th>状態を変える</th></tr>';
    if (!$rs) { $o .= '<tr><td colspan="5" class="src">まだありません。</td></tr>'; }
    foreach ($rs as $q) {
        $sel = '';
        foreach (MIND_OD_STATUS as $k => $t) { $sel .= '<option value="' . $k . '"' . ($k === (string)$q['status'] ? ' selected' : '') . '>' . h($t) . '</option>'; }
        $o .= '<tr><td>' . (int)$q['id'] . '</td><td class="src" style="white-space:nowrap">' . h(substr((string)$q['created_at'], 0, 16)) . '</td>'
            . '<td>' . h((string)$q['name']) . '<br><span style="font-size:12.5px">' . h($q['email']) . '</span>'
            . ((string)($q['token'] ?? '') !== '' ? '<br><a class="src" href="' . h(mind_url('ondemand/me/' . $q['token'])) . '">その人のページ</a>' : '') . '</td>'
            . '<td><b>' . h($q['title']) . '</b>' . ((string)$q['detail'] !== '' ? '<br><span style="font-size:13px">' . nl2br(h($q['detail'])) . '</span>' : '') . '</td>'
            . '<td><form method="post" action="' . $act . '" style="display:grid;gap:4px;min-width:230px">' . $csrfField . '<input type="hidden" name="id" value="' . (int)$q['id'] . '">'
            . '<select name="status">' . $sel . '</select>'
            . '<input type="text" name="slug" placeholder="公開した本の slug" value="' . h($q['book_slug']) . '">'
            . '<textarea name="reply" rows="2" placeholder="依頼した人への一言（任意）">' . h($q['reply']) . '</textarea>'
            . '<label style="font-size:13px"><input type="checkbox" name="mail" value="1" checked style="width:auto"> 知らせる</label>'
            . '<button class="btn gray" name="do" value="od_set">保存</button></form></td></tr>';
    }
    $o .= '</table></div>';

    $ps = mind_db()->query("SELECT * FROM od_payouts WHERE kind='bank' ORDER BY CASE state WHEN 'requested' THEN 0 ELSE 1 END, id DESC LIMIT 200")->fetchAll();
    $o .= '<p style="margin:14px 0 6px;font-weight:700">銀行振込の申し込み</p><div class="scroll"><table class="t"><tr><th>#</th><th>申し込み</th><th>依頼した人</th><th>金額</th><th>状態</th><th></th></tr>';
    if (!$ps) { $o .= '<tr><td colspan="6" class="src">ありません。</td></tr>'; }
    foreach ($ps as $p) {
        $o .= '<tr><td>' . (int)$p['id'] . '</td><td class="src" style="white-space:nowrap">' . h(substr((string)$p['created_at'], 0, 16)) . '</td><td>' . h($p['email']) . '</td>'
            . '<td style="white-space:nowrap">' . number_format((int)$p['yen']) . '円</td>'
            . '<td>' . ((string)$p['state'] === 'requested' ? '<span class="warn">まだ払っていない</span>' : ((string)$p['state'] === 'paid' ? '払った ' . h(substr((string)$p['paid_at'], 0, 10)) : '取り消し') . ' ' . h($p['note'])) . '</td><td>';
        if ((string)$p['state'] === 'requested') {
            $o .= '<form method="post" action="' . $act . '" style="display:flex;gap:4px;flex-wrap:wrap">' . $csrfField . '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
                . '<input type="text" name="note" placeholder="振込の日など" style="max-width:11em"><button class="btn gray" name="do" value="od_paid">払った</button><button class="btn gray" name="do" value="od_cancel">取り消す</button></form>';
        }
        $o .= '</td></tr>';
    }
    $o .= '</table></div>';

    $cs = mind_db()->query('SELECT * FROM od_credits ORDER BY id DESC LIMIT 300')->fetchAll();
    $sum = (int)mind_db()->query('SELECT COALESCE(SUM(yen),0) FROM od_credits WHERE void=0')->fetchColumn();
    $out = (int)mind_db()->query("SELECT COALESCE(SUM(yen),0) FROM od_payouts WHERE state<>'cancelled'")->fetchColumn();
    $o .= '<p style="margin:14px 0 6px;font-weight:700">積んだお礼（合計 ' . number_format($sum) . '円　／　まだ渡していない残高 ' . number_format($sum - $out) . '円）</p>'
        . '<div class="scroll"><table class="t"><tr><th>#</th><th>日時</th><th>本</th><th>依頼した人</th><th>冊数</th><th>お礼</th><th></th></tr>';
    if (!$cs) { $o .= '<tr><td colspan="7" class="src">まだありません。</td></tr>'; }
    foreach ($cs as $c) {
        $o .= '<tr><td>' . (int)$c['id'] . '</td><td class="src" style="white-space:nowrap">' . h(substr((string)$c['created_at'], 0, 16)) . '</td><td>' . h($c['book_slug']) . '</td><td>' . h($c['email']) . '</td>'
            . '<td>' . (int)$c['qty'] . '</td><td style="white-space:nowrap">' . number_format((int)$c['yen']) . '円' . ((int)($c['ref_yen'] ?? 0) > 0 ? '<br><span class="src">紹介へ ' . number_format((int)$c['ref_yen']) . '円</span>' : '') . ((int)$c['void'] === 1 ? '<br><span class="src">数えない</span>' : '') . '</td>'
            . '<td><form method="post" action="' . $act . '">' . $csrfField . '<input type="hidden" name="id" value="' . (int)$c['id'] . '">'
            . ((int)$c['void'] === 1 ? '<button class="btn gray" name="do" value="od_unvoid">数える</button>' : '<button class="btn gray" name="do" value="od_void">数えない（返金）</button>') . '</form></td></tr>';
    }
    return $o . '</table></div>';
}
