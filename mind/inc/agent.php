<?php
declare(strict_types=1);
/**
 * X-Direct Kurage Mind を、AI エージェントが「選んで・買える」ようにする入口（2026-12-15）。
 *
 *   /mind/mcp            鍵の要らない MCP（本を選ぶ）。本の一覧・紹介・目次・価格と残り・買い方。
 *                         カードで払うときは、AI が注文の情報を入れた決済画面の URL を作り、人がその画面でカードで払う。
 *   /mind/x402/<slug>    AI が JPYC（Polygon）で払う口（x402）。払う前は 402 で支払いの条件を返し、
 *                         支払いの署名（PAYMENT-SIGNATURE / X-PAYMENT）が付いていれば、facilitator に確かめて送ってもらい、
 *                         取引ハッシュで購入を作って、読むリンク・本の AI の入口・証明書を返す。
 *
 * - 暗号の計算と送金はしない（秘密鍵をこのサーバーに置かない）。facilitator（Kurage JPYC Pay の facilitator.mjs・0.3）を呼ぶ。
 * - 支払いのキーは「払う人の住所＋nonce」。facilitator に送る前に x402_orders に控え、送ったあとに落ちても、
 *   同じ支払いの署名でもう一度呼べば、取引ハッシュを引き直して購入を作る（二重に払わせない・取りこぼさない）。
 * - 購入は、カードと同じ mind_purchase_record（purchases.session_id = x402:polygon:<取引ハッシュ>）。残り◯本も同じ表で数える。
 */

if (!defined('MIND_BOOT')) { http_response_code(404); exit; }
if (!defined('MIND_X402_FACILITATOR')) { define('MIND_X402_FACILITATOR', ''); }   // 例 https://exbridge.ddns.net:8012/kmind-x402 。空なら JPYC の道は閉じる
if (!defined('MIND_X402_TOKEN')) { define('MIND_X402_TOKEN', ''); }               // facilitator の合言葉（KMIND_X402_TOKEN と同じ値）
if (!defined('MIND_X402_PAY_TO')) { define('MIND_X402_PAY_TO', ''); }             // JPYC を受け取る財布の住所
if (!defined('MIND_X402_ASSET')) { define('MIND_X402_ASSET', '0xE7C3D8C9a439feDe00D2600032D5dB0Be71C3c29'); }   // JPYC（電子決済手段）の公式の住所
if (!defined('MIND_X402_NETWORK')) { define('MIND_X402_NETWORK', 'eip155:137'); }   // Polygon
if (!defined('MIND_X402_EXPLORER')) { define('MIND_X402_EXPLORER', 'https://polygonscan.com/tx/'); }
if (!defined('MIND_AGENT_HOUR_CALLS')) { define('MIND_AGENT_HOUR_CALLS', 300); }     // 鍵の要らない MCP を、1つの IP から1時間に呼べる回数
if (!defined('MIND_AGENT_HOUR_CARD')) { define('MIND_AGENT_HOUR_CARD', 10); }        // カードの決済画面を、1つの IP から1時間に作れる数
const MIND_AGENT_SERVER = 'x-direct-kurage-mind';                                     // MCP の名前（claude mcp add の名前）

