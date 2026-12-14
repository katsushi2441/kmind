#!/usr/bin/env bash
# Kurage Mind-Store の見本（デモ）を https://proto.exbridge.jp/kmind/ に置く。先に scripts/build_demo.py で outputs/demo/kmind/ を組む。
# 訪問者の DB（data/visitors/）は手元に無いので触らない。heteml は短時間に接続を重ねると遮断されるので、1回の接続でまとめて送る。
set -euo pipefail
cd "$(dirname "$0")/.."
set -a; . /home/kojima/work/aixec/.env; set +a
src=outputs/demo/kmind
[[ -f $src/config.php && -f $src/data/seed.sqlite ]] || { echo "先に scripts/build_demo.py" >&2; exit 1; }
for f in $(find $src -name '*.php'); do php -l "$f" >/dev/null; done
grep -q "__DEMO_HASH__" $src/config.php && { echo "config.php のハッシュが入っていない" >&2; exit 1; }
remote="/web/proto_exbridge_jp/kmind"
args=()
while IFS= read -r f; do
  rel="${f#$src/}"
  args+=(-T "$f" "ftp://${FTP_HOST}${remote}/${rel}")
done < <(find $src -type f | sort)
curl --fail --silent --show-error --ftp-create-dirs --user "${FTP_USER}:${FTP_PASS}" "${args[@]}"
echo "置いた: $(( ${#args[@]} / 3 )) ファイル → https://proto.exbridge.jp/kmind/"
