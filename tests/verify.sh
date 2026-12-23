#!/bin/bash
# Tiny Backupの動作検証（wpdocker上で実測する）
#
# 使い方:
#   tests/verify.sh
#
# 前提:
#   - wpdockerのコンテナ（wpdocker-wordpress-1とwpdocker-mysql-1）が起動していて、http://localhost:8080で開ける
#   - このプラグインがコンテナ内で有効化されている
#   - ホストにwp（WP-CLI）とcurlがある
#
# 既定の保存先（uploads/tiny-backup-datas）にダミーファイルを作って消す。
# 検証用のファイルはDB名の位置にtnbutestを使い、本物のバックアップと区別する。

set -u

CONTAINER=wpdocker-wordpress-1
MYSQL_CONTAINER=wpdocker-mysql-1
WP_PATH=/var/www/html
TESTS_DIR=$WP_PATH/wp-content/plugins/tiny-backup/tests
BACKUP_DIR=$WP_PATH/wp-content/uploads/tiny-backup-datas
SITE_URL=http://localhost:8080
BACKUP_URL=$SITE_URL/wp-content/uploads/tiny-backup-datas
# WordPressのルートへ張るリンク。require-symlinked-content-dir.phpと同じパスにすること
LINKED_ROOT=/tmp/tnbutest-wproot
# UPLOADS定数で移すアップロード先と、そのリンク先（wp-contentの外）。require-uploads-const.phpと同じパスにすること
UPLOADS_LINK=$WP_PATH/tnbutest-uploads-link
UPLOADS_TARGET=/tmp/tnbutest-uploads-ext
# 値の往復の検証で書き出すSQL。db-values-lib.phpと同じパスにすること
VALUES_SQL=/tmp/tnbutest-values.sql

FAIL=0

WP() {
  docker exec "$CONTAINER" php /tmp/wp.phar --allow-root --path="$WP_PATH" "$@"
}

# wp-cliのpharをコンテナへ配置する（なければ）
ensure_wp() {
  if ! docker exec "$CONTAINER" test -f /tmp/wp.phar; then
    local wp_bin
    wp_bin=$(command -v wp) || { echo "wp-cliがホストにない"; exit 1; }
    docker cp "$(realpath "$wp_bin")" "$CONTAINER":/tmp/wp.phar
  fi
}

# 検証ケース（PHP）をwp eval-fileで実行する。
# 引数: ケースファイル名 [--requireで先に読むファイル名...]
# --requireのファイルはWordPressより前に読まれるので、定数の定義に使える
run_case() {
  local case=$1; shift
  local args=()
  local r
  for r in "$@"; do args+=("--require=$TESTS_DIR/$r"); done
  echo "== $case${*:+ (require: $*)}"
  if ! WP ${args[@]+"${args[@]}"} eval-file "$TESTS_DIR/$case"; then
    FAIL=$((FAIL+1))
  fi
}

# 検証ケースをwww-data（Webサーバーと同じユーザー）で実行する。
# rootは読み取り権限のないフォルダーも読めてしまうので、権限を扱う検証はこちらで行う。
# 名前付きパイプを読みに行って止まる不具合が戻っても検証全体が止まらないよう、300秒で打ち切る（NGに数える）
run_case_www() {
  local case=$1
  echo "== $case (www-data)"
  if ! docker exec -u www-data "$CONTAINER" timeout 300 php /tmp/wp.phar --path="$WP_PATH" eval-file "$TESTS_DIR/$case"; then
    FAIL=$((FAIL+1))
  fi
}

# 引数: ラベル、期待するHTTPステータス、URL
check_http() {
  local label=$1 expect=$2 url=$3 actual mark
  actual=$(curl -s -o /dev/null -w '%{http_code}' "$url")
  if [ "$expect" = "$actual" ]; then mark="OK "; else mark="NG "; FAIL=$((FAIL+1)); fi
  printf '%s %-50s expect=%s got=%s\n' "$mark" "$label" "$expect" "$actual"
}

# 値の往復の検証で書き出したSQLを、mysqlクライアントで取り込む。復元のときに使われる道具で確かめるため、PHPからは取り込まない。
# 文字コードもsql_modeも--binary-modeも指定しない（コンテナ内のクライアントの既定はlatin1、サーバーの既定はstrictモード）
import_values() {
  echo "== mysqlクライアントで取り込む"
  if docker exec "$CONTAINER" cat "$VALUES_SQL" | docker exec -i "$MYSQL_CONTAINER" sh -c \
    'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"'; then
    echo "OK  最後までエラーなく取り込める"
  else
    echo "NG  最後までエラーなく取り込める"
    FAIL=$((FAIL+1))
  fi
}

# 検証用の一時的なマルチサイト
# shellcheck source=tests/ms-env.sh
. "$(dirname "$0")/ms-env.sh"

ensure_wp

