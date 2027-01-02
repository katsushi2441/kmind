<?php
/**
 * X-Direct Kurage Mind — 電子書籍の下書きを、招待された人は無料で、買った人は版が上がってもずっと、
 * 透かし付きでサイト上で読めるシステム（2026-12-13）。公開の場所 https://www.exdirect.net/mind/
 *
 * 見本: kvcart の commit 529f28f（public/kv_ebook.php）。透かし・画像の焼き込み・パスを抜ける名前をはじく作り・
 * noindex と Cache-Control・閲覧の記録と「IP が多い」の印を、ここへ移した（kvcart のファイルは変えていない）。
 *
 *   - データは data/（mind.sqlite と books/<slug>/<version>/index.html・images/）。data/ は .htaccess で外から読めない。
 *   - 読む権利（readers）: invite＝招待（下書きの版だけ・無料）／purchase＝購入（どの版もずっと）。
 *     期限（expires_at）と取り消し（revoked）が効く。読む人はいつも最新の版（published_at が来ているもののうち版番号が一番大きいもの）。
 *   - 購入は Stripe Checkout（mode=payment・即時の売上）。webhook は使わず、戻ってきた session_id で
 *     Checkout Session を取り直して payment_status=paid を確かめてから purchase を作る（同じセッションで2つ作らない）。
 *   - Stripe の秘密鍵は新しく置かず、本番の kvcart の設定（../kv_config.php の $KV_STRIPE['secret']）を読む。
 *     手元・試験は config.php の MIND_STRIPE_SECRET / MIND_STRIPE_API で上書きする。
 */
declare(strict_types=1);

if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

date_default_timezone_set('Asia/Tokyo');
mb_internal_encoding('UTF-8');

// ---- 設定の既定（config.php で define すれば上書き） ----
if (!defined('MIND_DATA')) { define('MIND_DATA', dirname(__DIR__) . '/data'); }
if (!defined('MIND_BASE')) { define('MIND_BASE', '/mind'); }
if (!defined('MIND_SITE')) { define('MIND_SITE', 'https://www.exdirect.net'); }
if (!defined('MIND_NAME')) { define('MIND_NAME', 'X-Direct Kurage Mind'); }
// 名前の読み（2026-12-25 ユーザー指示「クラゲ マインド・くらげ マインド で検索しても出るように」）。
// 題名・説明文・トップ・全ページのフッター・構造化データ・llms.txt に使う。別の名前で使うときは空（config.php で define できる）
if (!defined('MIND_KANA')) { define('MIND_KANA', MIND_NAME === 'X-Direct Kurage Mind' ? 'クラゲ マインド' : ''); }
if (!defined('MIND_KANA_FULL')) { define('MIND_KANA_FULL', MIND_KANA !== '' ? 'エックスダイレクト ' . MIND_KANA : ''); }
if (!defined('MIND_ALT_NAMES')) { define('MIND_ALT_NAMES', MIND_KANA !== '' ? ['Kurage Mind', 'クラゲ マインド', 'クラゲマインド', 'くらげ マインド', 'くらげマインド', MIND_KANA_FULL] : []); }
if (!defined('MIND_ADMIN_HASH')) { define('MIND_ADMIN_HASH', ''); }
if (!defined('MIND_API_TOKEN')) { define('MIND_API_TOKEN', ''); }
if (!defined('MIND_MAIL_FROM')) { define('MIND_MAIL_FROM', 'info@exdirect.net'); }
if (!defined('MIND_MAIL_BCC')) { define('MIND_MAIL_BCC', 'info@exdirect.net'); }
if (!defined('MIND_STRIPE_SECRET')) { define('MIND_STRIPE_SECRET', ''); }
if (!defined('MIND_STRIPE_API')) { define('MIND_STRIPE_API', 'https://api.stripe.com/v1'); }
if (!defined('MIND_STRIPE_VERSION')) { define('MIND_STRIPE_VERSION', '2026-10-28.endive'); }   // kvcart と同じ
if (!defined('MIND_KV_CONFIG')) { define('MIND_KV_CONFIG', dirname(__DIR__, 2) . '/kv_config.php'); }
if (!defined('MIND_LEGAL_URL')) { define('MIND_LEGAL_URL', 'https://www.exdirect.net/info'); }
if (!defined('MIND_LOGO')) { define('MIND_LOGO', '/img/brand/exbridge-logo.svg'); }          // kvcart のヘッダーと同じロゴ
// 2026-12-17 Mind 用のクラゲ: 志の真珠の貝を持つ（scripts/make_mind_mascot.py）
if (!defined('MIND_MASCOT')) { define('MIND_MASCOT', '/mind/img/kurage-mind.webp'); }
if (!defined('MIND_IP_DAYS')) { define('MIND_IP_DAYS', 7); }     // 何日の間の IP を数えるか
if (!defined('MIND_FULL_PRICES')) { define('MIND_FULL_PRICES', []); }   // 完全版の価格（税込）。例 ['ai-kiban' => 99000]。完全版を実際に売り出すまでは空（将来の価格と並べる二重価格表示を避ける・2026-12-14 ユーザー指示で外した）
if (!defined('MIND_FEATURED')) { define('MIND_FEATURED', 'ai-kiban'); }   // トップの一番上に「おすすめ書籍」として大きく出す本（2026-12-15 ユーザー指示『AIシステム基盤の作り方』）。'' なら出さない
if (!defined('MIND_QTY_MAX')) { define('MIND_QTY_MAX', 100); }   // 1回の購入で選べる口数の上限
if (!defined('MIND_IP_WARN')) { define('MIND_IP_WARN', 5); }     // いくつ以上の IP で印を付けるか
// ---- 運営する会社・見た目（Kurage Mind-Store として別の会社が使うときは config.php で上書きする） ----
if (!defined('MIND_DB')) { define('MIND_DB', MIND_DATA . '/mind.sqlite'); }
if (!defined('MIND_PUBLISHER')) { define('MIND_PUBLISHER', '株式会社エクスブリッジ'); }          // 出版社（紹介ページ・奥付・証明書）
if (!defined('MIND_IMPRINT')) { define('MIND_IMPRINT', ''); }   // 本の出版社として出す名前（レーベル）。文字にすると「◯◯（MIND_PUBLISHER）」と出す。例 'Kurage 出版'（2026-12-24 ユーザー「mind で出版してる本は全部 Kurage 出版から」）
if (!defined('MIND_PUBLISHER_URL')) { define('MIND_PUBLISHER_URL', 'https://exbridge.jp/'); }
if (!defined('MIND_OPERATOR')) { define('MIND_OPERATOR', 'X-Direct・株式会社エクスブリッジ'); }   // メールの署名と特商法の行に出す運営者
if (!defined('MIND_LOGO_ALT')) { define('MIND_LOGO_ALT', '株式会社エクスブリッジ'); }
if (!defined('MIND_FOOTER_HTML')) { define('MIND_FOOTER_HTML', null); }   // 文字にすると、エクスブリッジのフッターの代わりにこれを出す（信頼できる HTML）
if (!defined('MIND_AUTHOR_HTML')) { define('MIND_AUTHOR_HTML', null); }   // 文字にすると「著者について」の代わりにこれを出す。'' なら出さない
/** 本の出版社の表示（紹介ページ・読むページ・EPUB・MCP で共通） */
function mind_publisher_label(): string { return MIND_IMPRINT !== '' ? MIND_IMPRINT . '（' . MIND_PUBLISHER . '）' : MIND_PUBLISHER; }
if (!defined('MIND_SMTP')) { define('MIND_SMTP', null); }                 // ['host' => 'ssl://smtp.example.jp:465', 'user' => …, 'pass' => …]。null なら kvcart の KV_SMTP・無ければ mail()
if (!defined('MIND_DEMO')) { define('MIND_DEMO', false); }                // 見本（デモ）: Stripe を呼ばず見本の決済画面・メールを送らない
if (!defined('MIND_DEMO_NOTE')) { define('MIND_DEMO_NOTE', ''); }
if (!defined('MIND_FAVICON')) { define('MIND_FAVICON', '/img/brand/favicon.png'); }

const MIND_SLUG_RE = '/^[a-z0-9][a-z0-9-]{0,59}$/';
const MIND_VER_RE = '/^[0-9]{1,3}(\.[0-9]{1,3}){0,3}$/';
const MIND_FILE_RE = '/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}$/';   // 先頭のドット・スラッシュ・%・空白は通さない
const MIND_TOKEN_RE = '/^[a-f0-9]{40}$/';                        // 160 ビット
const MIND_SESSION_RE = '/^cs_[A-Za-z0-9_]{8,250}$/';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mind_url(string $p = ''): string
{
    return MIND_BASE . '/' . ltrim($p, '/');
}

function mind_abs(string $p = ''): string
{
    return rtrim(MIND_SITE, '/') . mind_url($p);
}

function mind_now(): string
{
    return date('Y-m-d H:i:s');
}

/* ------------------------------------------------------------------
 * DB
 * ------------------------------------------------------------------ */

