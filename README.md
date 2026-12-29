# Kurage Mind-Store（kmind）

**電子書籍の制作を、ファンに応援してもらうシステムです。**
書いている途中の本を「下書きの版」から公開し、読者に応援（購入）してもらいながら、同じ場所で完全版まで書き進めます。
クラウドファンディングやメンバーシップのように、制作の途中そのものを読者と分け合い、作者がさらに書き進められるようにする仕組みです。

- 見本（デモ）: https://proto.exbridge.jp/kmind/ （見本の決済で、お金は動きません。管理画面のパスワードは `demo`）
- 実際の運用: X-Direct Kurage Mind https://www.exdirect.net/mind/
- 導入のご相談: Kurage App Store https://kappstore.exbridge.jp/

## できること

**作者・運営する側**

- 本を版ごとに置く（下書き 0.1版 → 0.2版 → … → 完全版 1.0版）。版ごとの違いが「制作ノート」として残る
- 応援（購入）を Stripe Checkout で受ける。口数を選べ、何回でも応援できる
- 先行応援価格: 本ごとに「この価格で売る本数」を決めると、「先行応援価格・残り◯本」と出し、売り切れたらその価格では受けない（1口を1本と数える。管理画面か道具の `price_limit`。0 は上限なし）
- ギフト券を売る（`/giftcard`）: 金額を選んでカードで払うと16字のコードがメールで届く。贈られた人は本の購入の画面でコードを入れて使い、残高は使い切るまでコードに残る。足りない分はカードで払える。有効期限は発行の日から6か月（`MIND_GC_MONTHS`。6か月を超えると資金決済法の前払式支払手段の対象になるので、変える前に確かめる）。管理画面に発行の一覧と未使用の残高の合計が出る
- 作って欲しい本の依頼を受ける（On Demand・`/ondemand`）: 読者が「こんな本を読みたい」を送り、運営する側が管理画面で採用・見送りを決める。採用して出した本に依頼を結び付ける（公開した本の slug を入れる）と、その本が売れるたびに、1口の税別価格の50%（`MIND_OD_PERCENT`）が依頼した人のページ（`/ondemand/me/<鍵>`）に積まれる。依頼した本人が買った分も数える。受け取りはギフト券ならいつでも、銀行振込は残高が5,000円以上（`MIND_OD_BANK_MIN`）になってから（振込は管理画面で「払った」を押して記録する）。紹介パートナーの紹介リンクから売れた分は、紹介した人と依頼した人で25%ずつ（`MIND_OD_REF_PERCENT`）。返金した購入は管理画面で「数えない」にできる。依頼した人のページには、本を広めるための紹介文（#PR 入り）が出る
- 招待（お試し）のリンクを一人ずつ出す。招待で読めるのは下書きの版だけ。取り消し・期限も付けられる
- 版が上がったことを、購入した人にメールで知らせる（管理画面かコマンドから。変わったところを書いて渡すと、その人のリンク入りで1通ずつ送る。同じ版は同じ人に1回だけ。まず宛先と文面を見て、確かめてから送る）
- 管理画面で、読む人・購入・招待・評価（星とレビュー）を見て、評価は確認してから表に出す
- 本ごとのページに、目次・登録情報・評価・構造化データ（Book・Offer・AggregateRating）を出し、検索に載せる

**応援（購入）した読者**

- **ずっと読める**: 下書きの版から完全版、そのあとの改訂版まで、同じリンクで読める（サイト上で読む・透かし付き）
- **EPUB**: 電子書籍のファイルを落として、Kindle（Send to Kindle）・iPhone の「ブック」・Google Play ブックスなどで読める。奥付と各章の終わりに「◯◯様の閲覧用」の印が入る
- **AI と一緒に読む（MCP）**: その人専用の URL を ChatGPT や Claude にコネクタとして足すと、AI が目次を見て、節を読み、本の中を探し、版ごとの違いをたどれる。要約や対話は読者の AI がする（このシステムでは生成 AI を動かさない）。招待の人は、管理で印（mcp_ok）を付けたときだけ使える。本を選ぶ・紹介を読む・買う画面を出すまでの鍵の要らない入口 `/mind/mcp` もある
- **限定◯冊とデジタル所有証明書**: 電子書籍を本ごとに限定の冊数（既定 100・`MIND_EDITION`）まで売る。1冊ごとに番号（No.001〜）を付け、番号・応援したときの版・日付を記した画像の証明書を出す。売り切れたらその本の販売は終わる。`MIND_EDITION` を 0 にすると上限なし（証明書は「応援証明書」になる）
- **星とレビュー**: 読んだ感想を書ける

## 動く環境

- PHP 8.1 以上（`pdo_sqlite`・`mbstring`・`gd`（WebP・FreeType）・`dom`）。データベースは SQLite のファイル1つ
- Apache（`.htaccess` の mod_rewrite）。レンタルサーバーで動きます
- Stripe のアカウント（購入を受けるとき）。webhook は使いません

## 置き方