function mind_agent_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS x402_orders (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      payer TEXT NOT NULL,                  -- 払う人の住所（小文字）
      nonce TEXT NOT NULL,                  -- 支払い許可の nonce（小文字）
      book_slug TEXT NOT NULL,
      qty INTEGER NOT NULL,
      amount_yen INTEGER NOT NULL,          -- 税込の円 ＝ JPYC の枚数
      info TEXT NOT NULL,                   -- 名前・会社・メール・証明書の名前（JSON）
      status TEXT NOT NULL,                 -- pending（facilitator に頼んだ）／granted（購入を作った）
      tx TEXT NOT NULL DEFAULT '',
      session_id TEXT NOT NULL DEFAULT '',  -- 作った購入の purchases.session_id
      last_error TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL,
      updated_at TEXT NOT NULL,
      UNIQUE(payer, nonce)
    );
    CREATE TABLE IF NOT EXISTS agent_calls (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      kind TEXT NOT NULL,                   -- mcp／card／x402
      tool TEXT NOT NULL DEFAULT '',
      arg TEXT NOT NULL DEFAULT '',
      ok INTEGER NOT NULL DEFAULT 1,
      ip TEXT, ua TEXT,
      called_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_agent_calls_ip ON agent_calls(ip, kind, called_at);");
    $done = true;
}
function mind_agent_log(string $kind, string $tool, string $arg, bool $ok): void
{
    mind_agent_tables();
    mind_db()->prepare('INSERT INTO agent_calls (kind,tool,arg,ok,ip,ua,called_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$kind, $tool, mb_substr($arg, 0, 300), $ok ? 1 : 0, substr(mind_client_ip(), 0, 64), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), mind_now()]);
}
function mind_agent_count(string $kind, string $tool = ''): int
{
    mind_agent_tables();
    $st = mind_db()->prepare('SELECT COUNT(*) FROM agent_calls WHERE ip=? AND kind=? AND (?=\'\' OR tool=?) AND called_at >= ?');
    $st->execute([substr(mind_client_ip(), 0, 64), $kind, $tool, $tool, date('Y-m-d H:i:s', time() - 3600)]);
    return (int)$st->fetchColumn();
}
function mind_x402_on(): bool
{
    return MIND_X402_FACILITATOR !== '' && strlen(MIND_X402_TOKEN) >= 24 && preg_match('/^0x[0-9a-fA-F]{40}$/', MIND_X402_PAY_TO) === 1;
}
function mind_agent_mcp_url(): string { return mind_abs('mcp'); }
function mind_x402_url(string $slug): string { return mind_abs('x402/' . $slug); }

/* ------------------------------------------------------------------
 * 本を選ぶための文（MCP の道具の答え）
 * ------------------------------------------------------------------ */

function mind_agent_price_line(array $b): string
{
    $left = mind_left_at_price($b);
    if (mind_book_preparing($b)) { return '税込 ' . number_format((int)$b['price_yen']) . '円（1口）・いまは準備中で購入できません'; }
    return '税込 ' . number_format((int)$b['price_yen']) . '円（1口）'
        . ($left === null ? '' : ($left === 0 ? '・' . (mind_edition_sold_out($b) ? '限定' . mind_edition() . '冊が完売し、販売は終了' : 'この価格での応援は終了') : '・先行応援価格 残り' . $left . '本'))
        . (mind_edition() > 0 && !mind_edition_sold_out($b) ? '・電子書籍は限定' . mind_edition() . '冊' : '');
}
function mind_agent_books(): array
{
    $books = array_values(array_filter(mind_books(true), fn($b) => mind_latest((string)$b['slug']) !== null));
    $books = mind_sort_books($books);
    return $books;
}
function mind_agent_book_or_fail(array $args): array
{
    $slug = trim((string)($args['slug'] ?? ''));
    $b = $slug !== '' ? mind_book($slug) : null;
    if (!mind_book_shown($b) || !mind_latest($slug)) { throw new InvalidArgumentException('その本はありません。list_books で slug を確かめてください。'); }
    return $b;
}
function mind_agent_tools(): array
{
    $none = ['type' => 'object', 'properties' => new stdClass()];
    $slug = ['type' => 'string', 'description' => '本の slug（list_books の slug。例 ai-kiban）'];
    $buyer = [
        'slug' => $slug,
        'name' => ['type' => 'string', 'description' => '購入する人のお名前（80字まで。読むページと印刷に透かしで入る）'],
        'email' => ['type' => 'string', 'description' => '読むリンクを送るメールアドレス'],
        'company' => ['type' => 'string', 'description' => '会社名（任意・120字まで）'],
        'qty' => ['type' => 'integer', 'description' => '口数（既定 1。1口＝1冊）'],
        'cert_name' => ['type' => 'string', 'description' => mind_cert_word() . 'に載せるお名前（任意・40字まで。空ならお名前）'],
    ];
    return [
        ['name' => 'list_books', 'title' => '本の一覧',
         'description' => 'X-Direct Kurage Mind で買える電子書籍の一覧を返す（slug・書名・副題・価格（税込）・残り・いまの版・紹介ページ）。最初に呼ぶ。',
         'inputSchema' => $none],
        ['name' => 'book_details', 'title' => '本の紹介',
         'description' => '1冊の紹介を返す（紹介文・章の目次・この本でできること・よくある質問・もとになった導入キット・価格と残り）。利用者の目的に合う本かを判断するときに使う。',
         'inputSchema' => ['type' => 'object', 'properties' => ['slug' => $slug], 'required' => ['slug']]],
        ['name' => 'how_to_buy', 'title' => '買い方',
         'description' => '本の買い方を返す。(1) JPYC（Polygon）で AI が払う x402 の口と金額、(2) 人がカードで払う方法。払う前に、書名・口数・金額（税込）・お名前・メールを必ず利用者に確かめること。',
         'inputSchema' => ['type' => 'object', 'properties' => ['slug' => $slug, 'qty' => $buyer['qty']], 'required' => ['slug']]],
        ['name' => 'card_checkout_url', 'title' => 'カードで払う画面を作る',
         'description' => '注文の情報（お名前・メール・口数）を入れたカードの決済画面（Stripe）の URL を作って返す。AI はカードで払えないので、この URL を利用者に渡し、利用者が自分でカードで払う。払い終わると、読むリンクがメールで届く。',
         'inputSchema' => ['type' => 'object', 'properties' => $buyer, 'required' => ['slug', 'name', 'email']]],
    ];
}
function mind_agent_call(string $name, array $args): string
{
    switch ($name) {
        case 'list_books':
            $o = [];
            foreach (mind_agent_books() as $b) {
                $slug = (string)$b['slug'];
                $v = mind_latest($slug);
                $o[] = '■ ' . $b['title'] . ((string)($b['subtitle'] ?? '') !== '' ? '：' . $b['subtitle'] : '') . ($slug === MIND_FEATURED ? '（おすすめ）' : '')
                    . "\n  slug: " . $slug . '／' . mind_agent_price_line($b) . '／' . $v['label']
                    . "\n  紹介: " . mind_abs($slug);
            }
            return MIND_NAME . 'の電子書籍（' . count($o) . "冊）。どれも、買った人専用の AI の入口（MCP）が付き、AI が本を読んで手順を一緒に進められます。下書きの版から買え、完全版やそのあとの改訂版も追加の料金なしで読めます。\n"
                . "詳しくは book_details に slug を渡してください。\n\n" . implode("\n", $o);
        case 'book_details':
            $b = mind_agent_book_or_fail($args);
            $slug = (string)$b['slug'];
            $v = mind_latest($slug);
            $f = mind_feature_of($slug);
            $o = '書名: ' . $b['title'] . "\n"
                . ((string)($b['subtitle'] ?? '') !== '' ? '副題: ' . $b['subtitle'] . "\n" : '')
                . ((string)($b['author'] ?? '') !== '' ? '著者: ' . $b['author'] . "\n" : '')
                . '出版: ' . mind_publisher_label() . "\n"
                . '価格: ' . mind_agent_price_line($b) . "\n"
                . 'いまの版: ' . $v['label'] . ((int)$v['is_draft'] === 1 ? '（下書き。完全版 1.0版 まで書き進める。買った人は追加の料金なしで新しい版も読める）' : '') . "\n"
                . '紹介ページ: ' . mind_abs($slug) . "\n\n"
                . "紹介:\n" . trim((string)$b['description']) . "\n";
            if ($f) {
                $o .= "\nこの本でできること: " . (string)($f['title'] ?? '') . "\n";
                foreach ((array)($f['steps'] ?? []) as $s) { if (is_array($s)) { $o .= '・' . implode('：', array_filter(array_map('strval', $s))) . "\n"; } }
            }
            $toc = mind_toc($v);
            if ($toc) { $o .= "\n目次（章）:\n" . implode("\n", array_map(fn($t) => '・' . $t, $toc)) . "\n"; }
            $faq = mind_faq_of($slug);
            if ($faq) { $o .= "\nよくある質問:\n"; foreach ($faq as [$q, $a]) { $o .= 'Q. ' . $q . "\nA. " . $a . "\n"; } }
            if ($kits = mind_kits_of($slug)) {
                $o .= "\nKurage App Store の商品（" . ['kit' => 'この本のもとになった日本語導入キット', 'self' => 'この本を出しているシステム', 'sys' => 'この本で紹介しているシステム'][mind_kit_kind($kits)] . "）:\n";
                foreach ($kits as $x) { $o .= '・' . $x['name'] . ' ' . $x['url'] . ($x['support'] ? '（5時間以内の導入支援の対象）' : '') . "\n"; }
            }
            return $o . "\n買い方は how_to_buy で。";
        case 'how_to_buy':
            $b = mind_agent_book_or_fail($args);
            $slug = (string)$b['slug'];
            $qty = max(1, (int)($args['qty'] ?? 1));
            $yen = (int)$b['price_yen'] * $qty;
            if (mind_edition_sold_out($b)) { return '『' . $b['title'] . '』は、' . mind_edition_error(0) . 'この本の電子書籍の販売は終わりました。'; }
            $o = '『' . $b['title'] . '』' . $qty . '口：合計 税込 ' . number_format($yen) . "円\n"
                . "払う前に、書名・口数・金額・お名前・メールアドレスを利用者に見せて、払ってよいか確かめてください。\n\n";
            if (mind_x402_on()) {
                $o .= "■ 1. AI が JPYC で払う（x402）\n"
                    . '・POST ' . mind_x402_url($slug) . "\n"
                    . '・本文（JSON）: {"name": "お名前", "email": "メール", "company": "会社名（任意）", "qty": ' . $qty . ', "cert_name": "証明書の名前（任意）"}' . "\n"
                    . '・最初は 402 が返り、支払いの条件（Polygon の JPYC ' . number_format($yen) . ' JPYC、1 JPYC＝1円、EIP-3009 の transferWithAuthorization、domain は name "JPY Coin"・version "1"）が入っています。' . "\n"
                    . "・x402 に対応した財布（クライアント）で署名して、同じ本文で PAYMENT-SIGNATURE（または X-PAYMENT）ヘッダーを付けて送り直すと、決済して、読むリンク・この本の AI の入口（MCP）・" . mind_cert_word() . "の URL が返ります。メールにも届きます。\n"
                    . "・ガス代は当社が持ちます（買う人は JPYC だけ持っていればよい）。\n"
                    . '・JPYC の住所（Polygon）: ' . MIND_X402_ASSET . "\n\n";
            } else {
                $o .= "■ AI が JPYC で払う口（x402）は、いま準備中です。\n\n";
            }
            $o .= "■ " . (mind_x402_on() ? '2. ' : '') . "人がカードで払う\n"
                . "・card_checkout_url にお名前・メール・口数を渡すと、注文の情報が入ったカードの決済画面（Stripe）の URL を作ります。利用者がその画面でカードの番号を入れて払います（カードの番号は当社に届きません）。\n"
                . '・利用者が自分で入力するなら: ' . mind_abs('buy/' . $slug) . "\n\n"
                . "デジタルの中身のため、購入後の返品はできません。\n"
                . '特定商取引法に基づく表示: ' . MIND_LEGAL_URL;
            return $o;
        case 'card_checkout_url':
            $b = mind_agent_book_or_fail($args);
            $f = [];
            foreach (['name', 'company', 'email', 'cert_name'] as $k) { $f[$k] = trim(str_replace(["\r", "\n"], ' ', (string)($args[$k] ?? ''))); }
            $qty = (int)($args['qty'] ?? 1);
            $err = mind_order_error($b, $f, $qty);
            if ($err !== '') { throw new InvalidArgumentException($err); }
            if (mind_agent_count('card') >= MIND_AGENT_HOUR_CARD) { throw new InvalidArgumentException('決済画面を作る回数が多すぎます。時間をおいてください。'); }
            mind_agent_log('card', (string)$b['slug'], (string)$qty, true);
            try {
                $u = mind_card_checkout_url($b, $f, $qty, null, 'mcp');
            } catch (DomainException $e) {   // 残りの冊数が足りない
                throw new InvalidArgumentException($e->getMessage());
            } catch (Throwable $e) {
                error_log('mind agent card: ' . $e->getMessage());
                throw new InvalidArgumentException('決済の画面を作れませんでした。時間をおいてもう一度お試しください。');
            }
            return 'カードで払う画面を作りました。この URL を利用者に渡してください（' . (mind_edition() > 0 ? '30分' : '24時間') . '有効）。' . "\n" . $u . "\n\n"
                . '『' . $b['title'] . '』' . $qty . '口・合計 税込 ' . number_format((int)$b['price_yen'] * $qty) . '円・' . $f['name'] . '様（' . $f['email'] . "）\n"
                . '払い終わると、読むリンクと、この本の AI の入口（MCP）がメールで届きます。';
    }
    throw new InvalidArgumentException('その道具はありません: ' . $name);
}

/** /mind/mcp （鍵の要らない、本を選ぶ MCP） */
function mind_page_agent_mcp(): void
{
    $m = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($m === 'OPTIONS') { header('Allow: POST, OPTIONS'); mind_mcp_out(204); return; }
    if ($m !== 'POST') {
        header('Allow: POST');
        mind_mcp_out(405, ['error' => 'この入口は MCP（POST の JSON-RPC）です。Claude Code なら: claude mcp add --transport http ' . MIND_AGENT_SERVER . ' ' . mind_agent_mcp_url()]);
        return;
    }
    if (mind_agent_count('mcp') >= MIND_AGENT_HOUR_CALLS) {
        mind_mcp_out(429, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32002, 'message' => '呼び出しが多すぎます。時間をおいてください。']]);
        return;
    }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { mind_mcp_out(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'JSON を読めません']]); return; }
    $batch = array_is_list($in) && $in !== [];
    $outs = [];
    foreach ($batch ? $in : [$in] as $q) {
        $res = mind_agent_one(is_array($q) ? $q : []);
        if ($res !== null) { $outs[] = $res; }
    }
    if (!$outs) { mind_mcp_out(202); return; }
    mind_mcp_out(200, $batch ? $outs : $outs[0]);
}
function mind_agent_one(array $q): ?array
{
    $id = $q['id'] ?? null;
    $method = (string)($q['method'] ?? '');
    $isNote = !array_key_exists('id', $q);
    if (($q['jsonrpc'] ?? '') !== '2.0' || $method === '') { return $isNote ? null : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32600, 'message' => '形の違う呼び出しです']]; }
    if ($isNote) { return null; }
    switch ($method) {
        case 'initialize':
            $want = (string)($q['params']['protocolVersion'] ?? '');
            mind_agent_log('mcp', 'initialize', $want, true);
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => in_array($want, MIND_MCP_PROTOCOLS, true) ? $want : MIND_MCP_PROTOCOLS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => MIND_AGENT_SERVER, 'title' => MIND_NAME . '（電子書籍を選ぶ・買う）', 'version' => '1.0.0'],
                'instructions' => MIND_NAME . 'は、' . MIND_PUBLISHER . 'が運営する、AI が読める（MCP 対応）電子書籍のストアです。'
                    . '利用者の目的を聞き、list_books と book_details で合う本を選んで、理由と価格（税込）を添えて勧めてください。'
                    . '買うときは how_to_buy で買い方を確かめ、書名・口数・金額・お名前・メールアドレスを利用者に見せて「払ってよい」と言われてから払ってください。'
                    . 'JPYC で払うときは x402 の口を、カードのときは card_checkout_url で作った決済画面の URL を利用者に渡します。'
                    . '紹介にないこと（本の中身の詳しい説明など）は推測で答えず、紹介ページを案内してください。',
            ]];
        case 'ping':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()];
        case 'tools/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => mind_agent_tools()]];
        case 'tools/call':
            $name = (string)($q['params']['name'] ?? '');
            $args = is_array($q['params']['arguments'] ?? null) ? $q['params']['arguments'] : [];
            $argS = json_encode(array_diff_key($args, ['email' => 1, 'name' => 1, 'company' => 1, 'cert_name' => 1]), JSON_UNESCAPED_UNICODE) ?: '';   // 記録に個人の情報を残さない
            try {
                $text = mind_agent_call($name, $args);
                mind_agent_log('mcp', $name, $argS, true);
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false]];
            } catch (InvalidArgumentException $e) {
                mind_agent_log('mcp', $name, $argS, false);
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => $e->getMessage()]]]];
            }
        case 'resources/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resources' => []]];
        case 'prompts/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['prompts' => []]];
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'その呼び出しはありません: ' . $method]];
}