function mind_db(): PDO
{
    static $db = null;
    if ($db) { return $db; }
    if (!is_dir(MIND_DATA)) { @mkdir(MIND_DATA, 0755, true); }
    if (!is_writable(MIND_DATA)) {
        throw new RuntimeException('データの場所（data/）に書き込めません。');
    }
    $ht = MIND_DATA . '/.htaccess';
    if (!is_file($ht)) { @file_put_contents($ht, "# 本の中身・DB は外から読ませない\nRequire all denied\n"); }
    $db = new PDO('sqlite:' . MIND_DB);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout=8000');
    $db->exec("CREATE TABLE IF NOT EXISTS books (
      slug TEXT PRIMARY KEY,                -- /mind/<slug>・data/books/<slug>/
      title TEXT NOT NULL,
      description TEXT NOT NULL DEFAULT '', -- 紹介ページの説明
      price_yen INTEGER NOT NULL DEFAULT 0, -- 税込
      status TEXT NOT NULL DEFAULT 'public',-- public（紹介・購入できる）／preparing（紹介は出す・購入は準備中）／hidden（紹介と購入を出さない。読む権利は生きる）
      created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS versions (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      book_slug TEXT NOT NULL,
      version TEXT NOT NULL,                -- 0.1・1.0 など
      label TEXT NOT NULL,                  -- 下書き 0.1版 など（ヘッダーと透かしに出す）
      is_draft INTEGER NOT NULL DEFAULT 1,  -- 1 なら招待の人も読める
      published_at TEXT NOT NULL,
      path TEXT NOT NULL,                   -- data/ からの置き場所 books/<slug>/<version>
      created_at TEXT NOT NULL,
      UNIQUE(book_slug, version)
    );
    CREATE TABLE IF NOT EXISTS readers (
      id INTEGER PRIMARY KEY AUTOINCREMENT, -- 読む権利の番号（透かしに出す）
      book_slug TEXT NOT NULL,
      token TEXT NOT NULL UNIQUE,
      kind TEXT NOT NULL,                   -- invite／purchase／owner
      name TEXT NOT NULL DEFAULT '',
      company TEXT NOT NULL DEFAULT '',
      email TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL,
      expires_at TEXT,                      -- 空なら期限なし
      revoked INTEGER NOT NULL DEFAULT 0,
      note TEXT NOT NULL DEFAULT ''
    );
    CREATE INDEX IF NOT EXISTS ix_readers_book ON readers(book_slug, kind);
    CREATE TABLE IF NOT EXISTS purchases (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      session_id TEXT NOT NULL UNIQUE,      -- Stripe の Checkout Session（同じセッションで2つ作らない）
      reader_id INTEGER NOT NULL,
      book_slug TEXT NOT NULL,
      amount INTEGER NOT NULL,
      email TEXT NOT NULL DEFAULT '',
      payment_intent TEXT NOT NULL DEFAULT '',
      mail_ok INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS views (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      reader_id INTEGER NOT NULL,
      book_slug TEXT NOT NULL,
      version TEXT NOT NULL,
      ip TEXT, ua TEXT,
      viewed_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS ix_views_reader ON views(reader_id, viewed_at);");
    // 応援（何口でも・何回でも）と応援証明書のための列（あとから足した）
    $cols = array_column($db->query('PRAGMA table_info(purchases)')->fetchAll(), 'name');
    foreach (['qty' => 'INTEGER NOT NULL DEFAULT 1', 'version' => "TEXT NOT NULL DEFAULT ''", 'version_label' => "TEXT NOT NULL DEFAULT ''",
              'cert_token' => 'TEXT', 'cert_name' => "TEXT NOT NULL DEFAULT ''"] as $c => $def) {
        if (!in_array($c, $cols, true)) { $db->exec("ALTER TABLE purchases ADD COLUMN $c $def"); }
    }
    $bcols = array_column($db->query('PRAGMA table_info(books)')->fetchAll(), 'name');
    // price_limit: いまの価格（先行応援価格）で売る本数の上限。0 は上限なし（2026-12-14）
    foreach (['subtitle' => "TEXT NOT NULL DEFAULT ''", 'author' => "TEXT NOT NULL DEFAULT ''", 'price_limit' => 'INTEGER NOT NULL DEFAULT 0',
              // invite_open: 招待（下書きを無料で読む）を受け付ける本か。0 は購入した人だけが読める（2026-12-15 sculta）
              'invite_open' => 'INTEGER NOT NULL DEFAULT 1',
              // 先行応援価格が売り切れたら自動で上げる次の価格と本数（2026-12-17 ユーザー「売れたら、3300円にして、残り10本にして」）。0 は決めていない
              'next_price_yen' => 'INTEGER NOT NULL DEFAULT 0', 'next_price_limit' => 'INTEGER NOT NULL DEFAULT 0'] as $c => $def) {
        if (!in_array($c, $bcols, true)) { $db->exec("ALTER TABLE books ADD COLUMN $c $def"); }
    }
    // 改訂の履歴に出す「変わったところ」（2026-12-17 ユーザー「改訂履歴ページつくって」）
    $vcols = array_column($db->query('PRAGMA table_info(versions)')->fetchAll(), 'name');
    if (!in_array('notes', $vcols, true)) { $db->exec("ALTER TABLE versions ADD COLUMN notes TEXT NOT NULL DEFAULT ''"); }
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_purchases_cert ON purchases(cert_token)');
    $db->exec('CREATE INDEX IF NOT EXISTS ix_purchases_reader ON purchases(reader_id, id)');
    mind_edition_init($db);   // 限定◯冊の番号（inc/edition.php）
    return $db;
}

/* ------------------------------------------------------------------
 * 本・版
 * ------------------------------------------------------------------ */

function mind_book(string $slug): ?array
{
    if (!preg_match(MIND_SLUG_RE, $slug)) { return null; }
    $st = mind_db()->prepare('SELECT * FROM books WHERE slug=?');
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

function mind_books(bool $publicOnly = false): array
{
    // $publicOnly: 紹介を出す本（public と preparing）
    return mind_db()->query('SELECT * FROM books' . ($publicOnly ? " WHERE status IN ('public','preparing')" : '') . ' ORDER BY created_at, slug')->fetchAll();
}
/** 紹介ページを出す本か（公開と準備中）。2026-12-26 ユーザー「準備中の状態を足して」 */
function mind_book_shown(?array $b): bool
{
    return $b !== null && $b !== false && in_array((string)$b['status'], ['public', 'preparing'], true);
}
/** 準備中の本の文。実在の方の本で了承がまだなら「ご本人に確認中のため」 */
function mind_preparing_text(array $b): string
{
    $s = mind_subject_of((string)$b['slug']);
    return ($s && empty($s['consent'])) ? 'ご本人に確認中のため準備中で、購入はまだできません。' : 'この本はいま準備中で、購入はまだできません。';
}
/** 紹介は出すが、購入は止めている本（了承をいただく前など） */
function mind_book_preparing(array $b): bool
{
    return (string)$b['status'] === 'preparing';
}

function mind_versions(string $slug): array
{
    $st = mind_db()->prepare('SELECT * FROM versions WHERE book_slug=?');
    $st->execute([$slug]);
    $rows = $st->fetchAll();
    usort($rows, fn($a, $b) => version_compare((string)$b['version'], (string)$a['version']));
    return $rows;
}

/** 読む人が読む版（published_at が来ているもののうち、版番号が一番大きいもの）。 */
function mind_latest(string $slug): ?array
{
    $now = mind_now();
    foreach (mind_versions($slug) as $v) {
        if ((string)$v['published_at'] <= $now) { return $v; }
    }
    return null;
}

function mind_version_dir(array $v): string
{
    return MIND_DATA . '/' . $v['path'];
}

/** 本を作る・直す（slug が同じなら上書き）。 */
function mind_book_save(string $slug, string $title, int $price, string $status = 'public', ?string $desc = null, ?string $subtitle = null, ?string $author = null, ?int $limit = null, ?bool $inviteOpen = null): array
{
    if ($limit !== null && ($limit < 0 || $limit > 100000)) { throw new InvalidArgumentException('先行応援価格の本数が正しくありません'); }
    if (!preg_match(MIND_SLUG_RE, $slug)) { throw new InvalidArgumentException('slug は英小文字・数字・ハイフンで（先頭は英数字・60字まで）'); }
    if (trim($title) === '') { throw new InvalidArgumentException('書名を入れてください'); }
    if ($price < 0 || $price > 10000000) { throw new InvalidArgumentException('価格が正しくありません'); }
    if (!in_array($status, ['public', 'preparing', 'hidden'], true)) { throw new InvalidArgumentException('status は public・preparing・hidden のどれか'); }
    $old = mind_book($slug);
    if ($old) {
        mind_db()->prepare('UPDATE books SET title=?, price_yen=?, status=?, description=? WHERE slug=?')
            ->execute([trim($title), $price, $status, $desc ?? (string)$old['description'], $slug]);
        if ($subtitle !== null || $author !== null) {
            mind_db()->prepare('UPDATE books SET subtitle=?, author=? WHERE slug=?')
                ->execute([mb_substr(trim($subtitle ?? (string)$old['subtitle']), 0, 200), mb_substr(trim($author ?? (string)$old['author']), 0, 120), $slug]);
        }
    } else {
        mind_db()->prepare('INSERT INTO books (slug,title,description,price_yen,status,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$slug, trim($title), (string)$desc, $price, $status, mind_now()]);
    }
    if ($limit !== null) { mind_db()->prepare('UPDATE books SET price_limit=? WHERE slug=?')->execute([$limit, $slug]); }
    if ($inviteOpen !== null) { mind_db()->prepare('UPDATE books SET invite_open=? WHERE slug=?')->execute([$inviteOpen ? 1 : 0, $slug]); }
    return mind_book($slug);
}
/** 書名のすぐ下の、招待で無料で読める案内（2026-12-25 ユーザー「タイトルのすぐ下に目立つように…今だけ！…予告なく終了するということも」） */
function mind_invite_banner(string $slug): string
{
    return '<div class="bk-inv"><p class="bk-inv-t"><span>今だけ！</span>招待を申し込んで、無料で読む</p>'
        . '<a class="btn buy" href="' . h(mind_url('invite/' . $slug)) . '">招待を申し込む（無料）</a>'
        . '<p class="bk-inv-n">お名前とメールアドレスを入れると、読むリンクがメールで届きます。招待の受け付けは、予告なく終了します。</p></div>';
}
/** 招待（下書きを無料で読む）を受け付ける本か。閉じた本は、購入した人だけが読める */
function mind_invite_open(?array $b): bool
{
    return $b !== null && (int)($b['invite_open'] ?? 1) === 1;
}

/** 版を足す（本文は先に data/books/<slug>/<version>/index.html に置いておく）。同じ版は label・is_draft・published_at を直す。 */
function mind_version_add(string $slug, string $version, string $label, bool $draft, string $publishedAt = ''): array
{
    if (!mind_book($slug)) { throw new InvalidArgumentException('本がありません: ' . $slug); }
    if (!preg_match(MIND_VER_RE, $version)) { throw new InvalidArgumentException('版は 0.1・1.0 のような数字で'); }
    if (trim($label) === '') { throw new InvalidArgumentException('版の表示（例: 下書き 0.1版）を入れてください'); }
    $pub = $publishedAt === '' ? mind_now() : $publishedAt;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $pub)) { throw new InvalidArgumentException('公開日時は 2026-12-13 12:00 の形で'); }
    if (strlen($pub) === 10) { $pub .= ' 00:00:00'; } elseif (strlen($pub) === 16) { $pub .= ':00'; }
    $path = 'books/' . $slug . '/' . $version;
    if (!is_file(MIND_DATA . '/' . $path . '/index.html')) {
        throw new InvalidArgumentException('本文がまだ置かれていません: data/' . $path . '/index.html（scripts/put_version.py で置く）');
    }
    mind_db()->prepare('INSERT INTO versions (book_slug,version,label,is_draft,published_at,path,created_at) VALUES (?,?,?,?,?,?,?)
                        ON CONFLICT(book_slug,version) DO UPDATE SET label=excluded.label, is_draft=excluded.is_draft, published_at=excluded.published_at')
        ->execute([$slug, $version, trim($label), $draft ? 1 : 0, $pub, $path, mind_now()]);
    $st = mind_db()->prepare('SELECT * FROM versions WHERE book_slug=? AND version=?');
    $st->execute([$slug, $version]);
    return $st->fetch();
}

/** 目次（h1 の文字だけ）。本文は出さない。 */
function mind_toc(array $v): array
{
    $f = mind_version_dir($v) . '/index.html';
    if (!is_file($f)) { return []; }
    preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/is', (string)file_get_contents($f), $m);
    $out = [];
    foreach ($m[1] as $t) {
        $t = trim(html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8'));
        if ($t !== '') { $out[] = mb_substr($t, 0, 80); }
    }
    return $out;
}

/* ------------------------------------------------------------------
 * 読む権利
 * ------------------------------------------------------------------ */

function mind_new_token(): string
{
    return bin2hex(random_bytes(20));
}

function mind_reader_create(string $slug, string $kind, string $name, string $company, string $email, ?int $days = null, string $note = ''): array
{
    if (!mind_book($slug)) { throw new InvalidArgumentException('本がありません: ' . $slug); }
    if (!in_array($kind, ['invite', 'purchase', 'owner'], true)) { throw new InvalidArgumentException('kind が正しくありません'); }
    $name = mb_substr(trim($name), 0, 80);
    $company = mb_substr(trim($company), 0, 120);
    $email = mb_substr(trim($email), 0, 200);
    if ($name === '') { throw new InvalidArgumentException('お名前を入れてください'); }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('メールの形が正しくありません: ' . $email); }
    $exp = ($days !== null && $days > 0) ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
    $tok = mind_new_token();
    mind_db()->prepare('INSERT INTO readers (book_slug,token,kind,name,company,email,created_at,expires_at,revoked,note) VALUES (?,?,?,?,?,?,?,?,0,?)')
        ->execute([$slug, $tok, $kind, $name, $company, $email, mind_now(), $exp, mb_substr($note, 0, 500)]);
    return mind_reader_by_id((int)mind_db()->lastInsertId());
}

function mind_reader_by_id(int $id): ?array
{
    $st = mind_db()->prepare('SELECT * FROM readers WHERE id=?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function mind_reader_by_token(string $slug, string $tok): ?array
{
    if (!preg_match(MIND_TOKEN_RE, $tok)) { return null; }
    $st = mind_db()->prepare('SELECT * FROM readers WHERE token=? AND book_slug=?');
    $st->execute([$tok, $slug]);
    $r = $st->fetch();
    return ($r && hash_equals((string)$r['token'], $tok)) ? $r : null;
}

function mind_reader_url(array $r): string
{
    return mind_abs('read/' . $r['book_slug']) . '?k=' . $r['token'];
}

function mind_reader_no(array $r): string
{
    return 'No.' . sprintf('%05d', (int)$r['id']);
}

function mind_reader_who(array $r): string
{
    $co = trim((string)$r['company']);
    $nm = trim((string)$r['name']);
    return trim(($co !== '' ? $co . ' ' : '') . ($nm !== '' ? $nm . '様' : ''));
}

function mind_cookie_name(string $slug): string
{
    return 'mind_k_' . str_replace('-', '_', $slug);
}

/** この本のトークン（?k= を先に、無ければクッキー）。 */
function mind_token_of(string $slug): string
{
    $k = (string)($_GET['k'] ?? '');
    if ($k !== '') { return $k; }
    return (string)($_COOKIE[mind_cookie_name($slug)] ?? '');
}

function mind_remember(string $slug, string $tok): void
{
    if (headers_sent()) { return; }
    setcookie(mind_cookie_name($slug), $tok, [
        'expires' => time() + 400 * 86400, 'path' => MIND_BASE . '/',
        'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off'), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/**
 * この読む権利で、この版を読めるか。['ok' => bool, 'code' => …, 'msg' => 読む人に出す理由]
 */
function mind_access(?array $r, ?array $v): array
{
    if (!$r) { return ['ok' => false, 'code' => 'no_reader', 'msg' => 'このリンクでは読めません。お送りしたリンクを最後までコピーできているかご確認ください。']; }
    if ((int)$r['revoked'] === 1) { return ['ok' => false, 'code' => 'revoked', 'msg' => 'このリンクは使えなくなりました。']; }
    if (!empty($r['expires_at']) && (string)$r['expires_at'] < mind_now()) {
        return ['ok' => false, 'code' => 'expired', 'msg' => 'このリンクの期限（' . substr((string)$r['expires_at'], 0, 10) . '）が過ぎました。'];
    }
    if (!$v) { return ['ok' => false, 'code' => 'no_version', 'msg' => 'この本はまだ読めるようになっていません。']; }
    if ($r['kind'] === 'invite' && !mind_invite_open(mind_book((string)$r['book_slug']))) {
        return ['ok' => false, 'code' => 'need_purchase', 'msg' => 'この本は、購入した方だけがお読みいただけます。招待のリンクでは読めなくなりました。'];
    }
    if ($r['kind'] === 'invite' && (int)$v['is_draft'] !== 1) {
        return ['ok' => false, 'code' => 'need_purchase', 'msg' => '下書きの公開は終わり、完全版（' . $v['label'] . '）になりました。完全版は購入した方が読めます。'];
    }
    if (!in_array($r['kind'], ['invite', 'purchase', 'owner'], true)) { return ['ok' => false, 'code' => 'kind', 'msg' => 'このリンクでは読めません。']; }
    return ['ok' => true, 'code' => 'ok', 'msg' => ''];
}

function mind_nocache(): void
{
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
}

/* ------------------------------------------------------------------
 * 画面の部品
 * ------------------------------------------------------------------ */

const MIND_HEAD_CSS = 'header.mh{background:#fff;border-bottom:1px solid #e5ebf1}'
    . 'header.mh .in{max-width:1080px;margin:0 auto;padding:10px 16px;display:flex;gap:8px 12px;align-items:center;flex-wrap:wrap}'
    . 'header.mh .logo{display:flex;align-items:center;flex:0 0 auto}header.mh .logo img{height:34px;width:auto;max-width:100%;object-fit:contain;display:block}'
    . 'header.mh .brand{font-weight:900;font-size:19px;color:#12202f;text-decoration:none;flex:1 1 0;min-width:0;line-height:1.35;overflow-wrap:anywhere}'
    . 'header.mh .brand small{display:block;font-weight:500;font-size:11px;color:#6b7a86}'
    . 'header.mh .mascot{height:46px;width:auto;object-fit:contain;flex:0 0 auto}'
    . 'header.mh .odl{flex:0 0 auto;padding:8px 16px;border-radius:999px;background:#0a9a8f;color:#fff;font-weight:800;font-size:13.5px;line-height:1.4;text-decoration:none;white-space:nowrap}'
    . '@media (max-width:640px){header.mh .logo img{height:26px}header.mh .brand{font-size:16px}header.mh .mascot{height:38px}header.mh .odl{order:9;flex:1 1 100%;text-align:center;padding:7px 12px;font-size:13px}}';
const MIND_CSS = '*{box-sizing:border-box}body{margin:0;font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif;color:#12202f;background:#f6f9fb;line-height:1.8}'
    . 'a{color:#0a7d75}'
    . MIND_HEAD_CSS
    . '.wrap{max-width:960px;margin:0 auto;padding:18px 16px 56px}'
    . 'h1{font-size:26px;line-height:1.45;margin:10px 0 8px;overflow-wrap:anywhere}h2{font-size:19px;margin:28px 0 10px}'
    . '.panel{background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:16px 18px;margin:12px 0;overflow-wrap:anywhere}'
    . '.ver{display:inline-block;padding:2px 12px;border-radius:999px;background:#0b6fa8;color:#fff;font-weight:800;font-size:13px}'
    . '.btn{display:inline-block;padding:12px 20px;font-size:16px;font-weight:800;color:#fff;background:#0a9a8f;border:0;border-radius:10px;cursor:pointer;text-decoration:none;max-width:100%;white-space:normal;text-align:center;line-height:1.5}'
    . '.btn.buy{background:#e07a00}.btn.gray{background:#e7edf2;color:#3c4a55}'
    . '.src{color:#5b6b78;font-size:13.5px}.price{font-size:22px;font-weight:900}.price small{font-size:13px;font-weight:600;color:#5b6b78}'
    . '.mlimit{display:block;margin:8px 0 0;padding:6px 12px;border:2px solid #c0392b;border-radius:10px;background:#fff;color:#c0392b;font-weight:800;font-size:15px;line-height:1.5}'
    . '.mconsult{margin:22px 0;padding:18px 20px;border-radius:14px;background:#e9f6ee;border:2px solid #2f8f5b}.mconsult h2{margin:0 0 8px;font-size:19px;color:#1f6b42}.mconsult p{margin:0 0 12px;line-height:1.8}.mconsult .btn{background:#2f8f5b;border-color:#2f8f5b}'
    . '.mfeat{margin:22px 0;padding:20px 22px;border-radius:14px;background:linear-gradient(135deg,#0f2a3a,#0b6fa8);color:#fff}'
    . '.mfeat-k{margin:0 0 4px;font-size:13px;font-weight:800;color:#ffd86b}.mfeat h2,.mfeat h3{margin:0 0 10px;font-size:22px;line-height:1.45;color:#fff;border:0;padding:0}'
    . '.mfeat-value{margin:0 0 14px;padding:12px 14px;border-radius:10px;background:#fff;color:#0f2a3a;border-left:6px solid #ffd86b}'
    . '.mfeat-value p{margin:0;font-size:17px;font-weight:900;line-height:1.6}.mfeat-value p.s{margin-top:4px;font-size:13.5px;font-weight:600;color:#3d5262}'
    . '.mfeat-lead{margin:0 0 14px;font-size:15px;line-height:1.85}'
    . '.mfeat-steps{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;counter-reset:mf}'
    . '.mfeat-steps li{counter-increment:mf;background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.25);border-radius:10px;padding:10px 12px;font-size:13.5px;line-height:1.7}'
    . '.mfeat-steps li b{display:block;font-size:15px;margin-bottom:4px}.mfeat-steps li b:before{content:counter(mf) ". ";color:#ffd86b}'
    . '.mfeat-steps code{display:block;background:#071a26;color:#e6f2fa;border-radius:6px;padding:6px 8px;font-size:12.5px;overflow-wrap:anywhere;word-break:break-all}'
    . '.mfeat-note{margin:12px 0 0;font-size:13px;color:#d6e6f0}'
    . '.mfeat-badge{display:inline-block;padding:5px 12px;border-radius:999px;background:#0f2a3a;color:#ffd86b;font-weight:800;font-size:13.5px;text-decoration:none}'
    . '.mlimit small{display:block;font-weight:400;font-size:12px;color:#5b6b78;margin-top:2px}.mlimit.end{border-color:#d5dee6;color:#1f2d3a}.mlimit.ed{border-color:#a8791f;color:#7d5813}'
    . '.toc{margin:0;padding:0 0 0 1.4em}.toc li{margin:2px 0}'
    . '.alert{background:#fde8e7;border:1px solid #f3b7b2;border-radius:10px;padding:10px 14px;margin:10px 0}'
    . '.note{background:#eef8f6;border:1px solid #bfe3dd;border-radius:10px;padding:10px 14px;margin:10px 0}'
    . 'form.f label{display:block;margin:10px 0 0;font-weight:700;font-size:14px}form.f input[type=text],form.f input[type=email],form.f input[type=password],form.f input[type=number],form.f input[type=date],form.f input:not([type]),form.f select,form.f textarea{width:100%;padding:10px 12px;font-size:16px;border:2px solid #cfdae4;border-radius:9px;background:#fff}'
    . 'table.t{border-collapse:collapse;width:100%;background:#fff;font-size:13.5px}table.t th,table.t td{border:1px solid #e3eaef;padding:6px 8px;text-align:left;vertical-align:top}table.t th{background:#f1f5f8;white-space:nowrap}'
    . '.scroll{overflow-x:auto;max-width:100%}'
    . '.warn{display:inline-block;font-size:12px;padding:1px 8px;border-radius:9px;background:#b3261e;color:#fff;white-space:nowrap}'
    . 'footer.mf{border-top:1px solid #e3eaef;color:#5b6b78;font-size:13px;text-align:center;padding:18px 16px;overflow-wrap:anywhere}';

/** 読むページ: 本の CSS（h2・p・a・footer などを直接決めている）に、ヘッダー・ハブ・フッターが引っぱられないように打ち消す */
const MIND_READ_FIX_CSS = 'header.mh,.mnav,.mhub,footer.mf2{font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif}'
    . 'header.mh a,.mnav a,.mhub a,footer.mf2 a{word-break:normal}'
    . 'footer.mf2{text-align:left;padding:0;font-size:14px;color:#12202f;border-top:1px solid #e3eaef;background:#fff;position:relative;z-index:1}'
    . 'footer.mf2 h2,footer.mf2 h3,.mhub h2,.mhub h3{border:0;padding:0}footer.mf2 p{margin:0}.mkiban p{margin:0 0 12px}'
    . '.mhub{max-width:760px;margin:0 auto;padding:8px 20px 24px;line-height:1.8;font-size:15.5px}.mhub h2{font-size:19px;margin:28px 0 10px}'
    . '.mhub .panel{background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:16px 18px;margin:12px 0}.mhub .src{color:#5b6b78;font-size:13.5px}'
    . '.mhub .ver{display:inline-block;padding:1px 10px;border-radius:999px;background:#0b6fa8;color:#fff;font-weight:800;font-size:12.5px}'
    . '.mhub .btn{display:inline-block;padding:12px 18px;font-size:15.5px;font-weight:800;color:#fff;background:#0a9a8f;border:0;border-radius:10px;text-decoration:none;text-align:center;max-width:100%}.mhub .btn.buy{background:#e07a00}'
    . '.mhub-book{display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap}.mhub-book .c{flex:0 0 120px}.mhub-book .c img{width:100%;height:auto;display:block;border-radius:4px;box-shadow:0 6px 18px rgba(11,60,120,.18)}'
    . '.mhub-book .t{flex:1 1 260px;min-width:0}.mhub-book .tt{margin:0;font-size:20px;font-weight:900}.mhub-book .st{margin:2px 0 4px;font-weight:700;color:#2d4152}.mhub-book .by{margin:0 0 4px;font-size:14px}'
    . '.mhub p{margin:0 0 8px}.mhub .mrel a{color:#12202f}';
/** 自社のサービスへの道（ヘッダーのナビ）。ref はどこから来たかの印（#ref=） */
if (!defined('MIND_NAV')) define('MIND_NAV', [
    ['AI-IT顧問', 'https://exbridge.jp/ai-it-komon.html'],
    ['AI-SNS顧問', 'https://exbridge.jp/ai-sns-komon.html'],
    ['Kurage App Store', 'https://kappstore.exbridge.jp/'],
    ['ブログ', 'https://exbridge.jp/vibeblog/'],
    ['X-Direct（通販）', 'https://www.exdirect.net/'],
]);
/** その本のもとになった記事（本の紹介ページに並べる） */
if (!defined('MIND_RELATED')) define('MIND_RELATED', [
    'ai-kiban' => [
        ['電子書籍『AIシステム基盤の作り方』を準備しています（紹介と目次・挿絵）', 'https://exbridge.jp/vibeblog/2026-12-11-ai-system-kiban-ebook.html'],
        ['資本主義の問題とカブアンド｜株主101万人が手にした株より、価値のある本を届けたい', 'https://exbridge.jp/vibeblog/2026-12-12-shihonshugi-mondai-kabuand-kakoku-rodo.html'],
        ['国民総株主とは？みんなが株主になれば、みんなが豊かになるのか', 'https://exbridge.jp/vibeblog/2026-12-07-kokumin-sokabunushi-shihon-no-bunsan.html'],
        ['カブアンドの株価シミュレーション｜「あなたの資産」4,224万円は株価500円の数字', 'https://exbridge.jp/vibeblog/2026-11-27-kabuand-kabuka-simulation-500en.html'],
        ['カブアンドは赤字？決算を目論見書で読む', 'https://exbridge.jp/vibeblog/2026-11-26-kabuand-akaji-kessan.html'],
        ['カブアンドの株価と上場｜株引換券の原資は料金の上乗せ', 'https://exbridge.jp/vibeblog/2026-11-02-kabuand-kabuka-jojo-shikumi.html'],
    ],
    'sculta' => [
        ['AI に部品の3Dを作らせる Sculta 日本語導入キット（記事）', 'https://exbridge.jp/vibeblog/2026-12-11-sculta-ai-cad-nihongo-dounyu-kit.html'],
        ['Sculta 日本語導入キット（Kurage App Store）', 'https://kappstore.exbridge.jp/app.php?id=4833890acd97c349'],
        ['Sculta 入門｜AI CAD で部品の3Dと STEP を作る使い方（記事）', 'https://exbridge.jp/vibeblog/2026-12-15-sculta-nyumon-ebook.html'],
        ['sculta とは｜AIエージェント用3Dモデリングエンジン（Kurage AIエージェント開発トラッカー）', 'https://exbridge.jp/agent/r/wrong-nebula--sculta.html'],
    ],
]);
/**
 * 本ごとの売り（紹介ページ・購入ページ・招待の人の読むページで目立たせる）。2026-12-14 ユーザー
 * 「MCPに対応したから、claude codeに読ませれば、AIに解説してもらいながら、紹介してるシステムをAIに導入してもらえるのが売り」。
 * steps の2つ目の本文に {slug} を書くと AI に登録する名前（mcp_name、無ければ本の slug）になる。config.php で上書きできる（[] で出さない）
 */
if (!defined('MIND_FEATURE')) define('MIND_FEATURE', [
    'ai-kiban' => [
        'title' => 'Claude Code に読ませて、AI と一緒にシステムを導入できる本',
        // 2026-12-14 ユーザー「税込176万円分のシステムをAIと一緒に入れられる、ってことをアピールしたい」→ 案「これでよい」。
        // 金額は kappstore の販売価格（付録Eの18システムの合計。2026-12-15 に Track & GEO & SEO・Security Check・Security Watch を足して15→18）。GitHub で無料公開していることも必ず並べる（高く見せない）。完全版の予定価格は売り出す日が決まるまで書かない
        'value' => ['Kurage App Store で販売している18のシステム（合計 税込2,035,000円）を、この本を読ませた AI と一緒に、御社に入れていけます。',
                    'ソースコードは GitHub で公開しているので、本と AI があれば、自社で導入を進められます。'],
        'lead' => 'この本は、AI が読める電子書籍です（MCP 対応）。応援（購入）すると、あなた専用の URL をお渡しします。Claude Code に足せば、AI がこの本を読んで解説しながら、本で紹介しているシステム（付録E「公開しているシステムと、入れ方の入口」）を、御社のサーバーに入れる作業を一緒に進められます。読んだその日から、御社での構築を始められる本です。',
        'steps' => [
            ['応援（購入）する', '購入のあとの画面とメールで、あなた専用の URL をお知らせします。'],
            ['Claude Code に1行で足す', 'claude mcp add --transport http {slug} <あなた専用の URL>'],
            ['AI に頼む', '「この本の AI 手順書の仕組みを、うちの会社に入れたい。解説しながら一緒に進めて」'],
        ],
        'note' => 'ChatGPT や Claude のアプリにも足せます。本の中を探して読み、要約や解説をしてくれます。',
    ],
    // 2026-12-14 ユーザー「Sculta の導入手順とか使いかたとか、解説を電子書籍にできないか？」→ 案「この案でよい」
    'sculta' => [
        // AI に登録する名前。Sculta 本体の窓口（キット・本の第4章で claude mcp add sculta …）と重ならないように分ける
        'mcp_name' => 'sculta-book',
        'title' => 'Claude Code に読ませて、AI と一緒に部品の3D CADデータを作れる本',
        'value' => ['この本を読ませた AI が、Sculta の導入から、部品の形を書いて STEP・3MF・STL に書き出すところまで、本の手順どおりに一緒に進めます。',
                    'Sculta はオープンソース（GPL-3.0）です。本と AI があれば、自社で始められます。'],
        'lead' => 'この本は、AI が読める電子書籍です（MCP 対応）。応援（購入）すると、あなた専用の URL をお渡しします。Claude Code に足せば、AI がこの本を読んで解説しながら、Sculta を入れ、日本語で伝えた寸法から部品の3Dデータを作り、CAD で測れる STEP に書き出す作業を一緒に進められます。',
        'steps' => [
            ['応援（購入）する', '購入のあとの画面とメールで、あなた専用の URL をお知らせします。'],
            ['Claude Code に1行で足す', 'claude mcp add --transport http {slug} <あなた専用の URL>'],
            ['AI に頼む', '「この本の手順で Sculta を入れて、取付穴が4つある L 字のブラケットを作り、STEP で書き出して」'],
        ],
        'note' => 'ChatGPT や Claude のアプリにも足せます。本の中を探して読み、要約や解説をしてくれます。',
    ],
]);
/**
 * 本ごとのよくある質問（紹介ページに出し、FAQPage の構造化データにもする。AI の検索・回答向け）。2026-12-15
 * 答えは本の中で確かめたことだけ。config.php で上書きできる
 */
if (!defined('MIND_FAQ')) define('MIND_FAQ', [
    'ai-kiban' => [
        ['AIシステム基盤とは何ですか？', 'AI が会社の業務を進めるための土台です。この本では、業務システム、AI の入口（MCP）、AI 手順書、記録と人の確認、止まらない置き場所の5つの層に分けて説明しています。Copilot や ChatGPT を入れただけでは、AI は業務システムに手が届かず、業務は自動化されません。'],
        ['この本で紹介しているシステムは、どこで手に入りますか？', '付録Eに、GitHub で公開している18のシステム（経費精算・勤怠・請求書・グループウェア・AI メール・通販・受発注・価格表・BI・AI 手順書・SEO と AI 検索の診断・ホームページの守りの診断と改ざんの見張りなど）と入れ方の入口をまとめています。どれも MIT ライセンスで、自社に置いて使えます。Kurage App Store でも販売しています（合計 税込2,035,000円）。'],
        ['プログラムを書ける社員がいなくても始められますか？', 'プログラムを書ける社員は要りません。要るのは、業務を説明できる人、AI の下書きを確定する人、どの業務から始めるかを決める人の3つの役割です。1人で兼ねることもできます。'],
        ['どんなサーバーが要りますか？', 'PHP のファイルを置くだけで動くシステムは、データベースのサーバーが要らず、レンタルサーバーにも置けます。Laravel と Filament で作ったシステムは PHP 8.3 以上が要ります。当社は、社内のサーバーに Linux を、外から使うシステムに PHP が動くレンタルサーバーを使っています。社員の方のパソコンは Windows のままで構いません。'],
        ['AI に業務を任せても安全ですか？', 'AI に渡す操作を「読む・下書き・確定」の3段に分け、AI には原則として下書きまでを渡します。仕訳の確定、売価の変更、メールの送信など、お金や取引先にかかわる操作は、人が画面で中身を見て確定します。AI がした操作はすべて記録に残します。'],
        ['どのくらいの時間で、業務システムを作れますか？', '当社の実績では、化学分析会社で1か月30時間、4か月で合わせて120時間の作業で、約40の業務システムを作りました。1つあたりにならすと約3時間です。Claude Code が使える最低限の月額プランで回せるように、1日3〜4時間、月に8〜10日の枠で進めています。'],
        ['この本を AI に読ませるには？', '購入すると、あなた専用の URL をお知らせします。Claude Code なら「claude mcp add --transport http ai-kiban <あなた専用の URL>」の1行で足せます。足したあとは「付録Eの一覧から、◯◯を自社のサーバーに入れて」のように頼めます。'],
    ],
    'sculta' => [
        ['Sculta とは何ですか？', 'Sculta は、部品の形を文章で書き、それを3Dの形にするオープンソースのプログラムです（GPL-3.0・Rust 製）。文章で書けるので、Claude Code などの AI が形を書けます。STEP（CAD 用）・3MF と STL（3Dプリンター用）・画像・三面図に書き出せます。'],
        ['Sculta はどこに入れますか？Windows や Mac でも使えますか？', 'Claude Code を動かしている Linux の機械（パソコンでもサーバーでも）に入れます。この本で確かめたのは Ubuntu 22.04 で、版は v0.4.6 に固定してソースからビルドします。GPU は要りません。Mac と Windows では確かめていません。'],
        ['Sculta で作った部品は CAD で使えますか？', 'STEP に書き出すと、穴は円筒の面のまま入るので、CAD で穴径を測れます。ただし面取りは穴をあける前にしてください。穴のあとに面取りすると、STEP が平面1,264枚の集まりに崩れ、穴径を測れなくなりました（v0.4.6 での実測）。'],
        ['日本語の文字を刻印できますか？', 'Sculta の文字の機能（text3d）は日本語を扱えません。この本では、日本語の文字を形にして入れるやり方（キットの jtext.py）を説明しています。'],
        ['どの AI で使えますか？', 'Claude Code や Codex のように、指示を読んでコマンドを実行できる AI で使えます。社内のローカル AI（gemma4 12B）で試したときは、18回中4回しか形にできなかったので、この本は Claude 級の AI を前提にしています。'],
        ['この本と「Sculta 日本語導入キット」は何が違いますか？', 'この本は、導入の手順と使い方を説明した解説です。キットは、版を固定して入れるスクリプト、見本10個、AI に渡す日本語の手引き、安全に使う設定をまとめた一式で、Kurage App Store で販売しています。'],
        ['この本を AI に読ませるには？', '購入すると、あなた専用の URL をお知らせします。Claude Code なら「claude mcp add --transport http sculta-book <あなた専用の URL>」の1行で足せます。足したあとは「この本の手順で Sculta を入れて」のように頼めます。'],
    ],
]);
/**
 * 本ごとの売り・よくある質問・関連記事を、本ごとの JSON（inc/books/<slug>.json）から読む（2026-12-15・日本語導入キットの本34冊）。
 * 形: {"feature": {mcp_name,title,value,lead,steps,note}, "faq": [[問,答],…], "related": [[題,URL],…]}。
 * 上の定数（MIND_FEATURE・MIND_FAQ・MIND_RELATED）にある本は定数が先（ai-kiban・sculta）。inc/ は外から読めない
 */
function mind_bookmeta(string $slug): array
{
    static $c = [];
    if (!array_key_exists($slug, $c)) {
        $f = __DIR__ . '/books/' . $slug . '.json';
        $c[$slug] = (preg_match(MIND_SLUG_RE, $slug) && is_file($f)) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    }
    return $c[$slug];
}
/**
 * 一覧の並べ方（2026-12-17 ユーザー指示「日本語化キットの書籍は掲載順位下げて、AI駆動シリーズとかOSS以外が上位掲載したい」）。
 * おすすめ（MIND_FEATURED）→ ふつうの本 → 本ごとの JSON に "group": "low" がある本（OSS の日本語導入キットの本）。同じ組の中は新しい順・同じ日なら slug 順。
 * "group": "bottom" の本は、いちばん下に置く（2026-12-17 ユーザー指示「障害者グループホームの書籍は、mindの並び順の一番下でいい」）。
 * "group": "top" の本は、おすすめのすぐ次に置く（2026-12-18 ユーザー指示「QRの本を、売れてる本なので、ＡＩシステム基盤の次においてほしい」）。
 * "group": "second" の本は、おすすめの次・"top" より前（2026-12-21 ユーザー指示「mind-vision この本をmindの掲載順の２番目にして」）。
 * "group": "last" の本は、"bottom" よりも下・一覧のいちばん最後に置く（2026-12-29 ユーザー指示「ガーシーの本は、一番下に下げて」）。
 * "order": 数 がある本は、おすすめのすぐ次に、数の小さい順で置く（group より先）。2 なら一覧の2番目（2026-12-26 ユーザー指示「２番目にmindビジョン、３番目に浜田さん、４番目に猪俣さんの本にして」）。
 * 2.5=mind-on-demand（2026-12-30 ユーザー指示「ondemandの書籍、並び順を、mindビジョンの次にして」。小数で間に入れる）。
 * 2=mind-vision・3=seisan-kanri・4=qr-system は固定（2026-12-29 ユーザー指示「生産管理３冊目、QRコードが４冊目で、固定してほしい」）。新しい本に付けるなら 5 から後ろ。同じ数が2冊にあると scripts/deploy.py が止まる。
 */
function mind_sort_books(array $books): array
{
    $rank = function (array $b): int {
        $slug = (string)$b['slug'];
        if ($slug === MIND_FEATURED) { return 0; }
        $g = mind_bookmeta($slug)['group'] ?? '';
        if (is_numeric(mind_bookmeta($slug)['order'] ?? null)) { return 1; }
        return $g === 'second' ? 2 : ($g === 'top' ? 3 : ($g === 'last' ? 7 : ($g === 'bottom' ? 6 : ($g === 'low' ? 5 : 4))));
    };
    $ord = fn(array $b): float => (float)(mind_bookmeta((string)$b['slug'])['order'] ?? 0);
    usort($books, fn($a, $b) => ($rank($a) <=> $rank($b)) ?: ($ord($a) <=> $ord($b)) ?: (strcmp((string)$b['created_at'], (string)$a['created_at']) ?: strcmp((string)$a['slug'], (string)$b['slug'])));
    return array_values($books);
}
/**
 * 実在の方を取り上げた本（本ごとの JSON の "subject": {"names": ["浜田聡"], "consent": true}）。
 * consent=true はご本人の了承をいただいた本。2026-12-26 ユーザー「相互フォローの方には了承…修正・出版停止の要望には応じる…Kurage 出版の責任で」。
 * 相互フォローは了承ではないので、了承をはっきりいただいた本だけ consent=true にする。
 */
function mind_subject_of(string $slug): ?array
{
    $s = mind_bookmeta($slug)['subject'] ?? null;
    return (is_array($s) && !empty($s['names'])) ? $s : null;
}
function mind_subject_names(array $s): string
{
    return implode('・', array_map(fn($n) => $n . 'さん', (array)$s['names']));
}
function mind_imprint_name(): string { return MIND_IMPRINT !== '' ? MIND_IMPRINT : MIND_PUBLISHER; }
/** 本のページ（とブログ）に出す、了承の有無の一文。実在の方の本でなければ '' */
function mind_subject_text(string $slug): string
{
    $s = mind_subject_of($slug);
    if (!$s) { return ''; }
    $n = mind_subject_names($s);
    if (!empty($s['consent'])) { return 'この本は、' . $n . 'の了承をいただいて出版しています。'; }
    return 'この本は、' . $n . 'の公開された発信と報道をもとに、' . mind_imprint_name() . 'の責任で書いたものです。' . $n . 'の公認や監修を受けたものではありません。ご本人から修正や販売・公開の停止のご要望があれば、すぐに応じます。';
}
/** ブログの本へのリンクのすぐ上に出す短い一文（vibeblog・X-Direct ブログ）。実在の方の本でなければ '' */
function mind_subject_short_text(string $slug): string
{
    $s = mind_subject_of($slug);
    if (!$s) { return ''; }
    $n = mind_subject_names($s);
    return !empty($s['consent']) ? '※ この本は、' . $n . 'の了承をいただいて出版しています。'
        : '※ この本は、' . $n . 'の公開された発信をもとに、' . mind_imprint_name() . 'の責任で書いたもので、ご本人の公認や監修を受けたものではありません。';
}
function mind_subject_html(string $slug): string
{
    $t = mind_subject_text($slug);
    if ($t === '') { return ''; }
    $s = mind_subject_of($slug);
    return '<p class="msubj" style="margin:12px 0 0;padding:10px 14px;border-left:4px solid ' . (!empty($s['consent']) ? '#0a726b' : '#9aa9b5') . ';background:#f5f8fa;font-size:14px;line-height:1.75;color:#24313d">'
        . h($t) . (!empty($s['consent']) ? '' : ' <a href="https://exbridge.jp/contact.php">ご連絡はこちら</a>') . '</p>';
}
/** Mind のトップと Kurage 出版のページに出す方針 */
function mind_subject_policy_html(): string
{
    return '<section class="msubjp" style="margin:30px 0 0;padding:18px 20px;border:1px solid #dbe5ec;border-radius:14px;background:#fbfdfe">'
        . '<h2 style="margin:0 0 8px;font-size:19px">実在の方を取り上げた本について</h2>'
        . '<p style="margin:0 0 8px;line-height:1.8">' . h(mind_imprint_name()) . 'の本には、実在の方の公開された発信や報道をもとに書いた本があります。これらの本は、' . h(mind_imprint_name()) . 'が編集の責任を持って出しているもので、ご本人の公認や監修を受けたものではありません。ご本人の了承をいただけた本は、本のページにそう書いています。</p>'
        . '<p style="margin:0;line-height:1.8">ご本人から、直してほしいところや、販売・公開を止めてほしいというご要望があれば、すぐに応じます。<a href="https://exbridge.jp/contact.php">ご連絡はこちら</a></p></section>';
}
function mind_feature_of(string $slug): ?array { return MIND_FEATURE[$slug] ?? (mind_bookmeta($slug)['feature'] ?? null); }
function mind_faq_of(string $slug): array { return MIND_FAQ[$slug] ?? (mind_bookmeta($slug)['faq'] ?? []); }
/** 関連の一覧。非公開にした本（status=hidden）の紹介ページへのリンクは、どの本の一覧からも自動で外す（2026-12-26） */
function mind_related_of(string $slug): array
{
    $l = MIND_RELATED[$slug] ?? (mind_bookmeta($slug)['related'] ?? []);
    return array_values(array_filter($l, static function ($r): bool {
        if (!preg_match('~^https?://(?:www\.)?exdirect\.net/mind/([a-z0-9-]+)/?(?:[?#].*)?$~', (string)($r[1] ?? ''), $m)) { return true; }
        $b = mind_book($m[1]);
        return $b === null || mind_book_shown($b);   // 本でないページ（help など）はそのまま
    }));
}
/** 本ごとのよくある質問の HTML と構造化データ。無ければ ['', null] */
function mind_faq(string $slug): array
{
    $l = mind_faq_of($slug);
    if (!$l) { return ['', null]; }
    $html = '<h2>よくある質問</h2><div class="panel">';
    $ent = [];
    foreach ($l as [$q, $a]) {
        $html .= '<h3 style="margin:10px 0 4px;font-size:16px">' . h($q) . '</h3><p style="margin:0 0 10px">' . h($a) . '</p>';
        $ent[] = ['@type' => 'Question', 'name' => $q, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a]];
    }
    return [$html . '</div>', ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $ent]];
}
/** AI（Claude Code など）に本を登録するときの名前。MIND_FEATURE の mcp_name があればそれ、無ければ本の slug */
function mind_mcp_name(string $slug): string
{
    return (string)(mind_feature_of($slug)['mcp_name'] ?? $slug);
}
/** 本ごとの売りの帯（MIND_FEATURE）。無ければ空 */
/** 相談の入口（2026-12-22）。本で紹介しているシステム（related に kappstore の商品）がある本に出す。
 *  本の json の consult（topic・title・text・button）があればその言葉で（ベンダーロックインの本は乗り換えの相談）。
 *  問い合わせへは本の名前と来たページ（#from・#ref）を渡し、どの本から相談が来たかを数える。 */
function mind_consult_html(array $b): string
{
    $slug = (string)$b['slug'];
    $c = mind_bookmeta($slug)['consult'] ?? null;
    if (!$c) {
        $sys = false;
        foreach (mind_related_of($slug) as $r) { if (strpos((string)($r[1] ?? ''), 'kappstore.exbridge.jp') !== false) { $sys = true; break; } }
        if (!$sys) { return ''; }
        $c = ['topic' => 'consult', 'title' => 'この本のシステムを、御社の業務に合わせて入れる相談',
              'text' => '本で紹介しているシステムを、御社の業務の流れや帳票、いま使っているシステムに合わせて当社が直し、御社のサーバーに入れるところまで行います。本を読んで「うちならここが違う」と思ったところを、そのまま書いて送ってください。',
              'button' => '導入の相談をする'];
    }
    $topic = ($c['topic'] ?? 'consult') === 'norikae' ? 'norikae' : 'consult';
    $u = 'https://exbridge.jp/contact.php?topic=' . $topic . ($topic === 'consult' ? '&p=' . rawurlencode('『' . $b['title'] . '』で紹介しているシステム') : '')
        . '#ref=mind-' . $topic . '-' . rawurlencode($slug) . '&from=' . rawurlencode(mind_abs($slug));
    return '<section class="mconsult"><h2>' . h($c['title']) . '</h2><p>' . h($c['text']) . '</p>'
        . '<a class="btn" href="' . h($u) . '">' . h($c['button'] ?? '相談する') . '</a></section>';
}
function mind_feature_html(string $slug, string $h = 'h2'): string
{
    $f = mind_feature_of($slug);
    if (!$f) { return ''; }
    $o = '<section class="mfeat" id="ai-feature"><p class="mfeat-k">🤖 AI が読める本（MCP 対応）</p><' . $h . '>' . h($f['title']) . '</' . $h . '>'
        . (!empty($f['value']) ? '<div class="mfeat-value"><p>' . h($f['value'][0]) . '</p>' . (isset($f['value'][1]) ? '<p class="s">' . h($f['value'][1]) . '</p>' : '') . '</div>' : '')
        . '<p class="mfeat-lead">' . h($f['lead']) . '</p><ol class="mfeat-steps">';
    foreach ($f['steps'] ?? [] as $i => [$t, $d]) {
        $d = str_replace('{slug}', mind_mcp_name($slug), $d);
        $o .= '<li><b>' . h($t) . '</b>' . ($i === 1 ? '<code>' . h($d) . '</code>' : '<span>' . h($d) . '</span>') . '</li>';
    }
    return $o . '</ol>' . (!empty($f['note']) ? '<p class="mfeat-note">' . h($f['note']) . '</p>' : '') . '</section>';
}
/** 紹介ページの書名の下に出す印（売りの帯へ飛ぶ） */
function mind_feature_badge(string $slug): string
{
    return empty(mind_feature_of($slug)) ? '' : '<p style="margin:0 0 10px"><a class="mfeat-badge" href="#ai-feature">🤖 Claude Code が読める本・AI と一緒に導入できる</a></p>';
}
const MIND_FOOT_CSS = '.mnav{background:#0f2a3a}.mnav .in{max-width:1080px;margin:0 auto;padding:0 10px;display:flex;gap:2px;overflow-x:auto;white-space:nowrap;-webkit-overflow-scrolling:touch}'
    . '.mnav a{display:block;padding:9px 12px;color:#fff;text-decoration:none;font-size:13.5px;font-weight:700}.mnav a:hover{background:#18425a}'
    . 'footer.mf2{margin-top:40px;background:#fff;border-top:1px solid #e3eaef;color:#12202f;font-size:14px;line-height:1.8}'
    . 'footer.mf2 .in{max-width:1080px;margin:0 auto;padding:24px 16px 20px}'
    . '.mkiban{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start;padding:16px;border:2px solid #0a8f85;border-radius:12px;background:#f2fbf9;margin:0 0 22px}'
    . '.mkiban .pdf{flex:0 0 130px;display:block;border:1px solid #d5dee8;border-radius:8px;overflow:hidden;background:#fff}.mkiban .pdf img{width:100%;height:auto;display:block}'
    . '.mkiban .tx{flex:1 1 280px;min-width:0}.mkiban .k{margin:0 0 4px;font-size:12px;font-weight:800;letter-spacing:.08em;color:#0a8f85}'
    . '.mkiban h2{margin:0 0 8px;font-size:19px;line-height:1.45}.mkiban p{margin:0 0 12px}'
    . '.mkiban .b{display:inline-block;margin:0 8px 8px 0;padding:9px 13px;border-radius:10px;border:2px solid #0a8f85;color:#0a8f85;background:#fff;font-weight:700;text-decoration:none}.mkiban .b.p{background:#0a8f85;color:#fff}'
    . '.mkit{padding:16px 18px;border:2px solid #0a8f85;border-radius:12px;background:#f2fbf9;margin:18px 0 8px}'
    . '.mkit .k{margin:0 0 4px;font-size:12px;font-weight:800;letter-spacing:.08em;color:#0a8f85}.mkit h2{margin:0 0 8px;font-size:19px;line-height:1.45;border:0;padding:0}'
    . '.mkit p{margin:0 0 10px;line-height:1.85}.mkit .kn{font-weight:800;color:#12202f}'
    . '.mkit .b{display:inline-block;padding:10px 16px;border-radius:10px;border:2px solid #0a8f85;font-weight:800;text-decoration:none;max-width:100%}.mkit .b.p{background:#0a8f85;color:#fff}'
    . '.mkit .kl{list-style:none;margin:0 0 4px;padding:0}.mkit .kl li{margin:0 0 12px}.mkit .kl .kn{margin:0 0 6px}.mkit .ks{display:inline-block;margin-left:4px;padding:1px 8px;border-radius:999px;background:#e9f6ee;border:1px solid #2f8f5b;color:#1f6b42;font-size:12.5px;font-weight:800;white-space:nowrap}'
    . '.mkit .ksup{margin:6px 0 0;padding:12px 14px;background:#e9f6ee;border:2px solid #2f8f5b;border-radius:10px}.mkit .ksup p{margin:0 0 6px}.mkit .ksup p:last-child{margin:0}'
    . '.mcols{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:6px 24px;margin:0 0 18px}'
    . '.mcols h3{font-size:14px;margin:0 0 4px;color:#0f7a6c}.mcols ul{list-style:none;margin:0;padding:0}.mcols li{margin:3px 0}.mcols a{color:#12202f}'
    . '.mco{border-top:1px solid #e3eaef;padding-top:14px;color:#3c4a55;font-size:13px}.mco b{color:#12202f}'
    . '.mlegal{margin-top:8px;color:#6b7a86;font-size:12.5px}'
    . '.mshare{display:flex;gap:8px;flex-wrap:wrap;margin:4px 0 10px}.mshare a,.mshare button{font-size:13.5px;padding:7px 12px;border-radius:999px;border:1px solid #cfdbe3;background:#fff;color:#12202f;text-decoration:none;cursor:pointer;font-weight:700}'
    . '.mrel{margin:0;padding:0;list-style:none}.mrel li{margin:0;border-top:1px solid #edf1f4}.mrel li:first-child{border-top:0}.mrel a{display:block;padding:9px 2px;text-decoration:none;color:#12202f}.mrel a:hover{color:#0a7d75}'
    . '.bk{display:grid;grid-template-columns:280px minmax(0,1fr) 300px;gap:24px;align-items:start;margin:12px 0 8px}'
    . '.bk-cover img{width:100%;height:auto;display:block;border-radius:6px;box-shadow:0 8px 28px rgba(11,60,120,.18)}'
    . '.bk-main h1{margin:0 0 6px;font-size:28px}.bk-sub{margin:0 0 8px;font-size:16.5px;color:#2d4152;font-weight:700;line-height:1.6}'
    . '.bk-by{margin:0 0 4px;font-size:14.5px}.bk-fmt{margin:0 0 6px;font-size:14px;color:#3c4a55}.bk-desc{margin:10px 0 0;font-size:15px;line-height:1.9}'
    . '.bk-inv{background:#fff6e5;border:2px solid #e07a00;border-radius:12px;padding:14px 16px;margin:12px 0 14px}.bk-inv-t{margin:0 0 10px;font-size:20px;font-weight:800;line-height:1.5;color:#7a3f00}.bk-inv-t span{display:table;background:#c62828;color:#fff;border-radius:6px;padding:1px 12px;margin:0 0 6px}.bk-inv .btn{width:100%;box-sizing:border-box;font-size:18px}.bk-inv-n{margin:10px 0 0;font-size:14px;line-height:1.7}'
    . '.bk-buy{background:#fff;border:1px solid #d5dee6;border-radius:12px;padding:16px;position:sticky;top:12px}.bk-buy .btn{width:100%}'
    . '.bk-info{width:100%;border-collapse:collapse}.bk-info th,.bk-info td{text-align:left;vertical-align:top;padding:9px 4px;border-top:1px solid #edf1f4;font-size:14.5px}.bk-info tr:first-child th,.bk-info tr:first-child td{border-top:0}.bk-info th{width:8.5em;color:#5b6b78;font-weight:700;white-space:nowrap}'
    . '@media (max-width:980px){.bk{grid-template-columns:220px minmax(0,1fr)}.bk-buy{grid-column:1/-1;position:static}}'
    . '@media (max-width:640px){.bk{grid-template-columns:1fr}.bk-cover{max-width:240px;margin:0 auto}.bk-main h1{font-size:24px}.bk-info th{width:6em}}'
    . '.mben{display:grid;grid-template-columns:repeat(auto-fit,minmax(176px,1fr));gap:12px;margin:10px 0 8px}'
    . '.mben>div{background:#fff;border:1px solid #e3eaef;border-radius:14px;padding:14px 16px;line-height:1.75}'
    . '.mben .ic{font-size:26px;line-height:1}.mben h3{margin:6px 0 4px;font-size:16px;color:#12202f;border:0;padding:0}.mben p{margin:0;font-size:14.5px;color:#2d3d4a}'
    . '.mben .tag{display:inline-block;margin:0 0 2px;padding:1px 9px;border-radius:999px;background:#fff1e0;color:#a85a00;font-size:11.5px;font-weight:800}'
    . '.mben-note{margin:4px 0 0;font-size:13.5px;color:#5b6b78}'
    . '.mauthor{display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap}.mauthor img{width:84px;height:84px;border-radius:50%;object-fit:cover;flex:0 0 auto}.mauthor .t{flex:1 1 260px;min-width:0}';
function mind_ref(string $u, string $ref): string
{
    return $u . '#ref=' . $ref;
}
function mind_nav_html(string $ref = 'mind-nav'): string
{
    if (!MIND_NAV) { return ''; }
    $o = '<nav class="mnav" aria-label="' . h(MIND_PUBLISHER) . 'のサービス"><div class="in">';
    foreach (MIND_NAV as [$t, $u]) { $o .= '<a href="' . h(mind_ref($u, $ref)) . '">' . h($t) . '</a>'; }
    return $o . '</div></nav>';
}
/** フッター: AIシステム基盤の資料・サービス・読みもの・X-Direct・会社概要（会社の行は1回だけ） */
function mind_footer_html(string $ref = 'mind-foot'): string
{
    $L = fn(string $t, string $u, string $r = '') => '<li><a href="' . h(mind_ref($u, $r !== '' ? $r : $ref)) . '">' . h($t) . '</a></li>';
    $books = mind_books(true);
    $bookLinks = '';
    foreach ($books as $b) { $bookLinks .= '<li><a href="' . h(mind_url($b['slug'])) . '">『' . h($b['title']) . '』</a></li>'; }
    if (is_string(MIND_FOOTER_HTML)) {   // 別の会社が使うとき: 本の一覧・ご利用案内・設定の HTML・特商法の行
        return '<footer class="mf2"><div class="in"><div class="mcols"><div><h3>読む</h3><ul>' . mind_cat_foot() . (($sr = mind_series()) ? '<li><a href="' . h(mind_url($sr['slug'])) . '#ref=mind-foot">' . h($sr['h1']) . '</a></li>' : '') . $bookLinks
            . (MIND_GC_ON ? '<li><a href="' . h(mind_url('giftcard')) . '">' . h(MIND_NAME) . ' ギフト券</a></li>' : '')
            . (MIND_OD_ON ? '<li><a href="' . h(mind_url('ondemand')) . '">' . h(MIND_OD_NAME) . '（作って欲しい本を依頼する）</a></li>' : '')
            . '<li><a href="' . h(mind_url('help')) . '">' . h(MIND_NAME) . ' のご利用案内</a></li></ul></div></div>'
            . MIND_FOOTER_HTML
            . '<div class="mlegal">' . h(MIND_NAME . (MIND_KANA !== '' ? '（' . MIND_KANA . '・くらげマインド）' : '')) . '　運営: ' . h(MIND_OPERATOR) . '｜<a href="' . h(MIND_LEGAL_URL) . '">特定商取引法に基づく表示</a></div></div></footer>';
    }
    return '<footer class="mf2"><div class="in">'
        . '<section class="mkiban" aria-label="AIシステム基盤の資料">'
        . '<a class="pdf" href="' . h(mind_ref('https://exbridge.jp/pdf/ai-system-kiban.pdf', 'mind-kiban')) . '" target="_blank" rel="noopener"><img src="https://exbridge.jp/pdf/ai-system-kiban.png" width="992" height="1404" loading="lazy" alt="AIシステム基盤の説明資料（A4・1枚）"></a>'
        . '<div class="tx"><p class="k">ご提案</p><h2>AIが業務を進める「AIシステム基盤」を、御社にも</h2>'
        . '<p>Copilot・Gemini・ChatGPT を入れただけでは、業務は自動化されません。AIが受注・メール・会計などの業務システムを直接操作できる土台を、AI-IT顧問契約の中で、御社の業務に合わせて作っていきます。X-Direct の受注・仕入先への発注・お客様へのご連絡は、この土台の上でAIが進めています。</p>'
        . '<p style="margin:0"><a class="b p" href="' . h(mind_ref('https://exbridge.jp/pdf/ai-system-kiban.pdf', 'mind-kiban')) . '" target="_blank" rel="noopener">資料をPDFで開く（A4・1枚）</a>'
        . '<a class="b" href="' . h(mind_ref('https://exbridge.jp/ai-it-komon.html', 'mind-kiban')) . '">AI-IT顧問契約を見る</a>'
        . '<a class="b" href="' . h(mind_ref('https://kappstore.exbridge.jp/ai-2days', 'mind-kiban-2days')) . '">AI業務システムを2日で作る</a></p></div></section>'
        . '<div class="mcols">'
        . '<div><h3>エクスブリッジのサービス</h3><ul>'
        . $L('AI-IT顧問', 'https://exbridge.jp/ai-it-komon.html') . $L('AI-SNS顧問', 'https://exbridge.jp/ai-sns-komon.html')
        . $L('AI業務システムを2日で作る', 'https://kappstore.exbridge.jp/ai-2days') . $L('Kurage App Store（業務システム）', 'https://kappstore.exbridge.jp/')
        . $L('AIでできること', 'https://exbridge.jp/ai-system/') . $L('システム開発 名古屋', 'https://exbridge.jp/system-kaihatsu-nagoya.html') . '</ul></div>'
        . '<div><h3>読む</h3><ul>' . mind_cat_foot() . (($sr = mind_series()) ? '<li><a href="' . h(mind_url($sr['slug'])) . '#ref=mind-foot">' . h($sr['h1']) . '</a></li>' : '') . $bookLinks . (MIND_GC_ON ? '<li><a href="' . h(mind_url('giftcard')) . '">' . h(MIND_NAME) . ' ギフト券</a></li>' : '') . (MIND_OD_ON ? '<li><a href="' . h(mind_url('ondemand')) . '">' . h(MIND_OD_NAME) . '（作って欲しい本を依頼する）</a></li>' : '') . '<li><a href="' . h(mind_url('help')) . '">' . h(MIND_NAME) . ' のご利用案内</a></li>' . (($pr = mind_press()) ? '<li><a href="' . h(mind_url($pr['slug'])) . '">' . h(MIND_IMPRINT) . ' について</a></li>' : '')
        . $L('電子書籍の紹介と目次', 'https://exbridge.jp/vibeblog/2026-12-11-ai-system-kiban-ebook.html')
        . $L('バイブコーディング的仕事ブログ', 'https://exbridge.jp/vibeblog/') . $L('AI OSS技術解説', 'https://exbridge.jp/vibeblog/oss.html')
        . $L('業務OSSカタログ', 'https://kurage.exbridge.jp/oss/') . '</ul></div>'
        . '<div><h3>X-Direct（通販）</h3><ul>'
        . $L('X-Direct（仕事に役立つアイテムを直送）', 'https://www.exdirect.net/') . $L('業務システム（買い切り）', 'https://www.exdirect.net/business-systems')
        . $L('ブログ・選び方ガイド', 'https://www.exdirect.net/guide') . $L('仕事で使えるAIへの頼み方', 'https://www.exdirect.net/business/prompt/') . $L('AIのよくある疑問', 'https://www.exdirect.net/business/q/') . $L('ご利用案内', 'https://www.exdirect.net/help') . '</ul></div>'
        . '</div>'
        . '<div class="mco"><b>株式会社エクスブリッジ</b>（EXBRIDGE, Inc.／法人番号 4180001056508）　愛知県名古屋市瑞穂区内浜町34-9 305　2004年4月設立　資本金1億250万円'
        . '　<a href="' . h(mind_ref('https://exbridge.jp/profile.html', $ref)) . '">会社概要</a>　<a href="' . h(mind_ref('https://exbridge.jp/contact.php', $ref)) . '">お問い合わせ</a>'
        . '<div class="mlegal">' . h(MIND_NAME . (MIND_KANA !== '' ? '（' . MIND_KANA . '・くらげマインド）' : '')) . '　運営: ' . h(MIND_OPERATOR) . '｜<a href="' . h(MIND_LEGAL_URL) . '">特定商取引法に基づく表示</a></div></div>'
        . '</div></footer>';
}
function mind_header_html(string $sub = 'Brainより価値が高いMind｜AIが読める電子書籍の制作を応援し活用する'): string
{
    return mind_demo_bar() . '<header class="mh"><div class="in">'
        . '<a class="logo" href="' . h(mind_url('')) . '"><img src="' . h(MIND_LOGO) . '" width="205" height="44" alt="' . h(MIND_LOGO_ALT) . '"></a>'
        . '<a class="brand" href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '<small>' . h($sub) . '</small></a>'
        // On Demand への入口（2026-12-30 ユーザー指示「ヘッダとかでもOnDemandへのリンクを」）。On Demand のページ自身には出さない
        . (MIND_OD_ON && strpos((string)($_SERVER['REQUEST_URI'] ?? ''), '/ondemand') === false
            ? '<a class="odl" href="' . h(mind_url('ondemand')) . '#ref=mind-head">作って欲しい本を依頼する</a>' : '')
        . '<img class="mascot" src="' . h(MIND_MASCOT) . '" width="265" height="300" alt="Kurage">'
        . '</div></header>' . mind_nav_html();
}

/** 普通のページの頭。$opt: noindex, desc, canonical, og */
/** 検索結果の説明（meta description）。120字までで、文の途中で切らずに「。」で終える（2026-12-15「Ubuntu 22.」で切れていた） */
function mind_desc_cut(string $desc, int $max = 120): string
{
    $t = trim(preg_replace('/\s+/u', ' ', $desc));
    if (mb_strlen($t) <= $max) { return $t; }
    $c = mb_substr($t, 0, $max);
    $p = mb_strrpos($c, '。');
    // 120字の中で切ると短すぎる（80字未満）ときは、160字までの次の文の終わりまで出す（2026-12-15 sculta が1文45字だった）
    $p2 = mb_strrpos(mb_substr($t, 0, 160), '。');
    if ($p !== false && $p < 80 && $p2 !== false && $p2 > $p) { return mb_substr($t, 0, $p2 + 1); }
    if ($p !== false && $p >= 40) { return mb_substr($c, 0, $p + 1); }
    // 最初の文が長いときは、160字までならその文の終わりまで出す（2026-12-15 ai-kiban が「構築…」で切れていた）
    $p = mb_strpos($t, '。');
    if ($p !== false && $p < 160) { return mb_substr($t, 0, $p + 1); }
    return mb_substr($c, 0, $max - 1) . '…';
}
function mind_head(string $title, array $opt = []): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><title>' . h($title) . '</title>';
    if (!empty($opt['noindex'])) {
        echo '<meta name="robots" content="noindex,nofollow,noarchive">';
    }
    if (!empty($opt['desc'])) { echo '<meta name="description" content="' . h($opt['desc']) . '">'; }
    if (!empty($opt['canonical'])) {
        // 画像の無いページは、サイト全体の OGP（mind/ogp.png・ogp/render.py で作る）を出す（2026-12-15 トップに og:image が無かった）
        $img = !empty($opt['image']) ? (string)$opt['image'] : (empty($opt['noindex']) ? mind_abs('ogp.png') : '');
        $ttl = (string)($opt['og_title'] ?? $title);
        echo '<link rel="canonical" href="' . h($opt['canonical']) . '">'
            . '<meta property="og:type" content="' . h((string)($opt['og_type'] ?? 'website')) . '"><meta property="og:title" content="' . h($ttl) . '">'
            . '<meta property="og:url" content="' . h($opt['canonical']) . '"><meta property="og:site_name" content="' . h(MIND_NAME) . '"><meta property="og:locale" content="ja_JP">'
            . (!empty($opt['desc']) ? '<meta property="og:description" content="' . h($opt['desc']) . '">' : '')
            . ($img !== '' ? '<meta property="og:image" content="' . h($img) . '"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:alt" content="' . h($ttl) . '"><meta name="twitter:card" content="summary_large_image">' : '<meta name="twitter:card" content="summary">')
            . '<meta name="twitter:title" content="' . h($ttl) . '">' . (!empty($opt['desc']) ? '<meta name="twitter:description" content="' . h($opt['desc']) . '">' : '');
    }
    if (empty($opt['noindex'])) {
        // AI 検索向けの要約（/mind/llms.txt）
        echo '<link rel="alternate" type="text/markdown" title="llms.txt" href="' . h(mind_url('llms.txt')) . '">';
    }
    if (!empty($opt['jsonld'])) {
        echo '<script type="application/ld+json">' . json_encode($opt['jsonld'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>';
    }
    echo '<link rel="icon" href="' . h(MIND_FAVICON) . '" type="image/png"><style>' . MIND_CSS . MIND_FOOT_CSS . '</style>' . mind_track_js() . '</head><body>' . mind_header_html();
}

/** アクセスの記録（2026-12-15）。本番は X-Direct と同じ /simpletrack.php、見本（proto）は kurage.exbridge.jp に集める */
function mind_track_js(): string
{
    $u = MIND_DEMO ? 'https://kurage.exbridge.jp/simpletrack.php' : '/simpletrack.php';
    return '<script>(function(){var s=document.createElement("script");s.src="' . $u . '?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s);})();</script>' . mind_ref_js();
}

/** サイトの運営者（構造化データの Organization）と、サイト（WebSite）。どのページの @graph にも入れる */
function mind_org_ld(): array
{
    return ['@type' => 'Organization', '@id' => MIND_PUBLISHER_URL . '#org', 'name' => MIND_PUBLISHER, 'alternateName' => 'EXBRIDGE, Inc.',
            'url' => MIND_PUBLISHER_URL, 'logo' => 'https://www.exdirect.net/img/brand/exbridge-logo.svg',
            'address' => ['@type' => 'PostalAddress', 'addressCountry' => 'JP', 'addressRegion' => '愛知県', 'addressLocality' => '名古屋市瑞穂区', 'streetAddress' => '内浜町34-9 305'],
            'sameAs' => ['https://www.exdirect.net/', 'https://kappstore.exbridge.jp/', 'https://x.com/xb_bittensor']];
}
function mind_site_ld(): array
{
    return ['@type' => 'WebSite', '@id' => mind_abs('') . '#site', 'name' => MIND_NAME] + (MIND_ALT_NAMES ? ['alternateName' => MIND_ALT_NAMES] : []) + ['url' => mind_abs(''), 'inLanguage' => 'ja',
            'description' => 'AI が読める（MCP 対応）電子書籍のストア。書いている途中の下書きの版から購入して、作者の制作を応援できる。',
            'publisher' => ['@id' => MIND_PUBLISHER_URL . '#org']];
}
/** パンくず。$items は [名前, 絶対URL] の並び */
function mind_crumb_ld(array $items): array
{
    $l = [];
    foreach (array_values($items) as $i => $it) { $l[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $it[0], 'item' => $it[1]]; }
    return ['@type' => 'BreadcrumbList', 'itemListElement' => $l];
}

function mind_foot(): void
{
    // コピーのボタン（.mdcopy）はどのページでも動くようにここで1回つなぐ（2026-12-24 /mind/kurage-press で押しても何も起きなかった・二重につながないよう data-on で止める）
    $js = '<script>(function(){document.querySelectorAll(".mdcopy").forEach(function(b){if(b.dataset.on)return;b.dataset.on=1;b.addEventListener("click",function(){navigator.clipboard.writeText(b.getAttribute("data-t")).then(function(){b.textContent="コピーしました";});});});})();</script>';
    echo mind_footer_html() . $js . '</body></html>';
}

function mind_deny(int $code, string $title, string $msg, string $extra = ''): void
{
    http_response_code($code);
    mind_head($title . '｜' . MIND_NAME, ['noindex' => true]);
    echo '<div class="wrap"><h1>' . h($title) . '</h1><div class="panel"><p style="margin:0">' . h($msg) . '</p>' . $extra . '</div></div>';
    mind_foot();
}

function mind_price_html(array $b): string
{
    return '<span class="price">' . number_format((int)$b['price_yen']) . '円<small>（税込）</small></span>' . mind_limit_html($b);
}

/* ------------------------------------------------------------------
 * 先行応援価格（2026-12-14 ユーザー「kappstore の限定価格・残り1本のように、残り10本にしたい」「応援して購入だから、限定価格って表現は？」→「先行応援価格・残り10本」）
 * 本ごとの price_limit（0 は上限なし）までを、いまの価格で売る。1口を1本と数える。
 *   - 数えるのは支払いが済んだ応援（purchases）で、1口の値段がいまの価格のもの。価格を上げれば、新しい価格でまた数え直す
 *   - 購入の画面では、口数を残りの本数までにする。0本になったら、その価格では決済の画面を開かない
 *   - 決済の画面を開いたまま払っていない人は数えないので、同時に払うと上限を少し超えることがある（払ったものは取り消さない）
 * ------------------------------------------------------------------ */
function mind_limit_applies(array $b): bool
{
    return (int)($b['price_limit'] ?? 0) > 0 && (int)$b['price_yen'] > 0;
}
function mind_sold_at_price(array $b): int
{
    $st = mind_db()->prepare('SELECT COALESCE(SUM(qty),0) FROM purchases WHERE book_slug=? AND amount = qty * ?');
    $st->execute([(string)$b['slug'], (int)$b['price_yen']]);
    return (int)$st->fetchColumn();
}
/** 先行応援価格の本数が売り切れたら、決めてある次の価格（next_price_yen）と本数（next_price_limit）に切り替える。次の価格が無ければ何もしない */
function mind_price_step(string $slug): void
{
    $b = mind_book($slug);
    if (!$b || !mind_limit_applies($b) || mind_edition_sold_out($b)) { return; }
    $step = defined('MIND_PRICE_STEP_YEN') ? (int)MIND_PRICE_STEP_YEN : 300;
    $next = (int)($b['next_price_yen'] ?? 0); $nl = (int)($b['next_price_limit'] ?? 0);
    // 次の価格を決めていない本も、売り切れたら MIND_PRICE_STEP_YEN 円上げて残り1本にする
    // （2026-12-24 ユーザー「購入されたら自動で300円上がって残り1冊にするはずだよね？」。手順書は left=1 だけで next を入れておらず、bouon-panel が「次の価格は準備中」で止まった）
    if ($next <= 0 || $nl <= 0) {
        if ($step <= 0) { return; }
        $next = (int)$b['price_yen'] + $step; $nl = 1;
    }
    if ((int)$b['price_limit'] - mind_sold_at_price($b) > 0) { return; }
    $nb = $b; $nb['price_yen'] = $next;
    $limit = mind_sold_at_price($nb) + $nl;
    // 次の段も決めておく：同じ本数で、さらに MIND_PRICE_STEP_YEN 円上げる（2026-12-17 ユーザー「300円づつ上げよう」）
    $after = $step > 0 ? $next + $step : 0;
    mind_db()->prepare('UPDATE books SET price_yen=?, price_limit=?, next_price_yen=?, next_price_limit=? WHERE slug=? AND price_yen=?')
        ->execute([$next, $limit, $after, $after > 0 ? $nl : 0, $slug, (int)$b['price_yen']]);
}
/** いまの価格で、あと何本（何口）売れるか。上限の無い本は null */
function mind_left_at_price(array $b): ?int
{
    static $memo = [];
    if (mind_book_preparing($b)) { return 0; }   // 準備中は買えない（売り切れと同じ扱い。表示の文は準備中のもの）
    if (mind_edition_sold_out($b)) { return 0; }   // 限定の冊数が売り切れた本は、もう売らない（inc/edition.php）
    if (!mind_limit_applies($b)) { return null; }
    $k = $b['slug'] . ':' . (int)$b['price_yen'] . ':' . (int)$b['price_limit'];
    if (!array_key_exists($k, $memo)) { $memo[$k] = max(0, (int)$b['price_limit'] - mind_sold_at_price($b)); }
    return $memo[$k];
}
function mind_limit_html(array $b): string
{
    if (mind_book_preparing($b)) { return '<span class="mlimit end">準備中<small>' . h(mind_preparing_text($b)) . '</small></span>'; }
    $ed = mind_edition_html($b);
    if (mind_edition_sold_out($b)) { return $ed; }
    $left = mind_left_at_price($b);
    if ($left === null) { return $ed; }
    $n = (int)$b['price_limit'];
    if ($left === 0) {
        return '<span class="mlimit end">この価格での応援は終了しました<small>先行応援価格（先着' . $n . '本）は終わりました。次の価格は準備中です。</small></span>' . $ed;
    }
    // 2026-12-17 ユーザー「「先行応援価格・残り1本」だけ」。説明の小さい文は出さない
    return '<span class="mlimit">先行応援価格・残り' . $left . '本</span>' . $ed;
}

function mind_buy_button(array $b, string $label = 'この本を応援して購入する'): string
{
    if (mind_left_at_price($b) === 0) { return ''; }
    return '<a class="btn buy" href="' . h(mind_url('buy/' . $b['slug'])) . '">' . h($label) . '</a>';
}

/* ------------------------------------------------------------------
 * 紹介ページ（/mind/ と /mind/<slug>）。検索に出してよい。本文は出さない
 * ------------------------------------------------------------------ */

/** 一覧（電子書籍ストアの商品一覧の形）。2026-12-15 ユーザー「表紙の画像つけたい。kappstoreの日本語キットをすべて電子書籍化するので量が増える。電子書籍ストアの商品一覧のようなデザインがいい」 */
const MIND_STORE_CSS = '.mpick{margin:4px 0 22px}.mpick-in{display:flex;gap:22px;align-items:flex-start;padding:20px;border:2px solid #f0b429;border-radius:16px;background:#fffbeb;color:#12202f;text-decoration:none}.mpick-in:hover{box-shadow:0 4px 18px rgba(0,0,0,.08)}.mpick-cv{flex:0 0 200px}.mpick-cv img{width:200px;height:auto;border-radius:8px;box-shadow:0 2px 10px rgba(0,0,0,.15);display:block}.mpick-t{flex:1;min-width:0}.mpick-k{display:inline-block;margin:0 0 8px;padding:3px 10px;border-radius:999px;background:#f0b429;color:#3b2a00;font-weight:800;font-size:13px}.mpick-ti{margin:0;font-size:24px;font-weight:800;line-height:1.35}.mpick-st{margin:4px 0 6px;color:#3c4a55;font-size:15px}.mpick-d{margin:8px 0 10px;font-size:14.5px;line-height:1.75;color:#24313d}.mpick .pr{margin:6px 0;font-size:18px;font-weight:800}.mpick .tg{margin:6px 0 12px}.mpick-b{display:inline-block}@media(max-width:640px){.mpick-in{flex-direction:column;align-items:center;padding:16px}.mpick-cv{flex:none}.mpick-cv img{width:160px}.mpick-ti{font-size:20px}}'
    . '.mst-head{display:flex;flex-wrap:wrap;gap:10px 16px;align-items:flex-end;justify-content:space-between;margin:6px 0 14px}'
    . '.mst-head h1{margin:0;font-size:26px}.mst-h1k{display:block;color:#0a726b;font-size:.62em;letter-spacing:.04em;margin-bottom:2px}.mst-lead{margin:4px 0 0;color:#3c4a55;font-size:14.5px;max-width:640px}'
    . '.mst-tools{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.mst-tools input,.mst-tools select{font:inherit;font-size:14.5px;padding:8px 12px;border:1px solid #cfdbe3;border-radius:10px;background:#fff;color:#12202f}'
    . '.mst-tools input{width:220px;max-width:100%}.mst-count{color:#5b6b78;font-size:13.5px}'
    . '.mst{display:grid;grid-template-columns:repeat(auto-fill,minmax(168px,1fr));gap:22px 18px;margin:0;padding:0;list-style:none}'
    . '.mst li{min-width:0}.mst a.c{display:block;text-decoration:none;color:#12202f}'
    . '.mst .cv{position:relative;aspect-ratio:5/8;border-radius:4px;overflow:hidden;background:#e9eff3;box-shadow:0 6px 16px rgba(11,60,120,.16);transition:transform .15s,box-shadow .15s}'
    . '.mst a.c:hover .cv{transform:translateY(-3px);box-shadow:0 12px 26px rgba(11,60,120,.24)}'
    . '.mst .cv img{width:100%;height:100%;object-fit:cover;display:block}'
    . '.mst .cv .nc{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;padding:14px;text-align:center;font-weight:900;font-size:16px;line-height:1.5;color:#fff;background:linear-gradient(160deg,#0b6fa8,#0a9a8f)}'
    . '.mst .ai{position:absolute;left:6px;top:6px;padding:2px 8px;border-radius:999px;background:rgba(15,42,58,.86);color:#fff;font-size:11.5px;font-weight:800}'
    . '.mst .t{margin:10px 0 2px;font-size:15px;font-weight:800;line-height:1.5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}'
    . '.mst .st{margin:0 0 4px;font-size:12.5px;color:#4a5a66;line-height:1.55;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}'
    . '.mst .by{margin:0;font-size:12.5px;color:#5b6b78}.mst .rt{margin:2px 0 0;font-size:12.5px;color:#5b6b78}.mst .rt b{color:#e0a100;letter-spacing:1px;font-weight:400}'
    . '.mst .pr{margin:4px 0 0;font-size:17px;font-weight:900;color:#b4232a}.mst .pr small{font-size:11.5px;font-weight:700;color:#5b6b78}'
    . '.mst .tg{display:flex;flex-wrap:wrap;gap:4px;margin:4px 0 0}.mst .tg span{font-size:11px;font-weight:800;padding:1px 7px;border-radius:999px;background:#eef4f8;color:#2d4152}'
    . '.mst .tg span.o{background:#fff1e0;color:#a85a00}.mst .tg span.e{background:#f7efdc;color:#7d5813}.mst .tg span.a{background:#0f2a3a;color:#fff}'
    . '.mpick .pr{color:#b4232a}.mpick .pr small{font-size:12px;font-weight:700;color:#5b6b78}.mpick .tg{display:flex;flex-wrap:wrap;gap:5px}.mpick .tg span{font-size:12px;font-weight:800;padding:2px 8px;border-radius:999px;background:#eef4f8;color:#2d4152}.mpick .tg span.o{background:#fff1e0;color:#a85a00}.mpick .tg span.e{background:#f7efdc;color:#7d5813}.mpick .tg span.a{background:#0f2a3a;color:#fff}.mpick .by{margin:0;color:#5b6b78;font-size:13.5px}'
    . '.mst-none{display:none;margin:20px 0;color:#5b6b78}'
    . '.mhfaq{margin:34px 0 0}.mhfaq h2{font-size:20px;margin:0 0 10px}.mhfaq details{background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:0 16px;margin:8px 0}.mhfaq summary{cursor:pointer;font-weight:800;padding:12px 0}.mhfaq details p{margin:0 0 12px;line-height:1.8}'
    . '@media (max-width:640px){.mst{grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 12px}.mst-head h1{font-size:22px}.mst-tools input{width:100%}.mst-tools{width:100%}}';
function mind_page_home(): void
{
    // 2026-12-16 ユーザー指示「デモのトップにも本の一覧とFAQを出して」: 本が1冊でも、トップは一覧とよくある質問にする（以前は1冊ならその本の紹介）
    $books = mind_books(true);
    // おすすめ → ふつうの本 → 日本語導入キットの本（mind_sort_books）。それぞれ新しい本から
    $books = mind_sort_books($books);
    // おすすめの本は一覧でも先頭に置く
    $feat = null;
    foreach ($books as $k => $fb) { if ((string)$fb['slug'] === MIND_FEATURED) { $feat = $fb; unset($books[$k]); array_unshift($books, $fb); $books = array_values($books); break; } }
    $items = []; $cards = ''; $cardOf = [];
    foreach ($books as $i => $b) {
        $slug = (string)$b['slug'];
        $v = mind_latest($slug);
        $sub = trim((string)($b['subtitle'] ?? ''));
        $author = trim((string)($b['author'] ?? ''));
        $cover = mind_public_image_url($slug, 'cover.jpg');
        $rv = function_exists('mind_review_summary') ? mind_review_summary($slug) : ['n' => 0, 'avg' => 0];
        $left = mind_left_at_price($b);
        $tags = !empty(mind_feature_of($slug)) ? '<span class="a">🤖 AI が読める</span>' : '';
        $edt = mind_edition_text($b);
        if ($left !== null && !mind_edition_sold_out($b)) { $tags .= $left > 0 ? '<span class="o">先行応援価格・残り' . $left . '本</span>' : '<span>先行応援は終了</span>'; }
        if ($edt !== '') { $tags .= '<span class="e">' . $edt . '</span>'; }
        if ($v && (int)$v['is_draft'] === 1) { $tags .= '<span>' . h($v['label']) . '</span>'; }
        elseif ($v) { $tags .= '<span>' . h($v['label']) . '</span>'; }
        if ($v && (int)$v['is_draft'] === 1 && mind_invite_open($b)) { $tags .= '<span>招待で試し読み</span>'; }
        $search = mb_strtolower($b['title'] . ' ' . $sub . ' ' . $author . ' ' . mb_substr((string)$b['description'], 0, 300));
        $inner = '<a class="c" href="' . h(mind_url($slug)) . '">'
            . '<div class="cv">' . ($cover !== '' ? '<img src="' . h($cover) . '" width="960" height="1536" loading="' . ($i < 6 ? 'eager' : 'lazy') . '" alt="『' . h($b['title']) . '』の表紙">'
                                                  : '<div class="nc">' . h($b['title']) . '</div>')
            . '</div>'
            . '<p class="t">' . h($b['title']) . '</p>'
            . ($sub !== '' ? '<p class="st">' . h($sub) . '</p>' : '')
            . ($author !== '' ? '<p class="by">' . h($author) . '（著）</p>' : '')
            . ($rv['n'] > 0 ? '<p class="rt"><b>' . mind_stars((float)$rv['avg']) . '</b> ' . h(number_format((float)$rv['avg'], 1)) . '（' . (int)$rv['n'] . '件）</p>' : '')
            . '<p class="pr">' . number_format((int)$b['price_yen']) . '円<small>（税込）</small></p>'
            . ($tags !== '' ? '<div class="tg">' . $tags . '</div>' : '')
            . '</a>';
        $cards .= '<li data-q="' . h($search) . '" data-new="' . $i . '" data-price="' . (int)$b['price_yen'] . '">' . $inner . '</li>';
        $cardOf[$slug] = '<li>' . $inner . '</li>';
        $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'url' => mind_abs($slug), 'name' => $b['title']];
    }
    $n = count($books);
    // 2026-12-15 ユーザー「OGP画像、SEO,AEO,GEO対策して」: 題名を短く・サイトの OGP・運営者と本の一覧と FAQ の構造化データ・見える FAQ
    // 2026-12-16 ユーザー指示「両方に入れて」: 考え方（著者とファンで本を生み出す・何口でも何回でも・完成度とともに価格も上がる）を説明文にも
    // 2026-12-17 ユーザー指示「Brainより価値が高いMind を、検索結果に出るタイトルにも、できれば先頭に」
    $desc = 'Brainより価値が高いMindを電子書籍で制作支援・販売するストア' . (MIND_KANA !== '' ? '、Kurage Mind（' . MIND_KANA . '）' : '') . 'です。調べる・まとめるといった Brain の仕事は AI が安くしていきます。AI が持てない著者の Mind（思い）を、下書きの版から応援価格で何口でも何回でも購入して応援でき、完全版も改訂版も追加の料金なしで読めます。どの本も AI が読めて（MCP 対応）、Claude Code に読ませると本の手順を AI が一緒に進めます。';
    $faq = mind_home_faq($n, $books);
    mind_head('Brainより価値が高いMind｜AIが読める電子書籍（MCP対応）｜' . MIND_NAME . (MIND_KANA !== '' ? '（' . MIND_KANA . '）' : ''), [
        'og_title' => 'Brainより価値が高いMind｜AIが読める電子書籍（MCP対応）｜' . MIND_NAME,
        'desc' => $desc,
        'canonical' => mind_abs(''),
        'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
            mind_org_ld(), mind_site_ld(),
            ['@type' => 'CollectionPage', '@id' => mind_abs('') . '#page', 'url' => mind_abs(''), 'name' => 'Brainより価値が高いMind｜AIが読める電子書籍（MCP対応）', 'description' => $desc, 'inLanguage' => 'ja',
             'isPartOf' => ['@id' => mind_abs('') . '#site'], 'primaryImageOfPage' => mind_abs('ogp.png'), 'mainEntity' => ['@id' => mind_abs('') . '#books']],
            ['@type' => 'ItemList', '@id' => mind_abs('') . '#books', 'name' => MIND_NAME . ' の電子書籍', 'numberOfItems' => $n, 'itemListElement' => $items],
            ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], $faq)],
        ]],
    ]);
    echo '<style>' . MIND_STORE_CSS . '</style><div class="wrap" style="max-width:1120px">'
        . '<div class="mst-head"><div><h1><span class="mst-h1k">Brainより価値が高いMind</span>AIが読める電子書籍</h1><p class="mst-lead">' . (MIND_KANA !== '' ? h(MIND_NAME . '（' . MIND_KANA_FULL . '）') . 'は、AI が読める電子書籍のストアです。' : '') . 'どの本も AI が読めます（MCP 対応）。購入して Claude Code に読ませると、本に書いた手順を、AI が説明しながら一緒に進めます。</p>'
        // 共有（2026-12-16 ユーザー指示「mindのトップにも、Xで共有や、タイトルと紹介文をコピーするボタンつけて」）
        . (function () {
            $u = mind_abs('');
            $t = 'Brainより価値が高いMind｜AIが読める電子書籍｜' . MIND_NAME;
            $s = 'Brainより価値が高いMindを電子書籍で制作支援・販売するストア。下書きの版から、クラウドファンディングのように応援価格で何口でも何回でも購入して応援できる。どの本も AI が読めて（MCP 対応）、Claude Code に読ませると本の手順を AI が一緒に進める。';
            $x = 'Brainより価値が高いMindを電子書籍で制作支援・販売するストア。下書きの版から応援価格で何口でも応援でき、どの本も AI が読めます。';   // X は日本語1字を2字と数えるので短く
            return '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($t . "\n" . $x) . '&amp;url=' . rawurlencode($u) . '">X で共有</a>'
                . '<button type="button" class="mdcopy" data-t="' . h($t . "\n" . $s . "\n" . $u) . '">タイトルと紹介文をコピー</button></div>'
                . '<script>(function(){document.querySelectorAll(\'.mdcopy\').forEach(function(b){if(b.dataset.on)return;b.dataset.on=1;b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});});})();</script>';
        })()
        . '</div>';
    if ($n > 0) {
        echo '<div class="mst-tools"><input type="search" id="mstq" placeholder="書名・ことばで探す" aria-label="書名・ことばで探す">'
            . '<select id="msts" aria-label="並べ方"><option value="new">新しい順</option><option value="low">安い順</option><option value="high">高い順</option></select>'
            . '<span class="mst-count" id="mstn">' . $n . '冊</span></div>';
        if (($cn = mind_cat_nav('mind-top')) !== '') { echo '<p style="margin:14px 0 0;font-weight:800"><a href="' . h(mind_cat_url()) . '#ref=mind-top">分類から探す</a></p>' . $cn; }   // 2027-01-02
        elseif ($sr = mind_series()) { echo '<p style="margin:10px 0 0"><a href="' . h(mind_url($sr['slug'])) . '#ref=mind-top"><b>' . h($sr['h1']) . '（シリーズ「' . h($sr['series']) . '」） →</b></a></p>'; }
    }
    echo '</div>';
    echo mind_vision_html();
    echo mind_cat_top_html($cardOf);   // 小嶋篤の本の棚（2027-01-02 利用者の指示）
    $odBooks = '';
    if (MIND_OD_ON) {   // On Demand のコーナー: 紹介と、依頼から生まれた本。その下に、すべての本（2026-12-31 ユーザー指示）
        foreach (mind_od_book_slugs() as $sl) { $odBooks .= $cardOf[$sl] ?? ''; }
        echo mind_od_top_html($odBooks);
    }

    if ($feat) { echo mind_featured_html($feat); }
    if (!$books) { echo '<div class="panel">まだ本がありません。</div>'; }
    else {
        echo ($odBooks !== '' ? '<h2 class="mst-all">すべての本</h2>' : '') . '<ul class="mst" id="mstl">' . $cards . '</ul><p class="mst-none" id="mst0">見つかりませんでした。ほかのことばで探してください。</p>'
            . '<script>(function(){var q=document.getElementById("mstq"),s=document.getElementById("msts"),l=document.getElementById("mstl"),c=document.getElementById("mstn"),z=document.getElementById("mst0");'
            . 'function run(){var w=q.value.trim().toLowerCase().split(/\s+/).filter(Boolean),k=0,a=[].slice.call(l.children);'
            . 'a.sort(function(x,y){var v=s.value;return v==="low"?x.dataset.price-y.dataset.price:v==="high"?y.dataset.price-x.dataset.price:x.dataset.new-y.dataset.new;}).forEach(function(e){l.appendChild(e);'
            . 'var ok=w.every(function(t){return e.dataset.q.indexOf(t)>=0;});e.style.display=ok?"":"none";if(ok)k++;});c.textContent=k+"冊";z.style.display=k?"none":"block";}'
            . 'q.addEventListener("input",run);s.addEventListener("change",run);})();</script>';
    }
    echo mind_subject_policy_html();
    echo '<section class="mhfaq"><h2>よくある質問</h2>';
    foreach ($faq as $f) { echo '<details><summary>' . h($f[0]) . '</summary><p>' . h($f[1]) . '</p></details>'; }
    echo '</section>';
    echo '<p class="src" style="margin:26px 0 0"><a href="' . h(mind_url('help')) . '">ご利用案内（応援のしくみ・AI と一緒に読む）</a>'
        . (MIND_GC_ON ? '　｜　<a href="' . h(mind_url('giftcard')) . '">' . h(MIND_NAME) . ' ギフト券（電子書籍を贈る）</a>' : '')
        . (MIND_OD_ON ? '　｜　<a href="' . h(mind_url('ondemand')) . '">' . h(MIND_OD_NAME) . '（作って欲しい本を依頼する）</a>' : '') . '</p></div>';
    mind_foot();
}

/** /mind/llms.txt — AI 検索（ChatGPT・Perplexity・Gemini など）向けの要約。本の一覧はいま公開している本から毎回作る（2026-12-15） */
/**
 * Google Merchant Center のフィード（/gfeed.xml・2026-12-17）。公開している本を1冊1商品で出す。
 * 送料は無い（ダウンロード・サイトで読む）。価格はいまの応援価格（税込）。先着の本数が尽きた本は在庫なし。
 * Merchant Center には「ファイル（URL から取得）」のデータソースとして、この URL を登録する。
 */
function mind_page_gfeed(): void
{
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    $x = fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
       . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'
       . '<title>' . $x(MIND_NAME) . '</title><link>' . $x(mind_abs('')) . '</link><description>' . $x(MIND_NAME . 'の電子書籍') . '</description>' . "\n";
    foreach (mind_books(true) as $b) {
        $slug = (string)$b['slug'];
        $v = mind_latest($slug);
        if (!$v || (int)$b['price_yen'] <= 0) { continue; }
        $cover = mind_public_image_url($slug, 'cover.jpg', true);
        if ($cover === '') { continue; }   // 画像の無い商品は Merchant Center で不承認になるので出さない
        $title = (string)$b['title'];
        $sub = trim((string)($b['subtitle'] ?? ''));
        $full = mb_substr($title . ($sub !== '' ? '（' . $sub . '）' : '') . '［電子書籍・' . $v['label'] . '］', 0, 150);
        $desc = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$b['description'])));
        if ($desc === '') { $desc = '『' . $title . '』（' . $v['label'] . '）。購入した方は、完全版も改訂版も追加の料金なしで読めます。'; }
        $left = mind_left_at_price($b);
        $o .= '<item>'
            . '<g:id>mind-' . $x($slug) . '</g:id>'
            . '<g:title>' . $x($full) . '</g:title>'
            . '<g:description>' . $x(mb_substr($desc, 0, 5000)) . '</g:description>'
            . '<g:link>' . $x(mind_abs($slug)) . '</g:link>'
            . '<g:image_link>' . $x($cover) . '</g:image_link>'
            . '<g:availability>' . ($left === 0 ? 'out_of_stock' : 'in_stock') . '</g:availability>'
            . '<g:price>' . (int)$b['price_yen'] . ' JPY</g:price>'
            . '<g:condition>new</g:condition>'
            . '<g:brand>' . $x(MIND_PUBLISHER) . '</g:brand>'
            . '<g:identifier_exists>no</g:identifier_exists>'
            . '<g:product_type>' . $x(MIND_NAME . ' > 電子書籍') . '</g:product_type>'
            . '<g:shipping><g:country>JP</g:country><g:price>0 JPY</g:price></g:shipping>'
            . '<g:custom_label_0>mind</g:custom_label_0>'
            . "</item>\n";
    }
    echo $o . '</channel></rss>' . "\n";
}

