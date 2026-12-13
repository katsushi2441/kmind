# X-Direct Kurage Mind（kmind）

電子書籍の下書きを、招待された人は無料で（下書きの版だけ）、買った人は版が上がってもずっと、透かし付きでサイト上で読めるシステム。
公開の場所 https://www.exdirect.net/mind/ （heteml・kvcart と同じドキュメントルートの mind/）。

- `mind/` … 本番に置くもの（`index.php`・`inc/`・`.htaccess`）。`config.php`（人が作る・Git に入れない）と `data/`（SQLite と本の中身・Git に入れない）
- `scripts/put_version.py` … kbook-ai-kiban の outputs/index.html から本文と画像を取り出して版を置く（本番は `--ftp --go`）
- `scripts/invite.py` … 招待を作って URL を出す（メールは送らない）。`--local`／`--data`／`--api`
- `scripts/deploy.py` … mind/ のプログラムを本番へ（`--go` のときだけ。config.php と data/ は上書きしない）
- `tests/e2e.py` … 手元の写し（outputs/testroot）・偽の Stripe・php -S で通しの試験

見本: kvcart commit 529f28f（public/kv_ebook.php・scripts/ebook_put.py・tests/ebook_e2e.py）。
