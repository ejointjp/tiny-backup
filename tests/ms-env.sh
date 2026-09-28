# 検証用の一時的なマルチサイト（verify.shから読み込む）
#
# wpdockerのコンテナ内の/tmp/tnbutest-msに、サブディレクトリ型のネットワークを作る。
# wordpressユーザーにはDBを作る権限がないため、開発サイトと同じDBに別の接頭辞（tnbutestms_）でテーブルを作る。
# 前提: 読み込む側でCONTAINER・WP_PATH・TESTS_DIR・FAILとWP()を定義しておく

MS_PATH=/tmp/tnbutest-ms
MS_URL=http://tnbutest-ms.localhost
MS_SUB_URL=$MS_URL/sub/

WPMS() {
  docker exec "$CONTAINER" php /tmp/wp.phar --allow-root --path="$MS_PATH" "$@"
}

# 一時的なマルチサイトのテーブルとファイルを消す（前回の検証が途中で止まった残りも）
ms_teardown() {
  WP eval-file "$TESTS_DIR/ms-drop-tables.php" >/dev/null
  docker exec "$CONTAINER" rm -rf "$MS_PATH"
}

# 一時的なマルチサイトを作る。メインサイトとサブサイト（/sub/）に、スーパー管理者（tnbutestsuper）、
# サブサイトの管理者（tnbutestsubadmin）、メインサイトのスーパー管理者でない管理者（tnbutestmainadmin）を置き、
# プラグインをネットワーク有効化する。マルチサイトのユーザー名は英小文字と数字だけ
ms_setup() {
  ms_teardown
  docker exec "$CONTAINER" sh -c "mkdir -p '$MS_PATH/wp-content/uploads' \
    && cp -R '$WP_PATH/wp-admin' '$WP_PATH/wp-includes' '$MS_PATH/' \
    && cp $WP_PATH/*.php '$MS_PATH/' \
    && rm -f '$MS_PATH/wp-config.php' '$MS_PATH/wp-config-docker.php' '$MS_PATH/wp-config-sample.php' \
    && cp '$TESTS_DIR/ms-wp-config.php' '$MS_PATH/wp-config.php'" \
  && WPMS core multisite-install --url="$MS_URL" --title=tnbutest --admin_user=tnbutestsuper --admin_email=super@tnbutest.invalid --skip-email >/dev/null \
  && WPMS --url="$MS_URL" site create --slug=sub --title=tnbutest-sub >/dev/null \
  && WPMS --url="$MS_SUB_URL" user create tnbutestsubadmin subadmin@tnbutest.invalid --role=administrator >/dev/null \
  && WPMS --url="$MS_URL" user create tnbutestmainadmin mainadmin@tnbutest.invalid --role=administrator >/dev/null \
  && WPMS --url="$MS_URL" plugin activate tiny-backup --network >/dev/null
}

# 検証ケースを一時的なマルチサイトで実行する。引数: ケースファイル名、サイトのURL
run_case_ms() {
  local case=$1 url=$2
  echo "== $case ($url)"
  if ! WPMS --url="$url" eval-file "$TESTS_DIR/$case"; then
    FAIL=$((FAIL+1))
  fi
}