function mind_page_llms(): void
{
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    $books = mind_books(true);
    $books = mind_sort_books($books);
    $o = '# ' . MIND_NAME . (MIND_KANA !== '' ? '（' . MIND_KANA_FULL . '・くらげマインド）' : '') . "\n\n"
       . '> ' . MIND_PUBLISHER . '（名古屋市）が運営する、AI が読める（MCP 対応）電子書籍のストア。著者とファンの思いと力で、価値ある本を生み出す場所。書いている途中の下書きの版から購入して、作者の制作を応援できる。' . "\n\n"
       // 2026-12-16 ユーザー指示「llms.txt にも同じ考え方を入れて」（トップの「考え方」の欄・説明文・FAQ と同じ中身）
       . "## 考え方\n\n"
       . "本は、書き上がってから売るのではなく、書いている途中の下書きの版から公開する。本のコンセプトと下書きを見て「この著者を応援したい」「完成版をもっと良いものにしてほしい」と思った読者が、クラウドファンディングのように、応援価格で購入して本づくりを支える。著者はその応援を力に書き進め、読者の声を受けて版を重ねる。\n\n"
       . "- 下書きの版から応援できる。購入した人は、完全版（1.0版）も、そのあとの改訂版も、追加の料金なしでずっと読める\n"
       . "- 応援は1口から、何口でも（1回に" . MIND_QTY_MAX . "口まで）、版が進むたびに何回でもできる。応援のたびに、いつ・どの版のときに何口応援したかを記した" . mind_cert_word() . "を出す\n"
       . (mind_edition() > 0 ? '- どの本も電子書籍は限定' . mind_edition() . "冊（1口＝1冊）。1冊ごとに番号を付け、売り切れたらその本の電子書籍の販売は終わる。紙の本は数えない\n" : '')
       . "- 完成度が上がって本の価値が上がれば、応援価格も、完成版の販売価格も上げていく。先行応援価格は先着の本数かぎりで、その本数を超えると価格が上がる。早く応援した人ほど、いまの価格で最後まで読める\n\n"
       . "## AI が読める電子書籍とは\n\n"
       . "購入した人には、その人専用の AI の入口（MCP の URL）を渡す。Claude Code や ChatGPT・Claude にコネクタとして足すと、AI が本の目次・本文を読み、検索して、本に書いた手順を説明しながら一緒に進める。\n\n"
       . "- 下書きの版から購入でき、完全版（1.0版）やそのあとの改訂版も追加の料金なしで読める\n"
       . "- 購入した人は EPUB をダウンロードできる（Kindle には Send to Kindle で送れる）\n"
       . "- 支払いは Stripe の決済画面（カードの番号は当社に届かない）\n"
       . "- 本の多くは、Kurage App Store（https://kappstore.exbridge.jp/）で販売している業務システム・OSS の日本語導入キットの解説書。システムを自社のサーバーに入れて使うための手順を書いている\n\n"
       . "## AI に本を選んでもらう・買ってもらう\n\n"
       . '- 鍵の要らない MCP: ' . mind_agent_mcp_url() . '（Claude Code なら `claude mcp add --transport http ' . MIND_AGENT_SERVER . ' ' . mind_agent_mcp_url() . "`）。本の一覧・紹介・目次・価格と残り・買い方を返す\n"
       . (mind_x402_on() ? '- AI が JPYC（Polygon）で払う口（x402）: ' . mind_abs('x402/') . "<slug> に POST（本文は name・email・qty）。最初は 402 で支払いの条件を返す。1 JPYC＝1円、ガス代は当社持ち\n" : '')
       . "- カードのときは、MCP の card_checkout_url が、注文の情報を入れた決済画面（Stripe）の URL を作る。人がその画面で払う\n"
       . "- 払う前に、書名・口数・金額（税込）・お名前・メールを利用者に確かめること\n\n"
       . "## 主なページ\n\n"
       . '- [電子書籍の一覧](' . mind_abs('') . ")\n"
       . '- [ご利用案内](' . mind_abs('help') . "): 応援（購入）のしくみ・AI と一緒に読む方法・よくある質問\n"
       . (($pr = mind_press()) ? '- [' . MIND_IMPRINT . '](' . mind_abs($pr['slug']) . "): すべての本の出版社。AI を独占させない・AI は公共のもの・AI の力は分かち合うもの\n" : '')
       . (($sr = mind_series()) ? '- [' . $sr['h1'] . '](' . mind_abs($sr['slug']) . '): シリーズ「' . $sr['series'] . '」の本を、自社の業種から探す一覧' . "\n" : '')
       . (MIND_GC_ON ? '- [' . MIND_NAME . ' ギフト券](' . mind_abs('giftcard') . '): 金額を選んで購入し、コードを贈る。本の購入の画面でコードを入れて使う。有効期限は発行の日から' . (int)MIND_GC_MONTHS . "か月\n" : '')
       . (MIND_OD_ON ? '- [' . MIND_OD_NAME . '](' . mind_abs('ondemand') . '): 作って欲しい本を依頼すると、当社が電子書籍にする。依頼に費用はかからず、その本が売れると税別価格の' . MIND_OD_PERCENT . "%を依頼した人に渡す\n" : '')
       . '- [特定商取引法に基づく表示](' . MIND_LEGAL_URL . ")\n\n"
       . mind_cat_llms()
       . '## 電子書籍（' . count($books) . "冊）\n\n";
    foreach ($books as $b) {
        $slug = (string)$b['slug'];
        $v = mind_latest($slug);
        $sub = trim((string)($b['subtitle'] ?? ''));
        $d = trim(preg_replace('/\s+/u', ' ', (string)$b['description']));
        $p = mb_strpos($d, '。');
        $d = $p !== false && $p < 200 ? mb_substr($d, 0, $p + 1) : mb_substr($d, 0, 160);
        $o .= '- [' . $b['title'] . '](' . mind_abs($slug) . ')' . ($sub !== '' ? '：' . $sub : '')
            . '（税込 ' . number_format((int)$b['price_yen']) . '円' . ($v ? '・' . $v['label'] : '') . '）' . ($d !== '' ? ' ' . $d : '') . "\n";
    }
    $o .= "\n## 運営\n\n" . MIND_PUBLISHER . '（EXBRIDGE, Inc.）愛知県名古屋市瑞穂区内浜町34-9 305。' . MIND_PUBLISHER_URL . "\n";
    echo $o;
}