1. `mind/` をサーバーの公開フォルダに置く（`/mind/` 以外に置くときは `.htaccess` の `RewriteBase` と設定の `MIND_BASE` を合わせる）
2. `mind/config.php.example` を `mind/config.php` にコピーして値を入れる（Git に入れない）
3. `mind/data/` を PHP が書けるようにする（SQLite と本の中身が入る。外からは読めない）
4. 本を置く: `scripts/put_version.py --src <index.html と images/ のあるフォルダ> --book <slug> --version 0.1 --label "下書き 0.1版" --title "…" --price 3000 --data mind/data --site https://…`
5. 招待を作る: `scripts/invite.py`
6. 版を上げたら知らせる: `scripts/notify_version.py --book <slug> --notes-file <変わったところを書いたファイル> --api https://…/mind` で宛先と文面を見て、よければ `--go` を付けて送る（`--who all` で、下書きの版のあいだは招待の人にも）

### 設定（`mind/config.php`）

| 定数 | 中身 |
|---|---|
| `MIND_SITE`・`MIND_BASE` | 公開の場所（例 `https://example.jp` と `/mind`） |
| `MIND_NAME` | サイトの名前（既定は X-Direct Kurage Mind） |
| `MIND_KANA` | 名前の読み。検索でカナ・かなでも見つかるように、題名・フッター・構造化データ・llms.txt に入れる（既定の名前のときだけ「クラゲ マインド」） |
| `MIND_ADMIN_HASH` | 管理画面のパスワードの `password_hash()` |
| `MIND_API_TOKEN` | 道具（invite.py・put_version.py・notify_version.py）から使う合言葉（24字以上） |
| `MIND_STRIPE_SECRET` | Stripe の秘密鍵 |
| `MIND_MAIL_FROM`・`MIND_MAIL_BCC`・`MIND_SMTP` | 購入メールの差出人・控え・SMTP（`['host' => 'ssl://smtp.example.jp:465', 'user' => …, 'pass' => …]`。無ければ PHP の mail()） |
| `MIND_PUBLISHER`・`MIND_PUBLISHER_URL`・`MIND_OPERATOR` | 発行・運営する会社の名前（証明書・EPUB・メールの署名に出る） |
| `MIND_LEGAL_URL` | 特定商取引法に基づく表記のページ |
| `MIND_LOGO`・`MIND_LOGO_ALT`・`MIND_MASCOT`・`MIND_FAVICON` | ヘッダーのロゴ・キャラクター・ファビコン |
| `MIND_NAV`・`MIND_RELATED` | ヘッダーの案内・関連のリンク（`[['名前','URL'], …]`） |
| `MIND_FOOTER_HTML`・`MIND_AUTHOR_HTML` | フッター・著者紹介の HTML（`''` で著者紹介を出さない） |
| `MIND_MCP_DAY_CALLS`・`MIND_MCP_DAY_CHARS`・`MIND_MCP_SECTION_MAX` | AI の入口の上限。直前の24時間に呼べる回数（既定400）・渡す字数（既定40万字）と、1回に渡す字数（既定16,000字） |
| `MIND_GC_ON`・`MIND_GC_AMOUNTS`・`MIND_GC_MIN`・`MIND_GC_MAX`・`MIND_GC_MONTHS` | ギフト券。出すか（既定 true）・選べる金額（既定 3,300・6,600・11,000円）・自由な金額の下限と上限・有効期限の月数（既定 6） |
| `MIND_OD_ON`・`MIND_OD_NAME`・`MIND_OD_CATCH`・`MIND_OD_PERCENT`・`MIND_OD_REF_PERCENT`・`MIND_OD_BANK_MIN`・`MIND_OD_EXAMPLE_PRICE`・`MIND_OD_SAMPLES` | 作って欲しい本の依頼（On Demand）。出すか（既定 true）・名前・コピー・お礼の率（既定 50）・紹介パートナーから売れたときの紹介した人の率（既定 25）・銀行振込の下限（既定 5,000円）・説明に出す例の価格・声にこたえて作った本の例として出す slug |
| `MIND_DEMO` | 見本（デモ）にする。決済は見本の画面になり、メールは送らない |

## 開発

- `tests/e2e.py` … 手元の写し・偽の Stripe・php -S で、招待・購入・EPUB・MCP・評価まで通しの試験（`MIND_SHOTS=0` で画面の写真を撮らない）
- `tests/ondemand_test.php` … 依頼・採用・お礼の計算・受け取りの試験（`php tests/ondemand_test.php <空のフォルダ>`）
- `scripts/build_demo.py` → `tests/demo_test.py` → `scripts/deploy_demo.sh` … 見本を組んで、試して、置く
- `scripts/deploy.py` … `mind/` のプログラムを本番へ（`--go` のときだけ。`config.php` と `data/` は上書きしない）

## ライセンス

MIT（`LICENSE`）。証明書の画像に使う Noto Sans JP は SIL Open Font License（`mind/inc/fonts/OFL.txt`）。

開発・販売: 株式会社エクスブリッジ（https://exbridge.jp/）
