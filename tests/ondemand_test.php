<?php
declare(strict_types=1);
// Kurage Mind On Demand（inc/ondemand.php）の試験。サーバーもポートも使わない。
//   php tests/ondemand_test.php <空のフォルダ>
// 見本（MIND_DEMO）で動かすので、メールは送らず Stripe も呼ばない。
define('MIND_BOOT', 1);
define('MIND_DATA', $argv[1]);
define('MIND_DEMO', true);
require dirname(__DIR__) . '/mind/inc/lib.php';
require dirname(__DIR__) . '/mind/inc/admin.php';
$fails = 0;
function ck(string $name, bool $ok, string $extra = ''): void
{
    global $fails;
    echo ($ok ? 'OK  ' : 'NG  ') . $name . ($extra !== '' ? '  ' . $extra : '') . "\n";
    if (!$ok) { $fails++; }
}
function page(callable $f, array $post = []): string
{
    $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    $_POST = $post;
    ob_start();
    $f();
    return (string)ob_get_clean();
}
function buy(string $slug, string $sid, int $amount, int $qty, string $email, string $by = ''): array
{
    return mind_purchase_record($slug, $sid, ['amount' => $amount, 'email' => $email, 'name' => '買う人', 'company' => '', 'note' => '', 'qty' => $qty,
        'version' => '0.5', 'cert_name' => '', 'payment_ref' => 'pi_test', 'by' => $by]);
}
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

foreach (['od-book', 'plain-book'] as $sl) {   // 版を足すには本文のファイルが要る
    @mkdir(MIND_DATA . "/books/$sl/0.5", 0755, true);
    file_put_contents(MIND_DATA . "/books/$sl/0.5/index.html", '<h1>試験</h1><p>本文</p>');
}
mind_book_save('od-book', 'Claude Code で動画を編集する方法', 1100, 'public', null, null, null, 1, false);
mind_version_add('od-book', '0.5', '下書き 0.5版', true);
mind_book_save('plain-book', 'ふつうの本', 1100, 'public', null, null, null, 0, false);
mind_version_add('plain-book', '0.5', '下書き 0.5版', true);

ck('お礼の額: 税込1,100円 → 500円', mind_od_yen(1100) === 500, (string)mind_od_yen(1100));
ck('お礼の額: 税込1,400円の2口 → 1,272円', mind_od_yen(1400, 2) === 1272, (string)mind_od_yen(1400, 2));

// ---- 依頼 ----
$h = page('mind_page_ondemand');
ck('説明のページ: 名前・コピー・フォーム・決まり', strpos($h, 'Kurage Mind On Demand') !== false && strpos($h, 'みんなで作る電子書籍、みんなで稼ぐ電子書籍。') !== false
    && strpos($h, 'name="title"') !== false && strpos($h, 'id="terms"') !== false && strpos($h, 'noindex') === false);
ck('説明のページ: 5,000円以上・1冊につき500円', strpos($h, '5,000円以上') !== false && strpos($h, '1冊につき500円') !== false);
$h = page('mind_page_ondemand', ['title' => 'Claude Code で動画を編集する方法', 'detail' => '字幕と切り出し', 'name' => '依頼 花子', 'email' => 'Hanako@example.invalid']);
ck('同意の印が無いと受け付けない', strpos($h, '同意の欄に印') !== false && (int)mind_db()->query('SELECT COUNT(*) FROM od_requests')->fetchColumn() === 0);
$h = page('mind_page_ondemand', ['title' => 'x', 'name' => 'n', 'email' => 'bad', 'agree' => '1']);
ck('メールが正しくないと受け付けない', strpos($h, 'メールアドレスを正しく') !== false);
$h = page('mind_page_ondemand', ['title' => 'ロボット', 'name' => 'bot', 'email' => 'bot@example.invalid', 'agree' => '1', 'website' => 'http://x']);
ck('機械の書き込みは入れない', (int)mind_db()->query('SELECT COUNT(*) FROM od_requests')->fetchColumn() === 0);
$h = page('mind_page_ondemand', ['title' => 'Claude Code で動画を編集する方法', 'detail' => '字幕と切り出し', 'name' => '依頼 花子', 'email' => 'Hanako@example.invalid', 'agree' => '1']);
$person = mind_od_person('hanako@example.invalid');
ck('依頼を受け付ける（メールは小文字で1人1行）', strpos($h, 'ご依頼を受け付けました') !== false && $person && preg_match(MIND_TOKEN_RE, $person['token']) === 1);
$q1 = (int)mind_db()->query('SELECT id FROM od_requests')->fetchColumn();
$h = page('mind_page_ondemand');
ck('採用する前は、題を一覧に出さない', strpos($h, 'id="list"') === false && strpos($h, 'hanako') === false);