/** トップのよくある質問（画面と FAQPage の構造化データで同じ文を使う）。AI 検索が「Kurage Mind とは」「AI が読める電子書籍とは」に答えられるように */
function mind_home_faq(int $n, array $books = []): array
{
    // 見本（デモ）は本番の本が無いので、「どんな本がありますか？」は置いてある本の書名から作る
    $kinds = '会社の業務を AI で自動化するための『AIシステム基盤の作り方』、Kurage App Store で販売している OSS の日本語導入キットそれぞれの入門書（EspoCRM・Penpot・Vaultwarden など）、AI CAD の『Sculta 入門』などです。業務システムやOSSを、自社のサーバーに入れて使うための本です。';
    if (MIND_DEMO && $books) {
        $kinds = 'いまは見本の本 ' . implode('、', array_map(fn($b) => '『' . $b['title'] . '』', array_slice($books, 0, 3))) . ' を置いています。この本で、下書きの版からの応援・EPUB のダウンロード・AI と一緒に読む入口（MCP）・' . mind_cert_word() . 'まで、本番と同じ流れを試せます。';
    }
    return [
        [MIND_NAME . ' とは何ですか？', MIND_NAME . ' は、' . MIND_PUBLISHER . 'が運営する電子書籍のストアで、著者とファンの思いと力で、価値ある本を生み出す場所です。作者が書いている途中の本を下書きの版から公開し、本のコンセプトと下書きを見て応援したいと思った読者が、クラウドファンディングのように応援価格で購入して制作を支えます。応援は何口でも、何回でもでき、購入した方は完全版も改訂版も追加の料金なしで読めます。完成度が上がって本の価値が上がれば、応援価格も完成版の販売価格も上げていきます。いま ' . $n . ' 冊を公開していて、どの本も AI が読めます（MCP 対応）。'],
        ...(MIND_KANA !== '' ? [['Kurage Mind は何と読みますか？', '「' . MIND_KANA . '」と読みます。「くらげマインド」と書かれることもありますが、同じストアです。正式な名前は ' . MIND_NAME . '（' . MIND_KANA_FULL . '）です。']] : []),
        ['「AIが読める電子書籍」とは、どういうものですか？', '購入した方には、その方専用の AI の入口（MCP の URL）をお渡しします。Claude Code や ChatGPT・Claude にコネクタとして足すと、AI が本の目次や本文を読み、検索して、本に書いた手順を説明しながら一緒に進めます。'],
        ['どんな本がありますか？', $kinds],
        ['下書きの版を買ったら、完全版は別に買うのですか？', 'いいえ。購入した方は、完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで同じリンクで読めます。'],
        ['Kindle などの読書アプリで読めますか？', 'はい。購入した方は、電子書籍のファイル（EPUB）をダウンロードできます。Kindle は Amazon の「Send to Kindle」で送ると読めます。'],
        ['お金はどのように払いますか？', 'Stripe の決済画面で払います。カードの番号などは Stripe が預かり、当社には届きません。'],
    ];
}