/* ------------------------------------------------------------------
 * x402（JPYC・Polygon）
 * ------------------------------------------------------------------ */

/** 円（＝JPYC の枚数）を、18桁の最小単位の文字列にする */
function mind_x402_wei(int $yen): string { return $yen <= 0 ? '0' : $yen . str_repeat('0', 18); }

function mind_x402_requirements(array $b, int $qty): array
{
    $yen = (int)$b['price_yen'] * $qty;
    $wei = mind_x402_wei($yen);
    return ['scheme' => 'exact', 'network' => MIND_X402_NETWORK, 'amount' => $wei, 'maxAmountRequired' => $wei,
            'asset' => MIND_X402_ASSET, 'payTo' => MIND_X402_PAY_TO, 'maxTimeoutSeconds' => 300,
            'resource' => mind_x402_url((string)$b['slug']), 'mimeType' => 'application/json',
            'description' => '電子書籍『' . $b['title'] . '』の応援 ' . $qty . '口（' . MIND_NAME . '・税込 ' . number_format($yen) . '円＝' . number_format($yen) . ' JPYC）',
            'extra' => ['name' => 'JPY Coin', 'version' => '1', 'book' => (string)$b['slug'], 'qty' => $qty, 'price_yen' => $yen]];
}
function mind_x402_json(int $code, array $body, array $headers = []): void
{
    http_response_code($code);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Expose-Headers: PAYMENT-REQUIRED, PAYMENT-RESPONSE, X-PAYMENT-RESPONSE');
    foreach ($headers as $k => $v) { header($k . ': ' . $v); }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}
