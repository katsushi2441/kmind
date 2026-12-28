<?php
/**
 * X-Direct Kurage Mind — ご利用案内（/mind/help）。検索に出すページ。
 * 応援（購入）のしくみ・証明書・AI と一緒に読む（MCP）・評価・よくある質問。
 */
if (!defined('MIND_BOOT')) { http_response_code(404); exit; }

const MIND_HELP_CSS = '.hp-hero{background:linear-gradient(135deg,#eaf7f5 0%,#eef4fb 100%);border:1px solid #d3e6e3;border-radius:16px;padding:22px 22px 18px;margin:12px 0 18px}'
    . '.hp-hero h1{margin:0 0 8px;font-size:28px}.hp-hero .lead{margin:0 0 6px;font-size:16.5px;line-height:1.9}'
    . '.hp-k{display:inline-block;margin:0 0 6px;font-size:12.5px;font-weight:800;letter-spacing:.06em;color:#0a8f85}'
    . '.hp-3{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr));gap:14px;margin:14px 0}'
    . '.hp-card{background:#fff;border:1px solid #e3eaef;border-radius:14px;padding:16px 18px}.hp-card .ic{font-size:28px;line-height:1}'
    . '.hp-card h3{margin:6px 0 6px;font-size:17px}.hp-card p{margin:0;font-size:15px}'
    . '.hp-steps{counter-reset:s;display:grid;gap:10px;margin:12px 0}'
    . '.hp-step{position:relative;background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:14px 16px 14px 62px}'
    . '.hp-step:before{counter-increment:s;content:counter(s);position:absolute;left:16px;top:14px;width:32px;height:32px;border-radius:50%;background:#0a9a8f;color:#fff;font-weight:900;display:flex;align-items:center;justify-content:center}'
    . '.hp-step h3{margin:0 0 4px;font-size:16.5px}.hp-step p{margin:0;font-size:15px}'
    . '.hp-ai{background:#0f2a3a;color:#fff;border-radius:16px;padding:20px 22px;margin:14px 0}.hp-ai h3{margin:0 0 8px;font-size:18px;color:#fff}.hp-ai p{margin:0 0 10px}'
    . '.hp-ai .q{display:flex;flex-wrap:wrap;gap:8px;margin:6px 0 4px}.hp-ai .q span{background:#18425a;border:1px solid #2b5d78;border-radius:999px;padding:6px 12px;font-size:14px}'
    . '.hp-tools{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin:10px 0}'
    . '.hp-tools div{background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:12px 14px;font-size:14.5px}.hp-tools b{display:block;margin:0 0 2px;color:#0f7a6c}'
    . '.hp-faq details{background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:0 16px;margin:8px 0}'
    . '.hp-faq summary{cursor:pointer;font-weight:800;padding:12px 0;list-style-position:outside}.hp-faq details p{margin:0 0 12px}'
    . '.hp-books{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px}'
    . '.hp-book{display:flex;gap:12px;background:#fff;border:1px solid #e3eaef;border-radius:12px;padding:12px;text-decoration:none;color:#12202f}'
    . '.hp-book img{width:72px;height:auto;border-radius:4px;box-shadow:0 4px 12px rgba(11,60,120,.18);flex:0 0 auto;align-self:flex-start}.hp-book b{display:block}'
    . '@media (max-width:640px){.hp-hero h1{font-size:23px}.hp-hero{padding:18px 16px 14px}.hp-step{padding-left:56px}}';