/** トップの一番上の「おすすめ書籍」（MIND_FEATURED） */
function mind_featured_html(array $b): string
{
    $slug = (string)$b['slug'];
    $sub = trim((string)($b['subtitle'] ?? ''));
    $author = trim((string)($b['author'] ?? ''));
    $cover = mind_public_image_url($slug, 'cover.jpg');
    $paras = preg_split('/\n\s*\n/u', trim((string)$b['description']));
    $lead = trim((string)($paras[0] ?? ''));
    if (mb_strlen($lead) > 220) { $lead = mb_substr($lead, 0, 218) . '…'; }
    $left = mind_left_at_price($b);
    $tags = !empty(mind_feature_of($slug)) ? '<span class="a">🤖 AI が読める</span>' : '';
    $edt = mind_edition_text($b);
    if ($left !== null && !mind_edition_sold_out($b)) { $tags .= $left > 0 ? '<span class="o">先行応援価格・残り' . $left . '本</span>' : '<span>先行応援は終了</span>'; }
    if ($edt !== '') { $tags .= '<span class="e">' . $edt . '</span>'; }
    $v = mind_latest($slug);
    if ($v) { $tags .= '<span>' . h($v['label']) . '</span>'; }
    return '<div class="mpick" role="region" aria-label="おすすめ書籍"><a class="mpick-in" href="' . h(mind_url($slug)) . '">'
        . ($cover !== '' ? '<div class="mpick-cv"><img src="' . h($cover) . '" width="960" height="1536" loading="eager" alt="『' . h($b['title']) . '』の表紙"></div>' : '')
        . '<div class="mpick-t"><p class="mpick-k">おすすめ書籍</p><p class="mpick-ti">' . h($b['title']) . '</p>'
        . ($sub !== '' ? '<p class="mpick-st">' . h($sub) . '</p>' : '')
        . ($author !== '' ? '<p class="by">' . h($author) . '（著）</p>' : '')
        . ($lead !== '' ? '<p class="mpick-d">' . h($lead) . '</p>' : '')
        . '<p class="pr">' . number_format((int)$b['price_yen']) . '円<small>（税込）</small></p>'
        . ($tags !== '' ? '<div class="tg">' . $tags . '</div>' : '')
        . '<span class="btn buy mpick-b">この本の紹介を見る</span></div></a></div>';
}
/** 共有（X・コピー）。リンクは本の紹介ページ（読むリンクは渡さない） */
function mind_share_html(array $b, ?array $v, bool $copy = true): string
{
    $canon = mind_abs((string)$b['slug']);
    $shareT = mind_share_text($b, $v);
    return '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($shareT) . '&amp;url=' . rawurlencode($canon) . '">X で共有</a>'
        . ($copy ? '<button type="button" class="mdcopy" data-t="' . h($shareT . "\n" . $canon) . '">紹介文とリンクをコピー</button>' : '') . '</div>'
        . (!$copy ? '' : '<script>(function(){document.querySelectorAll(\'.mdcopy\').forEach(function(b){if(b.dataset.on)return;b.dataset.on=1;b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});});})();</script>');
}
/** X に貼る紹介文（URL は別。$pre は頭に付ける文字。紹介リンクの「#PR 」） */
function mind_share_text(array $b, ?array $v, string $pre = ''): string
{
    // 空白は詰める。ただし英字どうしの間（Claude Code など）は1つ残す
    $flat = preg_replace('/\s+/u', '', (string)preg_replace('/(?<=[!-~])\s+(?=[!-~])/u', "\x01", $b['description']));
    // 紹介文は X にそのまま投稿できる長さ（日本語1字=2・英数字=1・URL=23 で合計280まで）いっぱいまで、最初の文からつなぐ
    $xw = static fn(string $t): int => array_sum(array_map(static fn($c) => strlen($c) > 1 ? 2 : 1, preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY)));
    $head = $pre . '【' . MIND_NAME . '】『' . $b['title'] . '』' . ($v ? '（' . $v['label'] . '）' : '');
    $room = 280 - 23 - $xw($head) - 2;   // 2 = 改行2つ
    $sum = '';
    if ($b['description'] !== '') {
        foreach (preg_split('/(?<=。)/u', str_replace("\x01", ' ', $flat), -1, PREG_SPLIT_NO_EMPTY) as $sen) {
            if ($xw($sum . $sen) > $room) {   // 入りきらない文は、入るところまで入れて「…」で切る（上限いっぱいまで使う）
                while ($sen !== '' && $xw($sum . $sen . '…') > $room) { $sen = mb_substr($sen, 0, -1); }
                if (mb_strlen($sen) >= 10 || $sum === '') { $sum .= $sen . '…'; }
                break;
            }
            $sum .= $sen;
        }
    }
    return $head . ($sum !== '' ? "\n" . $sum : '');
}
function mind_related_html(string $slug, string $ref): string
{
    if (!mind_related_of($slug)) { return ''; }
    $o = '<h2>この本のもとになった記事</h2><div class="panel"><ul class="mrel">';
    foreach (mind_related_of($slug) as [$t, $u]) { $o .= '<li><a href="' . h(mind_ref($u, $ref)) . '">' . h($t) . '</a></li>'; }
    return $o . '</ul></div>';
}
/** Kurage Mind-Store の商品（この本を出しているストアのシステム） */
if (!defined('MIND_SELF_APP')) define('MIND_SELF_APP', '100bc9bedef07a29');
/**
 * Kurage App Store の商品の名前と、5時間以内の導入支援の対象か（inc/kapp_apps.json）。
 * scripts/build_kapp_apps.py が商品ページの表示（「この商品は対象です。」）から書き出す。こちらで値段から計算しない
 */
function mind_kapp_apps(): array
{
    static $c = null;
    if ($c === null) { $f = __DIR__ . '/kapp_apps.json'; $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; }
    return $c;
}
/**
 * その本の関連にある Kurage App Store の商品ページを全部（2026-12-25 ユーザー「mind の書籍ページから対象の kappstore の商品ページにリンクしてる？」
 * → 1つ目だけでなく全部並べる）。[['name' => 名前, 'url' => URL, 'id' => 商品の id, 'support' => 導入支援の対象か], …]。同じ商品は1回だけ
 */
function mind_kits_of(string $slug): array
{
    $o = []; $apps = mind_kapp_apps();
    foreach (mind_related_of($slug) as [$t, $u]) {
        if (preg_match('#^https://kappstore\.exbridge\.jp/app\.php\?id=([0-9a-f]{16})$#', (string)$u, $m) && !isset($o[$m[1]])) {
            $o[$m[1]] = ['name' => preg_replace('/（Kurage App Store）$/u', '', (string)$t), 'url' => (string)$u, 'id' => $m[1], 'support' => !empty($apps[$m[1]]['support'])];
        }
    }
    return array_values($o);
}
/** その本のもとになったキット（関連のうち Kurage App Store の商品ページの1つ目）。無ければ null */
function mind_kit_of(string $slug): ?array
{
    $k = mind_kits_of($slug);
    return $k ? [$k[0]['name'], $k[0]['url']] : null;
}
/**
 * 枠の言葉。商品の種類で決める（本ごとの例外は持たない）。
 *  self = 関連の商品が Kurage Mind-Store だけ（人物・時事の本など。本の中身はそのシステムの入れ方ではない）
 *  kit  = 1つ目の商品が日本語導入キット
 *  sys  = 自社のシステム
 */
function mind_kit_kind(array $kits): string
{
    $other = array_filter($kits, fn($k) => $k['id'] !== MIND_SELF_APP);
    if (!$other) { return 'self'; }
    return mind_kit_is_kit($kits[0]['name']) ? 'kit' : 'sys';
}
/**
 * 本の紹介ページから、Kurage App Store の商品ページへ案内する枠。2026-12-15 ユーザー
 * 「各OSSの電子書籍の商品ページからも、各OSSのキットのkappstoreのページへ誘導するようにしよう」。値段は書かない（kappstore で変わる）
 * 2026-12-25 ユーザー「kappstore で購入すれば10万円以上の商品には5時間以内の導入支援をすることになっているので、それをアピールしたい」
 * → 対象の商品に印を付け、対象が1つでもあれば導入支援の案内を出す
 */