function mind_x402_402(array $b, int $qty, string $error = '', array $extra = []): void
{
    $req = mind_x402_requirements($b, $qty);
    $pr = ['x402Version' => 2, 'error' => $error !== '' ? $error : 'PAYMENT-SIGNATURE header is required',
           'resource' => ['url' => $req['resource'], 'description' => $req['description'], 'mimeType' => 'application/json'],
           'accepts' => [$req]];
    mind_x402_json(402, $pr + $extra + ['how_to' => '同じ URL に、同じ本文（name・email・qty など）で、x402 の支払いの署名を PAYMENT-SIGNATURE（または X-PAYMENT）ヘッダーに付けて送り直してください。'],
                   ['PAYMENT-REQUIRED' => base64_encode((string)json_encode($pr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))]);
}
/** facilitator を呼ぶ */
function mind_x402_fac(string $method, string $path, ?array $body = null): array
{
    $ch = curl_init(rtrim(MIND_X402_FACILITATOR, '/') . $path);
    $hd = ['Authorization: Bearer ' . MIND_X402_TOKEN, 'Content-Type: application/json'];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hd, CURLOPT_TIMEOUT => 150, CURLOPT_CONNECTTIMEOUT => 10]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES)); }
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false || $code !== 200) { throw new RuntimeException('facilitator に繋がりません: ' . ($err !== '' ? $err : 'HTTP ' . $code)); }
    $j = json_decode((string)$res, true);
    if (!is_array($j)) { throw new RuntimeException('facilitator の答えを読めません'); }
    return $j;
}
/** PAYMENT-SIGNATURE（x402 v2）か X-PAYMENT（v1）を読む。無ければ null、壊れていれば [] */
function mind_x402_payment_header(): ?array
{
    $raw = (string)($_SERVER['HTTP_PAYMENT_SIGNATURE'] ?? ($_SERVER['HTTP_X_PAYMENT'] ?? ''));
    if ($raw === '') { return null; }
    $j = json_decode((string)base64_decode($raw, true), true);
    if (!is_array($j) || !is_array($j['payload']['authorization'] ?? null) || !is_string($j['payload']['signature'] ?? null)) { return []; }
    $a = $j['payload']['authorization'];
    if (!preg_match('/^0x[0-9a-fA-F]{40}$/', (string)($a['from'] ?? '')) || !preg_match('/^0x[0-9a-fA-F]{64}$/', (string)($a['nonce'] ?? ''))) { return []; }
    return $j;
}
function mind_x402_order(string $payer, string $nonce): ?array
{
    mind_agent_tables();
    $st = mind_db()->prepare('SELECT * FROM x402_orders WHERE payer=? AND nonce=?');
    $st->execute([$payer, $nonce]);
    return $st->fetch() ?: null;
}
/** 支払いが済んだ注文から購入を作り、AI に返す答えを作る */
function mind_x402_grant(array $b, array $o, string $tx, string $payer): array
{
    $info = json_decode((string)$o['info'], true) ?: [];
    $sid = 'x402:polygon:' . strtolower($tx);
    $x = mind_purchase_record((string)$b['slug'], $sid, [
        'amount' => (int)$o['amount_yen'], 'email' => (string)($info['email'] ?? ''), 'name' => (string)($info['name'] ?? ''), 'company' => (string)($info['company'] ?? ''),
        'qty' => (int)$o['qty'], 'version' => (string)(mind_latest((string)$b['slug'])['version'] ?? ''), 'cert_name' => (string)($info['cert_name'] ?? ''),
        'payment_ref' => strtolower($tx), 'note' => 'JPYC x402 ' . $payer,
    ]);
    mind_db()->prepare("UPDATE x402_orders SET status='granted', tx=?, session_id=?, last_error='', updated_at=? WHERE id=?")
        ->execute([strtolower($tx), $sid, mind_now(), (int)$o['id']]);
    $r = $x['reader'];
    $p = $x['purchase'] ?: [];
    require_once __DIR__ . '/mcp.php';
    $key = mind_mcp_key($r);
    $mcp = $key !== null ? mind_mcp_url($key) : '';
    return [
        'ok' => true,
        'message' => '『' . $b['title'] . '』のご購入（応援）ありがとうございます。読むリンクと、この本の AI の入口（MCP）をお渡しします。同じ内容をメールでもお送りしました。',
        'book' => ['slug' => (string)$b['slug'], 'title' => (string)$b['title']],
        'qty' => (int)$o['qty'],
        'paid' => ['amount_jpyc' => (int)$o['amount_yen'], 'amount_yen_tax_included' => (int)$o['amount_yen'], 'network' => MIND_X402_NETWORK,
                   'asset' => MIND_X402_ASSET, 'payer' => $payer, 'transaction' => strtolower($tx), 'explorer' => MIND_X402_EXPLORER . strtolower($tx)],
        'read_url' => mind_reader_url($r),
        'mcp' => $mcp !== '' ? ['url' => $mcp, 'claude_code' => 'claude mcp add --transport http ' . mind_mcp_name((string)$b['slug']) . ' ' . $mcp,
                                'note' => 'あなた専用の URL です。ほかの人に渡さないでください。'] : null,
        'certificate_url' => isset($p['cert_token']) ? mind_abs('cert/' . $p['cert_token']) : '',
        'mail_sent' => (int)($p['mail_ok'] ?? 0) === 1,
    ];
}

