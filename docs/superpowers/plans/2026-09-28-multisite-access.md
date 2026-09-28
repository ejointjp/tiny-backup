# マルチサイトでのバックアップの権限とDBダンプの範囲 実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** マルチサイトでサブサイトの管理者がネットワーク全体のDBのダンプを取得できる問題を塞ぐ。

**Architecture:** 権限を`TNBU_Core::get_capability()`に集め、マルチサイトでは`manage_network_options`（スーパー管理者）を求める。
DBバックアップの実行可否を`TNBU_Core::is_db_backup_available()`に集め、マルチサイトではメインネットワークのメインサイトに限る。
ダンプは`$wpdb->base_prefix`で始まるテーブルだけにし、マルチサイトでは更新後に1回だけDropbox接続を解除する。

**Tech Stack:** PHP 7.4+、WordPress 6.0+、WP-CLI（wpdockerのコンテナ内の`/tmp/wp.phar`）、phpcs（WPCS、グローバル）

設計書: `docs/superpowers/specs/2026-09-28-multisite-access-design.md`

## Global Constraints

- コミットメッセージ・コードコメント・ドキュメントは日本語で書き、和欧のあいだに半角スペースを入れない（`Tiny Backupの`、`AJAXの3本`）。「無い」ではなく「ない」
- mainに直接コミットする。pushしない。コミットメッセージの末尾に`Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`を付ける
- 作業ツリーはほかのセッションと共有している。コミットは`git commit -m ... -- <paths>`で対象のパスを明示する。
  共有するファイル（`tests/verify.sh`・`readme.txt`・`languages/`）は、コミット前に`git diff <path>`で自分の変更だけかを確かめる。
  ほかのセッションの変更が混ざっていたら、コミットせずに止めてユーザーに知らせる
- 失敗する状態の検証ケースを`tests/verify.sh`に足さない（ほかのセッションが走らせる）。新しいケースは直接実行し、通ってから`verify.sh`に足す
- 変更したPHPは`php -l`を通す。phpcsはリポジトリ直下で`phpcs`（`.phpcs.xml.dist`、`tests/`は対象外）を実行し、0件にする
- 表示文字列を足したら、コミット前に`/wp-translate-ja`で`languages/`の.pot / .po / .moを更新する（wordpress.orgの訳は和欧のあいだに半角スペースを入れる）。未訳を残してコミットしない
- 新しい名前（ほかのタスクもこの名前を使う）
  - `TNBU_Core::get_capability(): string` — マルチサイトは`'manage_network_options'`、単一サイトは`'manage_options'`
  - `TNBU_Core::is_db_backup_available(): bool` — 単一サイトとメインネットワークのメインサイトでtrue
  - `TNBU_Core::get_db_backup_unavailable_message(): string`
  - `TNBU_Dropbox::MS_RESET_OPTION_KEY = 'tnbu_dropbox_ms_reset'`
  - `TNBU_Dropbox::maybe_reset_for_multisite(): void`
- 追加する文言（英語はこのとおりにする）
  - `Database backups include every site in the network, so they can be run only on the main site.`
  - `You do not have permission to manage backups. Log in as a super admin and try again.`
- 検証用の一時的なマルチサイト: コンテナ`wpdocker-wordpress-1`の`/tmp/tnbutest-ms`、URL`http://tnbutest-ms.localhost`（サブサイトは`/sub/`）、
  接頭辞`tnbutestms_`、ユーザー`tnbutestsuper`（スーパー管理者）・`tnbutestsubadmin`（サブサイトの管理者）・`tnbutestmainadmin`（メインサイトのスーパー管理者でない管理者）。
  マルチサイトのユーザー名は英小文字と数字だけ（ハイフン不可）

## 検証の実行方法（全タスク共通）

単一サイトのケースは、開発サイトで直接実行する。

```bash
docker exec wpdocker-wordpress-1 php /tmp/wp.phar --allow-root --path=/var/www/html eval-file /var/www/html/wp-content/plugins/tiny-backup/tests/<case>.php
```

マルチサイトのケースは、Task 2で作る`tests/ms-env.sh`をスクラッチの起動スクリプトから読み込んで実行する。
`verify.sh`に足す前の開発中はこちらを使う。起動スクリプト（スクラッチに置く。リポジトリには入れない）:

```bash
CONTAINER=wpdocker-wordpress-1
WP_PATH=/var/www/html
TESTS_DIR=$WP_PATH/wp-content/plugins/tiny-backup/tests
FAIL=0
WP() {
  docker exec "$CONTAINER" php /tmp/wp.phar --allow-root --path="$WP_PATH" "$@"
}
. /Users/fujisaki/Dev/wordpress-plugins/tiny-backup/tests/ms-env.sh
```

これを読み込んだシェルで`ms_setup`、`run_case_ms <case>.php "$MS_URL"`、`run_case_ms <case>.php "$MS_SUB_URL"`、`ms_teardown`を呼ぶ。
1回のBashツール呼び出しの中で、読み込みから`ms_teardown`までを続けて行う（シェルの関数は呼び出しをまたいで残らない）。

---

### Task 1: DBのダンプを接頭辞のテーブルだけにする

**Files:**
- Create: `tests/db-table-prefix.php`
- Modify: `includes/class-tnbu-database-backup.php`（`dump_database_with_php()`の`SHOW TABLES`）
- Modify: `tests/verify.sh`（最後の集計の前に節を足す）

**Interfaces:**
- Consumes: なし
- Produces: ダンプの対象が`$wpdb->base_prefix`で始まるテーブルだけになる（Task 3のマルチサイトの検証が前提にする）

- [ ] **Step 1: 失敗する検証ケースを書く**

`tests/db-table-prefix.php`:

