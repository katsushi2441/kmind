<?php
declare(strict_types=1);
/**
 * X-Direct Kurage Mind の MCP の入口（応援して購入した人だけ）。
 *
 * 購入した人が、自分の ChatGPT・Claude などに /mind/mcp/<AI 用の鍵> をコネクタとして足すと、
 * AI がこの本の目次を見て、節を読み、本の中を探し、版ごとの変化（制作ノート）をたどれる。
 * 要約や対話は、その人の AI がする（こちらで生成 AI は動かさない）。
 *
 * - 入口は Streamable HTTP（POST に JSON-RPC 2.0・答えは application/json の1通）。GET は 405。
 * - 鍵は読むリンクとは別（readers.mcp_key・40桁）。招待の人には出さない（管理で mcp_ok の印を付けた招待の人は使える）。取り消した人・期限切れは使えない。
 * - 直前の24時間に呼べる回数と渡す字数に上限（MIND_MCP_DAY_CALLS・MIND_MCP_DAY_CHARS）。呼んだ記録は mcp_calls に残す。
 * - 渡す本文の頭に「◯◯様（ご購入・No.…）の閲覧用」を付ける。
 */

if (!defined('MIND_BOOT')) { http_response_code(404); exit; }
if (!defined('MIND_MCP_DAY_CALLS')) { define('MIND_MCP_DAY_CALLS', 400); }
if (!defined('MIND_MCP_DAY_CHARS')) { define('MIND_MCP_DAY_CHARS', 400000); }
if (!defined('MIND_MCP_SECTION_MAX')) { define('MIND_MCP_SECTION_MAX', 16000); }   // 1回に渡す字数の上限（章をまとめて読むとき）
const MIND_MCP_PROTOCOLS = ['2025-06-18', '2025-03-26', '2024-11-05'];
const MIND_KEY_RE = '/^[a-f0-9]{40}$/';