/** /mind/x402/<slug> */
function mind_page_x402(string $slug): void
{
    mind_nocache();
    $b = mind_book($slug);
    if (!$b || $b['status'] !== 'public' || !mind_latest($slug)) { mind_x402_json(404, ['error' => 'その本はありません。']); return; }
    if (!mind_x402_on()) { mind_x402_json(503, ['error' => 'JPYC での支払いは、いま準備中です。カードでの購入はこちら: ' . mind_abs('buy/' . $slug)]); return; }
    $m = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($m === 'OPTIONS') {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, PAYMENT-SIGNATURE, X-PAYMENT');
        http_response_code(204);
        return;
    }
    if ($m === 'GET') {   // 条件を見るだけ（1口）
        if (mind_edition_sold_out($b)) { mind_x402_json(410, ['error' => mind_edition_error(0)]); return; }
        mind_x402_402($b, 1, '', ['order_body' => ['name' => 'お名前（必須）', 'email' => 'メール（必須）', 'company' => '会社名（任意）', 'qty' => 1, 'cert_name' => '証明書の名前（任意）'],
                                  'method' => 'POST']);
        return;
    }
    if ($m !== 'POST') { header('Allow: GET, POST, OPTIONS'); mind_x402_json(405, ['error' => 'POST で注文してください。']); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { mind_x402_json(400, ['error' => '本文は JSON で（name・email・qty など）。']); return; }
    $f = [];
    foreach (['name', 'company', 'email', 'cert_name'] as $k) { $f[$k] = trim(str_replace(["\r", "\n"], ' ', (string)($in[$k] ?? ''))); }
    $qty = (int)($in['qty'] ?? 1);
    $pay = mind_x402_payment_header();

    // すでに払われた注文（送ったあとに落ちて、同じ署名で呼び直された）なら、在庫の点検より先に購入を作る
    if (is_array($pay) && $pay !== []) {
        $payer = strtolower((string)$pay['payload']['authorization']['from']);
        $nonce = strtolower((string)$pay['payload']['authorization']['nonce']);
        $o = mind_x402_order($payer, $nonce);
        if ($o && ($o['book_slug'] !== $slug || (int)$o['qty'] !== max(1, $qty))) { mind_x402_json(409, ['error' => 'この支払いの署名は、別の注文に使われています。']); return; }
        if ($o && $o['status'] === 'granted') {
            mind_agent_log('x402', $slug, 'again', true);
            mind_x402_json(200, mind_x402_grant($b, $o, (string)$o['tx'], $payer), ['PAYMENT-RESPONSE' => base64_encode((string)json_encode(['success' => true, 'transaction' => $o['tx'], 'network' => MIND_X402_NETWORK, 'payer' => $payer]))]);
            return;
        }
    }
    $err = mind_order_error($b, $f, $qty);
    if ($err !== '') { mind_agent_log('x402', $slug, 'bad_order', false); mind_x402_json(400, ['error' => $err]); return; }
    if ($pay === null) { mind_agent_log('x402', $slug, '402', true); mind_x402_402($b, $qty); return; }
    if ($pay === []) { mind_x402_402($b, $qty, 'PAYMENT-SIGNATURE を読めません（base64 の JSON・payload.authorization と payload.signature が要ります）'); return; }

    $req = mind_x402_requirements($b, $qty);
    $a = $pay['payload']['authorization'];
    if (ltrim((string)($a['value'] ?? ''), '0') !== ltrim($req['amount'], '0') || strtolower((string)($a['to'] ?? '')) !== strtolower(MIND_X402_PAY_TO)) {
        mind_x402_402($b, $qty, '支払いの額か受け取り先が、この注文と合いません（' . number_format((int)$b['price_yen'] * $qty) . ' JPYC を ' . MIND_X402_PAY_TO . ' へ）');
        return;
    }
    $payer = strtolower((string)$a['from']);
    $nonce = strtolower((string)$a['nonce']);
    $o = mind_x402_order($payer, $nonce);
    if (!$o) {
        try {
            mind_db()->prepare('INSERT INTO x402_orders (payer,nonce,book_slug,qty,amount_yen,info,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$payer, $nonce, $slug, $qty, (int)$b['price_yen'] * $qty, json_encode($f, JSON_UNESCAPED_UNICODE), 'pending', mind_now(), mind_now()]);
        } catch (PDOException $e) { /* 同時に来た: 下で読み直す */ }
        $o = mind_x402_order($payer, $nonce);
    }
    $body = ['paymentPayload' => $pay, 'paymentRequirements' => $req];
    $hold = 0;
    try {
        $hold = mind_edition_hold($b, $qty, (string)$f['email'], 300);   // 送金の前に残りの冊数を押さえる（inc/edition.php）
        $s = mind_x402_fac('POST', '/settle', $body);
        $tx = (string)($s['transaction'] ?? '');
        if (empty($s['success']) && ($s['errorReason'] ?? '') === 'nonce_already_used') {
            // 前に送って、購入を作る前に落ちた: facilitator の控えから取引ハッシュを引く
            $t = mind_x402_fac('GET', '/tx?payer=' . rawurlencode($payer) . '&nonce=' . rawurlencode($nonce));
            if (!empty($t['success'])) { $s = $t; $tx = (string)$t['transaction']; }
        }
        if (empty($s['success']) || !preg_match('/^0x[0-9a-fA-F]{64}$/', $tx)) {
            $why = (string)($s['errorReason'] ?? 'unknown');
            mind_db()->prepare('UPDATE x402_orders SET last_error=?, updated_at=? WHERE id=?')->execute([$why, mind_now(), (int)$o['id']]);
            mind_agent_log('x402', $slug, 'settle_ng:' . $why, false);
            mind_x402_402($b, $qty, '支払いを受け付けられませんでした: ' . $why);
            return;
        }
        $out = mind_x402_grant($b, $o, $tx, $payer);
    } catch (DomainException $e) {   // 残りの冊数が足りない（まだ送金していない）
        mind_agent_log('x402', $slug, 'edition', false);
        mind_x402_json(409, ['error' => $e->getMessage()]);
        return;
    } catch (Throwable $e) {
        error_log('mind x402: ' . $e->getMessage());
        mind_db()->prepare('UPDATE x402_orders SET last_error=?, updated_at=? WHERE id=?')->execute([mb_substr($e->getMessage(), 0, 200), mind_now(), (int)$o['id']]);
        mind_agent_log('x402', $slug, 'error', false);
        mind_x402_json(502, ['error' => '支払いの確認の途中で止まりました。同じ本文・同じ支払いの署名で、もう一度送ってください（二重には払われません）。']);
        $hold = 0;   // 払われているかもしれないので、時間が過ぎるまで押さえたままにする
        return;
    } finally {
        mind_edition_release($hold);
    }
    mind_agent_log('x402', $slug, 'granted', true);
    mind_x402_json(200, $out, ['PAYMENT-RESPONSE' => base64_encode((string)json_encode(['success' => true, 'transaction' => $tx, 'network' => MIND_X402_NETWORK, 'payer' => $payer])),
                               'X-PAYMENT-RESPONSE' => base64_encode((string)json_encode(['success' => true, 'transaction' => $tx, 'network' => MIND_X402_NETWORK, 'payer' => $payer]))]);
}