function mind_help_faq(): array
{
    $ed = mind_edition();
    return array_merge([
    ['お金はどのように払いますか？', 'Stripe の決済画面で払います。カードの番号などは Stripe が預かり、当社には届きません。'],
    ['1口はいくらですか？何口でも買えますか？', '本ごとに決まっています（1口の価格は、本の紹介ページに税込で出ています）。1回に1〜100口、何回でも応援できます。読むリンクは同じメールアドレスなら1つのままで、応援のたびに' . mind_cert_word() . 'が増えます。'],
    ], $ed > 0 ? [
    ['限定' . $ed . '冊とは何ですか？', 'どの本も、電子書籍を売るのは' . $ed . '冊までです。1口が1冊で、支払いが済んだ順に No.001 から番号が付きます。' . $ed . '冊が売れたら、その本の電子書籍の販売は終わります。あとから冊数を増やすことはありません。版が上がっても、番号は変わりません。'],
    ['紙の本や、招待・紹介で読んでいる本も数えますか？', '数えません。限定' . $ed . '冊に数えるのは、購入された電子書籍だけです。紙の本、招待で読む下書き、紹介のお礼でお贈りする本、著者からお贈りする本には、番号も証明書も付きません。'],
    ['デジタル所有証明書を持っていると、何の権利がありますか？', mind_edition_note() . '本は、ご購入の方が、版が上がったあともずっと読めます。'],
    ] : [], [
    ['応援価格は、あとで上がりますか？', 'はい。完成度が上がって本の価値が上がれば、応援価格も、完成版の販売価格も上げていきます。先行応援価格は先着の本数かぎりで、その本数を超えると価格が上がります。早く応援した方ほど、いまの価格で、完全版も改訂版も追加の料金なしで最後まで読めます。'],
    ['下書きの版を買ったら、完全版は別に買うのですか？', 'いいえ。購入した方は、完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで同じリンクで読めます。'],
    ['Kindle などの読書アプリで読めますか？', 'はい。購入した方は、電子書籍のファイル（EPUB）をダウンロードできます。Kindle は Amazon の「Send to Kindle」で送ると読めます。iPhone の「ブック」や Google Play ブックスでも読めます。'],
    ['招待と購入は何が違いますか？', '招待は、書いている途中の下書きの版を、お試しで読むためのものです。招待を受け付けている本だけで申し込めます（受け付けていない本は、購入した方だけが読めます）。完全版が出ると、招待のリンクでは読めなくなります。購入（応援）した方は、ずっと読めて、EPUB のダウンロード、AI と一緒に読む入口、評価を書く欄も使えます。'],
    ['AI と一緒に読むには、何が要りますか？', 'MCP（AI が外のサービスを使うための共通のつなぎ方）のコネクタを足せる AI が要ります。ChatGPT や Claude などです。プランや設定によっては、カスタムのコネクタを足せないことがあります。'],
    ['AI 用の URL を、ほかの人に渡してもいいですか？', 'いいえ。購入した方お一人のための URL です。AI に渡す本文には、お名前が入ります。'],
    ['返品・返金はできますか？', 'デジタルの中身のため、購入後の返品はできません。くわしくは特定商取引法に基づく表示をご覧ください。'],
    ['紹介すると何がもらえますか？', '購入した方の読むページに、その方専用の紹介リンクが出ます。そのリンクから誰かが本を購入すると、売れた本の価格以下の本から、好きな1冊をお贈りします（1冊売れたら1冊・お金はお渡ししません）。ご自分で購入した分は数えません。紹介の投稿には「#PR」を付けてください。'],
    ['評価は誰でも書けますか？', '購入（応援）した方だけが書けます。届いた評価は、確かめてから本の紹介ページに載せます。'],
    ]);
}