function mind_mcp_tables(): void
{
    static $done = false;
    if ($done) { return; }
    $db = mind_db();
    $cols = array_column($db->query('PRAGMA table_info(readers)')->fetchAll(), 'name');
    if (!in_array('mcp_key', $cols, true)) { $db->exec('ALTER TABLE readers ADD COLUMN mcp_key TEXT'); }
    if (!in_array('mcp_ok', $cols, true)) { $db->exec('ALTER TABLE readers ADD COLUMN mcp_ok INTEGER NOT NULL DEFAULT 0'); }   // 招待でも AI の入口を許す印（管理の画面・API で付ける）
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_readers_mcp ON readers(mcp_key)');
    $db->exec("CREATE TABLE IF NOT EXISTS mcp_calls (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      reader_id INTEGER NOT NULL,
      book_slug TEXT NOT NULL,
      method TEXT NOT NULL,
      tool TEXT NOT NULL DEFAULT '',
      arg TEXT NOT NULL DEFAULT '',
      chars INTEGER NOT NULL DEFAULT 0,
      ok INTEGER NOT NULL DEFAULT 1,
      ip TEXT, ua TEXT,
      called_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_mcp_calls_reader ON mcp_calls(reader_id, called_at);");
    $done = true;
}

/** AI の入口を使えるか: 購入した人と、管理で印（mcp_ok）を付けた招待の人 */
function mind_mcp_allowed(array $r): bool
{
    mind_mcp_tables();   // 新しい DB でも列があるように（最初の購入者が読むページを開いたときに無いと止まる）
    if ((int)$r['revoked'] === 1) { return false; }
    if ($r['kind'] === 'purchase') { return true; }
    $st = mind_db()->prepare('SELECT mcp_ok FROM readers WHERE id=?');
    $st->execute([(int)$r['id']]);
    return $r['kind'] === 'invite' && (int)$st->fetchColumn() === 1;
}
/** AI 用の鍵（無ければ作る）。使えない人には null */
function mind_mcp_key(array $r): ?string
{
    if (!mind_mcp_allowed($r)) { return null; }
    $st = mind_db()->prepare('SELECT mcp_key FROM readers WHERE id=?');
    $st->execute([(int)$r['id']]);
    $k = (string)($st->fetchColumn() ?: '');
    $st->closeCursor();   // 読みかけのまま書くと、同時に開かれたとき database is locked になる
    if ($k === '') {
        $k = bin2hex(random_bytes(20));
        mind_db()->prepare('UPDATE readers SET mcp_key=? WHERE id=? AND (mcp_key IS NULL OR mcp_key=\'\')')->execute([$k, (int)$r['id']]);
        $st->execute([(int)$r['id']]);
        $k = (string)$st->fetchColumn();
    }
    return $k;
}
function mind_mcp_url(string $key): string
{
    return mind_abs('mcp/' . $key);
}
function mind_reader_by_mcp_key(string $key): ?array
{
    if (!preg_match(MIND_KEY_RE, $key)) { return null; }
    mind_mcp_tables();
    $st = mind_db()->prepare('SELECT * FROM readers WHERE mcp_key=?');
    $st->execute([$key]);
    $r = $st->fetch();
    return ($r && hash_equals((string)$r['mcp_key'], $key)) ? $r : null;
}

/** 購入した人に見せる「AI と一緒に読む」の欄（読むページ・購入のあとの画面で使う）。script は使わない */
function mind_mcp_panel_html(array $r): string
{
    $k = mind_mcp_key($r);
    if ($k === null) { return ''; }
    $u = mind_mcp_url($k);
    return '<div class="panel mhub-ai"><p style="margin:0 0 6px;font-weight:800">AI と一緒に読む（応援してくださった方だけ）</p>'
        . '<p style="margin:0 0 8px">お使いの ChatGPT や Claude などに、下の URL を「コネクタ（MCP サーバー）」として足すと、AI がこの本を読めるようになります。「第3章を3行で」「うちの場合は何から始める？」のように、対話しながら読めます。版ごとに何が変わったか（制作ノート）も AI に聞けます。</p>'
        . '<p style="margin:0 0 4px" class="src">あなた専用の URL（ほかの人に渡さないでください）</p>'
        . '<p style="margin:0 0 8px;padding:8px 10px;background:#f1f5f8;border-radius:8px;font-size:13px;overflow-wrap:anywhere;word-break:break-all;font-family:monospace">' . h($u) . '</p>'
        . '<p style="margin:0 0 4px;font-weight:700">Claude Code に足す（端末で1行）</p>'
        . '<p style="margin:0 0 8px;padding:8px 10px;background:#071a26;color:#e6f2fa;border-radius:8px;font-size:13px;overflow-wrap:anywhere;word-break:break-all;font-family:monospace">' . h('claude mcp add --transport http ' . mind_mcp_name((string)$r['book_slug']) . ' ' . $u) . '</p>'
        . '<p style="margin:0 0 8px">足したら、Claude Code に' . h((mind_feature_of((string)$r['book_slug'])['steps'][2][1] ?? null) ?? '「この本で紹介しているシステムを、うちの会社に入れたい。解説しながら一緒に進めて」') . 'のように頼めます。</p>'
        . '<p style="margin:0" class="src">足し方：ChatGPT は「設定」の「コネクタ（アプリ）」から、Claude は「設定」の「コネクタ」から、カスタムのコネクタとしてこの URL を足します（認証は「なし」）。画面の名前はアプリの版で変わることがあります。AI に渡す本文にも、お名前が入ります。</p></div>';
}

/* ------------------------------------------------------------------
 * 本文を節に分ける（版の index.html → sections.json に取っておく）
 * ------------------------------------------------------------------ */

function mind_mcp_text(DOMNode $n): string
{
    return trim((string)preg_replace('/[ \t\x{3000}]*\n[ \t\x{3000}]*/u', "\n", (string)preg_replace('/[ \t]+/u', ' ', $n->textContent)));
}
/** 1つの要素を、AI が読みやすい文にする */
function mind_mcp_block(DOMElement $el): string
{
    $tag = strtolower($el->tagName);
    switch ($tag) {
        case 'h3': case 'h4': return '■ ' . mind_mcp_text($el);
        case 'ul': case 'ol':
            $o = []; $i = 0;
            foreach ($el->childNodes as $li) {
                if ($li instanceof DOMElement && strtolower($li->tagName) === 'li') { $i++; $o[] = ($tag === 'ol' ? $i . '. ' : '・') . mind_mcp_text($li); }
            }
            return implode("\n", $o);
        case 'table':
            $o = [];
            foreach ($el->getElementsByTagName('tr') as $tr) {
                $cells = [];
                foreach ($tr->childNodes as $c) { if ($c instanceof DOMElement && in_array(strtolower($c->tagName), ['td', 'th'], true)) { $cells[] = mind_mcp_text($c); } }
                $o[] = implode(' | ', $cells);
            }
            return implode("\n", $o);
        case 'figure':
            $cap = $el->getElementsByTagName('figcaption')->item(0);
            return '［図］' . ($cap ? mind_mcp_text($cap) : '');
        case 'blockquote': return '＞ ' . str_replace("\n", "\n＞ ", mind_mcp_text($el));
        case 'pre': return "```\n" . trim($el->textContent) . "\n```";
        case 'a': return (strpos(' ' . $el->getAttribute('class') . ' ', ' totop ') !== false) ? '' : mind_mcp_text($el);
        default: return mind_mcp_text($el);
    }
}
/** 版の節の一覧: [['id','chapter'（章の id）,'title','level'(1|2),'text'], …] */
function mind_mcp_sections(array $v): array
{
    $dir = mind_version_dir($v);
    $cache = $dir . '/sections.json';
    $src = $dir . '/index.html';
    if (is_file($cache) && is_file($src) && filemtime($cache) >= filemtime($src)) {
        $j = json_decode((string)file_get_contents($cache), true);
        if (is_array($j)) { return $j; }
    }
    $html = is_file($src) ? (string)file_get_contents($src) : '';
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><div id="mdroot">' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    $out = [];
    $xp = new DOMXPath($dom);
    foreach ($xp->query('//section[contains(concat(" ", normalize-space(@class), " "), " chapter ")]') as $sec) {
        $cur = null; $chap = '';
        foreach ($sec->childNodes as $el) {
            if (!$el instanceof DOMElement) { continue; }
            $tag = strtolower($el->tagName);
            if ($tag === 'h1' || $tag === 'h2') {
                if ($cur) { $out[] = $cur; }
                $id = $el->getAttribute('id') ?: ('s' . count($out));
                if ($tag === 'h1') { $chap = $id; }
                $cur = ['id' => $id, 'chapter' => $chap !== '' ? $chap : $id, 'title' => mind_mcp_text($el), 'level' => $tag === 'h1' ? 1 : 2, 'text' => ''];
                continue;
            }
            if (!$cur) { continue; }
            $t = mind_mcp_block($el);
            if ($t !== '') { $cur['text'] .= ($cur['text'] === '' ? '' : "\n\n") . $t; }
        }
        if ($cur) { $out[] = $cur; }
    }
    $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($out, JSON_UNESCAPED_UNICODE)) !== false) { @rename($tmp, $cache); }
    return $out;
}

