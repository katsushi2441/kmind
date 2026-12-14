<?php
/**
 * X-Direct Kurage Mind — 購入した人の評価（星とレビュー）。
 *
 *   - 書けるのは、購入した人（readers.kind=purchase）だけ。1人1冊に1件で、書き直せる。
 *   - 書いた評価・書き直した評価は「確認待ち」で入り、管理画面で公開したものだけ本の紹介ページに出る
 *     （kvcart の商品の評価と同じ考え方）。
 *   - 紹介ページは、公開した評価が1件以上あるときだけ「購入した方の評価」と、構造化データ Book の
 *     aggregateRating・review を出す。0件なら何も出さない。
 *   - 出すのは表示名（ニックネーム。空なら「応援者 No.◯◯◯◯」）・星・題・本文・日付だけ。お名前・会社・メールは出さない。
 *   - 読むページには script を置かない決まりなので、星はラジオボタンで選ぶ。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_REVIEW_BODY_MIN = 10;
const MIND_REVIEW_BODY_MAX = 2000;
const MIND_REVIEW_TITLE_MAX = 60;
const MIND_REVIEW_NICK_MAX = 30;

function mind_review_tables(): void
{
    static $done = false;
    if ($done) { return; }
    mind_db()->exec("CREATE TABLE IF NOT EXISTS reviews (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      reader_id INTEGER NOT NULL,
      book_slug TEXT NOT NULL,
      rating INTEGER NOT NULL,
      title TEXT NOT NULL DEFAULT '',
      body TEXT NOT NULL,
      nickname TEXT NOT NULL DEFAULT '',
      version_label TEXT NOT NULL DEFAULT '',
      status TEXT NOT NULL DEFAULT 'pending',
      created_at TEXT NOT NULL,
      updated_at TEXT NOT NULL,
      UNIQUE(reader_id, book_slug)
    );
    CREATE INDEX IF NOT EXISTS ix_reviews_book ON reviews(book_slug, status);");
    $done = true;
}
function mind_review_of(array $r): ?array
{
    mind_review_tables();
    $st = mind_db()->prepare('SELECT * FROM reviews WHERE reader_id=? AND book_slug=?');
    $st->execute([(int)$r['id'], (string)$r['book_slug']]);
    return $st->fetch() ?: null;
}
function mind_reviews_approved(string $slug): array
{
    mind_review_tables();
    $st = mind_db()->prepare("SELECT * FROM reviews WHERE book_slug=? AND status='approved' ORDER BY updated_at DESC, id DESC");
    $st->execute([$slug]);
    return $st->fetchAll();
}
function mind_review_summary(string $slug): array
{
    $rs = mind_reviews_approved($slug);
    $n = count($rs);
    $avg = $n ? round(array_sum(array_map(fn($x) => (int)$x['rating'], $rs)) / $n, 1) : 0.0;
    return ['n' => $n, 'avg' => $avg, 'rows' => $rs];
}
function mind_stars(float $n): string
{
    $k = (int)round($n);
    return str_repeat('★', $k) . str_repeat('☆', 5 - $k);
}
function mind_review_name(array $rv): string
{
    $n = trim((string)$rv['nickname']);
    return $n !== '' ? $n : '応援者 ' . mind_supporter_no((int)$rv['reader_id']);
}

/** 読むページのハブに出す欄（購入した人だけ）。script なし */
function mind_review_form_html(array $b, array $v, array $r): string
{
    if ($r['kind'] !== 'purchase' || (int)$r['revoked'] === 1) { return ''; }
    $rv = mind_review_of($r);
    $cur = $rv ? (int)$rv['rating'] : 0;
    $state = '';
    if ($rv) {
        $state = $rv['status'] === 'approved' ? '<p class="note" style="margin:0 0 10px">いま、本の紹介ページに載っています。書き直すと、確認するまでのあいだ載らなくなります。</p>'
            : ($rv['status'] === 'hidden' ? '<p class="note" style="margin:0 0 10px">この評価は、紹介ページに載せていません。</p>'
            : '<p class="note" style="margin:0 0 10px">受け付けました。確認してから、本の紹介ページに載せます。</p>');
    }
    $stars = '';
    for ($i = 5; $i >= 1; $i--) {
        $stars .= '<label style="display:inline-flex;align-items:center;gap:4px;margin:0 12px 6px 0;font-weight:700;cursor:pointer">'
            . '<input type="radio" name="rating" value="' . $i . '" required' . ($cur === $i ? ' checked' : '') . '>'
            . '<span style="color:#e0a100;font-size:18px;letter-spacing:1px">' . mind_stars($i) . '</span></label>';
    }
    $inp = 'width:100%;padding:10px 12px;font-size:16px;border:2px solid #cfdae4;border-radius:9px;background:#fff;font-family:inherit';
    return '<h2 id="mreview">この本を評価する</h2><div class="panel">'
        . '<p style="margin:0 0 10px">応援してくださった方だけが書けます。ほかの方が買うかどうか決めるときの参考になります。紹介ページに出るのは、表示名・星・題・本文・日付だけです（お名前・会社名・メールは出ません）。</p>'
        . $state
        . '<form method="post" action="' . h(mind_url('review/' . $b['slug'])) . '">'
        . '<input type="hidden" name="k" value="' . h((string)$r['token']) . '">'
        . '<p style="margin:0 0 4px;font-weight:700">星（5がいちばん高い）</p><div>' . $stars . '</div>'
        . '<p style="margin:8px 0 4px;font-weight:700">題（' . MIND_REVIEW_TITLE_MAX . '字まで・なくてもかまいません）</p>'
        . '<input type="text" name="title" maxlength="' . MIND_REVIEW_TITLE_MAX . '" value="' . h($rv['title'] ?? '') . '" style="' . $inp . '">'
        . '<p style="margin:10px 0 4px;font-weight:700">本文（' . MIND_REVIEW_BODY_MIN . '〜' . MIND_REVIEW_BODY_MAX . '字）</p>'
        . '<textarea name="body" required minlength="' . MIND_REVIEW_BODY_MIN . '" maxlength="' . MIND_REVIEW_BODY_MAX . '" rows="6" style="' . $inp . '">' . h($rv['body'] ?? '') . '</textarea>'
        . '<p style="margin:10px 0 4px;font-weight:700">表示名（' . MIND_REVIEW_NICK_MAX . '字まで・空なら「応援者 ' . h(mind_supporter_no((int)$r['id'])) . '」）</p>'
        . '<input type="text" name="nickname" maxlength="' . MIND_REVIEW_NICK_MAX . '" value="' . h($rv['nickname'] ?? '') . '" style="' . $inp . '">'
        . '<p style="margin:12px 0 0"><button class="btn" type="submit">' . ($rv ? '書き直して送る' : '評価を送る') . '</button></p>'
        . '<p class="src" style="margin:8px 0 0">いま読んでいる版（' . h($v['label']) . '）への評価として記録します。</p>'
        . '</form></div>';
}