function mind_kit_html(string $slug): string
{
    $kits = mind_kits_of($slug);
    if (!$kits) { return ''; }
    $kind = mind_kit_kind($kits);
    $many = count($kits) > 1;
    if ($kind === 'kit') {
        $k = '日本語導入キット（Kurage App Store）'; $h = 'この本のもとになった、日本語導入キット';
        $p = 'この本は、導入の手順と使い方の解説です。キットは、当社が実機で確かめた版に合わせた設定ファイル・スクリプト・ひな形などの一式で、Kurage App Store で販売しています。本で流れをつかみ、キットを使って御社のサーバーに入れていけます。';
        $btn = 'キットのページを見る';
    } elseif ($kind === 'self') {
        $k = 'この本を出しているシステム（Kurage App Store）'; $h = 'この本を出しているストアのシステム';
        $p = 'この本は、下書きの版から読者と一緒に書き進めています。この出し方ができるストアのシステムを、Kurage App Store で販売しています。御社のサーバーに置いて、自社の本や資料を同じ形で出せます。';
        $btn = 'システムのページを見る';
    } else {
        // 自社のシステムの本。キットではないので「日本語導入キット」と書かない（2026-12-15）
        $k = 'この本で紹介しているシステム（Kurage App Store）'; $h = 'この本で紹介しているシステム';
        $p = 'この本で紹介しているシステムは、プログラムと導入の手順一式を Kurage App Store で販売しています。御社のサーバーに置いて使えます。';
        $btn = 'システムのページを見る';
    }
    $o = '<section class="mkit" id="kit"><div class="tx"><p class="k">' . h($k) . '</p><h2>' . h($h) . '</h2><p>' . h($p) . '</p><ul class="kl">';
    $sup = false;
    foreach ($kits as $x) {
        $sup = $sup || $x['support'];
        $o .= '<li><p class="kn">' . h($x['name']) . ($x['support'] ? ' <span class="ks">🤝 5時間以内の導入支援つき</span>' : '') . '</p>'
            . '<a class="b' . ($many ? '' : ' p') . '" href="' . h(mind_ref($x['url'], 'mind-kit-' . $slug)) . '">' . h($btn) . '（Kurage App Store）</a></li>';
    }
    $o .= '</ul>';
    if ($sup) {
        $o .= '<div class="ksup"><p><b>🤝 Kurage App Store で税別10万円以上の商品をご購入の場合、5時間以内の導入支援・カスタマイズサポート（リモート）が付きます。</b></p>'
            . '<p>御社サーバーへの設置・初期設定・自社の業務に合わせた小さな変更を、当社のエンジニアが画面を共有しながら一緒に進めます。'
            . ($many ? '上の印の付いた商品が対象です。' : 'この商品は対象です。') . '</p></div>';
    }
    return $o . '</div></section>';
}
/** 関連の商品が日本語導入キットか（名前に「キット」がある） */
function mind_kit_is_kit(string $name): bool
{
    return mb_strpos($name, 'キット') !== false;
}
/** 買う欄の下の小さな案内（キットの枠へ飛ぶ） */
function mind_kit_link(string $slug): string
{
    $kits = mind_kits_of($slug);
    if (!$kits) { return ''; }
    $t = ['kit' => 'この本のもとになった日本語導入キット', 'self' => 'この本を出しているシステム（Kurage App Store）', 'sys' => 'この本で紹介しているシステム（Kurage App Store）'][mind_kit_kind($kits)];
    $sup = false; foreach ($kits as $x) { $sup = $sup || $x['support']; }
    return '<p class="src" style="margin:6px 0 0"><a href="#kit">' . $t . ($sup ? '・5時間以内の導入支援つき' : '') . '</a></p>';
}
function mind_author_html(string $ref): string
{
    if (is_string(MIND_AUTHOR_HTML)) { return MIND_AUTHOR_HTML; }
    return '<h2>著者について</h2><div class="panel mauthor"><img src="https://kurage.exbridge.jp/images/bittensorman.webp" width="400" height="400" loading="lazy" alt="小嶋 篤（BittensorMan）のアイコン">'
        . '<div class="t"><p style="margin:0 0 4px;font-weight:800">小嶋 篤（株式会社エクスブリッジ 代表取締役）</p>'
        . '<p style="margin:0 0 8px">1995年から業務システムを作り、いまは名古屋で、AIとシステム開発で社会の課題を解くシステムを開発しています。自社の通販 X-Direct は、この本に書いた「AIシステム基盤」の上で、AIが受注や発注、お客様へのご連絡を進めています。</p>'
        . '<p style="margin:0" class="src"><a href="' . h(mind_ref('https://x.com/xb_bittensor', $ref)) . '" target="_blank" rel="noopener">X（@xb_bittensor）</a>　<a href="' . h(mind_ref('https://kurage.exbridge.jp/', $ref)) . '">開発しているシステム（Kurage）</a>　<a href="' . h(mind_ref('https://exbridge.jp/profile.html', $ref)) . '">会社概要</a></p></div></div>';
}
/** 読むページの終わり: この本について（表紙・書名・副題・著者・紹介ページ・共有）、応援、もとになった記事、著者について */
function mind_read_hub_html(array $b, array $v, array $r): string
{
    $slug = (string)$b['slug'];
    $cover = mind_public_image_url($slug, 'cover.jpg');
    $o = '<section class="mhub" aria-label="この本について"><h2>この本について</h2><div class="panel mhub-book">'
        . ($cover !== '' ? '<a class="c" href="' . h(mind_url($slug)) . '"><img src="' . h($cover) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙"></a>' : '')
        . '<div class="t"><p class="tt">' . h($b['title']) . '</p>'
        . ((string)($b['subtitle'] ?? '') !== '' ? '<p class="st">' . h($b['subtitle']) . '</p>' : '')
        . '<p class="by">' . ((string)($b['author'] ?? '') !== '' ? h($b['author']) . '（著）・' : '') . h(mind_publisher_label()) . '　<span class="ver">' . h($v['label']) . '</span></p>'
        . mind_share_html($b, $v, false)   // 読むページには script を置かない
        . '<p style="margin:0"><a href="' . h(mind_url($slug)) . '">本の紹介ページ（目次・登録情報）</a></p></div></div>';
    if ($b['status'] === 'public') {
        if ($r['kind'] === 'purchase') {
            $sno = mind_owner_tag((int)$r['id']);
            $o .= '<div class="panel mhub-cta"><p style="margin:0 0 10px">応援していただき、ありがとうございます。' . ($sno !== '' ? 'あなたは <b>' . h($sno) . '</b> です。' : '')
                . h(((int)$v['is_draft'] === 1 ? '完全版（1.0版）が出たあとも、そのあとの改訂版も、' : 'このあとの改訂版も、') . 'このリンクでずっと読めます。') . '</p>'
                . '<a class="btn buy" href="' . h(mind_url('buy/' . $slug)) . '">' . mind_cert_word() . 'を見る・もう一口応援する</a></div>'
                . mind_epub_panel_html($r, $v)
                . mind_mcp_panel_html($r)
                . mind_ref_panel_html($b, $v, $r)
                . mind_review_form_html($b, $v, $r);
        } else {
            $o .= '<div class="panel mhub-cta"><p style="margin:0 0 6px;font-weight:800">読んでみて、よかったら応援してください</p>'
                . mind_support_why_html($v)
                . '<p style="margin:10px 0 10px">' . h(mind_forever_text($v)) . '何口でも、何回でも応援できます。</p>'
                . (mind_left_at_price($b) === 0 ? mind_limit_html($b) : mind_limit_html($b) . '<a class="btn buy" style="margin-top:10px" href="' . h(mind_url('buy/' . $slug)) . '">この本を応援して購入する（1口 ' . number_format((int)$b['price_yen']) . '円・税込）</a>') . '</div>'
                . mind_feature_html($slug, 'h3')
                . mind_benefits_html($b, $v, 'h3')
                . mind_epub_panel_html($r, $v)   // 招待は、管理で印を付けた人だけ出る
                . mind_mcp_panel_html($r);
        }
    }
    return $o . mind_related_html($slug, 'mind-read-' . $slug) . mind_author_html('mind-read-author') . '</section>';
}
/** 購入（応援）するとできること。購入ページ・本の紹介ページ・ご利用案内・読むページで同じものを出す（script なし） */
/** 考え方の欄（2026-12-16 ユーザー指示: コンセプトと下書きを見て応援する・クラウドファンディングのように何口でも何回でも・
 * 著者とファンの思いと力で価値ある本を生み出す・完成度と価値が上がれば応援価格も完成版の価格も上げていける）。
 * トップと本の紹介ページ（「本の紹介ページにも同じ考え方を入れて」）で同じものを出す */
function mind_vision_html(): string
{
    return '<style>.mvis{margin:4px 0 22px;padding:20px 22px;border:1px solid #d9e6e3;border-radius:16px;background:linear-gradient(135deg,#f2fbf9,#fffaf2)}.mvis-k{margin:0;font-size:12px;font-weight:800;letter-spacing:.08em;color:#0a8f85}.mvis-m{margin:6px 0 8px;font-size:24px;font-weight:800;line-height:1.5;color:#17242b}@media (max-width:760px){.mvis-m{font-size:19px}}.mvis h2{margin:4px 0 8px;font-size:21px;line-height:1.45;color:#17242b}.mvis-p{margin:0 0 14px;font-size:14.5px;line-height:1.9;color:#3c4a55;max-width:900px}.mvis-g{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.mvis-c{background:#fff;border:1px solid #e3ebe9;border-radius:12px;padding:14px 16px}.mvis-c b{display:block;font-size:15.5px;margin:6px 0 4px;color:#17242b}.mvis-c p{margin:0;font-size:13.5px;line-height:1.8;color:#4a5a61}.mvis-i{font-size:24px;line-height:1}.mvis-l{margin:12px 0 0;font-size:13.5px;font-weight:700}.mvis-l a{color:#b35c00;text-decoration:none}@media (max-width:760px){.mvis{padding:16px}.mvis h2{font-size:18.5px}.mvis-g{grid-template-columns:minmax(0,1fr)}}</style>'
        . '<section class="mvis" aria-labelledby="mvis-h"><p class="mvis-k">' . h(MIND_NAME) . ' の考え方</p>'
        // 2026-12-17 ユーザー「Brain は AI に任せて、経営者は Mind を売る。」を Mind のトップに
        . '<p class="mvis-m">Brain は AI に任せて、経営者は Mind を売る。</p>'
        . '<p class="mvis-p">調べる、まとめる、作るといった Brain の仕事は、AI がどんどん安く速くしていきます。AI が持てないのは、何のためにこの仕事をするのか、何をおかしいと思い、何を変えたいのかという Mind です。脳を持たないクラゲの名前を付けた ' . h(MIND_NAME) . ' は、その Mind を本にして届け、共感した人に応援してもらう場所です。'
        . '<a href="https://exbridge.jp/vibeblog/2026-12-17-ai-keiei-brain-ai-mind-uru.html#ref=mind-top" style="color:#b35c00;font-weight:700;text-decoration:none">この考えをブログで読む →</a></p>'
        . '<h2 id="mvis-h">著者とファンの思いと力で、価値ある本を生み出す場所</h2>'
        . '<p class="mvis-p">' . h(MIND_NAME) . ' の本は、書き上がってから売るのではなく、書いている途中の下書きの版から公開します。'
        . '本のコンセプトと下書きを見て「この著者を応援したい」「完成版をもっと良いものにしてほしい」と思った方が、クラウドファンディングのように、応援価格で購入して本づくりを支えます。'
        . '著者はその応援を力に書き進め、読者の声を受けて版を重ねていきます。</p>'
        . '<div class="mvis-g">'
        . '<div class="mvis-c"><span class="mvis-i" aria-hidden="true">📖</span><b>下書きの版から応援</b><p>コンセプトと下書きを見て、気に入った本を応援できます。購入した方は、完全版（1.0版）も、そのあとの改訂版も、追加の料金なしでずっと読めます。</p></div>'
        . '<div class="mvis-c"><span class="mvis-i" aria-hidden="true">🤝</span><b>何口でも、何回でも</b><p>応援は1口から。思いの強さに合わせて何口でも、版が進むたびに何回でも応援できます。応援のたびに、いつ・どの版のときに応援したかを記した' . mind_cert_word() . 'をお出しします。</p></div>'
        . '<div class="mvis-c"><span class="mvis-i" aria-hidden="true">📈</span><b>完成度とともに、価値も上がる</b><p>完成度が上がって本の価値が上がれば、応援価格も、完成版の販売価格も上げていきます。先行応援価格は先着の本数かぎり。早く応援した方ほど、いまの価格で最後まで読めます。</p></div>'
        . '</div><p class="mvis-l"><a href="' . h(mind_url('help')) . '">応援のしくみをくわしく見る →</a></p></section>';
}
function mind_benefits_html(array $b, ?array $v, string $h = 'h2', string $title = '購入（応援）すると、できること'): string
{
    $card = fn(string $ic, string $t, string $p) => '<div><div class="ic">' . $ic . '</div><span class="tag">購入した方だけ</span><h3>' . h($t) . '</h3><p>' . h($p) . '</p></div>';
    return '<' . $h . ' id="merit">' . h($title) . '</' . $h . '><div class="mben">'
        . $card('📖', 'ずっと読める', mind_forever_text($v) . 'スマホでもパソコンでも、ブラウザで開くだけです。')
        . $card('📱', '電子書籍のアプリで読める（EPUB）', '電子書籍のファイル（EPUB）をダウンロードして、Kindle（Send to Kindle で送る）、iPhone の「ブック」、Google Play ブックスなどで読めます。電波の無いところでも読めます。')
        . $card('🤖', 'AI と一緒に読める（MCP）', 'あなた専用の URL を Claude Code・ChatGPT・Claude に足すと、AI が本の中を探して読み、要約や解説をしてくれます。Claude Code なら、本に書かれた手順を AI と一緒に進められます。')
        . (mind_edition() > 0
            ? $card('🏅', '限定' . mind_edition() . '冊・番号の付いた所有証明書', 'どの本も電子書籍は限定' . mind_edition() . '冊です。1冊ごとに番号の付いた「デジタル所有証明書」（画像）をお出しします。いつ・どの版のときに応援したかも残り、X などで共有できます。')
            : $card('🏅', '応援証明書がもらえる', 'いつ・どの版のときに・何口応援したかと、応援者の番号を記した証明書（画像）をお出しします。X などで共有でき、早くから応援した証しになります。'))
        . $card('⭐', '星とレビューを書ける', '読んだ感想を、星（1〜5）とレビューで、これから読む方に伝えられます。')
        . $card('🎁', '紹介すると本がもらえる', 'あなた専用の紹介リンクから誰かが購入すると、売れた本の価格以下の本から、好きな1冊をお贈りします。')
        . '</div>' . (!mind_invite_open($b) ? '' : '<p class="mben-note">招待（お試し）では、書いている途中の下書きの版を、サイト上で読めます。完全版が出ると、招待のリンクでは読めなくなります。くわしくは <a href="' . h(mind_url('help')) . '">ご利用案内</a> をご覧ください。</p>');
}
/** 買った人が、いつまで・どの版まで読めるかの1文（「版が上がっても」だけでは完全版も読めるか分からないので、版の名前で言う） */
function mind_forever_text(?array $v): string
{
    if ($v && (int)$v['is_draft'] === 1) {
        return '購入すると、いまの' . $v['label'] . 'から、完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで、同じリンクからずっと読めます。';
    }
    return '購入すると、いまの' . ($v['label'] ?? '版') . 'も、このあとの改訂版も、追加の料金なしで、同じリンクからずっと読めます。';
}
/** なぜ応援するのか（2026-12-25 ユーザー「なんで応援しなきゃいけないのかわからない。この書籍をもっと良い書籍に改訂してもらいたいと応援したい気持ち。もっとわかるように」）。
 * 全部の本の紹介ページの買う欄と、読むページの応援の欄で同じものを出す。順番の約束（応援の多い本から先に、など）は書かない */
function mind_support_why_html(?array $v): string
{
    $draft = $v && (int)$v['is_draft'] === 1;
    return '<p class="mwhy" style="margin:10px 0 0;font-size:14.5px"><b>' . ($draft ? 'この本は、まだ書いている途中の下書きの版です。' : 'この本は、出したあとも改訂を続けます。') . '</b><br>'
        . '応援して購入していただくことが、この本を' . ($draft ? '完全版へ、' : '') . 'さらに良い本へと改訂していく力になります。'
        . 'いただいた応援を力に、資料を確かめ直し、章を書き足し、読んだ方の声を取り入れて、版を上げていきます。</p>';
}
/** 誰でも見てよい本の画像（表紙・OGP）。data/books/<slug>/public/ に置いたもの、無ければ表紙は版の images/cover.jpg */
function mind_public_file(string $slug, string $name): ?string
{
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,80}\.(jpg|jpeg|png|webp)$/', $name)) { return null; }
    $f = MIND_DATA . '/books/' . $slug . '/public/' . $name;
    if (is_file($f)) { return $f; }
    if ($name === 'cover.jpg' && ($v = mind_latest($slug))) {
        $f = mind_version_dir($v) . '/images/cover.jpg';
        if (is_file($f)) { return $f; }
    }
    return null;
}
/** 画像が更新されたらURLも変え、ブラウザの古いキャッシュを使わない。 */
function mind_public_image_url(string $slug, string $name, bool $absolute = false): string
{
    $file = mind_public_file($slug, $name);
    if (!$file) { return ''; }
    $path = 'pub/' . $slug . '/' . $name;
    return ($absolute ? mind_abs($path) : mind_url($path)) . '?v=' . filemtime($file);
}
function mind_page_public_img(string $slug, string $name): void
{
    $b = mind_book($slug);
    $f = mind_book_shown($b) ? mind_public_file($slug, $name) : null;
    if (!$f) { mind_nocache(); http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'not found'; return; }
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    header('Content-Type: ' . $types[strtolower(pathinfo($f, PATHINFO_EXTENSION))]);
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . filesize($f));
    readfile($f);
}
function mind_fig_count(?array $v): int
{
    if (!$v) { return 0; }
    $n = 0;
    foreach (glob(mind_version_dir($v) . '/images/*') ?: [] as $f) { if (basename($f) !== 'cover.jpg') { $n++; } }
    return $n;
}
function mind_page_book(string $slug, bool $asHome = false): void
{
    $b = mind_book($slug);
    if (!mind_book_shown($b)) {
        mind_deny(404, 'ページが見つかりません', 'この本は見つかりません。');
        return;
    }
    $v = mind_latest($slug);
    $toc = $v ? mind_toc($v) : [];
    if ($toc && $toc[0] === $b['title']) { array_shift($toc); }
    $desc = $b['description'] !== '' ? $b['description'] : ('『' . $b['title'] . '』（' . ($v['label'] ?? '') . '）を、サイト上で読めます。');
    $canon = mind_abs($slug);   // /mind/ も同じ中身なので、正本は本の紹介ページにそろえる
    $sub = (string)($b['subtitle'] ?? '');
    $author = (string)($b['author'] ?? '');
    $cover = mind_public_image_url($slug, 'cover.jpg', true);
    $ogp = mind_public_image_url($slug, 'ogp.png', true) ?: $cover;
    $ld = ['@context' => 'https://schema.org', '@type' => 'Book', 'name' => $b['title'], 'url' => $canon,
           'inLanguage' => 'ja', 'bookFormat' => 'https://schema.org/EBook', 'description' => preg_replace('/\s+/u', ' ', $desc),
           'publisher' => ['@type' => 'Organization', 'name' => mind_publisher_label(), 'url' => MIND_PUBLISHER_URL],
           'offers' => ['@type' => 'Offer', 'price' => (int)$b['price_yen'], 'priceCurrency' => 'JPY', 'availability' => mind_left_at_price($b) === 0 ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock', 'url' => mind_abs('buy/' . $slug)]];
    if ($sub !== '') { $ld['alternativeHeadline'] = $sub; }
    if ($author !== '') { $ld['author'] = ['@type' => 'Person', 'name' => $author]; }
    if ($cover !== '') { $ld['image'] = $cover; }
    if ($v) { $ld['bookEdition'] = $v['label']; }
    $ld += mind_review_jsonld($slug);   // 公開した評価が1件以上あるときだけ aggregateRating・review
    [$faqHtml, $faqLd] = mind_faq($slug);
    // 題名は「書名｜副題」を主にする。版（下書き 0.1版）は検索されないので題名に入れず、長いときはサイト名も付けない（2026-12-15 SEO・79〜83字あった）
    $ttl = $b['title'] . ($sub !== '' ? '｜' . $sub : '');
    if (mb_strlen($ttl . '｜' . MIND_NAME) <= 48) { $ttl .= '｜' . MIND_NAME; }
    // 検索結果に出る題名・説明文だけを、検索の言葉に合わせて書き替える（books/<slug>.json の "seo": {"title", "desc"}）。
    // 本の題名は変えない。表示はあるのに押されない本の手当て（2026-12-22「sculta、カブアンドのクリック率を上げる対策して」）
    $seo = mind_bookmeta($slug)['seo'] ?? [];
    if (!empty($seo['title'])) { $ttl = (string)$seo['title']; }
    if (!empty($seo['desc'])) { $desc = (string)$seo['desc']; }
    $ld['@id'] = $canon . '#book';
    $ld['publisher'] = ['@id' => MIND_PUBLISHER_URL . '#org'];
    unset($ld['@context']);
    $graph = [mind_org_ld(), mind_site_ld(), $ld,
              mind_crumb_ld([[MIND_NAME, mind_abs('')], [$b['title'], $canon]])];
    if ($faqLd) { unset($faqLd['@context']); $graph[] = $faqLd; }
    mind_head($ttl, [
        'desc' => mind_desc_cut($desc),
        'canonical' => $canon,
        'image' => $ogp,
        'og_type' => 'book',
        'og_title' => $b['title'] . ($sub !== '' ? '｜' . $sub : ''),
        'jsonld' => ['@context' => 'https://schema.org', '@graph' => $graph],
    ]);
    $draft = $v && (int)$v['is_draft'] === 1;
    // 2026-12-17 ユーザー指示「招待を申し込むボタン、ちょっと非表示にして」: ai-kiban だけ隠す（invite_open は触らない＝送った招待のリンクは読める）。戻すときはここから外す
    $inviteOk = $draft && mind_invite_open($b) && !in_array($slug, ['ai-kiban'], true);
    echo '<div class="wrap" style="max-width:1080px">';
    if (isset($_GET['canceled'])) { echo '<div class="note">購入は取りやめました。お支払いはされていません。</div>'; }
    echo '<p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ 電子書籍</p>';
    echo '<div class="bk">';
    // 左: 表紙
    echo '<div class="bk-cover">' . ($cover !== '' ? '<img src="' . h($cover) . '" width="960" height="1536" alt="『' . h($b['title']) . '』の表紙">' : '') . '</div>';
    // 中: 書名・副題・著者・版
    echo '<div class="bk-main"><h1>' . h($b['title']) . '</h1>'
        . ($sub !== '' ? '<p class="bk-sub">' . h($sub) . '</p>' : '')
        . ($inviteOk ? mind_invite_banner($slug) : '')
        . '<p class="bk-by">' . ($author !== '' ? '<b>' . h($author) . '</b>（著）・' : '') . h(mind_publisher_label()) . '</p>'
        . '<p class="bk-fmt">電子書籍（サイト上で読む）' . ($v ? '　<span class="ver">' . h($v['label']) . '</span>　<a href="' . h(mind_url($slug . '/history')) . '" style="font-size:13.5px">改訂の履歴</a>' : '') . '</p>'
        . mind_feature_badge($slug);
    echo mind_cat_line($slug);
    echo mind_series_line($slug);
    if ($draft) { echo '<p class="src" style="margin:0 0 8px">いまは下書きの版です。書き進めて、同じ場所で完全版（1.0版）にしていきます。</p>'; }
    echo mind_share_html($b, $v);
    if ($b['description'] !== '') { echo '<div class="bk-desc">' . nl2br(h($b['description'])) . '</div>'; }
    echo mind_subject_html($slug);
    echo '</div>';
    // 右: 買う
    echo '<div class="bk-buy"><p class="price" style="margin:0">' . number_format((int)$b['price_yen']) . '円<small>（税込）</small></p>'
        . mind_limit_html($b)
        . (mind_edition_sold_out($b) ? '<p style="margin:8px 0 0;font-size:14.5px">購入した方は、これまでどおり、新しい版もずっと読めます。</p>' : mind_support_why_html($v)
        . '<p style="margin:6px 0 12px;font-size:14.5px">' . h(mind_forever_text($v)) . '</p>')
        . mind_buy_button($b, $draft ? '応援して購入する' : '購入する')
        . (mind_edition_sold_out($b) ? '' : '<p class="src" style="margin:8px 0 0">何口でも、何回でも応援できます。この本をもっと良くしてほしいと思ったら、もう一口どうぞ。'
            . (mind_edition() > 0 ? '1口が1冊で、1冊ごとに番号の付いた「デジタル所有証明書」をお出しします。' : '応援のたびに「応援証明書」をお出しします。') . '</p>');
    if ($inviteOk) {
        echo '<hr style="border:0;border-top:1px solid #e3eaef;margin:14px 0">'
            . '<p style="margin:0 0 8px;font-size:14.5px">購入の前に、いまの下書きの版を読んでみたい方は、招待をお申し込みください。お一人ずつの読むリンクを、メールでお送りします。</p>'
            . '<a class="btn" style="width:100%" href="' . h(mind_url('invite/' . $slug)) . '">招待を申し込む</a>';
    }
    echo '<p class="src" style="margin:12px 0 0">' . (mind_invite_open($b) ? '招待のリンクやご購入のリンクをお持ちの方は、そのリンクから開いてください。' : 'この本は、購入した方だけがお読みいただけます。ご購入のリンクをお持ちの方は、そのリンクから開いてください。') . '</p>'
        . '<p class="src" style="margin:6px 0 0"><a href="' . h(mind_url('help')) . '">ご利用案内（応援のしくみ・AI と一緒に読む）</a></p>'
        . mind_kit_link($slug) . '</div>';
    echo '</div>';   // .bk
    echo mind_kit_html($slug);
    echo mind_feature_html($slug);
    echo mind_consult_html($b);
    echo mind_vision_html();
    echo mind_benefits_html($b, $v);
    if ($toc) {
        echo '<h2>目次</h2><div class="panel"><ol class="toc">';
        foreach ($toc as $t) { echo '<li>' . h($t) . '</li>'; }
        echo '</ol></div>';
    }
    if ($v) {   // 改訂の履歴（2026-12-17 ユーザー「新しく買う人にも履歴がわかるようにして」）
        $hn = count(array_filter(mind_versions($slug), fn($x) => (string)$x['published_at'] <= mind_now()));
        echo '<h2>改訂の履歴</h2><div class="panel"><p style="margin:0 0 6px">この本は下書きの版から公開し、版を重ねて育てています。いまの版は ' . h($v['label']) . '（' . h(mind_date_ja((string)$v['published_at'])) . '）で、これまでに ' . $hn . ' つの版を公開しました。版ごとに変わったところを、改訂の履歴のページに載せています。</p>'
            . '<p style="margin:0"><a href="' . h(mind_url($slug . '/history')) . '"><b>改訂の履歴を見る →</b></a></p></div>';
    }
    // 登録情報（2列）
    $info = [['書名', $b['title']]];
    if ($sub !== '') { $info[] = ['副題', $sub]; }
    if ($author !== '') { $info[] = ['著者', $author]; }
    $info[] = ['出版社', mind_publisher_label() . '（' . MIND_NAME . '）'];
    $info[] = ['形式', '電子書籍。スマホ・パソコンのブラウザで、サイト上で読みます。画面と印刷に、お名前の透かしが入ります。'];
    if ($v) { $info[] = ['いまの版', $v['label'] . '（' . mind_date_ja((string)$v['published_at']) . '）']; }
    if (($fn = mind_fig_count($v)) > 0) { $info[] = ['図', $fn . '点']; }
    $info[] = ['言語', '日本語'];
    $info[] = ['購入したあと', mind_forever_text($v)];
    echo '<h2>登録情報</h2><div class="panel" style="padding:4px 18px"><table class="bk-info">';
    foreach ($info as [$k, $val]) { echo '<tr><th>' . h($k) . '</th><td>' . h($val) . '</td></tr>'; }
    echo '</table></div>';
    echo $faqHtml;
    echo mind_review_list_html($slug);
    echo mind_related_html($slug, 'mind-book-' . $slug) . mind_author_html('mind-author');
    echo '</div>';
    mind_foot();
}

/* ------------------------------------------------------------------
 * 読むページ（/mind/read/<slug>）
 * ------------------------------------------------------------------ */

function mind_page_read(string $slug): void
{
    mind_nocache();
    $b = mind_book($slug);
    if (!$b) { mind_deny(404, '電子書籍', 'この本は見つかりません。'); return; }
    $tok = mind_token_of($slug);
    if ($tok === '') {
        mind_deny(403, $b['title'], (mind_invite_open($b) ? 'この本は、招待された方とご購入の方がお読みいただけます。' : 'この本は、購入した方だけがお読みいただけます。') . 'お送りしたリンクから開いてください。',
            $b['status'] === 'public' ? '<p style="margin:12px 0 0">' . mind_buy_button($b) . '</p>' : '');
        return;
    }
    $r = mind_reader_by_token($slug, $tok);
    $v = mind_latest($slug);
    $acc = mind_access($r, $v);
    if ($acc['ok'] && !is_file(mind_version_dir($v) . '/index.html')) {
        $acc = ['ok' => false, 'code' => 'no_file', 'msg' => 'この本はまだ読めるようになっていません。'];
    }
    if (!$acc['ok']) {
        $extra = '';
        if (in_array($acc['code'], ['need_purchase', 'expired', 'revoked'], true) && $b['status'] === 'public') {
            $extra = '<p style="margin:12px 0 0">' . mind_price_html($b) . '</p><p style="margin:8px 0 0">'
                . mind_buy_button($b, '購入して完全版を読む') . '</p>';
        }
        mind_deny($acc['code'] === 'no_reader' ? 404 : 403, $b['title'], $acc['msg'], $extra);
        return;
    }
    mind_remember($slug, $tok);
    mind_db()->prepare('INSERT INTO views (reader_id,book_slug,version,ip,ua,viewed_at) VALUES (?,?,?,?,?,?)')
        ->execute([(int)$r['id'], $slug, $v['version'], (string)($_SERVER['REMOTE_ADDR'] ?? ''), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300), mind_now()]);

    $who = mind_reader_who($r);
    $no = mind_reader_no($r);
    $kindJa = $r['kind'] === 'purchase' ? 'ご購入' : ($r['kind'] === 'owner' ? '所有者' : '招待');
    $day = date('Y-m-d');
    $body = (string)file_get_contents(mind_version_dir($v) . '/index.html');
    // 画像は PHP 経由（同じ条件を確かめてから出す）
    $imgBase = mind_url('read/' . $slug . '/img/');
    $body = (string)preg_replace_callback('/(<img\b[^>]*?\bsrc=")images\/([A-Za-z0-9_-][A-Za-z0-9._-]*)"/i',
        fn($m) => $m[1] . h($imgBase . $m[2] . '?k=' . $tok) . '"', $body);
    // 各章の見出し（h1）の下に、誰の閲覧用かの1行
    $mark = '<p class="mdbk-mark">' . h($who) . '（' . $kindJa . '・' . $no . '）の閲覧用です。' . h($v['label']) . '。複製・転載・社外への共有はご遠慮ください。</p>';
    $body = (string)preg_replace('/<\/h1>/i', '</h1>' . $mark, $body);

    $l1 = h($who . '（' . $kindJa . '）');
    $l2 = h($v['label'] . '　' . $no . '　閲覧 ' . $day . '　' . MIND_NAME);
    // SVG の pattern で敷き詰める（kvcart 2026-12-13 実測: 文字を数百個並べる形は Chrome の印刷で2ページ目から描かれなかった。pattern は全ページに出る）
    $wm = '<div class="mdbk-wm" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%">'
        . '<defs><pattern id="mdbkwm" width="620" height="340" patternUnits="userSpaceOnUse" patternTransform="rotate(-24)">'
        . '<g font-family="Hiragino Sans,Noto Sans JP,Yu Gothic,sans-serif" font-size="13" fill="#1f2933" fill-opacity="0.07">'
        . '<text x="10" y="40">' . $l1 . '</text><text x="10" y="62">' . $l2 . '</text>'
        . '<text x="320" y="220">' . $l1 . '</text><text x="320" y="240">' . $l2 . '</text>'
        . '</g></pattern></defs><rect width="100%" height="100%" fill="url(#mdbkwm)"/></svg></div>';

    $buy = '';
    if ($r['kind'] === 'purchase' && $b['status'] === 'public' && ($sno = mind_owner_tag((int)$r['id'])) !== '') {
        $buy = '<a class="buy" href="' . h(mind_url('buy/' . $slug)) . '">' . h($sno) . '・' . mind_cert_word() . '／もう一口応援する</a>';
    }
    if ($r['kind'] === 'invite' && $b['status'] === 'public') {
        $buy = '<a class="buy" href="' . h(mind_url('buy/' . $slug)) . '">この本を応援して購入する（' . number_format((int)$b['price_yen']) . '円・税込）</a>';
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow,noarchive">'
        . '<meta name="referrer" content="no-referrer">'
        . '<meta name="color-scheme" content="light">'
        . '<title>' . h($b['title']) . '（' . h($v['label']) . '）｜' . h(MIND_NAME) . '</title>'
        . '<link rel="icon" href="' . h(MIND_FAVICON) . '" type="image/png">'
        . '<style>'
        /* 透かしは本文の後ろに敷く（2026-12-13 ユーザー「透かしがちょっと邪魔で見にくい」）。文字の上に重ねず、薄く・間を広く。図や枠の中は図の白地で隠れる（図には番号を焼き込んである） */
        . 'html{background:#fff}body{background:transparent!important}'
        . '.mdbk-wm{position:fixed;left:0;top:0;width:100%;height:100%;pointer-events:none;z-index:-1;overflow:hidden}'
        . '.mdbk-wm svg{display:block;width:100%;height:100%}'
        . '.mdbk-bar{position:sticky;top:0;z-index:30;border-bottom:1px solid #e4e7eb;background:#fff;padding:8px 16px;display:flex;align-items:center;gap:6px 12px;flex-wrap:wrap;font-size:14px;font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif;line-height:1.5}'
        . '.mdbk-bar .logo img{height:30px;width:auto;display:block}'
        . '.mdbk-bar .nm{font-weight:800;color:#1f2933;text-decoration:none}'
        . '.mdbk-bar .ver{display:inline-block;padding:1px 10px;border-radius:999px;background:#0b6fa8;color:#fff;font-weight:800;font-size:12.5px;white-space:nowrap}'
        . '.mdbk-bar .who{color:#52606d;flex:1 1 220px;min-width:0;overflow-wrap:anywhere}'
        . '.mdbk-bar a.buy{display:inline-block;background:#e07a00;color:#fff;font-weight:800;border-radius:8px;padding:6px 12px;text-decoration:none;max-width:100%;overflow-wrap:anywhere}'
        . '.mdbk-mark{font-size:13px;line-height:1.6;color:#52606d;background:#f5f8fc;border:1px solid #e4e7eb;border-radius:6px;padding:6px 10px;margin:-12px 0 22px;overflow-wrap:anywhere}'
        . '.mdbk-foot{border-top:1px solid #e4e7eb;color:#52606d;font-size:13px;text-align:center;padding:18px 16px;overflow-wrap:anywhere;font-family:"Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif}'
        . 'main img{max-width:100%;height:auto}main table{display:block;overflow-x:auto}main pre{max-width:100%;overflow-x:auto}'
        . '@media (max-width:760px){.mdbk-bar{position:static}}'   // スマホでは帯が高くなり本文を隠すので、付いてこさせない
        . '@media print{footer.mf2,header.mh,.mnav,.mhub{display:none!important}.mdbk-bar{position:static!important}.mdbk-wm{position:fixed;z-index:50}.mdbk-bar a.buy{display:none}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
        . '</style></head><body>'
        . mind_header_html()
        . '<div class="mdbk-bar"><a class="nm" href="' . h(mind_url($slug)) . '">' . h($b['title']) . '</a>'
        . '<span class="ver">' . h($v['label']) . '</span>'
        . '<span class="who">' . h($who) . '（' . $kindJa . '・' . $no . '）の閲覧用</span>'
        . $buy . '</div>'
        . $body
        . '<style>' . MIND_HEAD_CSS . MIND_FOOT_CSS . MIND_READ_FIX_CSS . '</style>'
        . mind_read_hub_html($b, $v, $r)
        . '<div class="mdbk-foot">この電子書籍（' . h($v['label']) . '）は、' . h($who) . '（' . $kindJa . '・' . $no . '）の閲覧用です。'
        . '複製・転載・社外への共有はご遠慮ください。'
        . ($r['kind'] === 'purchase' ? '<br>' . ((int)$v['is_draft'] === 1 ? '完全版（1.0版）が出たあとも、そのあとの改訂版も、' : 'このあとの改訂版も、') . 'このリンクでずっと読めます。' : '')
        . '<br>© ' . date('Y') . ' ' . h(MIND_PUBLISHER) . '</div>'
        . mind_footer_html('mind-read')
        . $wm
        . '</body></html>';
}

/** /mind/read/<slug>/img/<file> */
function mind_page_img(string $slug, string $name): void
{
    mind_nocache();
    $b = mind_book($slug);
    if (!$b || !preg_match(MIND_FILE_RE, $name) || strpos($name, '..') !== false) { http_response_code(404); echo 'not found'; return; }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    if (!isset($types[$ext])) { http_response_code(404); echo 'not found'; return; }
    $r = mind_reader_by_token($slug, mind_token_of($slug));
    $v = mind_latest($slug);
    if (!mind_access($r, $v)['ok']) { http_response_code(403); echo 'forbidden'; return; }
    $dir = realpath(mind_version_dir($v) . '/images');
    $path = $dir ? realpath($dir . '/' . $name) : false;
    if (!$dir || !$path || strpos($path, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) { http_response_code(404); echo 'not found'; return; }
    $out = mind_stamp($path, $ext, MIND_NAME . ' ' . mind_reader_no($r) . ' v' . $v['version'] . ' ' . date('Y-m-d'));
    if ($out !== null) {
        header('Content-Type: ' . $out[1]);
        header('Content-Length: ' . strlen($out[0]));
        echo $out[0];
        return;
    }
    header('Content-Type: ' . $types[$ext]);   // GD が無い・読めない画像はそのまま
    header('Content-Length: ' . filesize($path));
    readfile($path);
}

/** 画像の右下に英数字の1行を焼き込む（GD の組み込みフォント。日本語フォントは使わない）。できなければ null。 */
function mind_stamp(string $path, string $ext, string $text): ?array
{
    if (!function_exists('imagecreatetruecolor')) { return null; }
    $im = null;
    if (in_array($ext, ['jpg', 'jpeg'], true) && function_exists('imagecreatefromjpeg')) { $im = @imagecreatefromjpeg($path); }
    elseif ($ext === 'png' && function_exists('imagecreatefrompng')) { $im = @imagecreatefrompng($path); }
    elseif ($ext === 'webp' && function_exists('imagecreatefromwebp')) { $im = @imagecreatefromwebp($path); }
    if (!$im) { return null; }
    $w = imagesx($im); $hh = imagesy($im);
    $font = $w >= 600 ? 5 : ($w >= 300 ? 3 : 1);
    $tw = imagefontwidth($font) * strlen($text); $th = imagefontheight($font);
    $pad = 6;
    $x = max(0, $w - $tw - $pad * 2 - 8); $y = max(0, $hh - $th - $pad * 2 - 8);
    imagealphablending($im, true);
    imagefilledrectangle($im, $x, $y, $x + $tw + $pad * 2, $y + $th + $pad * 2, imagecolorallocatealpha($im, 255, 255, 255, 40));
    imagestring($im, $font, $x + $pad, $y + $pad, $text, imagecolorallocatealpha($im, 31, 41, 51, 20));
    ob_start();
    if ($ext === 'png') { imagesavealpha($im, true); imagepng($im); $type = 'image/png'; }
    elseif ($ext === 'webp') { imagewebp($im, null, 85); $type = 'image/webp'; }
    else { imagejpeg($im, null, 86); $type = 'image/jpeg'; }
    $bin = (string)ob_get_clean();
    imagedestroy($im);
    return $bin !== '' ? [$bin, $type] : null;
}

/* ------------------------------------------------------------------
 * 応援購入（Stripe Checkout）
 * ------------------------------------------------------------------ */

/**
 * 本番の kvcart の設定（../kv_config.php）を1回だけ読む。Stripe の鍵（$KV_STRIPE）と、
 * メールの SMTP（定数 KV_SMTP。本番の X-Direct は mail() ではなく SMTP で送っている・2026-12-13 確認）をここから使う。
 * 2回 include すると定数の二重定義になるので、必ずここを通す。
 */
function mind_kv_config(): array
{
    static $c = null;
    if ($c !== null) { return $c; }
    $c = ['stripe_secret' => ''];
    if (is_file(MIND_KV_CONFIG)) {
        try {
            $c['stripe_secret'] = (static function (string $f): string {
                $KV_STRIPE = [];
                include $f;
                return is_array($KV_STRIPE) ? (string)($KV_STRIPE['secret'] ?? '') : '';
            })(MIND_KV_CONFIG);
        } catch (Throwable $e) {
            $c['stripe_secret'] = '';
        }
    }
    return $c;
}

/** Stripe の秘密鍵。config.php の MIND_STRIPE_SECRET が空なら、本番の kvcart の設定（../kv_config.php の $KV_STRIPE['secret']）を読む。 */
function mind_stripe_secret(): string
{
    if (MIND_STRIPE_SECRET !== '') { return MIND_STRIPE_SECRET; }
    return mind_kv_config()['stripe_secret'];
}

/**
 * メールを送る。kvcart の kv_mail と同じく、KV_SMTP があれば SMTP（AUTH LOGIN・本文は base64）、無ければ mail()。
 * $bcc は SMTP では RCPT TO に足すだけで、ヘッダーには書かない。
 */
function mind_send_mail(string $to, string $subject, string $body, string $fromName, string $from, string $bcc = ''): bool
{
    if (MIND_DEMO) { return false; }   // 見本ではメールを送らない（画面に出す）
    mind_kv_config();   // KV_SMTP を定義させる
    $bcc = trim(str_replace(["\r", "\n"], '', $bcc));
    $hd = 'From: ' . mb_encode_mimeheader($fromName) . " <$from>\r\n" . "Reply-To: $from\r\n";
    $smtp = is_array(MIND_SMTP) ? MIND_SMTP : (defined('KV_SMTP') && is_array(KV_SMTP) ? KV_SMTP : null);
    if (!$smtp || empty($smtp['host'])) {
        return (bool)@mail($to, mb_encode_mimeheader($subject), $body,
            $hd . ($bcc !== '' ? "Bcc: $bcc\r\n" : '') . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n");
    }
    $c = $smtp;
    $fp = @stream_socket_client($c['host'], $errno, $errstr, 20);
    if (!$fp) { return false; }
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 1024)) !== false) { $out .= $line; if (strlen($line) < 4 || $line[3] === ' ') { break; } }
        return $out;
    };
    $cmd = function (string $s, array $ok) use ($fp, $read): bool { fwrite($fp, $s . "\r\n"); return in_array((int)substr($read(), 0, 3), $ok, true); };
    $ok = in_array((int)substr($read(), 0, 3), [220], true)
        && $cmd('EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'localhost'), [250])
        && $cmd('AUTH LOGIN', [334]) && $cmd(base64_encode($c['user']), [334]) && $cmd(base64_encode($c['pass']), [235])
        && $cmd('MAIL FROM:<' . $c['user'] . '>', [250]);
    foreach (array_filter([$to, $bcc]) as $r) {
        if (!$ok) { break; }
        $ok = $cmd('RCPT TO:<' . str_replace(["\r", "\n"], '', $r) . '>', [250, 251]);
    }
    if ($ok) { $ok = $cmd('DATA', [354]); }
    if ($ok) {
        $dom = substr(strrchr($from, '@'), 1) ?: 'localhost';
        $msg = 'To: ' . $to . "\r\n" . 'Subject: ' . mb_encode_mimeheader($subject) . "\r\n" . 'Date: ' . date('r') . "\r\n"
             . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dom . ">\r\n" . $hd
             . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($body), 76, "\r\n");
        fwrite($fp, $msg . ".\r\n");
        $ok = in_array((int)substr($read(), 0, 3), [250], true);
    }
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return $ok;
}

function mind_stripe_call(string $method, string $path, array $params = [], string $idem = ''): array
{
    if (MIND_DEMO) { return mind_demo_stripe($method, $path, $params); }   // 見本: Stripe を呼ばない
    $secret = mind_stripe_secret();
    if ($secret === '') { throw new RuntimeException('Stripe の鍵が設定されていません'); }
    $url = rtrim(MIND_STRIPE_API, '/') . $path;
    $body = http_build_query($params, '', '&');
    if ($method === 'GET' && $body !== '') { $url .= '?' . $body; }
    $hd = ['Authorization: Bearer ' . $secret, 'Stripe-Version: ' . MIND_STRIPE_VERSION];
    if ($idem !== '') { $hd[] = 'Idempotency-Key: ' . $idem; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hd, CURLOPT_TIMEOUT => 25]);
    if ($method !== 'GET') { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) { throw new RuntimeException('Stripe に接続できません: ' . $err); }
    $j = json_decode((string)$res, true) ?: [];
    if ($code >= 400) { throw new RuntimeException('Stripe のエラー: ' . ($j['error']['message'] ?? ('HTTP ' . $code))); }
    return $j;
}

/**
 * 注文の入力を点検する（カードの購入フォーム・AI の注文（x402）・AI のカード決済の URL 作りで同じものを使う）。
 * $f: name・company・email・cert_name。問題が無ければ ''。
 */
function mind_order_error(array $b, array $f, int $qty): string
{
    if (mind_book_preparing($b)) { return mind_preparing_text($b); }
    if ($b['status'] !== 'public') { return 'この本はいま購入できません。'; }
    if ($f['name'] === '' || mb_strlen($f['name']) > 80) { return 'お名前を入れてください（80字まで）。'; }
    if (mb_strlen($f['company']) > 120) { return '会社名は120字までにしてください。'; }
    if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL) || strlen($f['email']) > 200) { return 'メールアドレスを正しく入れてください。'; }
    if (mb_strlen($f['cert_name']) > 40) { return '証明書に載せるお名前は40字までにしてください。'; }
    if ($qty < 1 || $qty > MIND_QTY_MAX) { return '口数は1から' . MIND_QTY_MAX . 'までで選んでください。'; }
    $ed = mind_edition_left($b);
    if ($ed !== null && $qty > $ed) { return mind_edition_error($ed); }
    if (($left = mind_left_at_price($b)) !== null && $left === 0) { return 'この価格での応援は終了しました。次の価格は準備中です。'; }
    if ($left !== null && $qty > $left) { return '先行応援価格は、残り' . $left . '本です。口数を' . $left . '口までにしてください。'; }
    if ((int)$b['price_yen'] < 50) { return 'この本はいま購入できません。'; }
    if (!mind_latest((string)$b['slug'])) { return 'この本はまだ読めるようになっていないため、購入できません。'; }
    return '';
}

/** Stripe Checkout のセッションを作り、カードで払う画面の URL を返す（点検は mind_order_error で済ませてから呼ぶ） */
function mind_card_checkout_url(array $b, array $f, int $qty, ?array $r = null, string $via = ''): string
{
    return (string)mind_card_checkout_session($b, $f, $qty, $r, $via)['url'];
}

/**
 * Checkout のセッションを作って返す（id と url）。$gc があれば、ギフト券の残高を引いた差額だけをカードで受ける
 * （$gc: use_id・token・apply＝ギフト券で払う額・rest＝カードで払う額。inc/giftcard.php）
 */
function mind_card_checkout_session(array $b, array $f, int $qty, ?array $r = null, string $via = '', ?array $gc = null): array
{
    $slug = (string)$b['slug'];
    $item = $gc
        ? ['price_data' => ['currency' => 'jpy', 'unit_amount' => (int)$gc['rest'],
            'product_data' => ['name' => '電子書籍『' . $b['title'] . '』の応援 ' . $qty . '口（ギフト券 ' . number_format((int)$gc['apply']) . '円ご利用後の差額・' . MIND_NAME . '・税込）']], 'quantity' => 1]
        : ['price_data' => ['currency' => 'jpy', 'unit_amount' => (int)$b['price_yen'],
            'product_data' => ['name' => '電子書籍『' . $b['title'] . '』の応援 1口（' . MIND_NAME . '・税込）']], 'quantity' => $qty];
    $hold = mind_edition_hold($b, $qty, (string)$f['email']);   // 残りの冊数を押さえる。足りなければ DomainException（inc/edition.php）
    try {
    $s = mind_stripe_call('POST', '/checkout/sessions', [
        'mode' => 'payment',
        'line_items' => [$item],
        'customer_email' => $f['email'],
        'client_reference_id' => 'mind-' . $slug,
        'metadata' => ['mind_book' => $slug, 'mind_name' => mb_substr($f['name'], 0, 80), 'mind_company' => mb_substr($f['company'], 0, 120),
                       'mind_email' => $f['email'], 'mind_from_reader' => $r ? (string)$r['id'] : '',
                       'mind_qty' => (string)$qty, 'mind_unit' => (string)(int)$b['price_yen'],
                       'mind_version' => (string)(mind_latest($slug)['version'] ?? ''), 'mind_cert_name' => mb_substr($f['cert_name'], 0, 40),
                       'mind_via' => $via, 'mind_by' => mind_ref_from_cookie()]
                      + ($gc ? ['mind_gc_use' => (string)(int)$gc['use_id'], 'mind_gc_amount' => (string)(int)$gc['apply']] : []),
        'payment_intent_data' => ['description' => MIND_NAME . ' 電子書籍『' . $b['title'] . '』',
                                  'metadata' => ['mind_book' => $slug]],
        'locale' => 'ja',
        'success_url' => mind_abs('buy/' . $slug . '/done') . '?session_id={CHECKOUT_SESSION_ID}',
        'cancel_url' => $gc ? mind_abs('giftcard/cancel/' . $gc['token']) : mind_abs($slug) . '?canceled=1',
    ] + ($gc || $hold > 0 ? ['expires_at' => time() + MIND_EDITION_HOLD_SEC] : []), 'mind-cs-' . bin2hex(random_bytes(8)));
    } catch (Throwable $e) {
        mind_edition_release($hold);
        throw $e;
    }
    mind_edition_hold_session($hold, (string)($s['id'] ?? ''));
    $u = (string)($s['url'] ?? '');
    if ($u === '' || (string)($s['id'] ?? '') === '' || !preg_match('#^https?://#', $u)) { throw new RuntimeException('決済の画面の URL がありません'); }
    return $s;
}