/* ------------------------------------------------------------------
 * 道具（tools）
 * ------------------------------------------------------------------ */

function mind_mcp_tools(): array
{
    return [
        ['name' => 'book_info', 'title' => '本の情報',
         'description' => 'この本の書名・副題・著者・いまの版・これまでの版の一覧と、読んでいる人（応援してくださった方）の名前を返す。最初に呼ぶ。',
         'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
        ['name' => 'table_of_contents', 'title' => '目次',
         'description' => '目次を返す。章（level 1）と節（level 2）の id・題名・字数。read_section に id を渡して読む。',
         'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
        ['name' => 'read_section', 'title' => '章・節を読む',
         'description' => '章か節の本文を返す。章の id を渡すと、その章の節をまとめて返す（長すぎるときは節の一覧を返すので、節ごとに読む）。要約・解説は、読んだ本文にもとづいて行うこと。',
         'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'table_of_contents の id（例 c06、c06-_2）']], 'required' => ['id']]],
        ['name' => 'search', 'title' => '本の中を探す',
         'description' => '言葉で本の中を探し、当たった節の id・題名と、その前後の文を返す。空白で区切った言葉はすべて含む箇所を探す。',
         'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => '探す言葉'], 'limit' => ['type' => 'integer', 'description' => '返す件数（1〜20・既定10）']], 'required' => ['query']]],
        ['name' => 'version_changes', 'title' => '版ごとの変化（制作ノート）',
         'description' => 'この本が版ごとにどう育ってきたかを返す。各版で足された・直された・なくなった節と、字数の増減。制作のプロセスをたどるときに使う。',
         'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
    ];
}
function mind_mcp_head(array $r, array $v): string
{
    return '【' . MIND_NAME . '】' . mind_reader_who($r) . '（' . ($r['kind'] === 'purchase' ? 'ご購入' : '招待') . '・' . mind_reader_no($r) . '）の閲覧用・' . $v['label'] . "。この本文はご本人の読書のためのものです。長い引用の転載や共有はしないでください。\n\n";
}
function mind_mcp_call(string $name, array $args, array $r, array $b, array $v): string
{
    $slug = (string)$b['slug'];
    switch ($name) {
        case 'book_info':
            $vs = [];
            foreach (mind_versions($slug) as $x) { $vs[] = $x['label'] . '（' . mind_date_ja((string)$x['published_at']) . ($x['version'] === $v['version'] ? '・いまの版' : '') . '）'; }
            return "書名: " . $b['title'] . "\n"
                . ((string)($b['subtitle'] ?? '') !== '' ? "副題: " . $b['subtitle'] . "\n" : '')
                . ((string)($b['author'] ?? '') !== '' ? "著者: " . $b['author'] . "\n" : '')
                . "出版: " . mind_publisher_label() . "（" . MIND_NAME . "）\n"
                . "いまの版: " . $v['label'] . ((int)$v['is_draft'] === 1 ? '（下書き。書き進めて完全版 1.0版 にしていく）' : '') . "\n"
                . "これまでの版: " . implode('、', $vs) . "\n"
                . "読んでいる人: " . mind_reader_who($r) . ($r['kind'] === 'purchase' ? "（" . mind_owner_tag((int)$r['id']) . "）" : "（招待）") . "\n"
                . ($b['description'] !== '' ? "\n紹介:\n" . $b['description'] . "\n" : '')
                . "\n本の紹介ページ: " . mind_abs($slug);
        case 'table_of_contents':
            $o = [];
            foreach (mind_mcp_sections($v) as $s) {
                $o[] = ($s['level'] === 1 ? '' : '  ') . $s['id'] . "\t" . $s['title'] . '（' . mb_strlen($s['text']) . '字）';
            }
            return "目次（" . $v['label'] . "）。id を read_section に渡すと読めます。\n" . implode("\n", $o);
        case 'read_section':
            $id = trim((string)($args['id'] ?? ''));
            $secs = mind_mcp_sections($v);
            $one = null;
            foreach ($secs as $s) { if ($s['id'] === $id) { $one = $s; } }
            if (!$one) { throw new InvalidArgumentException('その id の章・節はありません。table_of_contents で id を確かめてください。'); }
            if ($one['level'] === 2) {
                $t = '## ' . $one['title'] . "\n\n" . $one['text'];
                return mind_mcp_head($r, $v) . mb_substr($t, 0, MIND_MCP_SECTION_MAX) . (mb_strlen($t) > MIND_MCP_SECTION_MAX ? "\n\n（ここで切りました）" : '');
            }
            $parts = array_values(array_filter($secs, fn($s) => $s['chapter'] === $one['id']));
            $all = implode("\n\n", array_map(fn($s) => ($s['level'] === 1 ? '# ' : '## ') . $s['title'] . "\n\n" . $s['text'], $parts));
            if (mb_strlen($all) <= MIND_MCP_SECTION_MAX) { return mind_mcp_head($r, $v) . $all; }
            $list = implode("\n", array_map(fn($s) => $s['id'] . "\t" . $s['title'] . '（' . mb_strlen($s['text']) . '字）', array_slice($parts, 1)));
            return mind_mcp_head($r, $v) . '# ' . $one['title'] . "\n\n" . $one['text']
                . "\n\n（この章は長いので、ここまでが章のはじめです。続きは次の節を read_section で1つずつ読んでください）\n" . $list;
        case 'search':
            $q = trim((string)($args['query'] ?? ''));
            if ($q === '' || mb_strlen($q) > 100) { throw new InvalidArgumentException('探す言葉を1〜100字で入れてください。'); }
            $terms = array_values(array_filter(preg_split('/[\s\x{3000}]+/u', $q) ?: []));
            $lim = max(1, min(20, (int)($args['limit'] ?? 10)));
            $hits = [];
            foreach (mind_mcp_sections($v) as $s) {
                $hay = $s['title'] . "\n" . $s['text'];
                $ok = true;
                foreach ($terms as $t) { if (mb_stripos($hay, $t) === false) { $ok = false; break; } }
                if (!$ok) { continue; }
                $p = mb_stripos($s['text'], $terms[0]);
                $snip = $p === false ? mb_substr($s['text'], 0, 160) : mb_substr($s['text'], max(0, $p - 70), 200);
                $hits[] = $s['id'] . "\t" . $s['title'] . "\n  …" . preg_replace('/\s+/u', ' ', $snip) . '…';
                if (count($hits) >= $lim) { break; }
            }
            return $hits ? mind_mcp_head($r, $v) . '「' . $q . '」が当たった節（' . count($hits) . "件）\n" . implode("\n", $hits) : '「' . $q . '」は見つかりませんでした。言葉を変えるか、短くしてください。';
        case 'version_changes':
            $vs = mind_versions($slug);
            usort($vs, fn($a, $b2) => strcmp((string)$a['published_at'] . $a['id'], (string)$b2['published_at'] . $b2['id']));
            $o = []; $prev = null;
            foreach ($vs as $x) {
                $cur = [];
                foreach (mind_mcp_sections($x) as $s) { $cur[$s['id']] = $s; }
                $sum = array_sum(array_map(fn($s) => mb_strlen($s['text']), $cur));
                $line = '■ ' . $x['label'] . '（' . mind_date_ja((string)$x['published_at']) . '）全体 ' . number_format($sum) . '字・' . count($cur) . '節';
                if ($prev === null) {
                    $o[] = $line . "\n  最初の版。";
                } else {
                    $add = []; $chg = []; $del = [];
                    foreach ($cur as $id => $s) {
                        if (!isset($prev[$id])) { $add[] = $s['title']; }
                        elseif ($prev[$id]['text'] !== $s['text']) { $d = mb_strlen($s['text']) - mb_strlen($prev[$id]['text']); $chg[] = $s['title'] . '（' . ($d >= 0 ? '+' : '') . $d . '字）'; }
                    }
                    foreach ($prev as $id => $s) { if (!isset($cur[$id])) { $del[] = $s['title']; } }
                    $o[] = $line
                        . ($add ? "\n  足した節: " . implode('、', $add) : '')
                        . ($chg ? "\n  直した節: " . implode('、', $chg) : '')
                        . ($del ? "\n  なくした節: " . implode('、', $del) : '')
                        . (!$add && !$chg && !$del ? "\n  本文の変化なし。" : '');
                }
                $prev = $cur;
            }
            return "この本の版ごとの変化（制作ノート）\n" . implode("\n", $o);
    }
    throw new InvalidArgumentException('その道具はありません: ' . $name);
}

/* ------------------------------------------------------------------
 * 入口
 * ------------------------------------------------------------------ */

function mind_mcp_out(int $code, $payload = null): void
{
    http_response_code($code);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    if ($payload === null) { return; }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
function mind_mcp_log(array $r, string $method, string $tool, string $arg, int $chars, bool $ok): void
{
    mind_db()->prepare('INSERT INTO mcp_calls (reader_id,book_slug,method,tool,arg,chars,ok,ip,ua,called_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([(int)$r['id'], (string)$r['book_slug'], $method, $tool, mb_substr($arg, 0, 200), $chars, $ok ? 1 : 0,
                   substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), mind_now()]);
}
/** /mind/mcp/<鍵> */
function mind_page_mcp(string $key): void
{
    $m = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($m === 'OPTIONS') { header('Allow: POST, OPTIONS'); mind_mcp_out(204); return; }
    if ($m !== 'POST') { header('Allow: POST'); mind_mcp_out(405, ['error' => 'この入口は MCP（POST の JSON-RPC）です。ChatGPT や Claude のコネクタに URL を足して使います。']); return; }
    $r = mind_reader_by_mcp_key($key);
    $b = $r ? mind_book((string)$r['book_slug']) : null;
    $v = $b ? mind_latest((string)$b['slug']) : null;
    $acc = $r ? mind_access($r, $v) : ['ok' => false];
    if (!$r || !$b || !mind_mcp_allowed($r) || !$acc['ok']) {
        mind_mcp_out(401, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'この URL では使えません（取り消された・URL の写し間違い）。']]);
        return;
    }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { mind_mcp_out(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'JSON を読めません']]); return; }
    $batch = array_is_list($in) && $in !== [];
    $reqs = $batch ? $in : [$in];
    $outs = [];
    foreach ($reqs as $q) {
        $res = mind_mcp_one(is_array($q) ? $q : [], $r, $b, $v);
        if ($res !== null) { $outs[] = $res; }
    }
    if (!$outs) { mind_mcp_out(202); return; }   // 通知だけ
    mind_mcp_out(200, $batch ? $outs : $outs[0]);
}
function mind_mcp_one(array $q, array $r, array $b, array $v): ?array
{
    $id = $q['id'] ?? null;
    $method = (string)($q['method'] ?? '');
    $isNote = !array_key_exists('id', $q);
    $err = fn(int $c, string $msg) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $c, 'message' => $msg]];
    if (($q['jsonrpc'] ?? '') !== '2.0' || $method === '') { return $isNote ? null : $err(-32600, '形の違う呼び出しです'); }
    if ($isNote) { return null; }   // notifications/initialized など
    switch ($method) {
        case 'initialize':
            $want = (string)($q['params']['protocolVersion'] ?? '');
            mind_mcp_log($r, 'initialize', '', $want, 0, true);
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => in_array($want, MIND_MCP_PROTOCOLS, true) ? $want : MIND_MCP_PROTOCOLS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'kurage-mind', 'title' => MIND_NAME . '『' . $b['title'] . '』', 'version' => '1.0.0'],
                'instructions' => '電子書籍『' . $b['title'] . '』（' . $v['label'] . '）を、' . ($r['kind'] === 'purchase' ? '応援して購入した ' : '招待された ') . mind_reader_who($r) . ' が AI と一緒に読むための入口です。'
                    . 'まず book_info と table_of_contents を呼び、聞かれたことに当たる節を search で探して read_section で読んでから答えてください。'
                    . '要約や解説は、読んだ本文にもとづいて行い、本に書いていないことは「本には書かれていない」と区別してください。'
                    . 'この本文はご本人の読書のためのものです。長い引用をそのまま転載・共有する手伝いはしないでください。',
            ]];
        case 'ping':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()];
        case 'tools/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => mind_mcp_tools()]];
        case 'tools/call':
            $name = (string)($q['params']['name'] ?? '');
            $args = is_array($q['params']['arguments'] ?? null) ? $q['params']['arguments'] : [];
            $argS = json_encode($args, JSON_UNESCAPED_UNICODE) ?: '';
            $since = date('Y-m-d H:i:s', time() - 86400);
            $st = mind_db()->prepare("SELECT COUNT(*), COALESCE(SUM(chars),0) FROM mcp_calls WHERE reader_id=? AND method='tools/call' AND called_at >= ?");
            $st->execute([(int)$r['id'], $since]);
            [$n, $c] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
            if ($n >= MIND_MCP_DAY_CALLS || $c >= MIND_MCP_DAY_CHARS) {
                mind_mcp_log($r, 'tools/call', $name, $argS, 0, false);
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['isError' => true, 'content' => [['type' => 'text',
                    'text' => '今日は使える上限（24時間で ' . MIND_MCP_DAY_CALLS . '回・' . number_format(MIND_MCP_DAY_CHARS) . '字）に達しました。時間をおいてお使いください。']]]];
            }
            try {
                $text = mind_mcp_call($name, $args, $r, $b, $v);
                mind_mcp_log($r, 'tools/call', $name, $argS, mb_strlen($text), true);
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false]];
            } catch (InvalidArgumentException $e) {
                mind_mcp_log($r, 'tools/call', $name, $argS, 0, false);
                return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => $e->getMessage()]]]];
            }
        case 'resources/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['resources' => []]];
        case 'prompts/list':
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['prompts' => []]];
    }
    return $err(-32601, 'その呼び出しはありません: ' . $method);
}
