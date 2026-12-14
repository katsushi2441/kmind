<?php
/**
 * Kurage Mind-Store の見本（デモ）https://proto.exbridge.jp/kmind/ の設定。scripts/build_demo.py が mind/config.php として置く。
 *
 *   - MIND_DEMO: Stripe を呼ばず「見本の決済画面」・メールを送らない（読むリンクは画面に出す）。
 *   - 訪問者ごとに別の DB（data/visitors/<16桁>.sqlite・はじめは data/seed.sqlite の写し）。2日たったら消す。
 *     クッキーの無い最初の1回と巡回ロボットは、みんなで使う data/visitors/common.sqlite を読む。
 *   - 管理画面のパスワードは demo（見本なので公開している。データは訪問者ごと）。道具の入口（/kmind/admin/api）は閉じる。
 */
declare(strict_types=1);

define('MIND_SITE', 'https://proto.exbridge.jp');
define('MIND_BASE', '/kmind');
define('MIND_NAME', 'Kurage Mind-Store');
define('MIND_DEMO', true);
define('MIND_DEMO_NOTE', 'これは <b>Kurage Mind-Store</b> の見本（デモ）です。<b>お金は動きません</b>・メールは送りません。データはあなた専用で、2日で消えます。'
    . '管理画面 <a href="/kmind/admin">/kmind/admin</a> のパスワードは <b>demo</b>');
define('MIND_ADMIN_HASH', '__DEMO_HASH__');   // build_demo.py が password_hash('demo') に差し替える
define('MIND_API_TOKEN', '');
define('MIND_MAIL_FROM', 'info@exbridge.jp');
define('MIND_MAIL_BCC', '');
define('MIND_PUBLISHER', '株式会社エクスブリッジ');
define('MIND_PUBLISHER_URL', 'https://exbridge.jp/');
define('MIND_OPERATOR', 'Kurage Mind-Store 見本・株式会社エクスブリッジ');
define('MIND_LEGAL_URL', 'https://kurage.exbridge.jp/tokusho.php');
define('MIND_LOGO', '/kmind/assets/exbridge-logo.svg');
define('MIND_MASCOT', '/kmind/assets/kurage-mascot.webp');
define('MIND_FAVICON', '/kmind/assets/favicon.png');
define('MIND_NAV', [
    ['Kurage App Store', 'https://kappstore.exbridge.jp/'],
    ['GitHub（kmind）', 'https://github.com/katsushi2441/kmind'],
    ['実際の運用（X-Direct Kurage Mind）', 'https://www.exdirect.net/mind/'],
    ['ブログ', 'https://exbridge.jp/vibeblog/'],
]);
define('MIND_RELATED', []);
define('MIND_AUTHOR_HTML', '');
define('MIND_FOOTER_HTML', '<div class="mco"><b>Kurage Mind-Store</b> は、作品の制作をファンに応援してもらう仕組みです。開発・販売: '
    . '<b>株式会社エクスブリッジ</b>（愛知県名古屋市）　<a href="https://kappstore.exbridge.jp/#ref=kmind-demo">Kurage App Store</a>　'
    . '<a href="https://exbridge.jp/profile.html#ref=kmind-demo">会社概要</a>　<a href="https://exbridge.jp/contact.php#ref=kmind-demo">お問い合わせ</a></div>');

// ---- 訪問者ごとの DB ----
(static function (): void {
    $dir = __DIR__ . '/data/visitors';
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    $seed = __DIR__ . '/data/seed.sqlite';
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $bot = $ua === '' || preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|wget|python|headless/i', $ua);
    $id = (string)($_COOKIE['kmind_demo'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
        $id = '';
        if (!$bot) {
            $new = bin2hex(random_bytes(8));
            setcookie('kmind_demo', $new, ['expires' => time() + 2 * 86400, 'path' => '/kmind/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        }
    }
    // AI（MCP）や別の端末は Cookie を持たないので、URL の鍵（/mcp/<鍵>・?k=<読む鍵>）から、その鍵を持つ訪問者の DB を探す
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $mk = preg_match('#/mcp/([a-f0-9]{40})$#', $path, $mm) ? $mm[1] : '';
    $rk = preg_match('/^[a-f0-9]{40}$/', (string)($_GET['k'] ?? '')) ? (string)$_GET['k'] : '';
    if ($mk !== '' || $rk !== '') {
        $mine = $id !== '' ? $dir . '/' . $id . '.sqlite' : '';
        $found = '';
        foreach (glob($dir . '/*.sqlite') ?: [] as $f) {
            try {
                $pdo = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $cols = array_column($pdo->query('PRAGMA table_info(readers)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                if ($mk !== '' && in_array('mcp_key', $cols, true)) { $st = $pdo->prepare('SELECT 1 FROM readers WHERE mcp_key=?'); $st->execute([$mk]); }
                else { $st = $pdo->prepare('SELECT 1 FROM readers WHERE token=?'); $st->execute([$rk]); }
                if ($st->fetchColumn()) { $found = $f; if ($f === $mine) { break; } }
            } catch (Throwable $e) { continue; }
        }
        if ($found !== '') { define('MIND_DB', $found); return; }
    }
    $db = $dir . '/' . ($id !== '' ? $id : 'common') . '.sqlite';
    if (!is_file($db) && is_file($seed)) { @copy($seed, $db); }
    if ($id !== '') { @touch($db); }
    define('MIND_DB', $db);
    if (random_int(1, 50) === 1) {   // ときどき、2日たった訪問者の DB と証明書の画像を消す
        foreach (array_merge(glob($dir . '/*.sqlite') ?: [], glob(__DIR__ . '/data/certs/*.png') ?: []) as $f) {
            if (basename($f) !== 'common.sqlite' && filemtime($f) < time() - 2 * 86400) { @unlink($f); }
        }
    }
})();