/** /mind/help */
function mind_page_help(): void
{
    $canon = mind_abs('help');
    $ed = mind_edition();
    $title = 'ご利用案内｜電子書籍の制作を応援し、AI と一緒に読む｜' . MIND_NAME;
    // 2026-12-16 ユーザー指示「ご利用案内にも同じ考え方を入れて」（トップの「考え方」・説明文・FAQ・llms.txt と同じ中身）
    $desc = MIND_NAME . ' は、著者とファンの思いと力で、価値ある本を生み出す場所です。書いている途中の電子書籍を、クラウドファンディングのように応援価格で何口でも何回でも購入して制作を応援でき、完全版も改訂版もずっと読めます。ChatGPT や Claude に MCP でつないで、AI に解説してもらいながら読めます。';
    $faqLd = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]], mind_help_faq())];
    $books = mind_books(true);
    // OGP はサイト全体のもの（mind/ogp.png）。以前は1冊目の本の OGP を借りていた（2026-12-15）
    mind_head($title, ['desc' => $desc, 'canonical' => $canon, 'jsonld' => ['@context' => 'https://schema.org', '@graph' => [
        mind_org_ld(), mind_site_ld(), $faqLd, mind_crumb_ld([[MIND_NAME, mind_abs('')], ['ご利用案内', $canon]])]]]);
    echo '<style>' . MIND_HELP_CSS . '</style><div class="wrap" style="max-width:1000px">';
    echo '<p class="src" style="margin:0"><a href="' . h(mind_url('')) . '">' . h(MIND_NAME) . '</a> ＞ ご利用案内</p>';

    // ---- はじめに
    $shareT = '【' . MIND_NAME . '】ご利用案内' . "\n" . '著者とファンの思いと力で、価値ある本を生み出す場所。下書きの版から応援価格で何口でも何回でも応援でき、AI と一緒に読める。';
    echo '<section class="hp-hero"><span class="hp-k">ご利用案内</span><h1>電子書籍の制作を、ファンが応援する場所</h1>'
        . '<div class="mshare"><a target="_blank" rel="noopener" href="https://x.com/intent/post?text=' . rawurlencode($shareT) . '&amp;url=' . rawurlencode($canon) . '">X で共有</a>'
        . '<button type="button" class="mdcopy" data-t="' . h($shareT . "\n" . $canon) . '">紹介文とリンクをコピー</button></div>'
        . '<p class="lead">' . h(MIND_NAME) . ' は、著者とファンの思いと力で、価値ある本を生み出す場所です。作者が書いている途中の電子書籍を、下書きの版から公開し、読者（ファン）に応援してもらいます。</p>'
        . '<p class="lead">本のコンセプトと下書きを見て「この著者を応援したい」「完成版をもっと良いものにしてほしい」と思った方が、クラウドファンディングのように、応援価格で購入して本づくりを支えます。著者はその応援を力に書き進め、読者の声を受けて版を重ねていきます。</p>'
        . '<p class="lead">応援は、本を購入することです。購入したお金が、作者の制作を支えます。応援した方は、完全版が出たあともずっと読めて、お使いの AI（ChatGPT や Claude など）に本を読ませ、解説してもらいながら理解を深められます。</p></section>';

    // ---- 3つのこと
    echo '<h2>' . h(MIND_NAME) . ' のしくみ</h2><div class="hp-3">'
        . '<div class="hp-card"><div class="ic">📖</div><h3>書いている途中から読める</h3><p>本は「下書き 0.1版」のように版を重ね、同じ場所で完全版（1.0版）へ育っていきます。どの版で何が足されたかも残ります。制作の過程そのものが、読みものになります。</p></div>'
        . '<div class="hp-card"><div class="ic">🤝</div><h3>購入して、作者を応援できる</h3><p>1口から、何口でも、何回でも応援できます。応援のたびに、いつ・どの版で・何口応援したかを記した「' . mind_cert_word() . '」をお出しします。早くから支えた方の証しになります。</p></div>'
        . ($ed > 0 ? '<div class="hp-card"><div class="ic">🔢</div><h3>どの本も、限定' . $ed . '冊</h3><p>電子書籍は、1冊の本につき' . $ed . '冊までです。1口が1冊で、1冊ごとに番号が付きます。売り切れたら、その本の電子書籍の販売は終わります。</p></div>' : '')
        . '<div class="hp-card"><div class="ic">✍️</div><h3>作者が、さらに書き進められる</h3><p>応援のお金が、作者の次の制作を支えます。読者は、作品が育っていく過程に立ち会い、その証しを持てます。</p></div>'
        . '<div class="hp-card"><div class="ic">📈</div><h3>完成度とともに、価値も上がる</h3><p>完成度が上がって本の価値が上がれば、応援価格も、完成版の販売価格も上げていきます。先行応援価格は先着の本数かぎり。早く応援した方ほど、いまの価格で最後まで読めます。</p></div>'
        . '</div>';
    $b0 = $books[0] ?? null;
    if ($b0) { echo mind_benefits_html($b0, mind_latest((string)$b0['slug'])); }

    // ---- 応援の流れ
    echo '<h2>応援（購入）の流れ</h2><div class="hp-steps">'
        . '<div class="hp-step"><h3>本の紹介ページを見る</h3><p>表紙・副題・目次・いまの版を確かめます。招待を受け付けている本は、下書きの版のうち、招待を申し込むとお試しで読めます（お一人ずつの読むリンクをメールでお送りします）。</p></div>'
        . '<div class="hp-step"><h3>「応援して購入する」を押す</h3><p>お名前・メールアドレスと口数（1〜100口）を入れ、Stripe の決済画面で払います。証明書に載せる名前は、ニックネームにもできます。</p></div>'
        . '<div class="hp-step"><h3>読むリンクと' . mind_cert_word() . 'が届く</h3><p>購入のあとの画面とメールで、あなた専用の読むリンクと、' . mind_cert_word() . 'の URL をお知らせします。証明書は X などで共有できる画像です（会社名・メールは載りません）。</p></div>'
        . '<div class="hp-step"><h3>完全版になっても、ずっと読める</h3><p>版が上がると、同じリンクで新しい版が開きます。完全版（1.0版）が出たあとも、そのあとの改訂版も、追加の料金なしで読めます。画面と印刷には、お名前の透かしが入ります。</p></div>'
        . '</div>';

    // ---- 証明書
    echo '<h2 id="cert">' . mind_cert_word() . '</h2><div class="panel">'
        . '<p style="margin:0 0 8px">' . ($ed > 0 ? '購入した電子書籍1冊ごとに、1枚ずつお出しする画像の証明書です。' : '応援（購入）のたびに、1枚ずつお出しする画像の証明書です。') . '購入のあとの画面とメールで、証明書の URL をお知らせします。購入ページの「これまでの応援」からも、いつでも開けます。</p>'
        . '<div class="hp-tools" style="margin:6px 0 8px">'
        . ($ed > 0
            ? '<div><b>載ること</b>書名・番号（No.001／' . $ed . ' など）・応援したときの版・応援した日・お名前（ニックネームにもできます）</div>'
            . '<div><b>番号</b>その本の電子書籍が、何冊目に売れたかの番号です。まとめて購入した方には、冊数分の番号が付きます。一度付いた番号は変わりません。</div>'
            : '<div><b>載ること</b>書名・応援したときの版・応援した日・口数と、その時点の合計口数・応援者の番号・お名前（ニックネームにもできます）</div>'
        . '<div><b>応援者の番号</b>その本を初めて応援した順の番号です（No.0001 から）。何回応援しても、番号は変わりません。</div>')
        . '<div><b>共有できる</b>X で共有するボタンがあります。下書きの版のころから応援していたことの証しになります。</div>'
        . '</div>'
        . '<p class="src" style="margin:0">証明書は、その URL を知っている人が見られます。会社名とメールアドレスは載りません。' . ($ed > 0 ? h(mind_edition_note()) : '') . '</p></div>';

    // ---- 読書アプリで読む
    echo '<h2 id="epub">電子書籍のアプリで読む（EPUB）</h2><div class="panel">'
        . '<p style="margin:0 0 8px">購入した方の読むページの下と、購入のあとの画面に「EPUB をダウンロード」のボタンが出ます。EPUB は電子書籍のふつうの形式で、いつもお使いの読書アプリで読めます。奥付と各章の終わりに、お名前が入ります。</p>'
        . '<div class="hp-tools" style="margin:6px 0 8px">'
        . '<div><b>Kindle</b>Amazon の「Send to Kindle」でファイルを送ると、Kindle のアプリと端末で読めます。</div>'
        . '<div><b>iPhone・iPad</b>ダウンロードしたファイルを開いて、「ブック」で開きます。</div>'
        . '<div><b>Android</b>Google Play ブックスにファイルを追加します。</div>'
        . '</div>'
        . '<p class="src" style="margin:0">ファイルは、ダウンロードしたときの版です。新しい版が出たら、読むページからダウンロードし直してください（サイトで読むページと AI の入口は、いつも最新の版です）。ファイルはお一人のためのものです。共有しないでください。</p></div>';

    // ---- AI と一緒に読む
    echo '<h2 id="ai">AI と一緒に読む（MCP）</h2>'
        . '<div class="hp-ai"><h3>長い本を、AI に解説してもらいながら読む</h3>'
        . '<p>購入した方の読むページの下と、購入のあとの画面に、あなた専用の「AI 用の URL」が出ます。お使いの AI に、この URL をコネクタ（MCP サーバー）として一度足しておくと、そのあとは話しかけるだけで、AI が本の中を探して読み、答えてくれます。PDF を探して AI に渡す手間はありません。</p>'
        . '<p style="margin:0 0 2px;font-weight:800">たとえば、こんなふうに聞けます</p><div class="q">'
        . '<span>この本の全体を5行で教えて</span><span>第6章を、例を挙げて説明して</span><span>うちは社員10人の会社。何から始めればいい？</span>'
        . '<span>「MCP」が出てくるところを探して</span><span>下書きの版から、どこが書き足された？</span></div></div>'
        . '<p>AI は、本の中の5つの道具を使って読みます。答えは、読んだ本文にもとづいて返すように AI に伝えてあります。</p>'
        . '<div class="hp-tools">'
        . '<div><b>本の情報</b>書名・副題・著者・いまの版・これまでの版</div>'
        . '<div><b>目次</b>章と節の一覧と、それぞれの字数</div>'
        . '<div><b>章・節を読む</b>聞かれたことに当たる章・節の本文</div>'
        . '<div><b>本の中を探す</b>言葉で探して、当たった節と前後の文</div>'
        . '<div><b>版ごとの変化</b>どの版で、どの節を足した・直したか（制作ノート）</div>'
        . '</div>'
        . '<div class="panel"><p style="margin:0 0 6px;font-weight:800">AI への足し方</p>'
        . '<p style="margin:0 0 6px">ChatGPT は「設定」の「コネクタ（アプリ）」から、Claude は「設定」の「コネクタ」から、カスタムのコネクタとして AI 用の URL を足します。認証は「なし」で足せます。</p>'
        . '<p class="src" style="margin:0">画面の名前は、アプリの版で変わることがあります。プランや設定によっては、カスタムのコネクタを足せないことがあります。AI 用の URL はお一人のためのものです。ほかの人に渡さないでください。使いすぎを防ぐため、1日に使える回数と字数に上限があります。</p></div>';

    // ---- 評価
    echo '<h2>星とレビューで評価する</h2><div class="panel">'
        . '<p style="margin:0 0 6px">購入した方は、読むページの下にある「この本を評価する」から、星（1〜5）とレビューを書けます。1冊に1件で、あとから書き直せます。</p>'
        . '<p style="margin:0">届いた評価は、確かめてから本の紹介ページの「購入した方の評価」に載せます。載るのは表示名（ニックネーム）・星・題・本文・日付だけで、お名前・会社名・メールは載りません。</p></div>';

    echo mind_gc_help_html();

    // ---- 本
    if ($books) {
        echo '<h2>応援できる本</h2><div class="hp-books">';
        foreach ($books as $b) {
            $v = mind_latest($b['slug']);
            $cv = mind_public_file($b['slug'], 'cover.jpg') ? mind_url('pub/' . $b['slug'] . '/cover.jpg') : '';
            echo '<a class="hp-book" href="' . h(mind_url($b['slug'])) . '">' . ($cv !== '' ? '<img src="' . h($cv) . '" width="960" height="1536" loading="lazy" alt="『' . h($b['title']) . '』の表紙">' : '')
                . '<span><b>' . h($b['title']) . '</b>' . ((string)($b['subtitle'] ?? '') !== '' ? '<span class="src">' . h($b['subtitle']) . '</span><br>' : '')
                . ($v ? '<span class="ver" style="margin-top:4px">' . h($v['label']) . '</span>' : '') . '</span></a>';
        }
        echo '</div>';
    }

    // ---- よくある質問
    echo '<h2>よくある質問</h2><div class="hp-faq">';
    foreach (mind_help_faq() as [$q, $a]) { echo '<details><summary>' . h($q) . '</summary><p>' . h($a) . '</p></details>'; }
    echo '</div>';
    echo '<p class="src" style="margin:16px 0 0">ご不明な点は ' . h(MIND_MAIL_FROM) . ' まで。<a href="' . h(MIND_LEGAL_URL) . '">特定商取引法に基づく表示</a></p>';
    echo '</div>';
    echo '<script>(function(){document.querySelectorAll(\'.mdcopy\').forEach(function(b){if(b.dataset.on)return;b.dataset.on=1;b.addEventListener(\'click\',function(){navigator.clipboard.writeText(b.getAttribute(\'data-t\')).then(function(){b.textContent=\'コピーしました\';});});});})();</script>';
    mind_foot();
}