echo "=== 保存先の解決 ==="
run_case backup-dir-default.php
run_case backup-dir-custom.php require-custom-dir.php
run_case backup-dir-relative.php require-relative-dir.php
run_case backup-dir-same-as-default.php require-default-dir.php

echo
echo "=== ファイル名のトークン ==="
run_case filename-token.php
run_case manual-backup.php
run_case cron-generations.php

echo
echo "=== WP-CLIコマンド ==="
run_case cli.php

echo
echo "=== 保護ファイル ==="
run_case storage-protect.php
docker exec "$CONTAINER" sh -c "echo dummy > $BACKUP_DIR/tnbutest-http-check.zip"
check_http "ZIPへの直接アクセスは403" 403 "$BACKUP_URL/tnbutest-http-check.zip"
check_http "公開チェック用ファイルへの直接アクセスは403" 403 "$BACKUP_URL/tnbu-access-check.txt"
check_http "ディレクトリへの直接アクセスは403" 403 "$BACKUP_URL/"
docker exec "$CONTAINER" rm -f "$BACKUP_DIR/tnbutest-http-check.zip"

echo
echo "=== 既存ファイルの移行 ==="
run_case storage-migrate.php

echo
echo "=== 公開チェックと警告 ==="
run_case storage-access-check.php
run_case storage-custom-dir.php require-custom-dir.php
run_case storage-relative-dir.php require-relative-dir.php

echo
echo "=== uploadsフォルダーの一覧 ==="
run_case list-uploads.php
# WP_CONTENT_DIRをシンボリックリンクを含むパスにして、同じ検証をする
docker exec "$CONTAINER" ln -sfn "$WP_PATH" "$LINKED_ROOT"
run_case list-uploads.php require-symlinked-content-dir.php
docker exec "$CONTAINER" rm -f "$LINKED_ROOT"

echo
echo "=== 選択した項目の親子 ==="
run_case optimize-targets.php

echo
echo "=== ZIP内の名前 ==="
run_case zip-names.php
docker exec "$CONTAINER" ln -sfn "$WP_PATH" "$LINKED_ROOT"
run_case zip-names.php require-symlinked-content-dir.php
docker exec "$CONTAINER" rm -f "$LINKED_ROOT"

echo
echo "=== フォルダーの中のディレクトリへのリンク ==="
run_case dir-links.php
docker exec "$CONTAINER" ln -sfn "$WP_PATH" "$LINKED_ROOT"
run_case dir-links.php require-symlinked-content-dir.php
docker exec "$CONTAINER" rm -f "$LINKED_ROOT"
run_case_www dir-links-unreadable.php

echo
echo "=== バックアップ中に開けなくなったフォルダー ==="
run_case dir-open-fails.php

echo
echo "=== バックアップ中に消えたファイル ==="
run_case zip-vanished-files.php
run_case_www zip-vanished-before-add.php

echo
echo "=== アップロード先を変えたサイト ==="
# UPLOADS定数で移したアップロード先を、wp-contentの外へのシンボリックリンクにする
docker exec "$CONTAINER" sh -c "rm -rf '$UPLOADS_LINK' '$UPLOADS_TARGET' && mkdir -p '$UPLOADS_TARGET' && ln -s '$UPLOADS_TARGET' '$UPLOADS_LINK'"
run_case list-uploads.php require-uploads-const.php
run_case zip-names.php require-uploads-const.php
run_case dir-links.php require-uploads-const.php
run_case uploads-dir.php require-uploads-const.php
docker exec "$CONTAINER" rm -rf "$UPLOADS_LINK" "$UPLOADS_TARGET"

echo
echo "=== DBのダンプの対象 ==="
run_case db-table-prefix.php
run_case db-short-write.php

echo
echo "=== DBの値の往復（書き出す→取り込む→比べる） ==="
run_case db-values-dump.php
import_values
run_case db-values-check.php

echo
echo "=== 権限（単一サイト） ==="
run_case access-single.php

echo
echo "=== マルチサイト ==="
if ms_setup; then
  run_case_ms ms-access.php "$MS_URL"
  run_case_ms ms-access.php "$MS_SUB_URL"
  run_case_ms ms-db-backup.php "$MS_URL"
  run_case_ms ms-db-backup.php "$MS_SUB_URL"
  run_case_ms ms-cli.php "$MS_URL"
  run_case_ms ms-cli.php "$MS_SUB_URL"
  run_case_ms ms-cron.php "$MS_URL"
  run_case_ms ms-cron.php "$MS_SUB_URL"
  run_case_ms ms-dropbox-reset.php "$MS_URL"
  run_case_ms ms-dropbox-reset.php "$MS_SUB_URL"
else
  echo "NG 検証用のマルチサイトを作れない"
  FAIL=$((FAIL+1))
fi
ms_teardown

echo
if [ "$FAIL" -eq 0 ]; then echo "ALL OK"; else echo "FAILED: $FAIL"; exit 1; fi