```php
<?php
/**
 * DBのダンプの対象（テーブル接頭辞で始まるテーブルだけ）
 *
 * 同じDBにある接頭辞の違うテーブル（別のWordPressや他のアプリ）はダンプに入れない。
 * 入れると、そのデータを渡してしまううえ、ダンプはテーブルごとにDROP TABLE IF EXISTSを含むため、
 * 復元したときに同居するテーブルを古い内容で上書きしてしまう
 */
require_once __DIR__ . '/lib.php';

global $wpdb;
$other = 'tnbutest_other'; // 接頭辞の違うテーブル

$wpdb->query( "DROP TABLE IF EXISTS `{$other}`" ); // 前回の検証が途中で止まった残り
$wpdb->query( "CREATE TABLE `{$other}` ( id INT NOT NULL PRIMARY KEY, secret VARCHAR(32) NOT NULL )" );
$wpdb->query( "INSERT INTO `{$other}` VALUES ( 1, 'tnbutest-secret' )" );
tnbu_check( '前提: 接頭辞の違うテーブルが同じDBにある', $other === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $other ) ) );
tnbu_check( '前提: 検証用のテーブルは接頭辞で始まらない', 0 !== strpos( $other, $wpdb->base_prefix ) );

$result = TNBU_Database_Backup::perform_backup();
tnbu_check( 'DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );

$sql = '';
$zip = new ZipArchive();
if ( ! is_wp_error( $result ) && true === $zip->open( $result ) ) {
	$sql = (string) $zip->getFromIndex( 0 );
	$zip->close();
}
preg_match_all( '/^CREATE TABLE `([^`]+)`/m', $sql, $m );
$tables  = $m[1];
$foreign = array_values(
	array_filter(
		$tables,
		static function ( $table ) use ( $wpdb ) {
			return 0 !== strpos( $table, $wpdb->base_prefix );
		}
	)
);
tnbu_check( '接頭辞の付いたテーブルが入る', in_array( $wpdb->options, $tables, true ), implode( ', ', $tables ) );
tnbu_check( 'ダンプのテーブルはすべて接頭辞で始まる', array() === $foreign, implode( ', ', $foreign ) );
tnbu_check( '接頭辞の違うテーブルの中身は入らない', false === strpos( $sql, 'tnbutest-secret' ) );

// 後始末
if ( ! is_wp_error( $result ) ) {
	unlink( $result );
}
$wpdb->query( "DROP TABLE IF EXISTS `{$other}`" );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `docker exec wpdocker-wordpress-1 php /tmp/wp.phar --allow-root --path=/var/www/html eval-file /var/www/html/wp-content/plugins/tiny-backup/tests/db-table-prefix.php`
Expected: `NG ダンプのテーブルはすべて接頭辞で始まる (tnbutest_other)`と`NG 接頭辞の違うテーブルの中身は入らない`、終了コード1

- [ ] **Step 3: テーブル一覧を接頭辞で絞る**

`includes/class-tnbu-database-backup.php`の`dump_database_with_php()`で、次の2行を置き換える。

置き換え前:

```php
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database dump requires direct queries
		$tables = $wpdb->get_col( 'SHOW TABLES' );
```

置き換え後:

```php
		// テーブル接頭辞で始まるテーブルだけを対象にする。同じDBにある別のサイトやアプリのデータは渡さず、
		// 復元したときに上書きもしない。マルチサイトでは全サイトのテーブルと共有テーブルが入る。
		// strpos()ではなくLIKEで絞り、大文字と小文字の扱いをMySQL自身の比較（lower_case_table_names）に合わせる
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Database dump requires direct queries
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) );
```

- [ ] **Step 4: 通ることを確かめる**

Run: Step 2と同じコマンド
Expected: すべて`OK`、終了コード0

既存の手動バックアップの検証も通ることを確かめる。
Run: `docker exec wpdocker-wordpress-1 php /tmp/wp.phar --allow-root --path=/var/www/html eval-file /var/www/html/wp-content/plugins/tiny-backup/tests/manual-backup.php`
Expected: すべて`OK`

- [ ] **Step 5: 構文とコーディング規約**

Run: `php -l includes/class-tnbu-database-backup.php && phpcs`
Expected: `No syntax errors detected`、phpcsの指摘0件

- [ ] **Step 6: verify.shに足す**

`tests/verify.sh`の最後の集計（`echo`と`if [ "$FAIL" -eq 0 ]; then ...`の2行）の直前に足す。

```bash
echo
echo "=== DBのダンプの対象 ==="
run_case db-table-prefix.php
```

- [ ] **Step 7: コミット**

`git diff tests/verify.sh`で自分の節だけが増えていることを確かめてから:

```bash
git add tests/db-table-prefix.php
git commit -m "$(cat <<'EOF'
DBのバックアップを、テーブル接頭辞で始まるテーブルだけにする

同じDBにある別のWordPressや他のアプリのテーブルまでダンプに入っていた。
そのデータを渡してしまううえ、ダンプはテーブルごとにDROP TABLE IF EXISTSを含むため、
復元すると同居するサイトのテーブルを古い内容で上書きしてしまう。
SHOW TABLESを$wpdb->base_prefixのLIKEで絞る。マルチサイトでは全サイトのテーブルと共有テーブルが入る。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)" -- includes/class-tnbu-database-backup.php tests/db-table-prefix.php tests/verify.sh
```

---

### Task 2: 検証用のマルチサイトと、権限をスーパー管理者に限る

**Files:**
- Create: `tests/ms-env.sh`、`tests/ms-wp-config.php`、`tests/ms-drop-tables.php`、`tests/ms-lib.php`、`tests/ms-access.php`、`tests/access-single.php`
- Modify: `includes/class-tnbu-core.php`（`get_capability()`の新設、`init()`にフィルター）
- Modify: `includes/class-tnbu-admin-interface.php`（`add_menu()`・`add_plugin_action_links()`・`render_page()`）
- Modify: `includes/class-tnbu-ajax-handler.php`（権限チェック5か所、`forbidden_message()`）
- Modify: `includes/class-tnbu-dropbox.php`（権限チェック5か所）
- Modify: `languages/tiny-backup.pot`、`languages/tiny-backup-ja.po`、`languages/tiny-backup-ja.mo`
- Modify: `tests/verify.sh`

**Interfaces:**
- Consumes: なし
- Produces: `TNBU_Core::get_capability()`。`tests/ms-env.sh`の`ms_setup`・`ms_teardown`・`run_case_ms`・`MS_URL`・`MS_SUB_URL`。
  `tests/ms-lib.php`の`tnbu_ms_user( $login ): int`・`tnbu_ms_call( $handler, $post = array(), $get = array() ): array`
  （キーは`json`・`die`・`output`）・`tnbu_ms_error_message( $res ): ?string`・`tnbu_ms_finish()`

- [ ] **Step 1: 一時的なマルチサイトを作る仕組みを書く**

`tests/ms-wp-config.php`:

```php
<?php
/**
 * 検証用の一時的なマルチサイトのwp-config.php（ms-env.shがコンテナの/tmp/tnbutest-msへ置く）
 *
 * DBの接続情報はコンテナの環境変数から読む。wordpressユーザーにはDBを作る権限がないため、
 * 開発サイトと同じDBに別の接頭辞（tnbutestms_）でテーブルを作る。プラグインは開発サイトのディレクトリから読む。
 * wp core multisite-installが、下の「That's all」の行の前にマルチサイトの定数を書き足す
 */
define( 'DB_NAME', getenv( 'WORDPRESS_DB_NAME' ) ? getenv( 'WORDPRESS_DB_NAME' ) : 'wordpress' );
define( 'DB_USER', getenv( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'WORDPRESS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_PLUGIN_DIR', '/var/www/html/wp-content/plugins' );

$table_prefix = 'tnbutestms_';

/* That's all, stop editing! Happy publishing. */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
```

`tests/ms-drop-tables.php`:

```php
<?php
/**
 * 一時的なマルチサイトのテーブル（接頭辞tnbutestms_）を消す（ms-env.shが開発サイトで実行する）
 *
 * 接頭辞は固定し、開発サイトのテーブルには触れない。一時的なマルチサイトの中からは実行しない
 */
global $wpdb;
$prefix = 'tnbutestms_';
if ( $wpdb->base_prefix === $prefix ) {
	echo "NG 一時的なマルチサイトの中では実行しない\n";
	exit( 1 );
}
$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
foreach ( $tables as $table ) {
	if ( 0 === strpos( $table, $prefix ) ) {
		$wpdb->query( "DROP TABLE `{$table}`" );
	}
}
echo 'dropped ' . count( $tables ) . "\n";
```

`tests/ms-env.sh`:

```bash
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
```

- [ ] **Step 2: マルチサイトの検証ケースの共通処理を書く**

`tests/ms-lib.php`:

```php
<?php
/**
 * マルチサイトの検証ケースの共通処理（ms-env.shが作る一時的なマルチサイトで使う）
 *
 * ハンドラーのwp_die()とwp_send_json_*()でプロセスが終わらないよう、wp_die()を例外に置き換える。
 * ハンドラーが途中でexitした（リダイレクトやダウンロードまで進んだ）ときは、NGを出して終了コード1で終える。
 * WP-CLIの中ではヘッダーが送信済みになり、wp_send_json_*()はステータスコードを付けないため、応答は本文で確かめる
 */
require_once __DIR__ . '/lib.php';

// wp_send_json_*()もwp_die()で終わるよう、AJAXとして扱う。WP-CLI自身のハンドラーより後に効かせる
add_filter( 'wp_doing_ajax', '__return_true' );
$tnbu_ms_thrower = static function () {
	return static function ( $message ) {
		throw new RuntimeException( is_string( $message ) ? $message : '' );
	};
};
add_filter( 'wp_die_ajax_handler', $tnbu_ms_thrower, PHP_INT_MAX );
add_filter( 'wp_die_handler', $tnbu_ms_thrower, PHP_INT_MAX );

$GLOBALS['tnbu_ms_done'] = false;
register_shutdown_function(
	static function () {
		if ( ! $GLOBALS['tnbu_ms_done'] ) {
			echo "NG 検証が最後まで進まなかった（ハンドラーが途中でexitした）\n";
			exit( 1 );
		}
	}
);

/**
 * 検証を終える（tnbu_finish()の代わりに呼ぶ）
 */
function tnbu_ms_finish() {
	$GLOBALS['tnbu_ms_done'] = true;
	tnbu_finish();
}

/**
 * 検証用のユーザーのIDを取得する
 *
 * @param string $login ユーザー名
 * @return int ユーザーID（いなければ0）
 */
function tnbu_ms_user( $login ) {
	$user = get_user_by( 'login', $login );
	return $user ? (int) $user->ID : 0;
}

/**
 * ハンドラーを呼び、応答を受け取る
 *
 * @param callable $handler 呼ぶハンドラー
 * @param array    $post    $_POSTに入れる値
 * @param array    $get     $_GETに入れる値
 * @return array 'json'（JSONの応答。JSONでなければnull）、'die'（wp_die()のメッセージ。呼ばれなければnull）、'output'（出力）
 */
function tnbu_ms_call( $handler, $post = array(), $get = array() ) {
	$_POST    = $post;
	$_GET     = $get;
	$_REQUEST = array_merge( $get, $post );
	$die      = null;
	ob_start();
	try {
		call_user_func( $handler );
	} catch ( RuntimeException $e ) {
		$die = $e->getMessage();
	}
	$output   = (string) ob_get_clean();
	$_POST    = array();
	$_GET     = array();
	$_REQUEST = array();
	return array(
		'json'   => json_decode( $output, true ),
		'die'    => $die,
		'output' => $output,
	);
}

/**
 * JSONのエラー応答のメッセージ
 *
 * @param array $res tnbu_ms_call()の戻り値
 * @return string|null エラー応答でなければnull
 */
function tnbu_ms_error_message( $res ) {
	if ( ! is_array( $res['json'] ) || false !== ( $res['json']['success'] ?? null ) ) {
		return null;
	}
	return isset( $res['json']['data']['message'] ) ? (string) $res['json']['data']['message'] : '';
}
```

- [ ] **Step 3: 失敗する検証ケースを書く**

`tests/ms-access.php`:

```php
<?php
/**
 * マルチサイトの権限（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * スーパー管理者だけがTiny Backupを使えることを確かめる。サイトの管理者（manage_optionsを持つが
 * スーパー管理者ではない）には、メニューも「設定」リンクも出さず、AJAX・admin-post・Dropboxのどの入口も拒否する。
 * 入口は有効なnonceを付けて呼び、nonceではなく権限で止まることを確かめる
 */
require_once __DIR__ . '/ms-lib.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$site       = is_main_site() ? 'メインサイト' : 'サブサイト';
$super      = tnbu_ms_user( 'tnbutestsuper' );
$site_admin = tnbu_ms_user( is_main_site() ? 'tnbutestmainadmin' : 'tnbutestsubadmin' );
tnbu_check( "{$site}: 前提: マルチサイト", is_multisite() );
tnbu_check( "{$site}: 前提: 検証用のユーザーがいる", $super > 0 && $site_admin > 0 );

tnbu_check( "{$site}: 権限はmanage_network_options", 'manage_network_options' === TNBU_Core::get_capability() );
tnbu_check(
	"{$site}: 設定の保存（options.php）にも同じ権限を求める",
	'manage_network_options' === apply_filters( 'option_page_capability_tnbu_settings_group', 'tnbutest' )
);

/**
 * メニューを登録し直し、ツールの下にTiny Backupが入ったかを返す
 *
 * @return bool
 */
function tnbu_ms_menu_registered() {
	$GLOBALS['submenu']            = array();
	$GLOBALS['_wp_submenu_nopriv'] = array();
	TNBU_Admin_Interface::add_menu();
	return in_array( 'tnbu', array_column( $GLOBALS['submenu']['tools.php'] ?? array(), 2 ), true );
}

// スーパー管理者
wp_set_current_user( $super );
tnbu_check( "{$site}: スーパー管理者は権限を満たす", current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( "{$site}: スーパー管理者にはメニューを出す", tnbu_ms_menu_registered() );
tnbu_check( "{$site}: スーパー管理者には「設定」リンクを付ける", 1 === count( TNBU_Admin_Interface::add_plugin_action_links( array() ) ) );
$res = tnbu_ms_call( array( 'TNBU_Ajax_Handler', 'ajax_list_wpcontent' ), array( 'nonce' => wp_create_nonce( 'tnbu_files_ops' ), 'path' => '' ) );
tnbu_check( "{$site}: スーパー管理者はuploadsの一覧を取れる", is_array( $res['json'] ) && true === $res['json']['success'], $res['output'] );

// サイトの管理者
wp_set_current_user( $site_admin );
tnbu_check( "{$site}: 前提: サイトの管理者はmanage_optionsを持つ", current_user_can( 'manage_options' ) );
tnbu_check( "{$site}: サイトの管理者は権限を満たさない", ! current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( "{$site}: サイトの管理者にはメニューを出さない", ! tnbu_ms_menu_registered() );
tnbu_check( "{$site}: サイトの管理者には「設定」リンクを付けない", array() === TNBU_Admin_Interface::add_plugin_action_links( array() ) );

// AJAX。拒否したうえで、スーパー管理者としてログインするよう案内する
$forbidden = 'You do not have permission to manage backups. Log in as a super admin and try again.';
$ajax      = array(
	'ajax_start_backup'   => array(
		'nonce'       => wp_create_nonce( 'tnbu_start_backup' ),
		'backup_type' => 'db',
	),
	'ajax_progress'       => array(),
	'ajax_list_wpcontent' => array(
		'nonce' => wp_create_nonce( 'tnbu_files_ops' ),
		'path'  => '',
	),
);
foreach ( $ajax as $method => $post ) {
	$res = tnbu_ms_call( array( 'TNBU_Ajax_Handler', $method ), $post );
	tnbu_check( "{$site}: サイトの管理者は{$method}を使えない", $forbidden === tnbu_ms_error_message( $res ), $res['output'] );
}

// admin-postとDropbox。wp_die()で止める
$denied   = 'You do not have permission.';
$handlers = array(
	'handle_download_backup'         => array(
		array( 'TNBU_Ajax_Handler', 'handle_download_backup' ),
		array(),
		array(
			'tnbu_download_nonce' => wp_create_nonce( 'tnbu_download_backup' ),
			'file'                => 'tnbutest.zip',
		),
	),
	'handle_delete_selected_backups' => array(
		array( 'TNBU_Ajax_Handler', 'handle_delete_selected_backups' ),
		array(
			'tnbu_delete_selected_nonce' => wp_create_nonce( 'tnbu_delete_selected_backups' ),
			'files'                      => array( 'tnbutest.zip' ),
		),
		array(),
	),
	'Dropboxのhandle_connect'         => array(
		array( 'TNBU_Dropbox', 'handle_connect' ),
		array( 'tnbu_dropbox_connect_nonce' => wp_create_nonce( 'tnbu_dropbox_connect' ) ),
		array(),
	),
	'Dropboxのhandle_disconnect'      => array(
		array( 'TNBU_Dropbox', 'handle_disconnect' ),
		array( 'tnbu_dropbox_disconnect_nonce' => wp_create_nonce( 'tnbu_dropbox_disconnect' ) ),
		array(),
	),
	'Dropboxのhandle_download'        => array(
		array( 'TNBU_Dropbox', 'handle_download' ),
		array(),
		array(
			'tnbu_dropbox_download_nonce' => wp_create_nonce( 'tnbu_dropbox_download' ),
			'file'                        => 'tnbutest.zip',
		),
	),
	'Dropboxのhandle_delete_selected' => array(
		array( 'TNBU_Dropbox', 'handle_delete_selected' ),
		array(
			'tnbu_dropbox_delete_nonce' => wp_create_nonce( 'tnbu_dropbox_delete_selected' ),
			'files'                     => array( 'tnbutest.zip' ),
		),
		array(),
	),
);
foreach ( $handlers as $label => $args ) {
	$res = tnbu_ms_call( $args[0], $args[1], $args[2] );
	tnbu_check( "{$site}: サイトの管理者は{$label}を使えない", $denied === $res['die'], (string) $res['die'] );
}

// Dropboxのコールバック（admin_initで動く）。進行中の接続があっても、権限がなければ何もしない
$requests = 0;
$count    = static function () use ( &$requests ) {
	++$requests;
	return new WP_Error( 'tnbutest', 'blocked' );
};
add_filter( 'pre_http_request', $count );
set_transient( TNBU_Dropbox::STATE_TRANSIENT_KEY . '_' . $site_admin, 'tnbutest-state', MINUTE_IN_SECONDS );
set_transient( TNBU_Dropbox::PKCE_TRANSIENT_KEY . '_' . $site_admin, 'tnbutest-verifier', MINUTE_IN_SECONDS );
tnbu_ms_call(
	array( 'TNBU_Dropbox', 'maybe_handle_callback' ),
	array(),
	array(
		'code'  => 'tnbutest-code',
		'state' => 'tnbutest-state',
	)
);
tnbu_check( "{$site}: サイトの管理者のDropboxのコールバックは外部へリクエストしない", 0 === $requests );
tnbu_check( "{$site}: サイトの管理者の進行中の接続を消費しない", 'tnbutest-state' === get_transient( TNBU_Dropbox::STATE_TRANSIENT_KEY . '_' . $site_admin ) );
remove_filter( 'pre_http_request', $count );

// 後始末
delete_transient( TNBU_Dropbox::STATE_TRANSIENT_KEY . '_' . $site_admin );
delete_transient( TNBU_Dropbox::PKCE_TRANSIENT_KEY . '_' . $site_admin );
delete_transient( 'tnbu_flash_' . $site_admin );
delete_transient( 'tnbu_progress_' . $site_admin );

tnbu_ms_finish();
```

`tests/access-single.php`:

```php
<?php
/**
 * 単一サイトの権限（今までどおりmanage_options）
 */
require_once __DIR__ . '/lib.php';

tnbu_check( '前提: 単一サイト', ! is_multisite() );
tnbu_check( '権限はmanage_options', 'manage_options' === TNBU_Core::get_capability() );
tnbu_check( '設定の保存（options.php）もmanage_options', 'manage_options' === apply_filters( 'option_page_capability_tnbu_settings_group', 'tnbutest' ) );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );
tnbu_check( '管理者は権限を満たす', current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( '管理者には「設定」リンクを付ける', 1 === count( TNBU_Admin_Interface::add_plugin_action_links( array() ) ) );

tnbu_finish();
```

- [ ] **Step 4: 失敗することを確かめる**

起動スクリプトを読み込んだシェルで:

```bash
ms_setup && echo SETUP-OK
run_case_ms ms-access.php "$MS_URL"
run_case_ms ms-access.php "$MS_SUB_URL"
WP eval-file "$TESTS_DIR/access-single.php"
ms_teardown
```

Expected: `SETUP-OK`。ms-access.phpは`get_capability()`が未定義のため致命的エラーで失敗する。access-single.phpも同じ理由で失敗する

- [ ] **Step 5: `TNBU_Core::get_capability()`とoptions.phpのフィルター**

`includes/class-tnbu-core.php`の`get_backup_dir()`の後ろに足す。

```php
	/**
	 * Tiny Backupを使うのに要る権限
	 * マルチサイトではネットワーク全体のDBと全サイトのバックアップを扱うため、スーパー管理者だけに許す。
	 * manage_network_optionsはどのロールにも入っておらず、スーパー管理者だけが持つ
	 *
	 * @return string 権限名
	 */
	public static function get_capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}
```

`init()`の`add_action( 'admin_init', array( 'TNBU_Admin_Interface', 'register_settings' ) );`の次の行に足す。

```php
		// 設定の保存（options.php）にも画面と同じ権限を求める
		add_filter( 'option_page_capability_tnbu_settings_group', array( 'TNBU_Core', 'get_capability' ) );
```

- [ ] **Step 6: 画面の権限**

`includes/class-tnbu-admin-interface.php`:

`add_menu()`の`'manage_options',`を`TNBU_Core::get_capability(),`に変える。

`add_plugin_action_links()`の先頭に足す。

```php
		// 開けないページへのリンクは出さない（マルチサイトのサイトの管理者など）
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			return $links;
		}
```

`render_page()`の`if ( ! current_user_can( 'manage_options' ) ) {`を`if ( ! current_user_can( TNBU_Core::get_capability() ) ) {`に変える。

- [ ] **Step 7: AJAXとadmin-postの権限**

`includes/class-tnbu-ajax-handler.php`の`current_user_can( 'manage_options' )`5か所（`ajax_start_backup()`・`ajax_progress()`・`ajax_list_wpcontent()`・`handle_download_backup()`・`handle_delete_selected_backups()`）を、
すべて`current_user_can( TNBU_Core::get_capability() )`に変える。

`forbidden_message()`を次のように変える。

```php
	/**
	 * 権限がないときに返す文言
	 * マルチサイトのサイトの管理者は「管理者」なので、スーパー管理者でログインするよう案内する
	 *
	 * @return string 翻訳済みの文言
	 */
	private static function forbidden_message() {
		if ( is_multisite() ) {
			return __( 'You do not have permission to manage backups. Log in as a super admin and try again.', 'tiny-backup' );
		}
		return __( 'You do not have permission to manage backups. Log in as an administrator and try again.', 'tiny-backup' );
	}
```

- [ ] **Step 8: Dropboxの権限**

`includes/class-tnbu-dropbox.php`の`current_user_can( 'manage_options' )`5か所（`handle_connect()`・`maybe_handle_callback()`・`handle_disconnect()`・`handle_download()`・`handle_delete_selected()`）を、
すべて`current_user_can( TNBU_Core::get_capability() )`に変える。

変えたあと、`manage_options`が残っていないことを確かめる。
Run: `grep -rn "manage_options" includes/`
Expected: `class-tnbu-core.php`の`get_capability()`の中だけ

- [ ] **Step 9: 通ることを確かめる**

起動スクリプトを読み込んだシェルで:

```bash
ms_setup && echo SETUP-OK
run_case_ms ms-access.php "$MS_URL"
run_case_ms ms-access.php "$MS_SUB_URL"
WP eval-file "$TESTS_DIR/access-single.php"
ms_teardown
echo "FAIL=$FAIL"
```

Expected: すべて`OK`、`FAIL=0`

- [ ] **Step 10: 翻訳**

`/wp-translate-ja`で、追加した`You do not have permission to manage backups. Log in as a super admin and try again.`を
`languages/tiny-backup.pot`・`tiny-backup-ja.po`・`tiny-backup-ja.mo`に反映する。PHPの文言だけなので、JSのJSONは変わらない。
訳の例: `バックアップを管理する権限がありません。特権管理者としてログインしてやり直してください。`
（WordPressの日本語訳では「Super Admin」を「特権管理者」とする。表記はスキルの規約に従う）

- [ ] **Step 11: 構文・コーディング規約・既存の検証**

Run: `php -l includes/class-tnbu-core.php && php -l includes/class-tnbu-admin-interface.php && php -l includes/class-tnbu-ajax-handler.php && php -l includes/class-tnbu-dropbox.php && phpcs`
Expected: 構文エラーなし、phpcsの指摘0件

既存の一覧の検証（AJAXの権限を通る）も通ることを確かめる。
Run: `docker exec wpdocker-wordpress-1 php /tmp/wp.phar --allow-root --path=/var/www/html eval-file /var/www/html/wp-content/plugins/tiny-backup/tests/list-uploads.php`
Expected: すべて`OK`

- [ ] **Step 12: verify.shに足す**

`tests/verify.sh`の`ensure_wp`の行の直前に、読み込みを足す。

```bash
# 検証用の一時的なマルチサイト
# shellcheck source=tests/ms-env.sh
. "$(dirname "$0")/ms-env.sh"

```

最後の集計の直前（Task 1の節の後ろ）に足す。

```bash
echo
echo "=== 権限（単一サイト） ==="
run_case access-single.php

echo
echo "=== マルチサイト ==="
if ms_setup; then
  run_case_ms ms-access.php "$MS_URL"
  run_case_ms ms-access.php "$MS_SUB_URL"
else
  echo "NG 検証用のマルチサイトを作れない"
  FAIL=$((FAIL+1))
fi
ms_teardown
```

- [ ] **Step 13: コミット**

`git diff tests/verify.sh languages/`で自分の変更だけかを確かめてから:

```bash
git add tests/ms-env.sh tests/ms-wp-config.php tests/ms-drop-tables.php tests/ms-lib.php tests/ms-access.php tests/access-single.php
git commit -m "$(cat <<'EOF'
マルチサイトでは、スーパー管理者だけがTiny Backupを使えるようにする

権限チェックがmanage_optionsだけで、マルチサイトではサブサイトの管理者も
「ツール > Tiny Backup」からネットワーク全体のDBのダンプを作ってダウンロードできた。
ダンプには他サイトのテーブルと、全ユーザーのパスワードハッシュを含むusers・usermetaが入る。

- 権限をTNBU_Core::get_capability()にまとめる。マルチサイトではmanage_network_options
  （スーパー管理者だけが持つ）、単一サイトは今までどおりmanage_options
- メニュー、画面、AJAXの3本、admin-postの2本、Dropboxの5本、options.phpでの設定の保存を
  この権限で確かめる。プラグイン一覧の「設定」リンクは、権限がなければ付けない
- AJAXの権限エラーは、マルチサイトではスーパー管理者でログインするよう案内する
- 検証用の一時的なマルチサイトをverify.shに足す（tests/ms-env.sh）。開発サイトと同じDBに
  接頭辞tnbutestms_で作り、終わったら消す

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)" -- includes/class-tnbu-core.php includes/class-tnbu-admin-interface.php includes/class-tnbu-ajax-handler.php includes/class-tnbu-dropbox.php languages/tiny-backup.pot languages/tiny-backup-ja.po languages/tiny-backup-ja.mo tests/verify.sh tests/ms-env.sh tests/ms-wp-config.php tests/ms-drop-tables.php tests/ms-lib.php tests/ms-access.php tests/access-single.php
```

---

### Task 3: マルチサイトのDBバックアップをメインサイトだけで実行する

**Files:**
- Create: `tests/ms-db-backup.php`、`tests/ms-cron.php`
- Modify: `includes/class-tnbu-core.php`（`is_db_backup_available()`・`get_db_backup_unavailable_message()`の新設）
- Modify: `includes/class-tnbu-admin-interface.php`（`register_settings()`・`section_auto_description()`・`render_page()`）
- Modify: `includes/class-tnbu-ajax-handler.php`（`ajax_start_backup()`）
- Modify: `includes/class-tnbu-cron.php`（`run_db_backup()`・`maybe_reschedule()`）
- Modify: `tests/access-single.php`、`tests/verify.sh`、`languages/`の3ファイル

**Interfaces:**
- Consumes: `TNBU_Core::get_capability()`（Task 2）、`tests/ms-lib.php`と`tests/ms-env.sh`（Task 2）、接頭辞で絞ったダンプ（Task 1）
- Produces: `TNBU_Core::is_db_backup_available(): bool`、`TNBU_Core::get_db_backup_unavailable_message(): string`

- [ ] **Step 1: 失敗する検証ケースを書く**

`tests/ms-db-backup.php`:

```php
<?php
/**
 * マルチサイトのDBバックアップ（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * DBバックアップはメインサイトでだけ実行でき、ダンプにはネットワーク全体（接頭辞tnbutestms_のテーブル）だけが入る。
 * サブサイトでは、スーパー管理者でもDBバックアップのボタンと自動バックアップの行を出さず、AJAXでも拒否する。
 * ファイルバックアップはサブサイトでも使える
 */
require_once __DIR__ . '/ms-lib.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

global $wpdb;
$main    = is_main_site();
$site    = $main ? 'メインサイト' : 'サブサイト';
$note    = 'Database backups include every site in the network, so they can be run only on the main site.';
$backups = trailingslashit( TNBU_Core::get_backup_dir() );
wp_set_current_user( tnbu_ms_user( 'tnbutestsuper' ) );

tnbu_check( "{$site}: DBバックアップを実行できるか", $main === TNBU_Core::is_db_backup_available() );

// 画面
TNBU_Admin_Interface::register_settings();
ob_start();
TNBU_Admin_Interface::render_page();
$html       = (string) ob_get_clean();
$has_button = false !== strpos( $html, 'data-backup-type="db"' );
$has_row    = false !== strpos( $html, '[auto_backup_db_schedule]' );
$note_count = substr_count( $html, esc_html( $note ) );
if ( $main ) {
	tnbu_check( 'メインサイト: DBバックアップのボタンと自動バックアップの行を出す', $has_button && $has_row );
	tnbu_check( 'メインサイト: 説明は出さない', 0 === $note_count );
} else {
	tnbu_check( 'サブサイト: DBバックアップのボタンを出さない', ! $has_button );
	tnbu_check( 'サブサイト: 自動バックアップのDBの行を出さない', ! $has_row );
	tnbu_check( 'サブサイト: 理由を自動バックアップの説明とボタンの下の2か所に出す', 2 === $note_count, (string) $note_count );
	tnbu_check( 'サブサイト: ファイルバックアップのボタンは出す', false !== strpos( $html, 'data-backup-type="files"' ) );
}

// AJAXでのDBバックアップ
$before = count( glob( $backups . '*-db-*.zip' ) );
$res    = tnbu_ms_call(
	array( 'TNBU_Ajax_Handler', 'ajax_start_backup' ),
	array(
		'nonce'       => wp_create_nonce( 'tnbu_start_backup' ),
		'backup_type' => 'db',
	)
);
if ( $main ) {
	$ok = is_array( $res['json'] ) && true === $res['json']['success'];
	tnbu_check( 'メインサイト: スーパー管理者のDBバックアップが成功する', $ok, $res['output'] );
	$path = $ok ? (string) $res['json']['data']['path'] : '';
	$sql  = '';
	$zip  = new ZipArchive();
	if ( '' !== $path && true === $zip->open( $path ) ) {
		$sql = (string) $zip->getFromIndex( 0 );
		$zip->close();
	}
	preg_match_all( '/^CREATE TABLE `([^`]+)`/m', $sql, $m );
	$tables  = $m[1];
	$foreign = array_values(
		array_filter(
			$tables,
			static function ( $table ) use ( $wpdb ) {
				return 0 !== strpos( $table, $wpdb->base_prefix );
			}
		)
	);
	tnbu_check( 'メインサイト: ダンプに共有テーブル（users）が入る', in_array( $wpdb->base_prefix . 'users', $tables, true ), implode( ', ', $tables ) );
	tnbu_check( 'メインサイト: ダンプにサブサイトのテーブルが入る', in_array( $wpdb->base_prefix . '2_posts', $tables, true ), implode( ', ', $tables ) );
	tnbu_check( 'メインサイト: 同じDBにある開発サイトのテーブルは入らない', count( $tables ) > 0 && array() === $foreign, implode( ', ', $foreign ) );
	if ( '' !== $path ) {
		unlink( $path );
	}
} else {
	tnbu_check( 'サブサイト: スーパー管理者でもDBバックアップを拒否し、理由を返す', $note === tnbu_ms_error_message( $res ), $res['output'] );
	tnbu_check( 'サブサイト: ダンプを作らない', count( glob( $backups . '*-db-*.zip' ) ) === $before );

	// ファイルバックアップは使える（対象はこのサイトのアップロード先）
	$uploads = TNBU_Core::get_uploads_dir();
	wp_mkdir_p( "$uploads/tnbutest-ms-files" );
	file_put_contents( "$uploads/tnbutest-ms-files/hello.txt", 'hello' );
	$res   = tnbu_ms_call(
		array( 'TNBU_Ajax_Handler', 'ajax_start_backup' ),
		array(
			'nonce'               => wp_create_nonce( 'tnbu_start_backup' ),
			'backup_type'         => 'files',
			'tnbu_selected_items' => array( 'uploads/tnbutest-ms-files' ),
		)
	);
	$ok    = is_array( $res['json'] ) && true === $res['json']['success'];
	$path  = $ok ? (string) $res['json']['data']['path'] : '';
	$hello = null;
	$zip   = new ZipArchive();
	if ( '' !== $path && true === $zip->open( $path ) ) {
		$hello = $zip->getFromName( 'uploads/tnbutest-ms-files/hello.txt' );
		$zip->close();
	}
	tnbu_check( 'サブサイト: スーパー管理者のファイルバックアップは成功する', $ok, $res['output'] );
	tnbu_check( 'サブサイト: ファイルバックアップにこのサイトのファイルが入る', 'hello' === $hello );
	if ( '' !== $path ) {
		unlink( $path );
	}
	unlink( "$uploads/tnbutest-ms-files/hello.txt" );
	rmdir( "$uploads/tnbutest-ms-files" );
}

// 後始末
delete_transient( 'tnbu_progress_' . get_current_user_id() );
delete_transient( 'tnbu_flash_' . get_current_user_id() );

tnbu_ms_finish();
```

`tests/ms-cron.php`:

```php
<?php
/**
 * マルチサイトの自動バックアップ（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * サブサイトでは、DBのスケジュールが設定に残っていても予定を登録しない。修正前に登録された予定が残っていても、
 * ダンプを作らずに予定を消し、その旨をログに残す。メインサイトは今までどおり予定を登録する
 */
require_once __DIR__ . '/ms-lib.php';

$main  = is_main_site();
$site  = $main ? 'メインサイト' : 'サブサイト';
$orig  = get_option( TNBU_Core::OPTION_KEY );
$hooks = array( TNBU_Cron::HOOK_DB, TNBU_Cron::HOOK_FILES );

// DBとファイルの両方を毎日にした設定（サブサイトでは、修正前にサイトの管理者が保存した設定に当たる）
update_option(
	TNBU_Core::OPTION_KEY,
	array_merge(
		TNBU_Core::defaults(),
		array(
			'auto_backup_db_schedule'    => 'daily',
			'auto_backup_files_schedule' => 'daily',
		)
	)
);
foreach ( $hooks as $hook ) {
	wp_clear_scheduled_hook( $hook );
	delete_option( 'tnbu_schedule_hash_' . $hook );
}

TNBU_Cron::maybe_reschedule();
if ( $main ) {
	tnbu_check( 'メインサイト: DBの予定を登録する', false !== wp_next_scheduled( TNBU_Cron::HOOK_DB ) );
} else {
	tnbu_check( 'サブサイト: DBの予定は登録しない', false === wp_next_scheduled( TNBU_Cron::HOOK_DB ) );
}
tnbu_check( "{$site}: ファイルの予定は登録する", false !== wp_next_scheduled( TNBU_Cron::HOOK_FILES ) );

if ( ! $main ) {
	// 修正前に登録された予定が残っているサイト
	wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', TNBU_Cron::HOOK_DB );
	$backups = trailingslashit( TNBU_Core::get_backup_dir() );
	$before  = count( glob( $backups . '*-db-*' ) );
	$log     = tempnam( sys_get_temp_dir(), 'tnbutest' );
	$old_log = ini_set( 'error_log', $log );
	TNBU_Cron::run_db_backup();
	ini_set( 'error_log', (string) $old_log );
	$logged = (string) file_get_contents( $log );
	unlink( $log );
	tnbu_check( 'サブサイト: 自動DBバックアップはダンプを作らない', count( glob( $backups . '*-db-*' ) ) === $before );
	tnbu_check( 'サブサイト: 残っていた予定を消す', false === wp_next_scheduled( TNBU_Cron::HOOK_DB ) );
	tnbu_check( 'サブサイト: 予定を消したことをログに残す', false !== strpos( $logged, 'only on the main site' ), $logged );
}

// 後始末
foreach ( $hooks as $hook ) {
	wp_clear_scheduled_hook( $hook );
	delete_option( 'tnbu_schedule_hash_' . $hook );
}
if ( false === $orig ) {
	delete_option( TNBU_Core::OPTION_KEY );
} else {
	update_option( TNBU_Core::OPTION_KEY, $orig );
}

tnbu_ms_finish();
```

`tests/access-single.php`の`tnbu_finish();`の直前に足す。

```php
tnbu_check( 'DBバックアップを実行できる', TNBU_Core::is_db_backup_available() );
```

- [ ] **Step 2: 失敗することを確かめる**

起動スクリプトを読み込んだシェルで:

```bash
ms_setup && echo SETUP-OK
run_case_ms ms-db-backup.php "$MS_URL"
run_case_ms ms-db-backup.php "$MS_SUB_URL"
run_case_ms ms-cron.php "$MS_URL"
run_case_ms ms-cron.php "$MS_SUB_URL"
ms_teardown
```

Expected: `is_db_backup_available()`が未定義のため、ms-db-backup.phpは両方とも致命的エラーで失敗する。
ms-cron.phpはサブサイトで`NG サブサイト: DBの予定は登録しない`などが出て失敗する

- [ ] **Step 3: `TNBU_Core`に実行可否と文言を足す**

`includes/class-tnbu-core.php`の`get_capability()`の後ろに足す。

```php
	/**
	 * このサイトでDBバックアップを実行できるか
	 * DBのダンプはどのサイトで作ってもネットワーク全体を含むため、マルチサイトではメインネットワークのメインサイトでだけ実行する。
	 * スーパー管理者はネットワークごとに決まるので、ほかのネットワークのスーパー管理者には取らせない。
	 * サブサイトに以前の自動バックアップの予定が残っていても、ダンプを作らない
	 *
	 * @return bool
	 */
	public static function is_db_backup_available() {
		return ! is_multisite() || is_main_site( null, get_main_network_id() );
	}

	/**
	 * DBバックアップを実行できないサイト（マルチサイトのサブサイト）で出す文言
	 *
	 * @return string 翻訳済みの文言
	 */
	public static function get_db_backup_unavailable_message() {
		return __( 'Database backups include every site in the network, so they can be run only on the main site.', 'tiny-backup' );
	}
```

- [ ] **Step 4: 画面（サブサイトではDBのボタンと行を出さない）**

`includes/class-tnbu-admin-interface.php`:

`register_settings()`の`auto_backup_db`の`add_settings_field()`を条件付きにする。

置き換え前:

```php
		add_settings_field( 'auto_backup_db', __( 'Database', 'tiny-backup' ), array( __CLASS__, 'field_auto_backup_db' ), 'tnbu', 'tnbu_section_auto' );
```

置き換え後:

```php
		// マルチサイトのサブサイトではDBバックアップを実行しないので、自動バックアップの行も出さない
		if ( TNBU_Core::is_db_backup_available() ) {
			add_settings_field( 'auto_backup_db', __( 'Database', 'tiny-backup' ), array( __CLASS__, 'field_auto_backup_db' ), 'tnbu', 'tnbu_section_auto' );
		}
```

`section_auto_description()`を次のように変える。

```php
	public static function section_auto_description() {
		echo '<p class="description">' . esc_html__( 'Automatic backups use the same targets as manual backups. Actual execution timing may vary depending on site traffic.', 'tiny-backup' ) . '</p>';
		if ( ! TNBU_Core::is_db_backup_available() ) {
			echo '<p class="description">' . esc_html( TNBU_Core::get_db_backup_unavailable_message() ) . '</p>';
		}
	}
```

`render_page()`のボタンの段落を次のように変える。

置き換え前:

```php
			<p class="tnbu-backup-buttons">
				<button type="button" class="button button-primary tnbu-backup-trigger" data-backup-type="db"><?php echo esc_html( __( 'Database backup', 'tiny-backup' ) ); ?></button>
				<button type="button" class="button button-primary tnbu-backup-trigger" data-backup-type="files"><?php echo esc_html( __( 'Files backup', 'tiny-backup' ) ); ?></button>
			</p>
```

置き換え後:

```php
			<p class="tnbu-backup-buttons">
				<?php if ( TNBU_Core::is_db_backup_available() ) : ?>
					<button type="button" class="button button-primary tnbu-backup-trigger" data-backup-type="db"><?php echo esc_html( __( 'Database backup', 'tiny-backup' ) ); ?></button>
				<?php endif; ?>
				<button type="button" class="button button-primary tnbu-backup-trigger" data-backup-type="files"><?php echo esc_html( __( 'Files backup', 'tiny-backup' ) ); ?></button>
			</p>
			<?php if ( ! TNBU_Core::is_db_backup_available() ) : ?>
				<p class="description"><?php echo esc_html( TNBU_Core::get_db_backup_unavailable_message() ); ?></p>
			<?php endif; ?>
```

- [ ] **Step 5: AJAX（サブサイトではDBのダンプを作らない）**

`includes/class-tnbu-ajax-handler.php`の`ajax_start_backup()`で、`backup_type`の検証（`Unknown backup type`を返す`if`）の直後に足す。

```php
		// マルチサイトのサブサイトでは、古い画面や直接の送信でもDBのダンプを作らない
		if ( 'db' === $backup_type && ! TNBU_Core::is_db_backup_available() ) {
			wp_send_json_error( array( 'message' => TNBU_Core::get_db_backup_unavailable_message() ), 403 );
		}
```

- [ ] **Step 6: 自動バックアップ（サブサイトではDBの予定を登録せず、残っていれば消す）**

`includes/class-tnbu-cron.php`:

`run_db_backup()`の先頭（`$opts = TNBU_Core::get_options( true );`の前）に足す。

```php
		if ( ! TNBU_Core::is_db_backup_available() ) {
			// マルチサイトのサブサイトに以前の予定が残っていた。ダンプは作らず、次回以降の予定も消す
			// （WP-Cronは繰り返しの予定を、このフックを呼ぶ前に次回へ登録し直している）
			wp_clear_scheduled_hook( self::HOOK_DB );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron context, no admin UI available
			error_log( 'Tiny Backup: database backups run only on the main site of a multisite network. Removed the automatic database backup schedule on this site.' );
			return;
		}
```

`maybe_reschedule()`のDBの`sync_schedule()`の2番目の引数を変える。

置き換え前:

```php
		// DB スケジュール
		self::sync_schedule(
			self::HOOK_DB,
			$opts['auto_backup_db_schedule'] ?? '',
```

置き換え後:

```php
		// DB スケジュール（マルチサイトのサブサイトでは空として同期し、以前の予定を消す）
		self::sync_schedule(
			self::HOOK_DB,
			TNBU_Core::is_db_backup_available() ? ( $opts['auto_backup_db_schedule'] ?? '' ) : '',
```

- [ ] **Step 7: 通ることを確かめる**

起動スクリプトを読み込んだシェルで:

```bash
ms_setup && echo SETUP-OK
run_case_ms ms-access.php "$MS_URL"
run_case_ms ms-access.php "$MS_SUB_URL"
run_case_ms ms-db-backup.php "$MS_URL"
run_case_ms ms-db-backup.php "$MS_SUB_URL"
run_case_ms ms-cron.php "$MS_URL"
run_case_ms ms-cron.php "$MS_SUB_URL"
WP eval-file "$TESTS_DIR/access-single.php"
WP eval-file "$TESTS_DIR/cron-generations.php"
ms_teardown
echo "FAIL=$FAIL"
```

Expected: すべて`OK`、`FAIL=0`

- [ ] **Step 8: 翻訳**

`/wp-translate-ja`で、追加した`Database backups include every site in the network, so they can be run only on the main site.`を
`languages/`の.pot / .po / .moに反映する。訳の例: `データベースのバックアップにはネットワーク内のすべてのサイトが含まれるため、メインサイトでのみ実行できます。`

- [ ] **Step 9: 構文とコーディング規約**

Run: `php -l includes/class-tnbu-core.php && php -l includes/class-tnbu-admin-interface.php && php -l includes/class-tnbu-ajax-handler.php && php -l includes/class-tnbu-cron.php && phpcs`
Expected: 構文エラーなし、phpcsの指摘0件

- [ ] **Step 10: verify.shに足す**

`tests/verify.sh`のマルチサイトの節の`run_case_ms ms-access.php "$MS_SUB_URL"`の後ろに足す。

```bash
  run_case_ms ms-db-backup.php "$MS_URL"
  run_case_ms ms-db-backup.php "$MS_SUB_URL"
  run_case_ms ms-cron.php "$MS_URL"
  run_case_ms ms-cron.php "$MS_SUB_URL"
```

- [ ] **Step 11: コミット**

`git diff tests/verify.sh languages/`で自分の変更だけかを確かめてから:

```bash
git add tests/ms-db-backup.php tests/ms-cron.php
git commit -m "$(cat <<'EOF'
マルチサイトのDBバックアップを、メインサイトでだけ実行する

DBのダンプはどのサイトで作ってもネットワーク全体を含む。サブサイトに修正前の
自動DBバックアップの予定が残っていると、権限を直してもダンプが作られ続け、
つながっているDropboxへ送られ続ける。

- TNBU_Core::is_db_backup_available()を足す。マルチサイトではメインネットワークの
  メインサイトでだけtrue
- サブサイトでは、DBバックアップのボタンと自動バックアップの行を出さず、理由を示す。
  AJAXでDBバックアップを求められても拒否する
- サブサイトではDBの予定を登録しない。以前の予定が残っていて呼ばれたときは、
  ダンプを作らずに予定を消し、ログに残す

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)" -- includes/class-tnbu-core.php includes/class-tnbu-admin-interface.php includes/class-tnbu-ajax-handler.php includes/class-tnbu-cron.php languages/tiny-backup.pot languages/tiny-backup-ja.po languages/tiny-backup-ja.mo tests/access-single.php tests/verify.sh tests/ms-db-backup.php tests/ms-cron.php
```

---

### Task 4: マルチサイトでは更新後に1回だけDropbox接続を解除する

**Files:**
- Create: `tests/ms-dropbox-reset.php`
- Modify: `includes/class-tnbu-dropbox.php`（定数・`init()`・`maybe_reset_for_multisite()`）
- Modify: `uninstall.php`
- Modify: `tests/access-single.php`、`tests/verify.sh`

**Interfaces:**
- Consumes: `tests/ms-lib.php`と`tests/ms-env.sh`（Task 2）
- Produces: `TNBU_Dropbox::MS_RESET_OPTION_KEY`、`TNBU_Dropbox::maybe_reset_for_multisite()`

- [ ] **Step 1: 失敗する検証ケースを書く**

`tests/ms-dropbox-reset.php`:

```php
<?php
/**
 * マルチサイトでのDropbox接続の解除（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * 修正前にサイトの管理者がつないだ接続へバックアップが送られ続けないよう、更新後の最初のリクエストで1回だけ解除する。
 * App keyなどの設定は残し、つなぎ直した接続は解除しない
 */
require_once __DIR__ . '/ms-lib.php';

$site = is_main_site() ? 'メインサイト' : 'サブサイト';
$orig = get_option( TNBU_Core::OPTION_KEY );
tnbu_check( "{$site}: このリクエストのinitで、解除済みの印が付いている", false !== get_option( TNBU_Dropbox::MS_RESET_OPTION_KEY ) );

// 修正前の状態（接続あり・印なし）を作る
update_option(
	TNBU_Core::OPTION_KEY,
	array_merge(
		TNBU_Core::defaults(),
		array(
			'dropbox_app_key' => 'tnbutestkey',
			'dropbox_use'     => true,
		)
	)
);
update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, 'enc:tnbutest', false );
delete_option( TNBU_Dropbox::MS_RESET_OPTION_KEY );

$log     = tempnam( sys_get_temp_dir(), 'tnbutest' );
$old_log = ini_set( 'error_log', $log );
TNBU_Dropbox::maybe_reset_for_multisite();
ini_set( 'error_log', (string) $old_log );
$logged = (string) file_get_contents( $log );
unlink( $log );
tnbu_check( "{$site}: 修正前の接続を解除する", false === get_option( TNBU_Dropbox::TOKEN_OPTION_KEY ) );
tnbu_check( "{$site}: 解除済みの印を残す", false !== get_option( TNBU_Dropbox::MS_RESET_OPTION_KEY ) );
tnbu_check( "{$site}: App keyなどの設定は残す", 'tnbutestkey' === TNBU_Core::get_options( true )['dropbox_app_key'] );
tnbu_check( "{$site}: 解除したことをログに残す", false !== strpos( $logged, 'disconnected Dropbox' ), $logged );

// つなぎ直した後
update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, 'enc:tnbutest-again', false );
TNBU_Dropbox::maybe_reset_for_multisite();
tnbu_check( "{$site}: つなぎ直した接続は解除しない", 'enc:tnbutest-again' === get_option( TNBU_Dropbox::TOKEN_OPTION_KEY ) );

// 後始末
delete_option( TNBU_Dropbox::TOKEN_OPTION_KEY );
if ( false === $orig ) {
	delete_option( TNBU_Core::OPTION_KEY );
} else {
	update_option( TNBU_Core::OPTION_KEY, $orig );
}

tnbu_ms_finish();
```

`tests/access-single.php`の`tnbu_finish();`の直前に足す。

```php
// Dropbox: 単一サイトでは接続を解除しない。開発サイトの接続を壊さないよう、元の値を退避して最後に戻す
$orig_tokens = get_option( TNBU_Dropbox::TOKEN_OPTION_KEY );
register_shutdown_function(
	static function () use ( $orig_tokens ) {
		if ( false === $orig_tokens ) {
			delete_option( TNBU_Dropbox::TOKEN_OPTION_KEY );
		} else {
			update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, $orig_tokens, false );
		}
	}
);
update_option( TNBU_Dropbox::TOKEN_OPTION_KEY, 'enc:tnbutest', false );
TNBU_Dropbox::maybe_reset_for_multisite();
tnbu_check( '単一サイトではDropbox接続を解除しない', 'enc:tnbutest' === get_option( TNBU_Dropbox::TOKEN_OPTION_KEY ) );
tnbu_check( '単一サイトでは解除済みの印を残さない', false === get_option( TNBU_Dropbox::MS_RESET_OPTION_KEY ) );
```

- [ ] **Step 2: 失敗することを確かめる**

起動スクリプトを読み込んだシェルで:

```bash
ms_setup && echo SETUP-OK
run_case_ms ms-dropbox-reset.php "$MS_URL"
run_case_ms ms-dropbox-reset.php "$MS_SUB_URL"
WP eval-file "$TESTS_DIR/access-single.php"
ms_teardown
```

Expected: `TNBU_Dropbox::MS_RESET_OPTION_KEY`が未定義のため、どれも致命的エラーで失敗する

- [ ] **Step 3: 解除の処理を書く**

`includes/class-tnbu-dropbox.php`:

`STATE_TRANSIENT_KEY`の定義の後ろに足す。

```php
	/** マルチサイトで、以前の接続を1回解除したかを記録するオプションキー */
	const MS_RESET_OPTION_KEY = 'tnbu_dropbox_ms_reset';
```

`init()`の`add_action( 'admin_init', array( __CLASS__, 'maybe_handle_callback' ) );`の後ろに足す。

```php
		// マルチサイトでは、以前の接続を更新後の最初のリクエストで1回解除する（WP-Cronのイベントより先に走る）
		add_action( 'init', array( __CLASS__, 'maybe_reset_for_multisite' ) );
```

`handle_disconnect()`の後ろに足す。

```php
	/**
	 * マルチサイトでは、以前の接続を1回だけ解除する
	 * 以前はサイトの管理者もDropboxへ接続できた。その接続には、ネットワーク全体のDBや他サイトのファイルを含む
	 * バックアップが送られうる。今は接続できるのがスーパー管理者だけなので、1回解除してつなぎ直してもらう。
	 * App keyなどの設定（tnbu_settings）は残す
	 */
	public static function maybe_reset_for_multisite() {
		if ( ! is_multisite() || get_option( self::MS_RESET_OPTION_KEY ) ) {
			return;
		}
		if ( false !== get_option( self::TOKEN_OPTION_KEY ) ) {
			delete_option( self::TOKEN_OPTION_KEY );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- initで走るため画面に出せない
			error_log( 'Tiny Backup: disconnected Dropbox on this site, because site administrators could connect it before. Super admins can connect it again from Tools > Tiny Backup.' );
		}
		update_option( self::MS_RESET_OPTION_KEY, 1 );
	}
```

`uninstall.php`:

`require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-storage.php';`の後ろに足す。

```php
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-dropbox.php';
```

`delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );`の後ろに足す。

```php
delete_option( TNBU_Dropbox::MS_RESET_OPTION_KEY );
```

あわせて、その上のコメント`// プラグインの設定と、保存形式のバージョン・公開チェックの結果を削除`を
`// プラグインの設定と、保存形式のバージョン・公開チェックの結果・マルチサイトでのDropbox接続の解除の記録を削除`に変える。

- [ ] **Step 4: 通ることを確かめる**

起動スクリプトを読み込んだシェルで:

```bash
ms_setup && echo SETUP-OK
run_case_ms ms-access.php "$MS_URL"
run_case_ms ms-access.php "$MS_SUB_URL"
run_case_ms ms-db-backup.php "$MS_URL"
run_case_ms ms-db-backup.php "$MS_SUB_URL"
run_case_ms ms-cron.php "$MS_URL"
run_case_ms ms-cron.php "$MS_SUB_URL"
run_case_ms ms-dropbox-reset.php "$MS_URL"
run_case_ms ms-dropbox-reset.php "$MS_SUB_URL"
WP eval-file "$TESTS_DIR/access-single.php"
ms_teardown
echo "FAIL=$FAIL"
```

Expected: すべて`OK`、`FAIL=0`。access-single.phpの後、開発サイトの`tnbu_dropbox_tokens`は元のとおり（なければないまま）

Run: `docker exec wpdocker-wordpress-1 php /tmp/wp.phar --allow-root --path=/var/www/html eval 'var_export( get_option( "tnbu_dropbox_tokens" ) ); echo "\n";'`
Expected: `false`（開発サイトは接続していない）

- [ ] **Step 5: 構文とコーディング規約**

Run: `php -l includes/class-tnbu-dropbox.php && php -l uninstall.php && phpcs`
Expected: 構文エラーなし、phpcsの指摘0件

- [ ] **Step 6: verify.shに足す**

`tests/verify.sh`のマルチサイトの節の`run_case_ms ms-cron.php "$MS_SUB_URL"`の後ろに足す。

```bash
  run_case_ms ms-dropbox-reset.php "$MS_URL"
  run_case_ms ms-dropbox-reset.php "$MS_SUB_URL"
```

- [ ] **Step 7: コミット**

`git diff tests/verify.sh`で自分の変更だけかを確かめてから:

```bash
git add tests/ms-dropbox-reset.php
git commit -m "$(cat <<'EOF'
マルチサイトでは、更新後に1回だけDropbox接続を解除する

以前はサイトの管理者もDropboxへ接続できた。その接続には、権限を直した後も
自動バックアップが送られ続ける。メインサイトの、スーパー管理者でない管理者が
つないでいた場合は、ネットワーク全体のDBがその人のDropboxへ送られる。

今は接続できるのがスーパー管理者だけなので、マルチサイトでは各サイトの
更新後の最初のリクエスト（initで、WP-Cronのイベントより先）で接続を1回解除する。
App keyなどの設定は残すので、スーパー管理者は「Dropboxに接続」を押し直せば戻れる。
単一サイトでは何もしない。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)" -- includes/class-tnbu-dropbox.php uninstall.php tests/access-single.php tests/verify.sh tests/ms-dropbox-reset.php
```

---

### Task 5: readmeのFAQ

**Files:**
- Modify: `readme.txt`（FAQの最後の項目の後ろ、`== Screenshots ==`の前）
- Modify: `languages/readme/tiny-backup-ja.po`

**Interfaces:**
- Consumes: Task 1〜3の挙動
- Produces: なし

- [ ] **Step 1: FAQを足す**

`readme.txt`の`= What folders can I select for file backup? =`の項目（シンボリックリンクの段落まで）の後ろ、`== Screenshots ==`の前に足す。

```
= Which database tables are backed up? =

Tables whose names start with your WordPress table prefix (`$table_prefix` in `wp-config.php`, `wp_` by default). Tables of other sites or applications in the same database are not included, so restoring a backup does not overwrite them.

If another site in the same database uses a table prefix that starts with yours (for example, `wp_` and `wp_shop_`), its tables are included as well.

= Does Tiny Backup work on WordPress Multisite? =

Yes, but only super admins can use it. Site administrators do not see the Tiny Backup menu.

A database backup contains every site in the network, so database backups (manual and automatic) run only on the main site. A files backup includes the uploads folder of the site where you run it.
```

- [ ] **Step 2: 訳を足す**

`/wp-translate-ja`で`languages/readme/tiny-backup-ja.po`に訳を足す（readmeの訳の手順とスタイルガイドはスキルに従う）。

- [ ] **Step 3: コミット**

`git diff readme.txt languages/readme/`で自分の変更だけかを確かめてから:

```bash
git commit -m "$(cat <<'EOF'
readmeのFAQに、DBバックアップの対象テーブルとマルチサイトでの使い方を書く

DBのダンプがテーブル接頭辞で始まるテーブルだけになったこと、マルチサイトでは
スーパー管理者だけが使え、DBバックアップはメインサイトでだけ実行することを書く。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)" -- readme.txt languages/readme/tiny-backup-ja.po
```

---

### Task 6: 全体の確認

**Files:** なし（直すところが見つかったときだけ、該当するタスクの手順で直してコミットする）

- [ ] **Step 1: 全検証**

Run: `tests/verify.sh`
Expected: 最後に`ALL OK`

- [ ] **Step 2: 構文とコーディング規約**

Run: `for f in tiny-backup.php uninstall.php includes/*.php; do php -l "$f" >/dev/null || echo "NG $f"; done; phpcs`
Expected: `NG`の行なし、phpcsの指摘0件

- [ ] **Step 3: 設計書との突き合わせ**

`docs/superpowers/specs/2026-09-28-multisite-access-design.md`の「設計」「テスト」の各項目に、対応する変更と検証があることを確かめる。
`git log --oneline`で、Task 1〜5のコミットがそろっていることを確かめる。