/** POST /mind/review/<slug> */
function mind_page_review_post(string $slug): void
{
    mind_nocache();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); mind_deny(405, '評価', 'この画面は直接開けません。'); return; }
    $b = mind_book($slug);
    $tok = (string)($_POST['k'] ?? '');
    $r = $b && preg_match(MIND_TOKEN_RE, $tok) ? mind_reader_by_token($slug, $tok) : null;
    $v = $b ? mind_latest($slug) : null;
    if (!$r || $r['kind'] !== 'purchase' || !mind_access($r, $v)['ok']) {
        mind_deny(403, '評価', '評価を書けるのは、この本を購入（応援）した方だけです。');
        return;
    }
    $rating = (int)($_POST['rating'] ?? 0);
    $title = trim(preg_replace('/\s+/u', ' ', (string)($_POST['title'] ?? '')) ?? '');
    $body = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['body'] ?? '')));
    $nick = trim(preg_replace('/\s+/u', ' ', (string)($_POST['nickname'] ?? '')) ?? '');
    $bad = '';
    if ($rating < 1 || $rating > 5) { $bad = '星を1〜5から選んでください。'; }
    elseif (mb_strlen($body) < MIND_REVIEW_BODY_MIN || mb_strlen($body) > MIND_REVIEW_BODY_MAX) { $bad = '本文は' . MIND_REVIEW_BODY_MIN . '〜' . MIND_REVIEW_BODY_MAX . '字で書いてください。'; }
    elseif (mb_strlen($title) > MIND_REVIEW_TITLE_MAX) { $bad = '題は' . MIND_REVIEW_TITLE_MAX . '字までです。'; }
    elseif (mb_strlen($nick) > MIND_REVIEW_NICK_MAX) { $bad = '表示名は' . MIND_REVIEW_NICK_MAX . '字までです。'; }
    if ($bad !== '') {
        mind_deny(400, '評価', $bad, '<p style="margin:12px 0 0"><a href="' . h(mind_reader_url($r)) . '#mreview">読むページに戻る</a>（ブラウザの「戻る」なら、書いた文が残ります）</p>');
        return;
    }
    mind_review_tables();
    $now = mind_now();
    $old = mind_review_of($r);
    mind_db()->prepare("INSERT INTO reviews (reader_id,book_slug,rating,title,body,nickname,version_label,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,'pending',?,?)
        ON CONFLICT(reader_id,book_slug) DO UPDATE SET rating=excluded.rating,title=excluded.title,body=excluded.body,nickname=excluded.nickname,
        version_label=excluded.version_label,status='pending',updated_at=excluded.updated_at")
        ->execute([(int)$r['id'], $slug, $rating, $title, $body, $nick, (string)$v['label'], $now, $now]);
    // 管理する人へ知らせる（確認して公開するため）
    mind_send_mail(MIND_MAIL_FROM, '【評価の確認待ち】『' . $b['title'] . '』' . mind_stars($rating) . ($old ? '（書き直し）' : ''),
        "評価が届きました。管理画面で確かめて、公開するか決めてください。\n\n"
        . "本: " . $b['title'] . "（" . $v['label'] . "）\n読者: " . mind_reader_no($r) . " " . mind_reader_who($r) . "\n表示名: " . ($nick !== '' ? $nick : '（空）') . "\n"
        . "星: " . mind_stars($rating) . "\n題: " . $title . "\n\n" . $body . "\n\n管理画面: " . mind_abs('admin') . "#reviews\n",
        MIND_NAME, MIND_MAIL_FROM);
    header('Location: ' . mind_reader_url($r) . '#mreview', true, 303);
}

