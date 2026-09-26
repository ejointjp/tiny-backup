#!/bin/bash
# Tiny Backup の動作検証（wpdocker 上で実測する）
#
# 使い方:
#   tests/verify.sh
#
# 前提:
#   - wpdocker のコンテナ（wpdocker-wordpress-1）が起動していて、http://localhost:8080 で開ける
#   - このプラグインがコンテナ内で有効化されている
#   - ホストに wp（WP-CLI）と curl がある
#
# 既定の保存先（uploads/tiny-backup-datas）にダミーファイルを作って消す。
# 検証用のファイルは DB 名の位置に tnbutest を使い、本物のバックアップと区別する。

set -u

CONTAINER=wpdocker-wordpress-1
WP_PATH=/var/www/html
TESTS_DIR=$WP_PATH/wp-content/plugins/tiny-backup/tests
BACKUP_DIR=$WP_PATH/wp-content/uploads/tiny-backup-datas
SITE_URL=http://localhost:8080
BACKUP_URL=$SITE_URL/wp-content/uploads/tiny-backup-datas

FAIL=0

WP() {
  docker exec "$CONTAINER" php /tmp/wp.phar --allow-root --path="$WP_PATH" "$@"
}

# wp-cli の phar をコンテナへ配置する（無ければ）
ensure_wp() {
  if ! docker exec "$CONTAINER" test -f /tmp/wp.phar; then
    local wp_bin
    wp_bin=$(command -v wp) || { echo "wp-cli がホストに無い"; exit 1; }
    docker cp "$(realpath "$wp_bin")" "$CONTAINER":/tmp/wp.phar
  fi
}

# 検証ケース（PHP）を wp eval-file で実行する。
# 引数: ケースファイル名 [--require で先に読むファイル名...]
# --require のファイルは WordPress より前に読まれるので、定数の定義に使える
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

# 引数: ラベル 期待する HTTP ステータス URL
check_http() {
  local label=$1 expect=$2 url=$3 actual mark
  actual=$(curl -s -o /dev/null -w '%{http_code}' "$url")
  if [ "$expect" = "$actual" ]; then mark="OK "; else mark="NG "; FAIL=$((FAIL+1)); fi
  printf '%s %-50s expect=%s got=%s\n' "$mark" "$label" "$expect" "$actual"
}

ensure_wp

echo "=== 保存先の解決 ==="
run_case backup-dir-default.php
run_case backup-dir-custom.php require-custom-dir.php
run_case backup-dir-relative.php require-relative-dir.php

echo
if [ "$FAIL" -eq 0 ]; then echo "ALL OK"; else echo "FAILED: $FAIL"; exit 1; fi