// ---- 採否 ----
try { mind_od_set($q1, 'published', 'no-such-book'); $ok = false; } catch (InvalidArgumentException $e) { $ok = true; }
ck('本の無い slug では公開にできない', $ok);
mind_od_set($q1, 'accepted');
$h = page('mind_page_ondemand');
ck('採用すると、題と「制作中」が一覧に出る（名前・メールは出ない）', strpos($h, 'id="list"') !== false && strpos($h, '制作中') !== false && strpos($h, '依頼 花子') === false && stripos($h, 'hanako@') === false);
$r0 = buy('od-book', 'cs_test_before0001', 1100, 1, 'early@example.invalid');
ck('公開にする前の購入には積まない', (int)mind_db()->query('SELECT COUNT(*) FROM od_credits')->fetchColumn() === 0);
mind_od_set($q1, 'published', 'od-book');
ck('公開にすると本とつながる', (mind_od_request_of_book('od-book')['id'] ?? 0) == $q1 && mind_od_request_of_book('plain-book') === null);
mind_od_submit(['title' => '同じ題', 'name' => '二番 目', 'email' => 'second@example.invalid', 'agree' => true], '203.0.113.10');
$q2 = (int)mind_db()->query('SELECT MAX(id) FROM od_requests')->fetchColumn();
try { mind_od_set($q2, 'published', 'od-book'); $ok = false; } catch (InvalidArgumentException $e) { $ok = true; }
ck('同じ本を2人の依頼の本にできない', $ok);
mind_od_set($q2, 'merged');

// ---- お礼を積む ----
$price = (int)mind_book('od-book')['price_yen'];
buy('od-book', 'cs_test_sale00000001', $price, 1, 'buyer1@example.invalid');
$c = mind_db()->query('SELECT * FROM od_credits')->fetchAll();
ck('売れたら税別価格の5割を積む', count($c) === 1 && (int)$c[0]['yen'] === mind_od_yen($price) && $c[0]['email'] === 'hanako@example.invalid', $price . '円 → ' . ($c[0]['yen'] ?? '?') . '円');
buy('od-book', 'cs_test_sale00000001', $price, 1, 'buyer1@example.invalid');
ck('同じ購入で2回積まない', (int)mind_db()->query('SELECT COUNT(*) FROM od_credits')->fetchColumn() === 1);
$price2 = (int)mind_book('od-book')['price_yen'];
buy('od-book', 'cs_test_self00000001', $price2 * 2, 2, 'hanako@example.invalid');
$bal = mind_od_balance('hanako@example.invalid');
ck('依頼した本人が買った分も数える（2口）', $bal['earned'] === mind_od_yen($price) + mind_od_yen($price2, 2), json_encode($bal));
buy('plain-book', 'cs_test_plain0000001', 1100, 1, 'buyer2@example.invalid');
ck('On Demand でない本には積まない', (int)mind_db()->query('SELECT COUNT(*) FROM od_credits')->fetchColumn() === 2);
ck('決まりに、紹介パートナーから売れた分は25%と書いてある', strpos(implode('', mind_od_terms()), '紹介パートナーの紹介リンクから売れた分') !== false && strpos(implode('', mind_od_terms()), '25%') !== false);