/** 本の紹介ページの「購入した方の評価」。公開した評価が無ければ空 */
function mind_review_list_html(string $slug): string
{
    $s = mind_review_summary($slug);
    if ($s['n'] === 0) { return ''; }
    $o = '<h2 id="reviews">購入した方の評価</h2><div class="panel">'
        . '<p style="margin:0 0 10px"><span style="color:#e0a100;font-size:22px;letter-spacing:2px">' . mind_stars($s['avg']) . '</span>'
        . ' <b style="font-size:18px">' . h(number_format($s['avg'], 1)) . '</b><span class="src">（5点満点・' . $s['n'] . '件）</span></p>';
    foreach ($s['rows'] as $rv) {
        $o .= '<div style="border-top:1px solid #edf1f4;padding:12px 0 4px">'
            . '<p style="margin:0"><span style="color:#e0a100;letter-spacing:1px">' . mind_stars((int)$rv['rating']) . '</span>'
            . ((string)$rv['title'] !== '' ? ' <b>' . h($rv['title']) . '</b>' : '') . '</p>'
            . '<p class="src" style="margin:2px 0 6px">' . h(mind_review_name($rv)) . '・' . h(mind_date_ja((string)$rv['updated_at']))
            . ((string)$rv['version_label'] !== '' ? '・' . h($rv['version_label']) . 'を読んで' : '') . '・購入した方</p>'
            . '<p style="margin:0;white-space:pre-wrap">' . h($rv['body']) . '</p></div>';
    }
    return $o . '</div>';
}
/** 構造化データ Book に足す aggregateRating と review。0件なら空 */
function mind_review_jsonld(string $slug): array
{
    $s = mind_review_summary($slug);
    if ($s['n'] === 0) { return []; }
    $rv = [];
    foreach (array_slice($s['rows'], 0, 10) as $x) {
        $one = ['@type' => 'Review', 'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (int)$x['rating'], 'bestRating' => 5, 'worstRating' => 1],
                'author' => ['@type' => 'Person', 'name' => mind_review_name($x)], 'datePublished' => substr((string)$x['updated_at'], 0, 10),
                'reviewBody' => (string)$x['body']];
        if ((string)$x['title'] !== '') { $one['name'] = (string)$x['title']; }
        $rv[] = $one;
    }
    return ['aggregateRating' => ['@type' => 'AggregateRating', 'ratingValue' => number_format($s['avg'], 1, '.', ''), 'reviewCount' => $s['n'], 'bestRating' => 5, 'worstRating' => 1],
            'review' => $rv];
}