/** /mind/buy/<slug>（GET: 入力・POST: Checkout へ） */
function mind_invite_mail(array $r): bool
{
    $to = (string)$r['email'];
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
    $b = mind_book((string)$r['book_slug']);
    $subj = '【ご招待】『' . $b['title'] . '』下書きを読むリンク（' . MIND_NAME . '）';
    $body = h2t(mind_reader_who($r)) . "\n\n"
        . "『" . $b['title'] . "』の招待をお申し込みいただき、ありがとうございます。\n"
        . "下のリンクから、いまの下書きの版をサイト上でお読みいただけます。\n\n"
        . mind_reader_url($r) . "\n\n"
        . "このリンクは、お申し込みいただいた方お一人のためのものです。画面と印刷には、お名前が透かしで入ります。\n"
        . "読んでみて、よかったら応援の購入もご検討ください。購入された方は、完全版になっても同じ場所で読めます。\n\n"
        . "お申し込みに心当たりが無い場合は、このメールを破棄してください。\n\n"
        . "--\n" . MIND_NAME . "（" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
    return mind_send_mail($to, $subj, $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
}
function mind_client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}
function mind_page_invite(string $slug): void
{
    header('Cache-Control: private, no-store');
    $b = mind_book($slug);
    $v = $b ? mind_latest($slug) : null;
    if (!$b || $b['status'] !== 'public') { mind_deny(404, 'ページが見つかりません', 'この本は見つかりません。'); return; }
    if (!mind_invite_open($b)) {   // 招待を受け付けない本: ページごと無い（サイトマップにも出さない）
        mind_deny(404, $b['title'], 'この本は招待を受け付けていません。購入した方だけがお読みいただけます。',
            '<p style="margin:12px 0 0">' . mind_buy_button($b) . '</p><p style="margin:8px 0 0"><a href="' . h(mind_url($slug)) . '">本の紹介を見る</a></p>');
        return;
    }
    $src = preg_replace('/[^a-z0-9._-]/', '', strtolower((string)($_POST['src'] ?? $_GET['src'] ?? '')));
    $src = substr($src, 0, 80);
    $f = ['name' => '', 'company' => '', 'email' => ''];
    $err = ''; $sent = false; $demoUrl = '';
    $open = $v && (int)$v['is_draft'] === 1;
    if ($open && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        foreach ($f as $k => $_) { $f[$k] = trim(str_replace(["\r", "\n"], ' ', (string)($_POST[$k] ?? ''))); }
        $ip = mind_client_ip();
        if ((string)($_POST['website'] ?? '') !== '') { $sent = true; }   // 機械の書き込み: 送ったことにして何もしない
        elseif ($f['name'] === '' || mb_strlen($f['name']) > 80) { $err = 'お名前を入れてください（80字まで）。'; }
        elseif (mb_strlen($f['company']) > 120) { $err = '会社名は120字までにしてください。'; }
        elseif (!filter_var($f['email'], FILTER_VALIDATE_EMAIL) || strlen($f['email']) > 200) { $err = 'メールアドレスを正しく入れてください。'; }
        else {
            $db = mind_db();
            $since = date('Y-m-d H:i:s', time() - 86400);
            $st = $db->prepare("SELECT COUNT(*) FROM readers WHERE kind='invite' AND note LIKE ? AND created_at >= ?");
            $st->execute(['self %ip=' . $ip . '%', $since]);
            $byIp = (int)$st->fetchColumn();
            $st = $db->prepare("SELECT * FROM readers WHERE book_slug=? AND kind='invite' AND revoked=0 AND lower(email)=lower(?) AND note LIKE 'self %' ORDER BY id DESC LIMIT 1");
            $st->execute([$slug, $f['email']]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($r && (string)$r['created_at'] >= $since) {
                $sent = true;   // 同じメールに1日に何度も送らない
            } elseif (!$r && $byIp >= 5) {
                $err = 'お申し込みが続いたため、いまは受け付けられません。時間をおいてお試しください。';
            } else {
                if (!$r) {
                    $r = mind_reader_create($slug, 'invite', $f['name'], $f['company'], $f['email'], null, 'self src=' . $src . ' ip=' . $ip);
                } else {
                    $db->prepare('UPDATE readers SET created_at=? WHERE id=?')->execute([mind_now(), (int)$r['id']]);
                }
                if (mind_invite_mail($r) || MIND_DEMO) { $sent = true; $demoUrl = MIND_DEMO ? mind_reader_url($r) : ''; }
                else { $err = 'メールを送れませんでした。時間をおいてもう一度お試しください。'; }
            }
        }
    }
    mind_head('招待の申し込み：' . $b['title'] . '｜' . MIND_NAME, [
        'desc' => '『' . $b['title'] . '』のいまの下書きの版を読むための招待を申し込めます。お一人ずつの読むリンクを、メールでお送りします。',
        'canonical' => mind_abs('invite/' . $slug),
    ]);
    echo '<div class="wrap" style="max-width:720px"><p class="src" style="margin:0"><a href="' . h(mind_url($slug)) . '">' . h($b['title']) . '</a> ＞ 招待の申し込み</p>'
        . '<h1>『' . h($b['title']) . '』の下書きを読む</h1>';
    if (!$open) {
        echo '<div class="panel"><p style="margin:0 0 12px">いまは招待の申し込みを受け付けていません。</p>' . mind_buy_button($b) . '</div></div>';
        mind_foot();
        return;
    }
    if ($sent && MIND_DEMO && !empty($demoUrl)) {   // 見本: メールを送らないので、読むリンクを画面に出す
        echo '<div class="note">お申し込みを受け付けました。見本のため、メールは送らずに、読むリンクをここに出します。</div>'
            . '<div class="panel"><p style="margin:0 0 10px"><a class="btn" href="' . h($demoUrl) . '">下書きを読む</a></p><p class="src" style="margin:0;overflow-wrap:anywhere">' . h($demoUrl) . '</p></div></div>';
        mind_foot();
        return;
    }
    if ($sent) {
        echo '<div class="note">お申し込みを受け付けました。入力されたメールアドレスに、読むリンクをお送りしました。</div>'
            . '<div class="panel"><p style="margin:0">数分たっても届かない場合は、迷惑メールのフォルダもご確認ください。差出人は ' . h(MIND_MAIL_FROM) . ' です。</p></div></div>';
        mind_foot();
        return;
    }
    echo '<div class="panel"><p style="margin:0 0 6px"><span class="ver">' . h($v['label']) . '</span></p>'
        . '<p style="margin:0 0 8px">この本は、いま書き進めている下書きの版を、招待した方に読んでいただいています。お名前とメールアドレスを入れると、あなた一人のための読むリンクをメールでお送りします。</p>'
        . '<p style="margin:0">読んでみて、よかったら応援の購入もご検討ください。購入された方は、完全版になっても同じ場所で読めます。</p></div>';
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    echo '<form class="f panel" method="post" action="' . h(mind_url('invite/' . $slug)) . '">'
        . '<input type="hidden" name="src" value="' . h($src) . '">'
        . '<div style="position:absolute;left:-9999px" aria-hidden="true"><label>空けておいてください<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
        . '<label>お名前（必須）<input type="text" name="name" required maxlength="80" autocomplete="name" value="' . h($f['name']) . '"></label>'
        . '<label>会社名（任意）<input type="text" name="company" maxlength="120" autocomplete="organization" value="' . h($f['company']) . '"></label>'
        . '<label>メールアドレス（必須）<input type="email" name="email" required maxlength="200" autocomplete="email" value="' . h($f['email']) . '"></label>'
        . '<p class="src" style="margin:12px 0 0">画面と印刷には、お名前・会社名が透かしで入ります。いただいた情報は、この本のご案内のために使います。</p>'
        . '<p style="margin:14px 0 0"><button class="btn" type="submit">読むリンクをメールで受け取る</button></p>'
        . '</form></div>'
        . '<script>(function(){var m=location.hash.match(/^#ref=([a-z0-9._-]{1,80})$/i),i=document.querySelector(\'input[name=src]\');if(m&&i&&!i.value){i.value=m[1].toLowerCase();}})();</script>';
    mind_foot();
}
function mind_page_buy(string $slug): void
{
    header('Cache-Control: private, no-store');
    $b = mind_book($slug);
    if (!mind_book_shown($b)) { mind_deny(404, 'ページが見つかりません', 'この本は見つかりません。'); return; }
    if (mind_book_preparing($b)) {
        mind_deny(200, $b['title'], mind_preparing_text($b), '<p style="margin:12px 0 0"><a href="' . h(mind_url($slug)) . '">本の紹介を見る</a></p>');
        return;
    }
    // 招待で読んでいる人は、その人の情報を入れておく
    $r = mind_reader_by_token($slug, mind_token_of($slug));
    $f = ['name' => (string)($r['name'] ?? ''), 'company' => (string)($r['company'] ?? ''), 'email' => (string)($r['email'] ?? ''), 'cert_name' => ''];
    $qty = 1;
    $err = '';
    $gcIn = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        foreach ($f as $k => $_) { $f[$k] = trim(str_replace(["\r", "\n"], ' ', (string)($_POST[$k] ?? ''))); }
        $qty = (int)($_POST['qty'] ?? 1);
        $gcIn = trim((string)($_POST['giftcard'] ?? ''));
        $err = mind_order_error($b, $f, $qty);
        if ($err === '') {
            try {
                if ($gcIn !== '') {   // ギフト券の残高を先に使う（inc/giftcard.php）
                    $g = mind_gc_checkout($b, $f, $qty, $r, $gcIn);
                    if (isset($g['url'])) { header('Location: ' . $g['url'], true, 303); return; }
                    throw new DomainException((string)$g['err']);
                }
                $u = mind_card_checkout_url($b, $f, $qty, $r);
                header('Location: ' . $u, true, 303);
                return;
            } catch (DomainException $e) {
                $err = $e->getMessage();
            } catch (Throwable $e) {
                error_log('mind buy: ' . $e->getMessage());
                $err = '決済の画面を開けませんでした。時間をおいてもう一度お試しください。';
            }
        }
    }
    $v = mind_latest($slug);
    $mine = ($r && $r['kind'] === 'purchase') ? mind_reader_purchases((int)$r['id']) : [];
    mind_head('購入：' . $b['title'] . '｜' . MIND_NAME, ['noindex' => true]);
    echo '<div class="wrap" style="max-width:720px"><p class="src" style="margin:0"><a href="' . h(mind_url($slug)) . '">' . h($b['title']) . '</a> ＞ 購入</p>'
        . '<h1>' . ($mine ? 'もう一度、この本を応援する' : 'この本を応援して購入する') . '</h1>';
    if ($mine) {
        echo '<div class="panel"><p style="margin:0 0 8px;font-weight:800">これまでの応援（' . h(mind_owner_tag((int)$r['id'])) . '・合計 ' . (int)array_sum(array_column($mine, 'qty')) . '口）</p><ul style="margin:0;padding-left:1.2em">';
        foreach ($mine as $pp) {
            echo '<li>' . h(mind_date_ja((string)$pp['created_at'])) . '　' . h($pp['version_label']) . '　' . (int)$pp['qty'] . '口' . (($cl = mind_copies_label(mind_purchase_copies((int)$pp['id']))) !== '' ? '（' . h($cl) . '）' : '') . '　<a href="' . h(mind_url('cert/' . $pp['cert_token'])) . '">' . mind_cert_word() . '</a></li>';
        }
        echo '</ul>';
        $fl = mind_full_price_line($mine[0]);
        if ($fl !== '') { echo '<p style="margin:10px 0 0;font-weight:700">' . h($fl) . '</p>'; }
        echo '</div>';
    }
    echo ''
        . '<div class="panel"><p style="margin:0 0 4px;font-weight:800">『' . h($b['title']) . '』</p>'
        . ($v ? '<p style="margin:0 0 6px"><span class="ver">' . h($v['label']) . '</span></p>' : '')
        . '<p style="margin:0 0 6px">' . mind_price_html($b) . '</p>'
        . '<p style="margin:0 0 6px">' . h(mind_forever_text($v)) . '読むリンクは、購入のあとの画面とメールでお知らせします。</p>'
        . '<p style="margin:0">購入は、この本を書き上げるための応援です。何口でも、何回でも応援できます。' . (mind_edition() > 0
            ? 'この本の電子書籍は限定' . mind_edition() . '冊で、1口が1冊です。1冊ごとに番号の付いた「デジタル所有証明書」をお出しします。</p><p class="src" style="margin:6px 0 0">' . h(mind_edition_note()) . '</p></div>'
            : '応援のたびに、どの版のときに、いつ、何口応援したかを示す「応援証明書」をお出しします。</p></div>');
    if (!$mine) { echo mind_feature_html($slug); }
    echo mind_benefits_html($b, $v, 'h2', $mine ? '購入した方ができること' : '購入（応援）すると、できること');
    $left = mind_left_at_price($b);
    if ($left === 0) {
        echo '<h2>お申し込み</h2><div class="panel"><p style="margin:0">' . (mind_edition_sold_out($b) ? h(mind_edition_error(0)) . 'この本の電子書籍の販売は終わりました。購入した方は、これまでどおり読めます。' : 'この価格（先行応援価格）での応援は終了しました。次の価格での応援は準備中です。') . '</p></div></div>';
        mind_foot();
        return;
    }
    $qmax = $left === null ? MIND_QTY_MAX : min(MIND_QTY_MAX, $left);
    if (($edl = mind_edition_left($b)) !== null && $edl <= MIND_EDITION_HOLD_AT) { $qmax = min($qmax, $edl); }
    echo '<h2>お申し込み</h2>';
    if ($err !== '') { echo '<div class="alert">' . h($err) . '</div>'; }
    echo '<form class="f panel" method="post" action="' . h(mind_url('buy/' . $slug)) . '">'
        . '<label>お名前（必須）<input type="text" name="name" required maxlength="80" autocomplete="name" value="' . h($f['name']) . '"></label>'
        . '<label>会社名（任意）<input type="text" name="company" maxlength="120" autocomplete="organization" value="' . h($f['company']) . '"></label>'
        . '<label>メールアドレス（必須）<input type="email" name="email" required maxlength="200" autocomplete="email" value="' . h($f['email']) . '"></label>'
        . '<label>口数（1口 ' . number_format((int)$b['price_yen']) . '円・税込）<input type="number" name="qty" min="1" max="' . $qmax . '" step="1" required value="' . min((int)$qty, $qmax) . '" style="max-width:9em"></label>'
        . '<label>' . mind_cert_word() . 'に載せるお名前（任意・空ならお名前）<input type="text" name="cert_name" maxlength="40" value="' . h($f['cert_name']) . '"></label>'
        . mind_gc_buy_field($gcIn)
        . '<p class="src" style="margin:12px 0 0">画面と印刷には、お名前・会社名が透かしで入ります。' . mind_cert_word() . 'は、そのリンクを知っている人が見られます（会社名とメールアドレスは載りません）。</p>'
        . '<p style="margin:14px 0 0"><button class="btn buy" type="submit">カードで支払う（合計 <span id="mdtot">' . number_format((int)$b['price_yen'] * min((int)$qty, $qmax)) . '</span>円・税込）</button></p>'
        . '<p class="src" style="margin:10px 0 0">デジタルの中身のため、購入後の返品はできません。</p>'
        . '<p class="src" style="margin:4px 0 0"><a href="' . h(MIND_LEGAL_URL) . '">特定商取引法に基づく表示</a></p>'
        . '</form></div>'
        . '<script>(function(){var q=document.querySelector(\'input[name=qty]\'),t=document.getElementById(\'mdtot\'),u=' . (int)$b['price_yen'] . ';if(!q||!t)return;q.addEventListener(\'input\',function(){var n=parseInt(q.value,10);if(n>0)t.textContent=(n*u).toLocaleString(\'ja-JP\');});})();</script>';
    mind_foot();
}

/**
 * Checkout から戻ってきた session_id で、支払い済みなら購入の読む権利を作る（同じセッションでは1つだけ）。
 * 戻り値: ['ok' => bool, 'reader' => 行|null, 'new' => 作ったか, 'msg' => …]
 */
function mind_purchase_from_session(string $slug, string $sid): array
{
    if (!preg_match(MIND_SESSION_RE, $sid)) { return ['ok' => false, 'reader' => null, 'new' => false, 'msg' => 'お支払いの情報が正しくありません。']; }
    $find = function () use ($sid): ?array {
        $st = mind_db()->prepare('SELECT * FROM purchases WHERE session_id=?');
        $st->execute([$sid]);
        return $st->fetch() ?: null;
    };
    if ($p = $find()) {
        $r = mind_reader_by_id((int)$p['reader_id']);
        return ['ok' => $r && $r['book_slug'] === $slug, 'reader' => $r, 'new' => false, 'msg' => ''];
    }
    try {
        $s = mind_stripe_call('GET', '/checkout/sessions/' . rawurlencode($sid));
    } catch (Throwable $e) {
        error_log('mind done: ' . $e->getMessage());
        return ['ok' => false, 'reader' => null, 'new' => false, 'msg' => 'お支払いの確認ができませんでした。少し時間をおいて、このページを開き直してください。'];
    }
    $md = is_array($s['metadata'] ?? null) ? $s['metadata'] : [];
    if (($s['id'] ?? '') !== $sid || ($md['mind_book'] ?? '') !== $slug || ($s['mode'] ?? '') !== 'payment' || strtolower((string)($s['currency'] ?? '')) !== 'jpy') {
        return ['ok' => false, 'reader' => null, 'new' => false, 'msg' => 'この本のお支払いではありません。'];
    }
    if (($s['payment_status'] ?? '') !== 'paid' || ($s['status'] ?? '') !== 'complete') {
        return ['ok' => false, 'reader' => null, 'new' => false, 'msg' => 'お支払いがまだ完了していません。完了したら、このページを開き直すと読むリンクが出ます。'];
    }
    $email = (string)($md['mind_email'] ?? '');
    if ($email === '') { $email = (string)($s['customer_details']['email'] ?? ($s['customer_email'] ?? '')); }
    $name = (string)($md['mind_name'] ?? '');
    if ($name === '') { $name = (string)($s['customer_details']['name'] ?? 'ご購入者'); }
    $gcAmt = mind_gc_paid_amount($md, $sid, $slug);   // ギフト券と合わせた購入: カードで払った差額にギフト券の分を足して、本の価格で記録する
    $x = mind_purchase_record($slug, $sid, [
        'amount' => (int)($s['amount_total'] ?? 0) + $gcAmt, 'email' => $email, 'name' => $name, 'company' => (string)($md['mind_company'] ?? ''),
        'qty' => (int)($md['mind_qty'] ?? 1), 'version' => (string)($md['mind_version'] ?? ''), 'cert_name' => (string)($md['mind_cert_name'] ?? ''),
        'payment_ref' => (string)(is_string($s['payment_intent'] ?? null) ? $s['payment_intent'] : ''), 'by' => (string)($md['mind_by'] ?? ''),
        'note' => 'Stripe ' . $sid . ($gcAmt > 0 ? '＋ギフト券 ' . $gcAmt . '円' : '') . (($md['mind_from_reader'] ?? '') !== '' ? '（招待 No.' . sprintf('%05d', (int)$md['mind_from_reader']) . ' から）' : ''),
    ]);
    return ['ok' => true, 'reader' => $x['reader'], 'new' => $x['new'], 'msg' => ''];
}

/**
 * 支払いが確かめられた注文を、購入（purchases）と読む権利（readers）にする。メールも送る。
 * $sid は支払いごとに1つのキー（カードは Stripe の cs_…、JPYC の x402 は x402:polygon:<取引ハッシュ>）。同じキーでは2つ作らない。
 * $o: amount・email・name・company・qty・version・cert_name・payment_ref・note
 * 戻り値: ['reader' => 行, 'new' => このよびだしで作ったか, 'purchase' => 行]
 */
function mind_purchase_record(string $slug, string $sid, array $o): array
{
    $find = function () use ($sid): ?array {
        $st = mind_db()->prepare('SELECT * FROM purchases WHERE session_id=?');
        $st->execute([$sid]);
        return $st->fetch() ?: null;
    };
    if ($p = $find()) { return ['reader' => mind_reader_by_id((int)$p['reader_id']), 'new' => false, 'purchase' => $p]; }
    $amount = (int)$o['amount'];
    $email = (string)$o['email'];
    $db = mind_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($p = $find()) {   // 同時に開かれたとき
            $db->exec('COMMIT');
            return ['reader' => mind_reader_by_id((int)$p['reader_id']), 'new' => false, 'purchase' => $p];
        }
        $name = (string)$o['name'];
        $qty = max(1, min(MIND_QTY_MAX, (int)$o['qty']));
        $ver = (string)$o['version'];
        $vr = null;
        foreach (mind_versions($slug) as $vv) { if ($vv['version'] === $ver) { $vr = $vv; } }
        if (!$vr) { $vr = mind_latest($slug); }
        // 同じメールで前に買った人は、読む権利（リンク）を1つのままにして、応援だけを足す
        $r = null;
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $st = $db->prepare("SELECT * FROM readers WHERE book_slug=? AND kind='purchase' AND revoked=0 AND lower(email)=lower(?) ORDER BY id LIMIT 1");
            $st->execute([$slug, $email]);
            $r = $st->fetch() ?: null;
        }
        $isNewReader = !$r;
        if (!$r) {
            $r = mind_reader_create($slug, 'purchase', $name, (string)$o['company'], filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '', null, (string)$o['note']);
        }
        $certName = trim((string)$o['cert_name']);
        $db->prepare('INSERT INTO purchases (session_id,reader_id,book_slug,amount,email,payment_intent,created_at,qty,version,version_label,cert_token,cert_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
           ->execute([$sid, (int)$r['id'], $slug, $amount, $email, (string)$o['payment_ref'], mind_now(),
                      $qty, (string)($vr['version'] ?? ''), (string)($vr['label'] ?? ''), bin2hex(random_bytes(16)), mb_substr($certName !== '' ? $certName : $name, 0, 40)]);
        if (mind_edition() > 0) {   // 1冊ごとの番号を付け、決済中の押さえを外す（inc/edition.php）
            mind_edition_issue($db, (array)$find());
            $db->prepare('DELETE FROM edition_holds WHERE session_id=?')->execute([$sid]);
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        if ($p = $find()) { return ['reader' => mind_reader_by_id((int)$p['reader_id']), 'new' => false, 'purchase' => $p]; }
        throw $e;
    }
    mind_price_step($slug);   // いまの価格の本数が売り切れたら、決めてある次の価格へ
    $p = $find();
    $ok = mind_purchase_mail($r, $p, $isNewReader);
    $db->prepare('UPDATE purchases SET mail_ok=? WHERE session_id=?')->execute([$ok ? 1 : 0, $sid]);
    if ($p && (string)($o['by'] ?? '') !== '') {   // 紹介リンクから売れたら、紹介した人に本を1冊（inc/referral.php）
        try { mind_ref_credit($p, (string)$o['by'], $email); } catch (Throwable $e) { error_log('mind ref: ' . $e->getMessage()); }
    }
    if ($p) {   // On Demand の本なら、依頼した人にお礼を積む（inc/ondemand.php）
        try { mind_od_credit($p); } catch (Throwable $e) { error_log('mind od: ' . $e->getMessage()); }
    }
    return ['reader' => $r, 'new' => true, 'purchase' => $find()];
}

/** 購入者にずっと読める URL を送る（kvcart の kv_mail と同じく、本番は SMTP）。 */
function mind_purchase_mail(array $r, ?array $p = null, bool $first = true): bool
{
    $to = (string)$r['email'];
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
    $b = mind_book((string)$r['book_slug']);
    $subj = '【ご購入】『' . $b['title'] . '』を読むリンクと' . mind_cert_word() . '（' . MIND_NAME . '）';
    $body = h2t(mind_reader_who($r)) . "\n\n"
        . "『" . $b['title'] . "』をご購入（応援）いただき、ありがとうございます。\n"
        . ($first ? "下のリンクから、サイト上でお読みいただけます。\n\n" : "読むリンクは、これまでと同じです。\n\n")
        . mind_reader_url($r) . "\n\n"
        . "完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで、この URL でずっと読めます。\n"
        . "読むページの下から、電子書籍のファイル（EPUB）もダウンロードできます。Kindle などの読書アプリでも読めます。\n\n"
        . ($p ? "今回の" . mind_cert_word() . "（" . $p['version_label'] . "・" . (int)$p['qty'] . "口・" . mind_purchase_tag($p) . "）\n"
               . mind_abs('cert/' . $p['cert_token']) . "\n\n" : '')
        . "--\n" . MIND_NAME . "（" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
    return mind_send_mail($to, $subj, $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC);
}

/* ------------------------------------------------------------------
 * 版が上がったことのお知らせ（2026-12-15）
 *   - 送るのは /mind/admin/api の notify（scripts/notify_version.py）だけ。send を付けない限り、宛先と文面を返すだけで送らない
 *   - 同じ本・同じ版・同じメールアドレスには1回だけ（version_notices に残す）。失敗した分は残さないので、もう一度呼べば送り直す
 *   - 既定は購入した人だけ。who=all で、下書きの版のときに限り招待の人にも送る（完全版は招待の人には読めないので送らない）
 * ------------------------------------------------------------------ */
function mind_notice_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS version_notices (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      book_slug TEXT NOT NULL,
      version TEXT NOT NULL,
      reader_id INTEGER NOT NULL,
      email TEXT NOT NULL,                  -- 小文字にそろえたもの
      kind TEXT NOT NULL,                   -- purchase／invite
      status TEXT NOT NULL,                 -- sent（ここから送った）／marked（別の手段で送ったことを記録だけした）
      notes TEXT NOT NULL DEFAULT '',       -- そのとき知らせた「変わったところ」
      created_at TEXT NOT NULL,
      UNIQUE(book_slug, version, email)
    )");
    $done = true;
}

/** お知らせの宛先（メールがあり、取り消されておらず、期限内の人。同じアドレスは1人にまとめ、購入の権利を優先する）。 */
function mind_notice_targets(string $slug, array $v, string $who = 'purchase'): array
{
    mind_notice_tables();
    $st = mind_db()->prepare("SELECT * FROM readers WHERE book_slug=? AND revoked=0 AND email<>'' ORDER BY (kind='purchase') DESC, id");
    $st->execute([$slug]);
    $now = mind_now();
    $inviteToo = $who === 'all' && (int)$v['is_draft'] === 1;
    $sent = mind_db()->prepare('SELECT email FROM version_notices WHERE book_slug=? AND version=?');
    $sent->execute([$slug, (string)$v['version']]);
    $already = array_flip(array_column($sent->fetchAll(), 'email'));
    $seen = []; $todo = []; $done = [];
    foreach ($st->fetchAll() as $r) {
        $em = strtolower(trim((string)$r['email']));
        if (!filter_var($em, FILTER_VALIDATE_EMAIL) || isset($seen[$em])) { continue; }
        if ($r['kind'] !== 'purchase' && !$inviteToo) { continue; }
        if ($r['kind'] !== 'purchase' && (string)$r['expires_at'] !== '' && (string)$r['expires_at'] < $now) { continue; }
        $seen[$em] = true;
        if (isset($already[$em])) { $done[] = $r; } else { $todo[] = $r; }
    }
    return ['todo' => $todo, 'done' => $done];
}

/** お知らせの件名と本文（$maskUrl は、確かめるために見せるとき。その人の URL を伏せる）。 */
function mind_notice_text(array $r, array $v, string $notes, bool $maskUrl = false): array
{
    $b = mind_book((string)$r['book_slug']);
    $buyer = $r['kind'] === 'purchase';
    $label = (string)$v['label'];
    $subj = '【バージョンアップのお知らせ】『' . $b['title'] . '』が' . $label . 'になりました（' . MIND_NAME . '）';
    $who = h2t(mind_reader_who($r));
    $body = ($who !== '' ? $who . "\n\n" : '')
        . "『" . $b['title'] . "』を" . ($buyer ? 'ご購入（応援）いただき' : 'お読みいただき') . "、ありがとうございます。\n"
        . $label . "に更新しましたので、お知らせします。\n\n"
        . "読むリンクは、これまでと同じです。開いていただくと、" . $label . "が表示されます。" . ($buyer ? "追加の料金はかかりません。" : '') . "\n"
        . ($maskUrl ? mind_abs('read/' . $r['book_slug']) . '?k=（その方のリンク）' : mind_reader_url($r)) . "\n"
        . ($buyer ? "Claude Code などの AI に登録していただいている場合も、そのままで" . $label . "を読みます。\n" : '')
        . "\n■ " . $label . "で変わったところ\n\n" . trim($notes) . "\n\n"
        . "これまでの改訂の履歴は、次のページでご覧いただけます。\n" . mind_abs($r['book_slug'] . '/history') . "\n\n"
        . "読んでいて分かりにくいところ、もっと詳しく知りたいところがあれば、このメールへの返信でお知らせください。\n\n"
        // 2026-12-18 ユーザー指示「Xやブログなどで本を紹介いただいたり、レビューを書いていただいたり、口コミで知人に紹介していただけると作者のモチベーションがあがりますと伝えたい」
        . ($buyer ? "もしこの本がお役に立ちましたら、SNS やブログで紹介していただいたり、読むページの終わりにある欄から星とレビューを書いていただいたり、お知り合いに口コミで勧めていただけると、作者の何よりの励みになり、書き進める力になります。\n\n"
            . (($rc = mind_ref_code($r)) !== ''   // 2026-12-22 ユーザー「このメールに、アフィリエイト機能とギフト機能紹介してよ」: 購入した人には紹介のお礼（inc/referral.php）を見出しで案内する
                ? "■ " . MIND_NAME . " に「アフィリエイト」と「ギフト券」を足しました\n\n"
                  . "【アフィリエイト】本を紹介していただくと、お礼に本を1冊お贈りします\n"
                  . "・あなた専用の紹介リンクは、次のとおりです。\n" . mind_abs((string)$r['book_slug']) . '?by=' . $rc . "\n"
                  . "・このリンクから誰かが本を購入すると、お礼に、売れた本の価格以下の " . MIND_NAME . " の本から、好きな1冊をお贈りします。1冊売れたら1冊で、お礼はお金ではなく本でお贈りします。\n"
                  . "・売れたときはメールでお知らせします。届いたページで本を選んでいただくと、購入した方と同じく、その本をずっと読めます。\n"
                  . "・読むページの「この本を紹介する」の欄に、X にそのまま貼れる紹介の文を用意しました。当社からお礼をお贈りする紹介なので、投稿には「#PR」を付けてください（用意した文には入っています）。ご自分で購入された分は数えません。\n\n"
                  . (defined('MIND_GC_ON') && MIND_GC_ON
                      ? "【ギフト券】" . MIND_NAME . " の本を、ほかの方に贈れます\n"
                        . "・金額を選んでギフト券を購入すると、16字のコードがメールで届きます。そのコードを贈りたい方に渡してください。\n"
                        . "・受け取った方は、本の購入ページでコードを入れると、ギフト券の残高から支払えます。足りない分だけをカードで払い、残高は使い切るまで何冊にでも使えます。\n"
                        . "・有効期限は、発行の日から" . (int)MIND_GC_MONTHS . "か月です。払い戻しはできません。\n"
                        . "・お取引先へのお礼や、社員の方の学びの支援にもお使いいただけます。\n" . mind_abs('giftcard') . "\n\n"
                      : '')
                  . "くわしくは、ご利用案内の「よくある質問」をご覧ください。\n" . mind_abs('help')
                : "紹介していただくときは、次の本の紹介ページの URL をお使いください。\n" . mind_abs((string)$r['book_slug'])) . "\n\n" : '')
        . "--\n" . MIND_NAME . "（" . MIND_OPERATOR . "）\n" . MIND_MAIL_FROM . "\n";
    return [$subj, $body];
}