// ---- 紹介のお礼と重ねない ----
mind_ref_tables();
$refReader = $r0['reader'];
$code = mind_ref_code($refReader);
mind_db()->prepare('INSERT INTO ref_partners (email,created_at) VALUES (?,?)')->execute(['early@example.invalid', mind_now()]);
buy('od-book', 'cs_test_ref000000001', (int)mind_book('od-book')['price_yen'], 1, 'buyer3@example.invalid', $code);
$w = mind_db()->query("SELECT * FROM referral_rewards WHERE session_id='cs_test_ref000000001'")->fetch();
$rp = (int)mind_book('od-book')['price_yen'];   // 次の購入の前の価格ではないので、記録から数える
$cr = mind_db()->query("SELECT * FROM od_credits WHERE session_id='cs_test_ref000000001'")->fetch();
$u = (int)$cr['unit'];
ck('紹介パートナーのリンクから売れた On Demand の本: 紹介した人に25%', $w && (int)$w['cash_yen'] === mind_ref_cash($u, 25) && mind_ref_percent('od-book') === 25, ($w['cash_yen'] ?? '?') . '円');
ck('そのとき依頼した人も25%（合計は50%のまま）', $cr && (int)$cr['ref_yen'] === (int)$w['cash_yen'] && (int)$cr['yen'] + (int)$cr['ref_yen'] === mind_od_yen($u), $cr['yen'] . '+' . $cr['ref_yen']);
mind_db()->exec("DELETE FROM ref_partners");
buy('od-book', 'cs_test_ref000000003', (int)mind_book('od-book')['price_yen'], 1, 'buyer4@example.invalid', $code);
$w3 = mind_db()->query("SELECT * FROM referral_rewards WHERE session_id='cs_test_ref000000003'")->fetch();
$c3 = mind_db()->query("SELECT * FROM od_credits WHERE session_id='cs_test_ref000000003'")->fetch();
ck('パートナーでない人の紹介（お礼は本）なら、依頼した人は50%のまま', $w3 && (int)$w3['cash_yen'] === 0 && (int)$c3['ref_yen'] === 0 && (int)$c3['yen'] === mind_od_yen((int)$c3['unit']));
mind_db()->prepare('INSERT INTO ref_partners (email,created_at) VALUES (?,?)')->execute(['early@example.invalid', mind_now()]);
buy('plain-book', 'cs_test_ref000000002', 1100, 1, 'buyer3@example.invalid', $code);
$w = mind_db()->query("SELECT * FROM referral_rewards WHERE session_id='cs_test_ref000000002'")->fetch();
ck('ふつうの本の紹介の現金は、これまでどおり50%', $w && (int)$w['cash_yen'] === 500 && mind_ref_percent('plain-book') === 50, (string)($w['cash_yen'] ?? '?'));

// ---- 依頼した人のページと受け取り ----
$tok = (string)$person['token'];
ck('鍵が違うページは 404 の文', strpos(page(fn() => mind_page_ondemand_me(str_repeat('0', 40))), '見つかりません') !== false);
$bal = mind_od_balance('hanako@example.invalid');
$h = page(fn() => mind_page_ondemand_me($tok));
ck('ページ: noindex・残高・ギフト券のボタン・振込のボタンは無い（5,000円未満）', strpos($h, 'noindex') !== false && strpos($h, number_format($bal['left']) . '円') !== false
    && strpos($h, 'value="gift"') !== false && strpos($h, 'value="bank"') === false, $bal['left'] . '円');
ck('ページ: 公開した本の紹介文（#PR と本の URL）とコピーのボタン', strpos($h, '#PR 【') !== false && strpos($h, mind_abs('od-book')) !== false && strpos($h, 'odcopy') !== false && strpos($h, 'x.com/intent/post') !== false);
ck('決まり: 販売促進のお礼と書いてある', strpos($h, '販売促進のお礼') !== false && strpos($h, '原稿料') === false);
$r = mind_od_take_bank($person);
ck('5,000円未満は振込を申し込めない', !$r['ok']);
$h = page(fn() => mind_page_ondemand_me($tok), ['do' => 'gift']);
mind_gc_tables();
$g = mind_db()->query("SELECT * FROM giftcards WHERE session_id LIKE 'od_payout_%'")->fetchAll();
ck('ギフト券で受け取る: 残高の全額の券が1枚・6か月', count($g) === 1 && (int)$g[0]['amount'] === $bal['left'] && mind_gc_remaining($g[0]) === $bal['left']
    && $g[0]['expires_at'] === mind_gc_expiry($g[0]['created_at']) && strpos($h, mind_gc_fmt($g[0]['code'])) !== false);
