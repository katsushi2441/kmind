<?php
/**
 * Kurage Mind-Store — 見本（デモ）のための決済の見本（MIND_DEMO が true のときだけ使う）。
 *
 *   - Stripe を呼ばない。mind_stripe_call() の代わりに、同じ形の Checkout Session をこの DB の demo_sessions に作る。
 *   - 購入ボタン → /demo-pay/<セッション> の「見本の決済画面」（お金は動かない）→「支払ったことにする」で
 *     paid にして success_url（/buy/<slug>/done）へ戻す。そこから先は本番と同じ処理（読む権利・証明書・EPUB・MCP）。
 *   - メールは送らない（mind_send_mail が false を返す）。読むリンクは画面に出す。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

function mind_demo_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS demo_sessions (
      id TEXT PRIMARY KEY,
      data TEXT NOT NULL,
      paid INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL
    )");
    $done = true;
}

/** mind_stripe_call と同じ答えの形を返す */
function mind_demo_stripe(string $method, string $path, array $params): array
{
    mind_demo_tables();
    if ($method === 'POST' && $path === '/checkout/sessions') {
        $id = 'cs_demo_' . bin2hex(random_bytes(20));
        mind_db()->prepare('INSERT INTO demo_sessions (id,data,paid,created_at) VALUES (?,?,0,?)')
            ->execute([$id, json_encode($params, JSON_UNESCAPED_UNICODE), mind_now()]);
        return ['id' => $id, 'url' => mind_abs('demo-pay/' . $id)];
    }
    if ($method === 'POST' && preg_match('#^/checkout/sessions/(cs_demo_[a-f0-9]{40})/expire$#', $path, $m)) {   // 開いたままの決済を閉じる（paid=-1）
        $st = mind_db()->prepare('UPDATE demo_sessions SET paid=-1 WHERE id=? AND paid=0');
        $st->execute([$m[1]]);
        if ($st->rowCount() !== 1) { throw new RuntimeException('Stripe のエラー: Only Checkout Sessions with a status in ["open"] can be expired'); }
        return ['id' => $m[1], 'status' => 'expired'];
    }
    if ($method === 'GET' && preg_match('#^/checkout/sessions/(cs_demo_[a-f0-9]{40})$#', $path, $m)) {
        $st = mind_db()->prepare('SELECT * FROM demo_sessions WHERE id=?');
        $st->execute([$m[1]]);
        $row = $st->fetch();
        if (!$row) { throw new RuntimeException('Stripe のエラー: No such checkout.session'); }
        $p = json_decode((string)$row['data'], true) ?: [];
        $li = $p['line_items'][0] ?? [];
        $paid = (int)$row['paid'] === 1;
        $gone = mind_demo_gone($row, $p);
        return ['id' => $row['id'], 'mode' => 'payment', 'currency' => 'jpy', 'metadata' => $p['metadata'] ?? [],
                'payment_status' => $paid ? 'paid' : 'unpaid', 'status' => $paid ? 'complete' : ($gone ? 'expired' : 'open'),
                'amount_total' => (int)($li['price_data']['unit_amount'] ?? 0) * (int)($li['quantity'] ?? 1),
                'customer_email' => (string)($p['customer_email'] ?? ''), 'payment_intent' => ''];
    }
    throw new RuntimeException('見本では使えない呼び出しです: ' . $path);
}

/** 閉じた決済か（やめた、または expires_at を過ぎた）。本番の Stripe の status=expired に当たる */
function mind_demo_gone(array $row, array $p): bool
{
    if ((int)$row['paid'] === 1) { return false; }
    return (int)$row['paid'] === -1 || (isset($p['expires_at']) && (int)$p['expires_at'] < time());
}

/** /demo-pay/<セッション>: 見本の決済画面 */
function mind_page_demo_pay(string $id): void
{
    mind_nocache();
    if (!MIND_DEMO) { mind_deny(404, 'ページが見つかりません', 'このページは見つかりません。'); return; }
    mind_demo_tables();
    $st = mind_db()->prepare('SELECT * FROM demo_sessions WHERE id=?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) { mind_deny(404, '見本の決済', 'この決済の見本は見つかりません。最初からやり直してください。'); return; }
    $p = json_decode((string)$row['data'], true) ?: [];
    $li = $p['line_items'][0] ?? [];
    $unit = (int)($li['price_data']['unit_amount'] ?? 0);
    $qty = (int)($li['quantity'] ?? 1);
    if (mind_demo_gone($row, $p)) { mind_deny(410, '見本の決済', 'この決済の見本は閉じました。最初からやり直してください。'); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        mind_db()->prepare('UPDATE demo_sessions SET paid=1 WHERE id=?')->execute([$id]);
        header('Location: ' . str_replace('{CHECKOUT_SESSION_ID}', $id, (string)($p['success_url'] ?? mind_abs(''))), true, 303);
        return;
    }
    mind_head('見本の決済画面｜' . MIND_NAME, ['noindex' => true]);
    echo '<div class="wrap" style="max-width:560px"><h1>見本の決済画面</h1>'
        . '<div class="note">これは見本（デモ）です。お金は動きません。本番では、この画面の代わりに Stripe の決済画面（カード払い）が開きます。</div>'
        . '<div class="panel"><p style="margin:0 0 6px;font-weight:800">' . h((string)($li['price_data']['product_data']['name'] ?? '')) . '</p>'
        . '<p style="margin:0 0 6px">' . number_format($unit) . '円 × ' . $qty . ' ＝ <b>' . number_format($unit * $qty) . '円</b>（税込・見本）</p>'
        . '<p class="src" style="margin:0">メール: ' . h((string)($p['customer_email'] ?? '')) . '</p></div>'
        . '<form method="post" action="' . h(mind_url('demo-pay/' . $id)) . '"><button class="btn buy" type="submit">支払ったことにする（見本）</button></form>'
        . '<p style="margin:12px 0 0"><a href="' . h((string)($p['cancel_url'] ?? mind_url(''))) . '">やめて戻る</a></p></div>';
    mind_foot();
}

/** 見本のときに、ヘッダーの上に出す帯 */
function mind_demo_bar(): string
{
    if (!MIND_DEMO || MIND_DEMO_NOTE === '') { return ''; }
    return '<div style="background:#fff4d6;border-bottom:1px solid #f0d58a;color:#5a4300;font-size:13.5px;padding:7px 14px;text-align:center;line-height:1.6">' . MIND_DEMO_NOTE . '</div>';
}