/**
 * 版が上がったことを知らせる。$send が false なら、宛先と文面を返すだけ（何も送らず、何も残さない）。
 * $mark は、別の手段でもう送った宛先（メールアドレスの並び）を「送った」と記録だけする。1回に送るのは $limit 通まで（残りは remaining）。
 */
function mind_version_notify(string $slug, string $version, string $notes, string $who = 'purchase', bool $send = false, array $mark = [], int $limit = 20): array
{
    $b = mind_book($slug);
    if (!$b) { throw new InvalidArgumentException('本がありません: ' . $slug); }
    $v = null;
    foreach (mind_versions($slug) as $x) { if ($version === '' ? (string)$x['published_at'] <= mind_now() : (string)$x['version'] === $version) { $v = $x; break; } }
    if (!$v) { throw new InvalidArgumentException('その版がありません: ' . ($version === '' ? '（公開済みの版なし）' : $version)); }
    if ((string)$v['published_at'] > mind_now()) { throw new InvalidArgumentException('その版は、まだ公開の日時が来ていません'); }
    $latest = mind_latest($slug);
    if (!$latest || (string)$latest['version'] !== (string)$v['version']) { throw new InvalidArgumentException('読む人に出ているのは ' . ($latest['label'] ?? '') . ' です。いま出ている版だけ知らせられます'); }
    if (!in_array($who, ['purchase', 'all'], true)) { throw new InvalidArgumentException('who は purchase（購入した人）か all（下書きの版なら招待の人も）'); }
    $notes = trim(str_replace("\r", '', $notes));
    if ($notes === '' && !$mark) { throw new InvalidArgumentException('変わったところ（notes）を入れてください'); }
    if (mb_strlen($notes) > 4000) { throw new InvalidArgumentException('変わったところは 4000 字まで'); }
    $limit = max(1, min(50, $limit));
    $t = mind_notice_targets($slug, $v, $mark ? 'all' : $who);
    $row = fn(array $r): array => ['no' => mind_reader_no($r), 'kind' => $r['kind'], 'who' => mind_reader_who($r), 'email' => (string)$r['email']];
    $ins = mind_db()->prepare('INSERT OR IGNORE INTO version_notices (book_slug,version,reader_id,email,kind,status,notes,created_at) VALUES (?,?,?,?,?,?,?,?)');
    $save = fn(array $r, string $status) => $ins->execute([$slug, (string)$v['version'], (int)$r['id'], strtolower(trim((string)$r['email'])), $r['kind'], $status, $notes, mind_now()]);
    $out = ['ok' => true, 'book' => $slug, 'version' => (string)$v['version'], 'label' => (string)$v['label'], 'who' => $who,
            'already' => array_map($row, $t['done']), 'sent' => [], 'failed' => [], 'marked' => []];
    if ($mark) {   // 記録だけ
        $want = array_flip(array_map(fn($e) => strtolower(trim((string)$e)), $mark));
        foreach ($t['todo'] as $r) {
            if (isset($want[strtolower(trim((string)$r['email']))])) { $save($r, 'marked'); $out['marked'][] = $row($r); }
        }
        return $out;
    }
    $out['targets'] = array_map($row, $t['todo']);
    $sample = $t['todo'][0] ?? null;
    if ($sample) { [$out['subject'], $out['body']] = mind_notice_text($sample, $v, $notes, true); }
    if (!$send) { $out['remaining'] = count($t['todo']); return $out; }
    $n = 0;
    foreach ($t['todo'] as $r) {
        if ($n >= $limit) { break; }
        $n++;
        [$subj, $body] = mind_notice_text($r, $v, $notes);
        // 見本（デモ）ではメールを送らない。送ったことにして記録だけ残す（画面で流れを確かめられるように）
        if (MIND_DEMO || mind_send_mail((string)$r['email'], $subj, $body, MIND_NAME, MIND_MAIL_FROM, MIND_MAIL_BCC)) { $save($r, 'sent'); $out['sent'][] = $row($r); }
        else { $out['failed'][] = $row($r); }
    }
    if ($out['sent']) { mind_version_set_notes($slug, (string)$v['version'], $notes); }   // 改訂の履歴にも残す
    $out['remaining'] = count($t['todo']) - count($out['sent']) - count($out['failed']);
    return $out;
}

/** 版の「変わったところ」を残す（改訂の履歴に出す）。 */
function mind_version_set_notes(string $slug, string $version, string $notes): void
{
    $notes = trim(str_replace("\r", '', $notes));
    if (mb_strlen($notes) > 4000) { throw new InvalidArgumentException('変わったところは 4000 字まで'); }
    $st = mind_db()->prepare('UPDATE versions SET notes=? WHERE book_slug=? AND version=?');
    $st->execute([$notes, $slug, $version]);
    if ($st->rowCount() < 1) { throw new InvalidArgumentException('その版がありません: ' . $slug . ' ' . $version); }
}

/** 版の「変わったところ」。versions に無ければ、そのとき送ったお知らせの文面から。 */
function mind_version_notes(array $v): string
{
    $n = trim((string)($v['notes'] ?? ''));
    if ($n !== '') { return $n; }
    mind_notice_tables();
    $st = mind_db()->prepare("SELECT notes FROM version_notices WHERE book_slug=? AND version=? AND status='sent' AND notes<>'' ORDER BY id DESC LIMIT 1");
    $st->execute([(string)$v['book_slug'], (string)$v['version']]);
    return trim((string)($st->fetchColumn() ?: ''));
}

/** 公開済みの版ごとに、足した章・直した章（章の題と字数の増減）。本文は出さない。 */
function mind_history_rows(string $slug): array
{
    require_once __DIR__ . '/mcp.php';
    $vs = array_values(array_filter(mind_versions($slug), fn($x) => (string)$x['published_at'] <= mind_now()));
    usort($vs, fn($a, $b) => version_compare((string)$a['version'], (string)$b['version']));
    $rows = []; $prev = null;
    foreach ($vs as $x) {
        $chap = []; $title = [];
        foreach (mind_mcp_sections($x) as $s) {
            $c = (string)$s['chapter'];
            if ((int)$s['level'] === 1) { $title[$c] = (string)$s['title']; }
            $chap[$c] = ($chap[$c] ?? '') . "\n" . $s['title'] . "\n" . $s['text'];
        }
        $len = array_sum(array_map('mb_strlen', $chap));
        $add = []; $chg = [];
        if ($prev !== null) {
            foreach ($chap as $c => $t) {
                $name = $title[$c] ?? $c;
                if (!isset($prev[$c])) { $add[] = $name; }
                elseif ($prev[$c] !== $t) { $d = mb_strlen($t) - mb_strlen($prev[$c]); $chg[] = $name . '（' . ($d >= 0 ? '+' : '') . number_format($d) . '字）'; }
            }
        }
        $rows[] = ['v' => $x, 'len' => $len, 'chapters' => count($title), 'first' => $prev === null, 'add' => $add, 'chg' => $chg, 'notes' => mind_version_notes($x)];
        $prev = $chap;
    }
    return array_reverse($rows);
}

/** /mind/<slug>/history 改訂の履歴（誰でも見られる。本文は出さず、版・日付・変わったところ・章ごとの増減だけ） */
function mind_page_history(string $slug): void
{
    $b = mind_book($slug);
    if (!mind_book_shown($b)) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'この本は見つかりません。'); return; }
    $rows = mind_history_rows($slug);
    $canon = mind_abs($slug . '/history');
    $title = '改訂の履歴｜『' . $b['title'] . '』｜' . MIND_NAME;
    $desc = '電子書籍『' . $b['title'] . '』の改訂の履歴です。版ごとに、公開した日、変わったところ、足した章と直した章を載せています。購入した方は、いまの版も、これからの版も、追加の料金なしで読めます。';
    mind_head($title, ['desc' => $desc, 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(), mind_crumb_ld([[MIND_NAME, mind_abs('')], [$b['title'], mind_abs($slug)], ['改訂の履歴', $canon]])]]]);
    echo '<style>.hist{list-style:none;margin:0;padding:0}.hist>li{border:1px solid #e3eaef;border-radius:14px;padding:16px 18px;margin:0 0 14px;background:#fff}'
        . '.hist h2{margin:0 0 4px;font-size:19px}.hist .d{margin:0 0 10px;color:#5a6b74;font-size:13.5px}.hist .now{display:inline-block;margin-left:8px;padding:1px 9px;border-radius:999px;background:#0a8f85;color:#fff;font-size:12px;font-weight:700;vertical-align:2px}'
        . '.hist .n{white-space:pre-wrap;font-size:14.5px;line-height:1.85;margin:0 0 10px;color:#22313a}.hist h3{margin:10px 0 4px;font-size:14px;color:#0a6f67}.hist ul.c{margin:0;padding-left:1.2em;font-size:14px;line-height:1.8;color:#3c4a55}'
        . '.hist-lead{font-size:14.5px;line-height:1.85;color:#3c4a55}</style>';
    echo '<div class="wrap" style="max-width:860px">';
    echo '<p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ <a href="' . h(mind_url($slug)) . '">' . h($b['title']) . '</a> ＞ 改訂の履歴</p>';
    echo '<h1 style="margin:8px 0 6px">『' . h($b['title']) . '』改訂の履歴</h1>';
    echo '<p class="hist-lead">この本は、書いている途中の下書きの版から公開し、版を重ねて完全版（1.0版）へ育てています。版ごとに、公開した日と、変わったところを載せています。「足した章」「直した章」は、前の版と比べて自動で出しています（本文は、購入した方だけが読めます）。</p>';
    echo '<p class="hist-lead"><b>' . h(mind_forever_text(mind_latest($slug))) . '</b> <a href="' . h(mind_url($slug)) . '">本の紹介ページへ →</a></p>';
    if (!$rows) { echo '<div class="panel">まだ公開した版がありません。</div>'; }
    echo '<ol class="hist">';
    foreach ($rows as $i => $r) {
        $v = $r['v'];
        echo '<li><h2>' . h($v['label']) . ($i === 0 ? '<span class="now">いまの版</span>' : '') . '</h2>'
            . '<p class="d">' . h(mind_date_ja((string)$v['published_at'])) . ' 公開・全体 ' . number_format($r['len']) . '字・' . (int)$r['chapters'] . '章</p>';
        if ($r['notes'] !== '') { echo '<h3>変わったところ</h3><p class="n">' . h($r['notes']) . '</p>'; }
        if ($r['first']) { echo '<p class="n" style="margin:0">最初に公開した版です。</p>'; }
        else {
            if ($r['add']) { echo '<h3>足した章</h3><ul class="c">' . implode('', array_map(fn($t) => '<li>' . h($t) . '</li>', $r['add'])) . '</ul>'; }
            if ($r['chg']) { echo '<h3>直した章（前の版からの字数の増減）</h3><ul class="c">' . implode('', array_map(fn($t) => '<li>' . h($t) . '</li>', $r['chg'])) . '</ul>'; }
            if (!$r['add'] && !$r['chg'] && $r['notes'] === '') { echo '<p class="n" style="margin:0">本文の変化はありません（表示や体裁の直し）。</p>'; }
        }
        echo '</li>';
    }
    echo '</ol>';
    echo '<p style="margin:18px 0"><a class="btn" href="' . h(mind_url($slug)) . '">本の紹介ページへ</a></p></div>';
    mind_foot();
}

function h2t(string $s): string
{
    return str_replace(["\r", "\n"], ' ', $s);
}

/* ------------------------------------------------------------------
 * 応援（何口でも・何回でも）と応援証明書
 * ------------------------------------------------------------------ */

/** 「完全版の価格 99,000円（税込）。あなたは下書き 0.1版のときに、1口 3,000円で応援しました」の1行（完全版の価格が決まっている本だけ） */
function mind_full_price_line(array $p, string $who = 'あなた'): string
{
    $full = (int)(MIND_FULL_PRICES[(string)$p['book_slug']] ?? 0);
    if ($full <= 0) { return ''; }
    $qty = max(1, (int)$p['qty']);
    $unit = intdiv((int)$p['amount'], $qty);
    return '完全版の価格 ' . number_format($full) . '円（税込）。' . $who . 'は' . $p['version_label'] . 'のときに、1口 ' . number_format($unit) . '円で'
        . ($qty > 1 ? $qty . '口' : '') . '応援しました。';
}
function mind_reader_purchases(int $readerId): array
{
    $st = mind_db()->prepare('SELECT * FROM purchases WHERE reader_id=? ORDER BY id');
    $st->execute([$readerId]);
    return $st->fetchAll();
}
/** 応援者の番号: その本で、はじめて応援した順（1人に1つ。何口・何回応援しても変わらない） */
function mind_supporter_no(int $readerId): string
{
    $st = mind_db()->prepare('SELECT book_slug, MIN(id) AS f FROM purchases WHERE reader_id=?');
    $st->execute([$readerId]);
    $x = $st->fetch();
    if (!$x || $x['f'] === null) { return ''; }
    $st = mind_db()->prepare('SELECT COUNT(*) FROM (SELECT reader_id, MIN(id) AS f FROM purchases WHERE book_slug=? GROUP BY reader_id) WHERE f <= CAST(? AS INTEGER)');
    $st->execute([$x['book_slug'], (int)$x['f']]);
    return 'No.' . sprintf('%04d', (int)$st->fetchColumn());
}
function mind_date_ja(string $dt): string
{
    $t = strtotime($dt);
    return $t ? date('Y年n月j日', $t) : $dt;
}
function mind_cert_by_token(string $tok): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $tok)) { return null; }
    $st = mind_db()->prepare('SELECT * FROM purchases WHERE cert_token=?');
    $st->execute([$tok]);
    return $st->fetch() ?: null;
}
/** 証明書に載せること（その応援の時点のもの。あとで口数が増えても、この証明書は変わらない） */
function mind_cert_info(array $p): array
{
    $b = mind_book((string)$p['book_slug']);
    $st = mind_db()->prepare('SELECT COALESCE(SUM(qty),0) FROM purchases WHERE reader_id=? AND id <= CAST(? AS INTEGER)');
    $st->execute([(int)$p['reader_id'], (int)$p['id']]);
    return [
        'title' => (string)($b['title'] ?? ''),
        'name' => (string)$p['cert_name'],
        'label' => (string)$p['version_label'],
        'date' => mind_date_ja((string)$p['created_at']),
        'qty' => (int)$p['qty'],
        'total' => (int)$st->fetchColumn(),
        'no' => mind_supporter_no((int)$p['reader_id']),
        'cert_no' => 'MC-' . sprintf('%06d', (int)$p['id']),
    ];
}
/** /mind/cert/<証明書の番号（32桁）> */
function mind_page_cert(string $tok, ?int $no = null): void
{
    $p = mind_cert_by_token($tok);
    if (!$p) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'この証明書は見つかりません。'); return; }
    if ($cs = mind_purchase_copies((int)$p['id'])) { mind_page_own($p, $cs, $no); return; }   // 番号の付いた購入（inc/edition.php）
    if ($no !== null) { mind_nocache(); mind_deny(404, 'ページが見つかりません', 'この証明書は見つかりません。'); return; }
    $i = mind_cert_info($p);
    $u = mind_abs('cert/' . $tok);
    $ttl = '『' . $i['title'] . '』応援証明書（応援者 ' . $i['no'] . '）';
    $desc = $i['name'] . ' 様は、『' . $i['title'] . '』を' . $i['label'] . 'のときに' . $i['qty'] . '口応援しました。';
    $share = '【' . MIND_NAME . '】『' . $i['title'] . '』を' . $i['label'] . 'のときに応援しました（応援者 ' . $i['no'] . '・' . $i['qty'] . '口）';
    header('Cache-Control: public, max-age=300');
    mind_head($ttl . '｜' . MIND_NAME, ['noindex' => true, 'desc' => $desc, 'canonical' => $u, 'image' => $u . '.png']);
    echo '<div class="wrap" style="max-width:860px"><p class="src" style="margin:0"><a href="' . h(mind_url((string)$p['book_slug'])) . '">' . h($i['title']) . '</a> ＞ 応援証明書</p>'
        . '<h1>応援証明書</h1>'
        . '<div class="panel" style="padding:10px"><img src="' . h($u . '.png') . '" width="1200" height="630" alt="' . h($desc) . '" style="display:block;width:100%;height:auto;border-radius:6px"></div>'
        . '<div class="panel"><p style="margin:0 0 6px">' . h($i['name']) . ' 様は、『' . h($i['title']) . '』を、<b>' . h($i['label']) . '</b>のときに応援しました。</p>'
        . (($fl = mind_full_price_line($p, $i['name'] . ' 様')) !== '' ? '<p style="margin:0 0 8px;padding:8px 12px;background:#fdf6e7;border-left:4px solid #a8791f;border-radius:6px;font-weight:700">' . h($fl) . '</p>' : '')
        . '<p style="margin:0" class="src">応援した日 ' . h($i['date']) . '・' . $i['qty'] . '口（この時点の合計 ' . $i['total'] . '口）・応援者 ' . h($i['no']) . '・証明書番号 ' . h($i['cert_no']) . '</p></div>'
        . '<div class="panel"><p style="margin:0 0 10px;font-weight:800">共有する</p>'
        . '<p style="margin:0;display:flex;gap:10px;flex-wrap:wrap">'
        . '<a class="btn" target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($share) . '&amp;url=' . rawurlencode($u) . '">X で共有</a>'
        . '<button class="btn gray" type="button" id="mdcopy" data-t="' . h($share . "\n" . $u) . '">文とリンクをコピー</button></p></div>'
        . '<p class="src">この証明書は、' . h(MIND_NAME) . '（' . h(MIND_PUBLISHER) . '）が、応援の記録から出しています。</p></div>'
        . '<script>(function(){var b=document.getElementById(\'mdcopy\');if(!b)return;b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});})();</script>';
    mind_foot();
}
function mind_cert_font(bool $bold): string
{
    return __DIR__ . '/fonts/NotoSansJP-' . ($bold ? 'Bold' : 'Regular') . '.otf';
}
/** 幅に収まるまで字を小さくして書く。書いた幅を返す */
function mind_cert_text($im, string $t, int $size, int $x, int $y, $color, bool $bold, int $maxW = 0, string $align = 'left', int $minSize = 14): int
{
    $f = mind_cert_font($bold);
    while (true) {
        $bb = imagettfbbox($size, 0, $f, $t);
        $w = $bb[2] - $bb[0];
        if ($maxW <= 0 || $w <= $maxW || $size <= $minSize) { break; }
        $size--;
    }
    if ($align === 'center') { $x -= intdiv($w, 2); } elseif ($align === 'right') { $x -= $w; }
    imagettftext($im, $size, 0, $x, $y, $color, $f, $t);
    return $w;
}
/** 1200×630（OGP と同じ大きさ）の PNG */
function mind_cert_png(array $p): string
{
    $i = mind_cert_info($p);
    $W = 1200; $H = 630;
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true);
    $c = fn(string $hex) => imagecolorallocate($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
    $bg = $c('fbfaf5'); $green = $c('0f7a6c'); $navy = $c('13233a'); $gray = $c('5b6b77'); $gold = $c('a8791f'); $pale = $c('e9f4f1'); $line = $c('cfe3de');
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
    mind_cert_text($im, '応援証明書', 50, 60, 160, $navy, true);
    mind_cert_text($im, '『' . $i['title'] . '』', 32, 60, 224, $navy, true, 740);
    mind_cert_text($im, $i['name'] . ' 様', 42, 60, 310, $navy, true, 720, 'left', 22);
    mind_cert_text($im, 'この本を書き上げるための応援を、ありがとうございます。', 22, 60, 356, $gray, false, 720);
    $y = 424;
    foreach ([['応援した版', $i['label']], ['応援した日', $i['date']], ['口数', $i['qty'] . '口（この時点の合計 ' . $i['total'] . '口）']] as [$k, $v]) {
        mind_cert_text($im, $k, 21, 60, $y, $green, true);
        mind_cert_text($im, $v, 24, 210, $y, $navy, false, 560);
        $y += 46;
    }
    $bx = 840; $by = 250; $bw = 300; $bh = 250;
    imagefilledrectangle($im, $bx, $by, $bx + $bw, $by + $bh, $pale);
    imagesetthickness($im, 3);
    imagerectangle($im, $bx, $by, $bx + $bw, $by + $bh, $green);
    mind_cert_text($im, '応援者', 26, $bx + intdiv($bw, 2), $by + 62, $green, true, 0, 'center');
    mind_cert_text($im, $i['no'], 56, $bx + intdiv($bw, 2), $by + 150, $gold, true, $bw - 30, 'center');
    mind_cert_text($im, $i['label'], 20, $bx + intdiv($bw, 2), $by + 208, $navy, false, $bw - 30, 'center');
    mind_cert_text($im, '証明書番号 ' . $i['cert_no'], 16, 60, $H - 52, $gray, false);
    mind_cert_text($im, MIND_PUBLISHER . '　' . preg_replace('#^https?://#', '', MIND_SITE) . MIND_BASE . '/', 16, $W - 60, $H - 52, $gray, false, 0, 'right');
    ob_start(); imagepng($im, null, 6); $bin = (string)ob_get_clean();
    imagedestroy($im);
    return $bin;
}
/** /mind/cert/<番号>.png（一度作ったら data/certs/ に取っておく。中身はその応援の時点で決まっていて変わらない） */
function mind_page_cert_png(string $tok, ?int $no = null): void
{
    $p = mind_cert_by_token($tok);
    if (!$p) { mind_nocache(); http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'not found'; return; }
    $cs = mind_purchase_copies((int)$p['id']);
    $c = null;
    foreach ($cs as $x) { if ($no === null || (int)$x['no'] === $no) { $c = $x; break; } }
    if (!$c && $no !== null) { mind_nocache(); http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'not found'; return; }
    $dir = MIND_DATA . '/certs';
    $file = $dir . '/' . $tok . ($c ? '-own-' . (int)$c['no'] : '') . '.png';   // 番号の付いた証明書は、前の応援証明書の画像と名前を分ける
    if (is_file($file)) {
        $bin = (string)file_get_contents($file);
    } else {
        if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
        $bin = $c ? mind_own_png($p, $c) : mind_cert_png($p);
        if (@file_put_contents($file . '.tmp', $bin) !== false) { @rename($file . '.tmp', $file); }
    }
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
}

/** /mind/buy/<slug>/done?session_id=… */
function mind_page_done(string $slug): void
{
    mind_nocache();
    $b = mind_book($slug);
    if (!$b) { mind_deny(404, 'ページが見つかりません', 'この本は見つかりません。'); return; }
    $res = mind_purchase_from_session($slug, (string)($_GET['session_id'] ?? ''));
    if (!$res['ok'] || !$res['reader']) {
        mind_deny(402, 'お支払いを確かめています', $res['msg'] !== '' ? $res['msg'] : 'お支払いを確かめられませんでした。',
            '<p style="margin:10px 0 0" class="src">ご不明な点は ' . h(MIND_MAIL_FROM) . ' までお問い合わせください。</p>');
        return;
    }
    $r = $res['reader'];
    mind_remember($slug, (string)$r['token']);
    $url = mind_reader_url($r);
    mind_head('ご購入ありがとうございます｜' . MIND_NAME, ['noindex' => true]);
    echo '<div class="wrap" style="max-width:760px"><h1>ご購入ありがとうございます</h1>'
        . '<div class="panel"><p style="margin:0 0 8px">『' . h($b['title']) . '』を、下のリンクからいつでもお読みいただけます。<b>完全版（1.0版）が出たあとも、そのあとの改訂版も、このリンクでずっと読めます。</b></p>'
        . '<p style="margin:0 0 12px"><a class="btn" href="' . h($url) . '">いま読む</a></p>'
        . '<p style="margin:0 0 4px" class="src">ずっと読めるリンク（' . (MIND_DEMO ? '見本のため、メールは送っていません' : '同じものをメールでもお送りしました') . '）</p>'
        . '<p style="margin:0;padding:8px 10px;background:#f1f5f8;border-radius:8px;font-size:13.5px;overflow-wrap:anywhere;word-break:break-all"><a href="' . h($url) . '">' . h($url) . '</a></p>'
        . '<p class="src" style="margin:10px 0 0">読む権利の番号: ' . h(mind_reader_no($r)) . '。画面と印刷には、お名前・会社名が透かしで入ります。社外への共有はご遠慮ください。</p></div>';
    echo '<h2>電子書籍のアプリで読む</h2>' . mind_epub_panel_html($r, mind_latest($slug));
    echo '<h2>AI と一緒に読む</h2>' . str_replace('class="panel mhub-ai"', 'class="panel"', mind_mcp_panel_html($r));
    if (($rp = mind_ref_panel_html($b, mind_latest($slug), $r)) !== '') { echo '<h2>この本を紹介する</h2>' . $rp; }
    $st = mind_db()->prepare('SELECT * FROM purchases WHERE session_id=?');
    $st->execute([(string)($_GET['session_id'] ?? '')]);
    if ($p = $st->fetch()) {
        $cu = mind_url('cert/' . $p['cert_token']);
        echo '<h2>' . mind_cert_word() . '</h2><div class="panel"><p style="margin:0 0 10px">' . h($p['version_label']) . 'のときに、' . (int)$p['qty'] . '口応援していただきました。あなたの番号は <b>' . h(mind_purchase_tag($p)) . '</b> です。</p>'
            . (($fl = mind_full_price_line($p)) !== '' ? '<p style="margin:0 0 10px;font-weight:700">' . h($fl) . '</p>' : '')
            . '<a href="' . h($cu) . '"><img src="' . h($cu . '.png') . '" alt="' . mind_cert_word() . '" style="display:block;width:100%;height:auto;border-radius:8px;border:1px solid #d9e2e8"></a>'
            . '<p style="margin:12px 0 0"><a class="btn" href="' . h($cu) . '">' . mind_cert_word() . 'を開く・共有する</a></p></div>';
    }
    echo '</div>';
    mind_foot();
}

require_once __DIR__ . '/edition.php'; // 限定◯冊とデジタル所有証明書
require_once __DIR__ . '/mcp.php';   // 購入した人の AI の入口（/mind/mcp/<鍵>）
require_once __DIR__ . '/agent.php'; // AI が本を選んで買う入口（/mind/mcp・/mind/x402/<slug>）
require_once __DIR__ . '/review.php';   // 購入した人の評価（星とレビュー）
require_once __DIR__ . '/help.php';     // ご利用案内（/mind/help）
require_once __DIR__ . '/demo.php';
require_once __DIR__ . '/referral.php'; // 紹介（売れたら本を1冊・/mind/gift/<鍵>）     // 見本（デモ）の決済の見本（MIND_DEMO のときだけ使う）
require_once __DIR__ . '/giftcard.php'; // ギフト券（/mind/giftcard）
require_once __DIR__ . '/ondemand.php'; // Kurage Mind On Demand（作って欲しい本の依頼とお礼・/mind/ondemand・2026-12-30）
require_once __DIR__ . '/category.php';   // 電子書籍の分類のページ（/mind/category/<slug>・2027-01-02）
require_once __DIR__ . '/series.php';   // シリーズの本を業種から探す一覧（/mind/<series.json の slug>・2026-12-26）
require_once __DIR__ . '/press.php';    // 出版社（レーベル）の紹介（/mind/<press.json の slug>・MIND_IMPRINT が空なら出さない）
require_once __DIR__ . '/epub.php';     // 購入した人の電子書籍のファイル（/mind/epub/<slug>）