ck('受け取ったら残高は 0円', mind_od_balance('hanako@example.invalid')['left'] === 0);
ck('残高が無いときは受け取れない', !mind_od_take_gift($person)['ok']);
// 振込: 残高を 5,000円以上にする
$n = 0;
while (mind_od_balance('hanako@example.invalid')['left'] < 5000 && $n < 30) { $n++; buy('od-book', sprintf('cs_test_more%08d', $n), (int)mind_book('od-book')['price_yen'], 1, "m$n@example.invalid"); }
$bal = mind_od_balance('hanako@example.invalid');
$h = page(fn() => mind_page_ondemand_me($tok));
ck('5,000円以上で振込のボタンが出る', $bal['left'] >= 5000 && strpos($h, 'value="bank"') !== false, $bal['left'] . '円');
$h = page(fn() => mind_page_ondemand_me($tok), ['do' => 'bank']);
$p = mind_db()->query("SELECT * FROM od_payouts WHERE kind='bank'")->fetchAll();
ck('振込の申し込み: 全額・申し込み中・残高 0円', count($p) === 1 && (int)$p[0]['yen'] === $bal['left'] && $p[0]['state'] === 'requested' && mind_od_balance('hanako@example.invalid')['left'] === 0);

// ---- 管理 ----
$_POST = ['id' => (string)$p[0]['id'], 'note' => '1/31 振込'];
ck('管理: 払った', strpos((string)mind_od_admin_post('od_paid'), '払った') !== false && mind_db()->query("SELECT state FROM od_payouts WHERE kind='bank'")->fetchColumn() === 'paid');
try { mind_od_admin_post('od_paid'); $ok = false; } catch (InvalidArgumentException $e) { $ok = true; }
ck('管理: 同じ申し込みを2回払えない', $ok);
$cid = (int)mind_db()->query('SELECT MAX(id) FROM od_credits')->fetchColumn();
$cy = (int)mind_db()->query("SELECT yen FROM od_credits WHERE id=$cid")->fetchColumn();
$_POST = ['id' => (string)$cid];
mind_od_admin_post('od_void');
ck('管理: 返金の分を数えない → 残高がその分へる', mind_od_balance('hanako@example.invalid')['left'] === -$cy);
mind_od_admin_post('od_unvoid');
ck('管理: ほかの do は扱わない', mind_od_admin_post('gc_revoke') === null);
$h = mind_od_admin_html('');
ck('管理の一覧: 依頼・振込・お礼', strpos($h, 'id="ondemand"') !== false && strpos($h, 'hanako@example.invalid') !== false && strpos($h, '1/31 振込') !== false);
$api = mind_api_dispatch(['action' => 'od_list']);
ck('道具: od_list', $api['ok'] && count($api['requests']) === 2);
$api = mind_api_dispatch(['action' => 'od_set', 'id' => $q2, 'status' => 'declined', 'reply' => '確かめられない題のため']);
ck('道具: od_set', $api['ok'] && $api['request']['status'] === 'declined');

// ---- 依頼の数の上限 ----
$last = ['ok' => true];
for ($i = 0; $i < 6; $i++) { $last = mind_od_submit(['title' => "続けて $i", 'name' => '続 ける', 'email' => "flood$i@example.invalid", 'agree' => true], '203.0.113.77'); }
ck('同じ IP から1日に6件目は受け付けない', !$last['ok']);

// ---- ほかのページにも入口 ----
$h = page('mind_page_home');
ck('トップに入口のリンク', strpos($h, mind_url('ondemand')) !== false);
ob_start(); mind_page_llms(); $t = (string)ob_get_clean();
ck('llms.txt に説明', strpos($t, 'Kurage Mind On Demand') !== false);

echo $fails === 0 ? "ondemand checks passed\n" : "NG: $fails\n";
exit($fails === 0 ? 0 : 1);
