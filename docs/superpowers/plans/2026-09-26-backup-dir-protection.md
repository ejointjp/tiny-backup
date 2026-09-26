# バックアップ保存先の保護 実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `wp-content/uploads/tiny-backup-datas/`に置いたバックアップが、ファイル名を推測すればWebから直接ダウンロードできる問題を塞ぐ。

**Architecture:** 新しいクラス`TNBU_Storage`（`includes/class-tnbu-storage.php`）に、保護ファイルの設置・作業ファイルの後片付け・既存ファイルの移行・公開チェックをまとめる。ファイル名には`{token}`（16桁の16進数）を足し、保存先の解決は`TNBU_Core`に集約して`TNBU_BACKUP_DIR`定数に対応する。既存のクラスへの変更は、呼び出しの差し替えと保存先の解決に限る。

**Tech Stack:** WordPress（PHP 7.4以上 / WP 6.0以上）、Settings API、WP HTTP API（`wp_remote_get`）、wpdocker + WP-CLIによる実測検証、phpcs（WordPress Coding Standards）、gettext（`wp i18n` / `msgmerge` / `msgfmt`）。

設計の根拠は`docs/superpowers/specs/2026-09-26-backup-dir-protection-design.md`にある。

## Global Constraints

- 識別子の接頭辞は`TNBU_`（クラス・定数）、`tnbu_`（オプション・transient・フック）。PHP名前空間は使わない
- 表示文字列はすべて`__()`系、テキストドメインは`tiny-backup`。**msgidは英語**
- 表示文字列を足したら、同じコミットで`languages/tiny-backup.pot`・`tiny-backup-ja.po`・`tiny-backup-ja.mo`を追従させる。表示文字列を足すのはTask 5だけで、Task 5の中でこれを行う。未訳を残したままコミットしない
- 翻訳カタログ（`.po`）の日本語だけは、WordPress日本語翻訳スタイルガイドに従って和欧のあいだに半角スペースを入れる。コード・コメント・ドキュメント・コミットメッセージには入れない
- PHPコメントとドキュメントは日本語。「無い」は「ない」と開く
- コミットメッセージは日本語。末尾に`Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`
- lintは変更後に必ず実行する。PHPは`php -l`と`phpcs`（リポジトリのルートで引数なし。`.phpcs.xml.dist`が読まれる）。JS/CSSは変更しない
- ファイルの読み書きは`file_put_contents()`・`rename()`・`scandir()`をそのまま使い、`phpcs:ignore`に理由を書く。`WP_Filesystem`はFTP方式の環境で認証情報を求めるためWP-Cronから使えない
- `TNBU_Storage`で`wp_delete_file()`を使うときは、結果を返さないので削除後に`file_exists()`で確かめて失敗を`error_log()`に残す。`TNBU_Database_Backup`の中の後始末は、既存のコードと同じく確かめない
- 独自の保存先（`TNBU_BACKUP_DIR`）には保護ファイルを書かない。公開チェックもしない
- ファイル名のトークンは16進数（`[0-9a-f]{16}`）。英数字にしない（トークンの中に`auto`が現れると、手動バックアップが世代管理の`-db-auto-`やDropbox側の`db-auto`の部分一致に誤って掛かる）
- readmeの日本語訳（`languages/readme/tiny-backup-ja.po`）は、公開後にGlotPressが新しいreadmeを取り込んでから`/wp-translate-ja`のreadmeの手順で追従させる。この計画では扱わない
- バージョン番号・Changelogは触らない（公開の作業で`/wp-plugin-publish`が行う）

## 前提

検証は`tests/verify.sh`をwpdocker上で実行する。実行前に次を満たしていること。

- `wpdocker-wordpress-1`コンテナが起動していて、`http://localhost:8080`で開ける
- このプラグインがコンテナ内で有効化されている（リポジトリが`/var/www/html/wp-content/plugins/tiny-backup`に直接マウントされている）
- ホストに`wp`（WP-CLI）と`curl`がある

実行はリポジトリのルートから。

```bash
tests/verify.sh
```

DBと実際のHTTPリクエストを必要とするためCIでは回さない。検証用のファイルはDB名の位置に`tnbutest`を使い、本物のバックアップと区別する。各ケースは自分が作ったファイルとオプションを終了時に戻す。

`wp eval-file`は`--require`で渡したPHPファイルをWordPressより前に読み込む。`TNBU_BACKUP_DIR`の検証はこれで定数を定義してから行う（wpdocker上で確認済み）。

## ファイル構成

| ファイル | 役割 |
|---|---|
| `includes/class-tnbu-storage.php`（新規） | 保護ファイル・後片付け・移行・公開チェック・管理画面の通知の組み立て |
| `includes/class-tnbu-core.php` | 保存先の解決（既定 / 定数）、テンプレート定数に`{token}` |
| `includes/class-tnbu-utilities.php` | トークンの生成、`{token}`の展開、既定の保存先の除外 |
| `includes/class-tnbu-database-backup.php` | `ensure_backup_dir()`の呼び出し、ダンプ失敗時の`.sql`削除 |
| `includes/class-tnbu-file-backup.php` | `ensure_backup_dir()`の呼び出し |
| `includes/class-tnbu-cron.php` | 世代管理のglobの修正 |
| `includes/class-tnbu-admin-interface.php` | 通知の表示 |
| `tiny-backup.php` | クラスの読み込みと`TNBU_Storage::init()` |
| `uninstall.php` | 新しいオプションとtransientの削除、コメントの修正 |
| `readme.txt` | 保存先の誤記の修正、FAQの書き直し |
| `languages/tiny-backup.pot`・`tiny-backup-ja.po`・`tiny-backup-ja.mo` | 翻訳の追従 |
| `.phpcs.xml.dist` | `tests/`を対象外にする |
| `tests/verify.sh`・`tests/*.php`（新規） | wpdocker上の実測検証 |

---

### Task 1: 保存先の解決と`TNBU_BACKUP_DIR`定数

**Files:**
- Modify: `includes/class-tnbu-core.php:42-52`（`get_backup_dir()`）
- Modify: `includes/class-tnbu-utilities.php:42-55`（`should_exclude_file()`のバックアップディレクトリ除外）
- Modify: `.phpcs.xml.dist`
- Create: `tests/verify.sh`、`tests/lib.php`、`tests/require-custom-dir.php`、`tests/require-relative-dir.php`、`tests/backup-dir-default.php`、`tests/backup-dir-custom.php`、`tests/backup-dir-relative.php`

**Interfaces:**
- Consumes: 既存の`TNBU_Core::DEFAULT_DIR_SUFFIX`、`TNBU_Utilities::should_exclude_file()`
- Produces:
  - `TNBU_Core::get_default_backup_dir(): string` — `uploads/tiny-backup-datas`の絶対パス
  - `TNBU_Core::get_custom_backup_dir(): string` — `TNBU_BACKUP_DIR`が絶対パスならその値（末尾スラッシュなし）、それ以外は`''`
  - `TNBU_Core::is_custom_backup_dir(): bool`
  - `TNBU_Core::has_invalid_backup_dir_constant(): bool` — 定数が定義されているのに相対パスならtrue
  - `TNBU_Core::get_backup_dir(): string` — 実際に使う保存先（Task 3〜5が使う）
  - `tests/lib.php`の`tnbu_check( $label, $ok, $detail = '' )`と`tnbu_finish()`（以降のすべてのテストが使う）
  - `tests/verify.sh`の`run_case`・`check_http`（以降のTaskがケースを追加する）

- [ ] **Step 1: 検証の土台を作る**

`tests/lib.php`を新規作成する。

```php
<?php
/**
 * 検証スクリプト共通の判定ヘルパー
 *
 * wp eval-fileから読み込む。OK / NGを1行ずつ出力し、tnbu_finish()でNGがあれば終了コード1を返す。
 */

$GLOBALS['tnbu_test_fail'] = 0;

/**
 * 判定結果を1行出力する
 *
 * @param string $label  何を確かめたか
 * @param bool   $ok     成否
 * @param string $detail 失敗時に添える情報
 */
function tnbu_check( $label, $ok, $detail = '' ) {
	if ( ! $ok ) {
		++$GLOBALS['tnbu_test_fail'];
	}
	printf( "%s %s%s\n", $ok ? 'OK ' : 'NG ', $label, ( ! $ok && '' !== $detail ) ? " ({$detail})" : '' );
}

/**
 * NGがあれば終了コード1で終える
 */
function tnbu_finish() {
	if ( $GLOBALS['tnbu_test_fail'] > 0 ) {
		exit( 1 );
	}
}

/**
 * 前回の検証が途中で止まって残した検証用ファイル（tnbutest- / other-tool-dump）を消す
 * 本物のバックアップ（DB名で始まる）には触らない
 *
 * @param string $dir 保存先
 */
function tnbu_test_clean_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $name ) {
		if ( 0 === strpos( $name, 'tnbutest-' ) || 0 === strpos( $name, 'other-tool-dump' ) ) {
			unlink( "$dir/$name" );
		}
	}
}
```

`tests/require-custom-dir.php`を新規作成する（末尾のスラッシュは`untrailingslashit()`の確認のためにわざと付ける）。

```php
<?php
// WordPressを読み込む前にTNBU_BACKUP_DIRを定義する（wp --requireで使う）
define( 'TNBU_BACKUP_DIR', '/tmp/tnbu-custom-backup/' );
```

`tests/require-relative-dir.php`を新規作成する。

```php
<?php
// 相対パスは受け付けないことの確認用（wp --requireで使う）
define( 'TNBU_BACKUP_DIR', 'relative/tiny-backup' );
```

`tests/verify.sh`を新規作成する。

```bash
#!/bin/bash
# Tiny Backupの動作検証（wpdocker上で実測する）
#
# 使い方:
#   tests/verify.sh
#
# 前提:
#   - wpdockerのコンテナ（wpdocker-wordpress-1）が起動していて、http://localhost:8080で開ける
#   - このプラグインがコンテナ内で有効化されている
#   - ホストにwp（WP-CLI）とcurlがある
#
# 既定の保存先（uploads/tiny-backup-datas）にダミーファイルを作って消す。
# 検証用のファイルはDB名の位置にtnbutestを使い、本物のバックアップと区別する。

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

# 引数: ラベル、期待するHTTPステータス、URL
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
```

作成後に実行権限を付ける。

```bash
chmod +x tests/verify.sh
```

`.phpcs.xml.dist`の`<exclude-pattern>*/vendor/*</exclude-pattern>`の直後に次を足す。

```xml
	<!-- tests/はwpdocker上で動かす検証スクリプト。配布物に含めないため対象外 -->
	<exclude-pattern>*/tests/*</exclude-pattern>
```

- [ ] **Step 2: 失敗するテストを書く**

`tests/backup-dir-default.php`を新規作成する。

```php
<?php
/**
 * 定数なしのときの保存先の解決
 */
require_once __DIR__ . '/lib.php';

$upload_dir = wp_upload_dir();
$default    = trailingslashit( $upload_dir['basedir'] ) . 'tiny-backup-datas';

tnbu_check( '定数なし: get_default_backup_dir()はuploads/tiny-backup-datas', TNBU_Core::get_default_backup_dir() === $default, TNBU_Core::get_default_backup_dir() );
tnbu_check( '定数なし: get_backup_dir()は既定の保存先', TNBU_Core::get_backup_dir() === $default, TNBU_Core::get_backup_dir() );
tnbu_check( '定数なし: get_custom_backup_dir()は空', '' === TNBU_Core::get_custom_backup_dir() );
tnbu_check( '定数なし: is_custom_backup_dir()はfalse', ! TNBU_Core::is_custom_backup_dir() );
tnbu_check( '定数なし: has_invalid_backup_dir_constant()はfalse', ! TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_finish();
```

`tests/backup-dir-custom.php`を新規作成する（`require-custom-dir.php`と組で実行する）。

```php
<?php
/**
 * TNBU_BACKUP_DIRに絶対パスを定義したときの保存先の解決
 */
require_once __DIR__ . '/lib.php';

$default = TNBU_Core::get_default_backup_dir();

tnbu_check( '絶対パスの定数: get_backup_dir()は定数の値（末尾スラッシュなし）', '/tmp/tnbu-custom-backup' === TNBU_Core::get_backup_dir(), TNBU_Core::get_backup_dir() );
tnbu_check( '絶対パスの定数: get_custom_backup_dir()も同じ', '/tmp/tnbu-custom-backup' === TNBU_Core::get_custom_backup_dir() );
tnbu_check( '絶対パスの定数: is_custom_backup_dir()はtrue', TNBU_Core::is_custom_backup_dir() );
tnbu_check( '絶対パスの定数: has_invalid_backup_dir_constant()はfalse', ! TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_check( '絶対パスの定数: get_default_backup_dir()は変わらない', $default === trailingslashit( wp_upload_dir()['basedir'] ) . 'tiny-backup-datas' );

// 既定の保存先に残った古いバックアップはファイルバックアップの対象外
wp_mkdir_p( $default );
$legacy = $default . '/tnbutest-20200101-000000-db.sql.zip';
file_put_contents( $legacy, 'dummy' );
tnbu_check( '絶対パスの定数: 既定の保存先のファイルはshould_exclude_file()で除外', TNBU_Utilities::should_exclude_file( $legacy, trailingslashit( WP_CONTENT_DIR ) ) );
unlink( $legacy );

tnbu_finish();
```

`tests/backup-dir-relative.php`を新規作成する（`require-relative-dir.php`と組で実行する）。

```php
<?php
/**
 * TNBU_BACKUP_DIRに相対パスを定義したときは既定の保存先を使う
 */
require_once __DIR__ . '/lib.php';

tnbu_check( '相対パスの定数: get_backup_dir()は既定の保存先', TNBU_Core::get_default_backup_dir() === TNBU_Core::get_backup_dir(), TNBU_Core::get_backup_dir() );
tnbu_check( '相対パスの定数: get_custom_backup_dir()は空', '' === TNBU_Core::get_custom_backup_dir() );
tnbu_check( '相対パスの定数: is_custom_backup_dir()はfalse', ! TNBU_Core::is_custom_backup_dir() );
tnbu_check( '相対パスの定数: has_invalid_backup_dir_constant()はtrue', TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_finish();
```

- [ ] **Step 3: テストを実行して失敗を確認する**

```bash
tests/verify.sh
```

期待: `backup-dir-default.php`で`Call to undefined method TNBU_Core::get_default_backup_dir()`のエラーが出て、最後に`FAILED: 3`。

- [ ] **Step 4: `TNBU_Core`の保存先の解決を実装する**

`includes/class-tnbu-core.php`の`get_backup_dir()`（42〜52行目）を次に置き換える。

```php
	/**
	 * 既定のバックアップディレクトリのパスを取得する
	 * wp_upload_dir()のuploads配下にDEFAULT_DIR_SUFFIXを付けたもの
	 *
	 * @return string 既定のバックアップディレクトリの絶対パス
	 */
	public static function get_default_backup_dir() {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['basedir'] ) . self::DEFAULT_DIR_SUFFIX;
	}

	/**
	 * wp-config.phpのTNBU_BACKUP_DIRで指定された保存先を取得する
	 * 絶対パスのときだけ採用する。リクエストの種類ごとにカレントディレクトリが変わり、
	 * 相対パスでは保存先が定まらないため
	 *
	 * @return string 保存先の絶対パス（末尾のスラッシュなし）。指定がない・使えないときは空文字列
	 */
	public static function get_custom_backup_dir() {
		if ( ! defined( 'TNBU_BACKUP_DIR' ) ) {
			return '';
		}
		$dir = trim( (string) TNBU_BACKUP_DIR );
		if ( '' === $dir || ! path_is_absolute( $dir ) ) {
			return '';
		}
		return untrailingslashit( $dir );
	}

	/**
	 * 独自の保存先（TNBU_BACKUP_DIR）を使っているか
	 *
	 * @return bool
	 */
	public static function is_custom_backup_dir() {
		return '' !== self::get_custom_backup_dir();
	}

	/**
	 * TNBU_BACKUP_DIRが定義されているのに使えない値（相対パス）か
	 * 管理画面で注意を出すために使う
	 *
	 * @return bool
	 */
	public static function has_invalid_backup_dir_constant() {
		if ( ! defined( 'TNBU_BACKUP_DIR' ) ) {
			return false;
		}
		$dir = trim( (string) TNBU_BACKUP_DIR );
		return '' !== $dir && ! path_is_absolute( $dir );
	}

	/**
	 * バックアップディレクトリのパスを取得する
	 * TNBU_BACKUP_DIRが絶対パスで定義されていればそれを、なければ既定の保存先を返す
	 *
	 * @return string バックアップディレクトリの絶対パス
	 */
	public static function get_backup_dir() {
		$custom = self::get_custom_backup_dir();
		return '' !== $custom ? $custom : self::get_default_backup_dir();
	}
```

- [ ] **Step 5: `should_exclude_file()`が既定の保存先も除外するようにする**

`includes/class-tnbu-utilities.php`の42〜55行目（`// バックアップディレクトリ除外（自己再帰防止強化）`から`}`まで）を次に置き換える。

```php
		// バックアップディレクトリ除外（自己再帰防止強化）
		// TNBU_BACKUP_DIRを使っていても、既定の保存先に残った古いバックアップをZIPに入れないよう両方を除外する
		$real_file_path = realpath( $file_path );
		if ( $real_file_path ) {
			$normalized_file = wp_normalize_path( $real_file_path );
			$backup_dirs     = array_unique( array( TNBU_Core::get_backup_dir(), TNBU_Core::get_default_backup_dir() ) );
			foreach ( $backup_dirs as $backup_dir ) {
				$real_backup_dir = realpath( $backup_dir );
				if ( ! $real_backup_dir ) {
					continue;
				}
				// 正規化されたパスで比較（より安全）
				if ( strpos( $normalized_file, wp_normalize_path( $real_backup_dir ) ) === 0 ) {
					return true;
				}
			}
		}
```

- [ ] **Step 6: テストとlintを通す**

```bash
tests/verify.sh
```

期待: すべて`OK`、最後に`ALL OK`。

```bash
php -l includes/class-tnbu-core.php && php -l includes/class-tnbu-utilities.php && phpcs
```

期待: `No syntax errors detected`が2回、phpcsは指摘なし。

- [ ] **Step 7: コミット**

```bash
git add .phpcs.xml.dist includes/class-tnbu-core.php includes/class-tnbu-utilities.php tests/
git commit -m "$(cat <<'EOF'
保存先の解決をTNBU_Coreにまとめ、TNBU_BACKUP_DIR定数に対応する

wp-config.phpで絶対パスを定義すれば公開ディレクトリの外に保存できるようにした。
定数を使っていても、既定の保存先に残った古いバックアップは
ファイルバックアップの対象から外す。
wpdocker上で実測する検証スクリプトをtests/に置く。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 2: ファイル名のトークンと世代管理の修正

**Files:**
- Modify: `includes/class-tnbu-core.php:25-26, 75-76`（テンプレート定数）
- Modify: `includes/class-tnbu-utilities.php:132-149`（`replace_template_vars()`）
- Modify: `includes/class-tnbu-database-backup.php:49-54`（ダンプ失敗時）
- Modify: `includes/class-tnbu-cron.php:331-340`（`cleanup_old_backups()`のglob）
- Create: `tests/filename-token.php`、`tests/manual-backup.php`、`tests/cron-generations.php`
- Modify: `tests/verify.sh`

**Interfaces:**
- Consumes: Task 1の`tests/lib.php`、`TNBU_Core::get_backup_dir()`
- Produces:
  - `TNBU_Utilities::generate_filename_token(): string` — `[0-9a-f]{16}`（Task 4の移行が使う）
  - テンプレート定数は`{db}-{date}-db-{token}`・`{db}-{date}-files-{token}`・`{db}-{date}-db-auto-{token}`・`{db}-{date}-files-auto-{token}`
  - `replace_template_vars()`が`{token}`を展開する

- [ ] **Step 1: 失敗するテストを書く**

`tests/filename-token.php`を新規作成する。

```php
<?php
/**
 * ファイル名のトークンとテンプレートの展開
 */
require_once __DIR__ . '/lib.php';

$token = TNBU_Utilities::generate_filename_token();
tnbu_check( 'トークンは16桁の16進数', 1 === preg_match( '/^[0-9a-f]{16}$/', $token ), $token );
tnbu_check( 'トークンは毎回変わる', $token !== TNBU_Utilities::generate_filename_token() );

$db = preg_quote( DB_NAME, '/' );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_DB_FILENAME_TEMPLATE );
tnbu_check( 'DB: {db}-{date}-db-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-[0-9a-f]{16}$/", $name ), $name );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_FILES_FILENAME_TEMPLATE );
tnbu_check( 'ファイル: {db}-{date}-files-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-files-[0-9a-f]{16}$/", $name ), $name );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_AUTO_DB_FILENAME_TEMPLATE );
tnbu_check( '自動DB: {db}-{date}-db-auto-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-auto-[0-9a-f]{16}$/", $name ), $name );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_AUTO_FILES_FILENAME_TEMPLATE );
tnbu_check( '自動ファイル: {db}-{date}-files-auto-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-files-auto-[0-9a-f]{16}$/", $name ), $name );

tnbu_finish();
```

`tests/manual-backup.php`を新規作成する。手動バックアップを実際に実行して、できたファイルの名前と、作業ファイルが残らないことを確かめる。

```php
<?php
/**
 * 手動バックアップの実行（実際にDBとファイルをバックアップする）
 */
require_once __DIR__ . '/lib.php';

$backup_dir = TNBU_Core::get_backup_dir();
$db         = preg_quote( DB_NAME, '/' );

// 検証用の対象フォルダー（小さいファイル1つ）
$target_dir = trailingslashit( WP_CONTENT_DIR ) . 'uploads/tnbutest-files';
wp_mkdir_p( $target_dir );
file_put_contents( $target_dir . '/hello.txt', 'hello' );

$created = array();

$result = TNBU_Database_Backup::perform_backup();
tnbu_check( 'DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	$created[] = $result;
	tnbu_check( 'DBバックアップは保存先に置かれる', 0 === strpos( $result, trailingslashit( $backup_dir ) ), $result );
	tnbu_check( 'DBバックアップの名前はトークン付き', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-[0-9a-f]{16}\.sql\.zip$/", basename( $result ) ), basename( $result ) );
	tnbu_check( 'DBバックアップの平文の.sqlは残らない', ! file_exists( preg_replace( '/\.zip$/', '', $result ) ) );
	tnbu_check( 'DBバックアップの.partは残らない', ! file_exists( $result . '.part' ) );
}

$result = TNBU_File_Backup::perform_files_backup_selected( array( 'uploads/tnbutest-files' ) );
tnbu_check( 'ファイルバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	$created[] = $result;
	tnbu_check( 'ファイルバックアップの名前はトークン付き', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-files-[0-9a-f]{16}\.zip$/", basename( $result ) ), basename( $result ) );
	tnbu_check( 'ファイルバックアップの.partは残らない', ! file_exists( $result . '.part' ) );
}

// 後始末
foreach ( $created as $f ) {
	unlink( $f );
}
unlink( $target_dir . '/hello.txt' );
rmdir( $target_dir );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();
```

`tests/cron-generations.php`を新規作成する。自動バックアップを3回ずつ実行し、保存数（2）だけ残ることを確かめる。files-autoの世代管理が一度も動いていなかったバグの修正確認を兼ねる。

```php
<?php
/**
 * 自動バックアップの世代管理（DB・ファイルとも保存数2で3回実行する）
 */
require_once __DIR__ . '/lib.php';

$backup_dir = TNBU_Core::get_backup_dir();
$saved      = get_option( TNBU_Core::OPTION_KEY );

// 検証用の対象フォルダー（小さいファイル1つ）
$target_dir = trailingslashit( WP_CONTENT_DIR ) . 'uploads/tnbutest-files';
wp_mkdir_p( $target_dir );
file_put_contents( $target_dir . '/hello.txt', 'hello' );

// 手動バックアップの名前は世代管理の対象外であること（消えずに残る）
wp_mkdir_p( $backup_dir );
tnbu_test_clean_dir( $backup_dir );
$manual = trailingslashit( $backup_dir ) . 'tnbutest-20200101-000000-db-0123456789abcdef.sql.zip';
file_put_contents( $manual, 'dummy' );

// 後始末で「この検証が作ったファイル」だけを消すため、実行前の一覧を控える
$before = array_flip( scandir( $backup_dir ) );

$opts                                      = wp_parse_args( is_array( $saved ) ? $saved : array(), TNBU_Core::defaults() );
$opts['auto_backup_db_schedule']           = 'daily';
$opts['auto_backup_files_schedule']        = 'daily';
$opts['auto_backup_db_max_generations']    = 2;
$opts['auto_backup_files_max_generations'] = 2;
$opts['selected_items']                    = array( 'uploads/tnbutest-files' );
$opts['dropbox_use']                       = false;
$opts['auto_backup_email_failure']         = false;
update_option( TNBU_Core::OPTION_KEY, $opts );
TNBU_Core::get_options( true );

for ( $i = 0; $i < 3; $i++ ) {
	TNBU_Cron::run_db_backup();
	TNBU_Cron::run_files_backup();
	sleep( 1 ); // 更新日時で並べるため
}

$db_files    = glob( trailingslashit( $backup_dir ) . '*-db-auto-*.zip' );
$files_files = glob( trailingslashit( $backup_dir ) . '*-files-auto-*.zip' );
tnbu_check( 'DBの自動バックアップは保存数（2）だけ残る', 2 === count( $db_files ), (string) count( $db_files ) );
tnbu_check( 'ファイルの自動バックアップは保存数（2）だけ残る', 2 === count( $files_files ), (string) count( $files_files ) );
foreach ( array_merge( $db_files, $files_files ) as $f ) {
	tnbu_check( 'トークン付きの名前: ' . basename( $f ), 1 === preg_match( '/-(?:db|files)-auto-[0-9a-f]{16}(?:\.sql)?\.zip$/', basename( $f ) ) );
}
tnbu_check( '手動バックアップは世代管理で消えない', file_exists( $manual ) );

// 後始末（実行前になかったファイルは、名前の形式にかかわらずこの検証が作ったもの）
foreach ( scandir( $backup_dir ) as $name ) {
	if ( ! isset( $before[ $name ] ) && is_file( "$backup_dir/$name" ) ) {
		unlink( "$backup_dir/$name" );
	}
}
unlink( $manual );
unlink( $target_dir . '/hello.txt' );
rmdir( $target_dir );
if ( false === $saved ) {
	delete_option( TNBU_Core::OPTION_KEY );
} else {
	update_option( TNBU_Core::OPTION_KEY, $saved );
}
TNBU_Core::get_options( true );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();
```

`tests/verify.sh`の`echo "=== 保存先の解決 ==="`のブロックの後に次を足す。

```bash
echo
echo "=== ファイル名のトークン ==="
run_case filename-token.php
run_case manual-backup.php
run_case cron-generations.php
```

- [ ] **Step 2: テストを実行して失敗を確認する**

```bash
tests/verify.sh
```

期待: `filename-token.php`で`Call to undefined method TNBU_Utilities::generate_filename_token()`、`manual-backup.php`で名前の判定が`NG`（トークンがない）、`cron-generations.php`でDB・ファイルとも「保存数（2）だけ残る」が`NG`（旧形式の名前はトークン付きのglobに一致せず0と数えられる）。

管理画面からのダウンロードは、ダウンロード処理（`handle_download_backup()`）を変えていないので自動では確かめない。目視する場合は、実装後に`http://localhost:8080/wp-admin/tools.php?page=tnbu`でバックアップを実行し、一覧の「ダウンロード」でトークン付きの名前のZIPが落ちてくることを見る。

- [ ] **Step 3: トークンの生成とテンプレートを実装する**

`includes/class-tnbu-utilities.php`の`replace_template_vars()`（132〜149行目）を次に置き換える。

```php
	/**
	 * ファイル名に付けるランダムなトークンを生成する
	 *
	 * 16桁の16進数（64ビット）。wp_rand()はrandom_int()を使うため推測できない。
	 * 英数字ではなく16進数にするのは、トークンの中にautoという並びが現れないようにするため。
	 * 現れると、手動バックアップが世代管理の「-db-auto-」やDropbox側の「db-auto」の部分一致に誤って掛かる。
	 *
	 * @return string 16桁の16進数（小文字）
	 */
	public static function generate_filename_token() {
		$token = '';
		for ( $i = 0; $i < 16; $i++ ) {
			$token .= dechex( wp_rand( 0, 15 ) );
		}
		return $token;
	}

	/**
	 * ファイル名テンプレート内の変数を実際の値に置換する
	 *
	 * @param string $template テンプレート文字列
	 * @return string 置換された文字列
	 */
	public static function replace_template_vars( $template ) {
		$date     = current_time( 'Ymd-His' );
		$db       = defined( 'DB_NAME' ) ? DB_NAME : 'wp';
		$replaced = strtr(
			$template,
			array(
				'{date}'  => $date,
				'{db}'    => $db,
				'{token}' => self::generate_filename_token(),
			)
		);
		return $replaced;
	}
```

`includes/class-tnbu-core.php`の25〜26行目を次に置き換える。

```php
	// {token}は推測できない16桁の16進数。保存先がWebから読める環境でもファイル名を当てられないようにする
	const DEFAULT_DB_FILENAME_TEMPLATE    = '{db}-{date}-db-{token}';
	const DEFAULT_FILES_FILENAME_TEMPLATE = '{db}-{date}-files-{token}';
```

同じファイルの75〜76行目を次に置き換える。

```php
	const DEFAULT_AUTO_DB_FILENAME_TEMPLATE    = '{db}-{date}-db-auto-{token}';
	const DEFAULT_AUTO_FILES_FILENAME_TEMPLATE = '{db}-{date}-files-auto-{token}';
```

- [ ] **Step 4: 世代管理のglobを直す**

`includes/class-tnbu-cron.php`の`cleanup_old_backups()`にある次の行（337行目）を置き換える。

置き換え前:

```php
		$files = glob( $backup_dir . '/*-' . $type . '.*.zip' );
```

置き換え後:

```php
		// 名前は「{db}-{date}-db-auto-{token}.sql.zip」「{db}-{date}-files-auto-{token}.zip」。
		// 手動バックアップには「-db-auto-」「-files-auto-」が現れないので誤って消さない
		$files = glob( $backup_dir . '/*-' . $type . '-*.zip' );
```

- [ ] **Step 5: ダンプ失敗時に平文の`.sql`を消す**

`includes/class-tnbu-database-backup.php`の51〜54行目を次に置き換える。

```php
		$php_dump = self::dump_database_with_php( $sql_path );
		if ( is_wp_error( $php_dump ) ) {
			// 途中まで書いた平文のSQLを保存先に残さない
			wp_delete_file( $sql_path );
			return $php_dump;
		}
```

- [ ] **Step 6: テストとlintを通す**

```bash
tests/verify.sh
```

期待: すべて`OK`、最後に`ALL OK`。`cron-generations.php`は実際にバックアップを6回作るので数十秒かかる。

```bash
php -l includes/class-tnbu-core.php && php -l includes/class-tnbu-utilities.php && php -l includes/class-tnbu-cron.php && php -l includes/class-tnbu-database-backup.php && phpcs
```

期待: `No syntax errors detected`が4回、phpcsは指摘なし。

- [ ] **Step 7: コミット**

```bash
git add includes/class-tnbu-core.php includes/class-tnbu-utilities.php includes/class-tnbu-cron.php includes/class-tnbu-database-backup.php tests/
git commit -m "$(cat <<'EOF'
バックアップのファイル名に推測できないトークンを付ける

保存先がWebから読める環境でも、日時の総当たりでファイル名を当てられないよう
16桁の16進数のトークンを末尾に付ける。作業中の.sqlと.partも同じ名前から作る。
ダンプに失敗したときは平文の.sqlを削除する。
あわせて、自動ファイルバックアップの世代管理のglobが実際のファイル名に
一致しておらず、古いファイルが一度も削除されていなかったのを直す。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 3: `TNBU_Storage`の保護ファイルと後片付け

**Files:**
- Create: `includes/class-tnbu-storage.php`
- Modify: `tiny-backup.php:23-31`（クラスの読み込み）
- Modify: `includes/class-tnbu-core.php`（`on_activate()`の`wp_mkdir_p()`）
- Modify: `includes/class-tnbu-database-backup.php:34-38`
- Modify: `includes/class-tnbu-file-backup.php:31-35`
- Create: `tests/storage-protect.php`
- Modify: `tests/verify.sh`

**Interfaces:**
- Consumes: `TNBU_Core::get_backup_dir()`、`TNBU_Core::is_custom_backup_dir()`、`TNBU_Utilities::ensure_directory()`
- Produces:
  - `TNBU_Storage::ensure_backup_dir(): true|WP_Error` — 保存先の確保＋保護ファイル＋後片付け（Task 5の通知が使う）
  - `TNBU_Storage::ACCESS_CHECK_FILE = 'tnbu-access-check.txt'`、`ACCESS_CHECK_MARKER = 'tiny-backup-access-check'`（Task 5が使う）
  - `TNBU_Storage::WORK_FILE_PATTERN`（正規表現）
  - 非公開の`write_protection_files( $dir )`と`cleanup_work_files( $dir )`（Task 4の移行が使う）

- [ ] **Step 1: 失敗するテストを書く**

`tests/storage-protect.php`を新規作成する。

```php
<?php
/**
 * 保護ファイルの設置と作業ファイルの後片付け
 */
require_once __DIR__ . '/lib.php';

$dir = TNBU_Core::get_default_backup_dir();
wp_mkdir_p( $dir );
tnbu_test_clean_dir( $dir );

// 保護ファイルがない状態から始める
foreach ( array( '.htaccess', 'index.php', 'tnbu-access-check.txt' ) as $name ) {
	if ( file_exists( "$dir/$name" ) ) {
		unlink( "$dir/$name" );
	}
}

// 作業ファイルのダミー: 2日前（消える）、1時間前（残る）、最終ZIP（残る）、パターン外（残る）
$old_sql   = "$dir/tnbutest-20200101-000000-db.sql";
$old_part  = "$dir/tnbutest-20200101-000000-files-auto.zip.part.abc123.part";
$new_sql   = "$dir/tnbutest-20200101-000001-db-0123456789abcdef.sql";
$final_zip = "$dir/tnbutest-20200101-000000-db.sql.zip";
$other     = "$dir/other-tool-dump.sql";
foreach ( array( $old_sql, $old_part, $new_sql, $final_zip, $other ) as $f ) {
	file_put_contents( $f, 'dummy' );
}
touch( $old_sql, time() - 2 * DAY_IN_SECONDS );
touch( $old_part, time() - 2 * DAY_IN_SECONDS );
touch( $new_sql, time() - HOUR_IN_SECONDS );
touch( $final_zip, time() - 2 * DAY_IN_SECONDS );
touch( $other, time() - 2 * DAY_IN_SECONDS );

$result = TNBU_Storage::ensure_backup_dir();
tnbu_check( 'ensure_backup_dir()はtrue', true === $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
tnbu_check( '.htaccessができる', file_exists( "$dir/.htaccess" ) );
tnbu_check( '.htaccessはRequire all deniedとDeny from allを含む', false !== strpos( (string) file_get_contents( "$dir/.htaccess" ), 'Require all denied' ) && false !== strpos( (string) file_get_contents( "$dir/.htaccess" ), 'Deny from all' ) );
tnbu_check( 'index.phpができる', file_exists( "$dir/index.php" ) );
tnbu_check( '公開チェック用ファイルができ、目印を含む', 'tiny-backup-access-check' === trim( (string) file_get_contents( "$dir/tnbu-access-check.txt" ) ) );
tnbu_check( '2日前の.sqlは消える', ! file_exists( $old_sql ) );
tnbu_check( '2日前のlibzipの一時ファイルは消える', ! file_exists( $old_part ) );
tnbu_check( '1時間前の.sqlは残る', file_exists( $new_sql ) );
tnbu_check( '最終ZIPは残る', file_exists( $final_zip ) );
tnbu_check( 'パターンに合わない古いファイルは残る', file_exists( $other ) );

// 既存の.htaccessは上書きしない
file_put_contents( "$dir/.htaccess", "# custom\n" );
TNBU_Storage::ensure_backup_dir();
tnbu_check( '既存の.htaccessは上書きしない', "# custom\n" === file_get_contents( "$dir/.htaccess" ) );

// 後始末（.htaccessは作り直す）
unlink( "$dir/.htaccess" );
TNBU_Storage::ensure_backup_dir();
foreach ( array( $new_sql, $final_zip, $other ) as $f ) {
	if ( file_exists( $f ) ) {
		unlink( $f );
	}
}

tnbu_finish();
```

`tests/verify.sh`の`=== ファイル名のトークン ===`のブロックの後に次を足す。ZIPと保護ファイルとディレクトリへの直接アクセスが403になることをホストのcurlで確かめる。

```bash
echo
echo "=== 保護ファイル ==="
run_case storage-protect.php
docker exec "$CONTAINER" sh -c "echo dummy > $BACKUP_DIR/tnbutest-http-check.zip"
check_http "ZIPへの直接アクセスは403" 403 "$BACKUP_URL/tnbutest-http-check.zip"
check_http "公開チェック用ファイルへの直接アクセスは403" 403 "$BACKUP_URL/tnbu-access-check.txt"
check_http "ディレクトリへの直接アクセスは403" 403 "$BACKUP_URL/"
docker exec "$CONTAINER" rm -f "$BACKUP_DIR/tnbutest-http-check.zip"
```

- [ ] **Step 2: テストを実行して失敗を確認する**

```bash
tests/verify.sh
```

期待: `storage-protect.php`で`Class "TNBU_Storage" not found`、「ZIPへの直接アクセスは403」が`got=200`で`NG`。

- [ ] **Step 3: `TNBU_Storage`を作る**

`includes/class-tnbu-storage.php`を新規作成する。

```php
<?php
/**
 * バックアップ保存先の保護クラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * バックアップ保存先の保護・後片付け・移行・公開チェックをまとめて受け持つクラス
 *
 * 既定の保存先（uploads/tiny-backup-datas）に.htaccessとindex.phpを置いてWebからのアクセスを止め、
 * 失敗したバックアップの作業ファイルを削除する。
 */
class TNBU_Storage {

	/** 公開チェック用のファイル名と、その中身の目印 */
	const ACCESS_CHECK_FILE   = 'tnbu-access-check.txt';
	const ACCESS_CHECK_MARKER = 'tiny-backup-access-check';

	/** 作業ファイル（.sql / .part）をこの秒数（1日）より古ければ削除する */
	const WORK_FILE_MAX_AGE = 86400;

	/**
	 * 作業ファイルの名前のパターン（旧形式・新形式の両方）
	 * 例: wordpress-20260926-120000-db.sql
	 *     wordpress-20260926-120000-db-3f9a1c0b7e2d4a61.sql.zip.part
	 *     wordpress-20260926-120000-files-auto.zip.part.xe7yqu.part（libzipがclose()中に作る一時ファイル）
	 * 最終のZIP（.sql.zip / .zip）には一致しない
	 */
	const WORK_FILE_PATTERN = '/^.+-\d{8}-\d{6}-(?:db|files)(?:-auto)?(?:-[0-9a-f]{16})?(?:\.sql|(?:\.sql)?\.zip\.part(?:\.[A-Za-z0-9]{6}(?:\.part)?)?)$/';

	/**
	 * 保存先を用意し、保護ファイルを置き、古い作業ファイルを削除する
	 * バックアップの前と、管理画面を開いたときに呼ぶ
	 *
	 * @return true|WP_Error 保存先を作れない・書き込めないときはWP_Error
	 */
	public static function ensure_backup_dir() {
		$dir    = TNBU_Core::get_backup_dir();
		$result = TNBU_Utilities::ensure_directory( $dir );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// 独自の保存先（TNBU_BACKUP_DIR）には保護ファイルを書かない。
		// 既存のディレクトリを指定されたとき、全拒否の.htaccessでサイトを壊さないため
		if ( ! TNBU_Core::is_custom_backup_dir() ) {
			self::write_protection_files( $dir );
		}
		self::cleanup_work_files( $dir );
		return true;
	}

	/**
	 * 保護ファイル（.htaccess / index.php / 公開チェック用ファイル）を置く
	 * すでにあるものは上書きしない
	 *
	 * @param string $dir 保存先の絶対パス
	 */
	private static function write_protection_files( $dir ) {
		$files = array(
			'.htaccess'             => self::get_htaccess_content(),
			'index.php'             => "<?php\n// Silence is golden.\n",
			self::ACCESS_CHECK_FILE => self::ACCESS_CHECK_MARKER . "\n",
		);
		foreach ( $files as $name => $content ) {
			$path = trailingslashit( $dir ) . $name;
			if ( file_exists( $path ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_FilesystemはFTP方式の環境で認証情報を求めWP-Cronから使えないため直接書く。失敗は戻り値で判定する
			if ( false === @file_put_contents( $path, $content ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 管理画面のないWP-Cronからも呼ばれるため
				error_log( 'Tiny Backup: could not write protection file: ' . $path );
			}
		}
	}

	/**
	 * .htaccessの中身（Apache 2.2 / 2.4の両方で全拒否）
	 *
	 * @return string
	 */
	private static function get_htaccess_content() {
		return "# Tiny Backup: deny web access to backup files.\n"
			. "<IfModule mod_authz_core.c>\n"
			. "\tRequire all denied\n"
			. "</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n"
			. "\tOrder deny,allow\n"
			. "\tDeny from all\n"
			. "</IfModule>\n";
	}

	/**
	 * 失敗したバックアップの作業ファイル（.sql / .part）のうち、1日より古いものを削除する
	 * 名前のパターンで絞るため、ほかのツールのファイルは消さない。
	 * 実行中のバックアップのファイルは更新日時が新しいので対象にならない
	 *
	 * @param string $dir 保存先の絶対パス
	 */
	private static function cleanup_work_files( $dir ) {
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読めないときは警告を出さず戻り値で判定する
		if ( ! is_array( $entries ) ) {
			return;
		}
		$threshold = time() - self::WORK_FILE_MAX_AGE;
		foreach ( $entries as $name ) {
			if ( ! preg_match( self::WORK_FILE_PATTERN, $name ) ) {
				continue;
			}
			$path = trailingslashit( $dir ) . $name;
			if ( ! is_file( $path ) ) {
				continue;
			}
			$mtime = filemtime( $path );
			if ( false === $mtime || $mtime > $threshold ) {
				continue;
			}
			wp_delete_file( $path );
			if ( file_exists( $path ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 管理画面のないWP-Cronからも呼ばれるため
				error_log( 'Tiny Backup: could not delete stale work file: ' . $path );
			}
		}
	}
}
```

`tiny-backup.php`の`require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-utilities.php';`の直後に次を足す。

```php
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-storage.php';
```

- [ ] **Step 4: バックアップと有効化の処理から呼ぶ**

`includes/class-tnbu-database-backup.php`の34〜38行目を次に置き換える。

```php
		$abs_dir   = TNBU_Core::get_backup_dir();
		$dir_check = TNBU_Storage::ensure_backup_dir();
		if ( is_wp_error( $dir_check ) ) {
			return $dir_check;
		}
```

`includes/class-tnbu-file-backup.php`の31〜35行目を次に置き換える。

```php
		$backup_dir = TNBU_Core::get_backup_dir();
		$ensure     = TNBU_Storage::ensure_backup_dir();
		if ( is_wp_error( $ensure ) ) {
			return $ensure;
		}
```

`includes/class-tnbu-core.php`の`on_activate()`にある次の3行を置き換える。

置き換え前:

```php
		// Ensure directory exists
		$abs_dir = self::get_backup_dir();
		wp_mkdir_p( $abs_dir );
```

置き換え後:

```php
		// 保存先を作り、保護ファイル（.htaccess / index.php）を置く
		$ensure = TNBU_Storage::ensure_backup_dir();
		if ( is_wp_error( $ensure ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 有効化時は画面に出せないため
			error_log( 'Tiny Backup: ' . $ensure->get_error_message() );
		}
```

- [ ] **Step 5: テストとlintを通す**

```bash
tests/verify.sh
```

期待: すべて`OK`、最後に`ALL OK`。

```bash
php -l includes/class-tnbu-storage.php && php -l tiny-backup.php && php -l includes/class-tnbu-core.php && php -l includes/class-tnbu-database-backup.php && php -l includes/class-tnbu-file-backup.php && phpcs
```

期待: `No syntax errors detected`が5回、phpcsは指摘なし。

- [ ] **Step 6: コミット**

```bash
git add includes/class-tnbu-storage.php tiny-backup.php includes/class-tnbu-core.php includes/class-tnbu-database-backup.php includes/class-tnbu-file-backup.php tests/
git commit -m "$(cat <<'EOF'
保存先に.htaccessとindex.phpを置き、古い作業ファイルを削除する

既定の保存先に全拒否の.htaccess、空のindex.php、公開チェック用のファイルを置く。
有効化時とバックアップのたびに、なければ作る。
失敗したバックアップが残した.sqlと.partは1日より古ければ削除する。
TNBU_BACKUP_DIRで指定した独自の保存先には、既存のディレクトリを
壊さないよう保護ファイルを書かない。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 4: 既存サイトの移行

**Files:**
- Modify: `includes/class-tnbu-storage.php`（定数と`init()`・`maybe_migrate()`・`rename_legacy_files()`を追加。`cleanup_work_files()`の`scandir()`失敗時のログを追加）
- Modify: `tiny-backup.php:34-37`（`TNBU_Storage::init()`）
- Create: `tests/storage-migrate.php`
- Modify: `tests/verify.sh`

**Interfaces:**
- Consumes: Task 3の`write_protection_files()`・`cleanup_work_files()`、Task 2の`TNBU_Utilities::generate_filename_token()`
- Produces:
  - `TNBU_Storage::STORAGE_VERSION = 1`、`TNBU_Storage::OPTION_VERSION = 'tnbu_storage_version'`（Task 6のuninstallが使う）
  - `TNBU_Storage::init()` — `init`アクションに`maybe_migrate()`を登録
  - `TNBU_Storage::maybe_migrate()` — 公開メソッド（テストが直接呼ぶ）
  - `TNBU_Storage::LEGACY_NAME_PATTERN`

- [ ] **Step 1: 失敗するテストを書く**

`tests/storage-migrate.php`を新規作成する。

```php
<?php
/**
 * 旧形式の名前のファイルの移行
 */
require_once __DIR__ . '/lib.php';

$dir = TNBU_Core::get_default_backup_dir();
wp_mkdir_p( $dir );
tnbu_test_clean_dir( $dir );
$past = strtotime( '2020-01-01 00:00:00' );

/**
 * 保存先にあるtnbutest-のファイル名のうち、正規表現に一致するものを返す
 *
 * @param string $dir     保存先
 * @param string $pattern 正規表現
 * @return array
 */
function tnbu_test_find( $dir, $pattern ) {
	$found = array();
	foreach ( scandir( $dir ) as $name ) {
		if ( preg_match( $pattern, $name ) ) {
			$found[] = $name;
		}
	}
	return $found;
}

$legacy = array(
	'tnbutest-20200101-000000-db.sql.zip',
	'tnbutest-20200101-000000-files.zip',
	'tnbutest-20200101-000000-db-auto.sql.zip',
	'tnbutest-20200101-000000-files-auto.zip',
	'tnbutest-20200101-000001-db.sql', // 1時間前の作業ファイル（残してリネーム）
);
$stale  = array(
	'tnbutest-20200101-000002-db.sql', // 2日前（消える）
	'tnbutest-20200101-000002-files.zip.part.abc123.part', // 2日前（消える）
);
$modern = 'tnbutest-20200101-000003-db-0123456789abcdef.sql.zip'; // 新形式（そのまま）
$other  = 'other-tool-dump.sql.zip'; // 対象外（そのまま）

foreach ( array_merge( $legacy, $stale, array( $modern, $other ) ) as $name ) {
	file_put_contents( "$dir/$name", 'dummy' );
	touch( "$dir/$name", $past );
}
touch( "$dir/{$legacy[4]}", time() - HOUR_IN_SECONDS );
if ( file_exists( "$dir/.htaccess" ) ) {
	unlink( "$dir/.htaccess" );
}

delete_option( TNBU_Storage::OPTION_VERSION );
TNBU_Storage::maybe_migrate();

tnbu_check( 'バージョンが記録される', TNBU_Storage::STORAGE_VERSION === (int) get_option( TNBU_Storage::OPTION_VERSION ), (string) get_option( TNBU_Storage::OPTION_VERSION ) );
tnbu_check( '.htaccessができる', file_exists( "$dir/.htaccess" ) );
foreach ( $stale as $name ) {
	tnbu_check( "古い作業ファイルが消える: $name", ! file_exists( "$dir/$name" ) );
}
foreach ( $legacy as $name ) {
	tnbu_check( "旧形式の名前がなくなる: $name", ! file_exists( "$dir/$name" ) );
}

$renamed = tnbu_test_find( $dir, '/^tnbutest-\d{8}-\d{6}-(?:db|files)(?:-auto)?-[0-9a-f]{16}(?:\.sql\.zip|\.zip|\.sql)$/' );
tnbu_check( 'トークン付きの名前が旧形式の5つ＋新形式の1つ', 6 === count( $renamed ), implode( ',', $renamed ) );
tnbu_check( '新形式の名前はそのまま', file_exists( "$dir/$modern" ) );
tnbu_check( '対象外のファイルはそのまま', file_exists( "$dir/$other" ) );

$db_zip = tnbu_test_find( $dir, '/^tnbutest-20200101-000000-db-[0-9a-f]{16}\.sql\.zip$/' );
tnbu_check( 'DBのZIPは1つだけリネームされる', 1 === count( $db_zip ), implode( ',', $db_zip ) );
tnbu_check( 'リネーム後も更新日時が変わらない', 1 === count( $db_zip ) && filemtime( "$dir/{$db_zip[0]}" ) === $past );
$auto_zip = tnbu_test_find( $dir, '/^tnbutest-20200101-000000-db-auto-[0-9a-f]{16}\.sql\.zip$/' );
tnbu_check( '自動バックアップは-db-auto-を保ってリネームされる', 1 === count( $auto_zip ), implode( ',', $auto_zip ) );

// 2回目は何もしない（バージョンが記録済み）
$before = scandir( $dir );
TNBU_Storage::maybe_migrate();
tnbu_check( '2回目は名前が変わらない', $before === scandir( $dir ) );

// 後始末
foreach ( scandir( $dir ) as $name ) {
	if ( 0 === strpos( $name, 'tnbutest-' ) || $name === $other ) {
		unlink( "$dir/$name" );
	}
}

tnbu_finish();
```

`tests/verify.sh`の`=== 保護ファイル ===`のブロックの後に次を足す。

```bash
echo
echo "=== 既存ファイルの移行 ==="
run_case storage-migrate.php
```

- [ ] **Step 2: テストを実行して失敗を確認する**

```bash
tests/verify.sh
```

期待: `storage-migrate.php`で`Undefined constant TNBU_Storage::OPTION_VERSION`のエラー。

- [ ] **Step 3: 移行処理を実装する**

`includes/class-tnbu-storage.php`の`const WORK_FILE_PATTERN = ...;`の直後に次を足す。

```php

	/** 保存形式のバージョン。上げるとmaybe_migrate()が走る */
	const STORAGE_VERSION = 1;
	const OPTION_VERSION  = 'tnbu_storage_version';

	/**
	 * 旧形式（トークンなし）の名前のパターン
	 * 1番目のグループの直後にトークンを挿入する。新形式の名前には一致しない
	 * （トークンにハイフンが含まれないため、「-db」の直後に拡張子が来る形にならない）
	 */
	const LEGACY_NAME_PATTERN = '/^(.+-\d{8}-\d{6}-(?:db|files)(?:-auto)?)(\.sql\.zip|\.zip|\.sql|(?:\.sql)?\.zip\.part(?:\.[A-Za-z0-9]{6}(?:\.part)?)?)$/';

	/**
	 * フックを登録する
	 * 管理画面を開かずWP-Cronだけで動いているサイトでも移行が走るよう、initで判定する
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_migrate' ) );
	}

	/**
	 * 保存形式が古ければ移行する（プラグインの更新後、最初のリクエストで1回だけ走る）
	 * 自動更新では有効化フックが走らないため、ここで行う
	 */
	public static function maybe_migrate() {
		if ( (int) get_option( self::OPTION_VERSION, 0 ) >= self::STORAGE_VERSION ) {
			return;
		}
		// 旧形式のファイルは既定の保存先にしかない
		$dir = TNBU_Core::get_default_backup_dir();
		if ( is_dir( $dir ) ) {
			self::write_protection_files( $dir );
			self::cleanup_work_files( $dir );
			self::rename_legacy_files( $dir );
		}
		// 途中で失敗してもバージョンは上げる。リクエストのたびに再試行させない
		update_option( self::OPTION_VERSION, self::STORAGE_VERSION );
	}

	/**
	 * 旧形式の名前のファイルに、推測できないトークンを付ける
	 * rename()は同じディレクトリ内の名前の変更なので、更新日時は変わらず一覧の並び順も保たれる
	 *
	 * @param string $dir 保存先の絶対パス
	 */
	private static function rename_legacy_files( $dir ) {
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読めないときは警告を出さず戻り値で判定する
		if ( ! is_array( $entries ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- initで走るため画面に出せない
			error_log( 'Tiny Backup: could not read backup directory: ' . $dir );
			return;
		}
		foreach ( $entries as $name ) {
			if ( ! preg_match( self::LEGACY_NAME_PATTERN, $name, $m ) ) {
				continue;
			}
			$path = trailingslashit( $dir ) . $name;
			if ( ! is_file( $path ) ) {
				continue;
			}
			// 移動先が万一存在したらトークンを作り直す
			$new_path = '';
			for ( $i = 0; $i < 3; $i++ ) {
				$candidate = trailingslashit( $dir ) . $m[1] . '-' . TNBU_Utilities::generate_filename_token() . $m[2];
				if ( ! file_exists( $candidate ) ) {
					$new_path = $candidate;
					break;
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- wp_move_file()は存在しない。失敗しても警告は出さず戻り値で判定する
			if ( '' === $new_path || ! @rename( $path, $new_path ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- initで走るため画面に出せない
				error_log( 'Tiny Backup: could not rename backup file: ' . $path );
			}
		}
	}
```

`tiny-backup.php`の`TNBU_Core::init();`の直後に次を足す。

```php
TNBU_Storage::init();
```

あわせて、Task 3で入れた`cleanup_work_files()`の`scandir()`が失敗したときも黙って戻らないようにする（エラーはサイレントに握りつぶさない）。`includes/class-tnbu-storage.php`の`cleanup_work_files()`にある次の部分を置き換える。

置き換え前:

```php
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読めないときは警告を出さず戻り値で判定する
		if ( ! is_array( $entries ) ) {
			return;
		}
		$threshold = time() - self::WORK_FILE_MAX_AGE;
```

置き換え後:

```php
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読めないときは警告を出さず戻り値で判定する
		if ( ! is_array( $entries ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 管理画面のないWP-Cronからも呼ばれるため
			error_log( 'Tiny Backup: could not read backup directory: ' . $dir );
			return;
		}
		$threshold = time() - self::WORK_FILE_MAX_AGE;
```

- [ ] **Step 4: テストとlintを通す**

```bash
tests/verify.sh
```

期待: すべて`OK`、最後に`ALL OK`。

```bash
php -l includes/class-tnbu-storage.php && php -l tiny-backup.php && phpcs
```

期待: `No syntax errors detected`が2回、phpcsは指摘なし。

- [ ] **Step 5: コミット**

```bash
git add includes/class-tnbu-storage.php tiny-backup.php tests/
git commit -m "$(cat <<'EOF'
既存のバックアップをトークン付きの名前に移行する

プラグインの更新後、最初のリクエストで保護ファイルを置き、古い作業ファイルを消し、
旧形式の名前のファイルにトークンを付ける。自動更新では有効化フックが走らないため
initで保存形式のバージョンを見て1回だけ行う。更新日時はそのまま保つ。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 5: 公開チェックと管理画面の警告

**Files:**
- Modify: `includes/class-tnbu-storage.php`（`TRANSIENT_ACCESS_CHECK`・`get_public_access_status()`・`get_admin_notices()`を追加）
- Modify: `includes/class-tnbu-admin-interface.php:917-925`（`show_admin_notices()`）
- Create: `tests/storage-access-check.php`、`tests/storage-custom-dir.php`、`tests/storage-relative-dir.php`
- Modify: `tests/verify.sh`
- Modify: `languages/tiny-backup.pot`、`languages/tiny-backup-ja.po`、`languages/tiny-backup-ja.mo`

**Interfaces:**
- Consumes: Task 3の`ensure_backup_dir()`・`ACCESS_CHECK_FILE`・`ACCESS_CHECK_MARKER`、Task 1の`is_custom_backup_dir()`・`has_invalid_backup_dir_constant()`・`get_default_backup_dir()`
- Produces:
  - `TNBU_Storage::TRANSIENT_ACCESS_CHECK = 'tnbu_access_check'`（Task 6のuninstallが使う）
  - `TNBU_Storage::get_public_access_status(): string` — `'exposed'|'protected'|'unknown'|'skipped'`
  - `TNBU_Storage::get_admin_notices(): array` — 各要素は`array( 'type' => 'error'|'warning', 'html' => string )`。`html`はエスケープ済みで`p`・`strong`・`code`・`pre`だけを含む
  - 新しい表示文字列5件（このTaskの中で翻訳する）

- [ ] **Step 1: 失敗するテストを書く**

`tests/storage-access-check.php`を新規作成する。

```php
<?php
/**
 * 公開チェックと警告（既定の保存先）
 *
 * コンテナ内からhome_url()のポート（8080）には届かないので、cURLの接続先を127.0.0.1:80に差し替える。
 * Hostヘッダーはそのままなので、Apacheは通常どおりのバーチャルホストで応答する。
 */
require_once __DIR__ . '/lib.php';

// テスト環境のサイトは日本語。通知の文言を英語の原文で照合するため英語に切り替える
switch_to_locale( 'en_US' );

$host = wp_parse_url( home_url(), PHP_URL_HOST );
$port = wp_parse_url( home_url(), PHP_URL_PORT );
add_action(
	'http_api_curl',
	function ( $handle ) use ( $host, $port ) {
		curl_setopt( $handle, CURLOPT_CONNECT_TO, array( $host . ':' . ( $port ? $port : 80 ) . ':127.0.0.1:80' ) );
	}
);

/**
 * 通知の中に文字列を含むものがあるか
 *
 * @param array  $notices get_admin_notices()の戻り値
 * @param string $type    通知の種類
 * @param string $needle  探す文字列
 * @return bool
 */
function tnbu_test_has_notice( $notices, $type, $needle ) {
	foreach ( $notices as $n ) {
		if ( $type === $n['type'] && false !== strpos( $n['html'], $needle ) ) {
			return true;
		}
	}
	return false;
}

$dir = TNBU_Core::get_default_backup_dir();
TNBU_Storage::ensure_backup_dir();
$htaccess = "$dir/.htaccess";
$original = file_get_contents( $htaccess );

// 保護が効いている
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( '.htaccessあり: protected', 'protected' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( 'protectedはtransientに残る', 'protected' === get_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK ) );
tnbu_check( '保護されていれば通知なし', array() === TNBU_Storage::get_admin_notices() );

// 公開状態を再現（.htaccessの中身を空にする。ファイルは残るのでensure_backup_dir()は作り直さない）
file_put_contents( $htaccess, '' );
tnbu_check( 'transientが残っている間は再検査しない', 'protected' === TNBU_Storage::get_public_access_status() );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( '.htaccessが効かない: exposed', 'exposed' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( 'exposedはtransientに残らない', false === get_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK ) );
$notices = TNBU_Storage::get_admin_notices();
tnbu_check( '公開状態の警告がerrorで出る', tnbu_test_has_notice( $notices, 'error', 'downloaded directly' ) );
tnbu_check( '警告にnginxの設定例が入る', tnbu_test_has_notice( $notices, 'error', 'deny all' ) );
tnbu_check( '警告のnginxの例に保存先のパスが入る', tnbu_test_has_notice( $notices, 'error', 'location ^~ /wp-content/uploads/tiny-backup-datas/' ) );
// esc_html()がクォートを&#039;に変えるので、クォートを含まない部分で探す
tnbu_check( '警告にTNBU_BACKUP_DIRの例が入る', tnbu_test_has_notice( $notices, 'error', '/path/outside/public/folder/tiny-backup' ) );

// 自サイトへのリクエストが通らない: unknown。警告は出さない
$block = function () {
	return new WP_Error( 'tnbu_test', 'blocked' );
};
add_filter( 'pre_http_request', $block );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( 'リクエストに失敗: unknown', 'unknown' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( 'unknownはtransientに残る', 'unknown' === get_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK ) );
tnbu_check( 'unknownのときは通知なし', array() === TNBU_Storage::get_admin_notices() );
remove_filter( 'pre_http_request', $block );

// 復旧
file_put_contents( $htaccess, $original );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );
tnbu_check( '復旧後: protected', 'protected' === TNBU_Storage::get_public_access_status() );
tnbu_check( '復旧後: 通知なし', array() === TNBU_Storage::get_admin_notices() );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );

tnbu_finish();
```

`tests/storage-custom-dir.php`を新規作成する（`require-custom-dir.php`と組で実行する）。

```php
<?php
/**
 * TNBU_BACKUP_DIRを使うときの保存・保護・公開チェック
 */
require_once __DIR__ . '/lib.php';

$custom = TNBU_Core::get_backup_dir();
$db     = preg_quote( DB_NAME, '/' );

tnbu_check( '独自の保存先: ensure_backup_dir()はtrue', true === TNBU_Storage::ensure_backup_dir() );
tnbu_check( '独自の保存先: ディレクトリができる', is_dir( $custom ) );
tnbu_check( '独自の保存先: .htaccessを置かない', ! file_exists( "$custom/.htaccess" ) );
tnbu_check( '独自の保存先: index.phpを置かない', ! file_exists( "$custom/index.php" ) );
tnbu_check( '独自の保存先: 公開チェック用ファイルを置かない', ! file_exists( "$custom/tnbu-access-check.txt" ) );
tnbu_check( '独自の保存先: 公開チェックはskipped', 'skipped' === TNBU_Storage::get_public_access_status(), TNBU_Storage::get_public_access_status() );
tnbu_check( '独自の保存先: 通知なし', array() === TNBU_Storage::get_admin_notices() );

$result = TNBU_Database_Backup::perform_backup();
tnbu_check( '独自の保存先: DBバックアップが成功する', ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
if ( ! is_wp_error( $result ) ) {
	tnbu_check( '独自の保存先: DBバックアップが独自の保存先に置かれる', 0 === strpos( $result, "$custom/" ), $result );
	tnbu_check( '独自の保存先: 名前はトークン付き', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-[0-9a-f]{16}\.sql\.zip$/", basename( $result ) ), basename( $result ) );
	unlink( $result );
}

// 後始末
foreach ( scandir( $custom ) as $name ) {
	if ( '.' !== $name && '..' !== $name ) {
		unlink( "$custom/$name" );
	}
}
rmdir( $custom );
delete_transient( 'tnbu_progress_' . get_current_user_id() );

tnbu_finish();
```

`tests/storage-relative-dir.php`を新規作成する（`require-relative-dir.php`と組で実行する）。

```php
<?php
/**
 * TNBU_BACKUP_DIRが相対パスのときの注意
 */
require_once __DIR__ . '/lib.php';

// テスト環境のサイトは日本語。通知の文言を英語の原文で照合するため英語に切り替える
switch_to_locale( 'en_US' );

$found = false;
foreach ( TNBU_Storage::get_admin_notices() as $n ) {
	if ( 'warning' === $n['type'] && false !== strpos( $n['html'], 'TNBU_BACKUP_DIR' ) && false !== strpos( $n['html'], 'absolute path' ) ) {
		$found = true;
	}
}
tnbu_check( '相対パスの定数: 既定の保存先を使う旨のwarningが出る', $found );
tnbu_check( '相対パスの定数: 既定の保存先に保護ファイルができる', file_exists( TNBU_Core::get_default_backup_dir() . '/.htaccess' ) );

tnbu_finish();
```

`tests/verify.sh`の`=== 既存ファイルの移行 ===`のブロックの後に次を足す。

```bash
echo
echo "=== 公開チェックと警告 ==="
run_case storage-access-check.php
run_case storage-custom-dir.php require-custom-dir.php
run_case storage-relative-dir.php require-relative-dir.php
```

- [ ] **Step 2: テストを実行して失敗を確認する**

```bash
tests/verify.sh
```

期待: `storage-access-check.php`で`Undefined constant TNBU_Storage::TRANSIENT_ACCESS_CHECK`、`storage-custom-dir.php`で`Call to undefined method TNBU_Storage::get_public_access_status()`。

- [ ] **Step 3: 公開チェックと通知を実装する**

`includes/class-tnbu-storage.php`の`const LEGACY_NAME_PATTERN = ...;`の直後に次を足す。

```php

	/** 公開チェックの結果（protected / unknown）を1日キャッシュするtransient */
	const TRANSIENT_ACCESS_CHECK = 'tnbu_access_check';
```

同じファイルの`rename_legacy_files()`の直後（クラスの閉じ括弧の前）に次を足す。

```php

	/**
	 * 既定の保存先がWebから読めるかを、実際のリクエストで調べる
	 *
	 * @return string 'exposed'（読める）| 'protected'（読めない）| 'unknown'（自サイトへのリクエストに失敗）| 'skipped'（調べない）
	 */
	public static function get_public_access_status() {
		// 独自の保存先は公開URLと対応づけられないため調べない
		if ( TNBU_Core::is_custom_backup_dir() ) {
			return 'skipped';
		}
		$dir = TNBU_Core::get_default_backup_dir();
		if ( ! is_file( trailingslashit( $dir ) . self::ACCESS_CHECK_FILE ) ) {
			return 'skipped';
		}
		$cached = get_transient( self::TRANSIENT_ACCESS_CHECK );
		if ( in_array( $cached, array( 'protected', 'unknown' ), true ) ) {
			return $cached;
		}

		$url      = add_query_arg( 'nocache', time(), self::get_access_check_url() );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				// WordPress本体のループバック検査と同じ扱い
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
		if ( is_wp_error( $response ) ) {
			$status = 'unknown';
		} elseif (
			200 === (int) wp_remote_retrieve_response_code( $response )
			&& false !== strpos( (string) wp_remote_retrieve_body( $response ), self::ACCESS_CHECK_MARKER )
		) {
			// 本文の目印まで確かめる。WAFやCDNが独自のエラーページを200で返しても誤検知しない
			$status = 'exposed';
		} else {
			$status = 'protected';
		}

		// 公開状態はキャッシュしない。対策すれば次に画面を開いたときに警告が消える
		if ( 'exposed' !== $status ) {
			set_transient( self::TRANSIENT_ACCESS_CHECK, $status, DAY_IN_SECONDS );
		}
		return $status;
	}

	/**
	 * 公開チェック用ファイルのURL
	 *
	 * @return string
	 */
	private static function get_access_check_url() {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['baseurl'] ) . TNBU_Core::DEFAULT_DIR_SUFFIX . '/' . self::ACCESS_CHECK_FILE;
	}

	/**
	 * 既定の保存先のURLパス（nginxの設定例に使う）
	 *
	 * @return string 例: /wp-content/uploads/tiny-backup-datas/
	 */
	private static function get_default_backup_url_path() {
		$upload_dir = wp_upload_dir();
		$path       = (string) wp_parse_url( $upload_dir['baseurl'], PHP_URL_PATH );
		return trailingslashit( $path ) . TNBU_Core::DEFAULT_DIR_SUFFIX . '/';
	}

	/**
	 * 管理画面（Tiny Backupのページ）に出す通知を組み立てる
	 * 保存先の準備も兼ねる（保護ファイルを手で消されても、画面を開けば戻る）
	 *
	 * @return array 各要素はarray( 'type' => 'error'|'warning', 'html' => string )。htmlはエスケープ済みでp・strong・code・preだけを含む
	 */
	public static function get_admin_notices() {
		$notices = array();

		$ensure = self::ensure_backup_dir();
		if ( is_wp_error( $ensure ) ) {
			$notices[] = array(
				'type' => 'error',
				'html' => '<p>' . esc_html( $ensure->get_error_message() ) . '</p>',
			);
		}

		if ( TNBU_Core::has_invalid_backup_dir_constant() ) {
			$notices[] = array(
				'type' => 'warning',
				'html' => '<p>' . sprintf(
					/* translators: %s: constant name */
					esc_html__( '%s must be an absolute path. The default backup folder is being used instead.', 'tiny-backup' ),
					'<code>TNBU_BACKUP_DIR</code>'
				) . '</p>',
			);
		}

		if ( 'exposed' === self::get_public_access_status() ) {
			// ^~を付けるのは、\.php$や静的ファイル用の正規表現のlocationに横取りされないようにするため
			$nginx = 'location ^~ ' . self::get_default_backup_url_path() . " {\n    deny all;\n}";
			$html  = '<p><strong>' . esc_html__( 'Your backup files can be downloaded directly from the web.', 'tiny-backup' ) . '</strong></p>';
			$html .= '<p>' . esc_html__( 'The .htaccess protection is not effective on this server (for example, nginx). File names are randomized, but you should still block access to the backup folder in one of the following ways.', 'tiny-backup' ) . '</p>';
			$html .= '<p>' . esc_html__( 'Add this to your nginx configuration:', 'tiny-backup' ) . '</p>';
			$html .= '<pre><code>' . esc_html( $nginx ) . '</code></pre>';
			$html .= '<p>' . sprintf(
				/* translators: %s: constant name */
				esc_html__( 'Or define %s in wp-config.php to store backups outside the public folder:', 'tiny-backup' ),
				'<code>TNBU_BACKUP_DIR</code>'
			) . '</p>';
			$html .= '<pre><code>' . esc_html( "define( 'TNBU_BACKUP_DIR', '/path/outside/public/folder/tiny-backup' );" ) . '</code></pre>';
			$notices[] = array(
				'type' => 'error',
				'html' => $html,
			);
		}

		return $notices;
	}
```

- [ ] **Step 4: 管理画面で表示する**

`includes/class-tnbu-admin-interface.php`の`show_admin_notices()`で、`// Settings API のメッセージ出力`の行の直前に次を足す。

```php
		// 保存先の状態（書き込めない / 定数の誤り / Webから読める）
		$allowed_html = array(
			'p'      => array(),
			'strong' => array(),
			'code'   => array(),
			'pre'    => array(),
		);
		foreach ( TNBU_Storage::get_admin_notices() as $notice ) {
			echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . '">' . wp_kses( $notice['html'], $allowed_html ) . '</div>';
		}

```

- [ ] **Step 5: テストとlintを通す**

```bash
tests/verify.sh
```

期待: すべて`OK`、最後に`ALL OK`。

```bash
php -l includes/class-tnbu-storage.php && php -l includes/class-tnbu-admin-interface.php && phpcs
```

期待: `No syntax errors detected`が2回、phpcsは指摘なし。

- [ ] **Step 6: 翻訳の原文を追従させる**

リポジトリのルートで実行する。`build`は除外し、`src`は含める（`build/admin.js`に対応するJSの翻訳JSONは`src/admin.js`の参照から作られているため。既存の`.pot`と同じ条件）。

```bash
wp i18n make-pot . languages/tiny-backup.pot --slug=tiny-backup --exclude=node_modules,build,docs,tests
msgmerge --update --backup=none languages/tiny-backup-ja.po languages/tiny-backup.pot
msgattrib --untranslated --fuzzy languages/tiny-backup-ja.po | grep -c '^msgid "'
```

期待: 最後の数が`5`（このTaskで足した文字列。`msgid ""`のヘッダーも数えられて`6`と出ることがある）。`fuzzy`が付いた既存の訳があれば内容を見て、正しければ`#, fuzzy`の行を消し、違えば訳し直す。

- [ ] **Step 7: 訳す**

`languages/tiny-backup-ja.po`の未訳5件に次の訳を入れる。翻訳カタログだけは和欧のあいだに半角スペースを入れる。

| msgid | msgstr |
|---|---|
| `%s must be an absolute path. The default backup folder is being used instead.` | `%s は絶対パスで指定してください。代わりに既定のバックアップフォルダーを使用しています。` |
| `Your backup files can be downloaded directly from the web.` | `バックアップファイルが Web から直接ダウンロードできる状態です。` |
| `The .htaccess protection is not effective on this server (for example, nginx). File names are randomized, but you should still block access to the backup folder in one of the following ways.` | `このサーバーでは .htaccess による保護が効いていません (nginx など)。ファイル名はランダムにしてありますが、次のいずれかの方法でバックアップフォルダーへのアクセスを遮断してください。` |
| `Add this to your nginx configuration:` | `nginx の設定に次を追加してください:` |
| `Or define %s in wp-config.php to store backups outside the public folder:` | `または wp-config.php で %s を定義し、公開フォルダーの外にバックアップを保存してください:` |

- [ ] **Step 8: 翻訳の検査と再生成**

```bash
python3 ~/.claude/skills/wp-translate-ja/scripts/fix_style.py languages/tiny-backup-ja.po languages/readme/tiny-backup-ja.po
```

期待: 「合計 0件」。違反が出たら差分を見て、納得できれば`--apply`で直す。

```bash
msgfmt --check --check-format --statistics -o languages/tiny-backup-ja.mo languages/tiny-backup-ja.po
msgcmp languages/tiny-backup-ja.po languages/tiny-backup.pot
```

期待: `msgfmt`が未訳0件で`.mo`を生成し、`msgcmp`が何も出さない。JSの文字列は変えていないので`languages/*.json`は触らない。

- [ ] **Step 9: 管理画面で目視する（任意）**

`.htaccess`の中身を空にし、transientを消してから、ブラウザで`http://localhost:8080/wp-admin/tools.php?page=tnbu`を開く。赤い通知にnginxの設定例と`TNBU_BACKUP_DIR`の例が表示される。確認後は`.htaccess`を削除して画面を再読み込みすると作り直される。

```bash
docker exec wpdocker-wordpress-1 sh -c ': > /var/www/html/wp-content/uploads/tiny-backup-datas/.htaccess'
docker exec wpdocker-wordpress-1 php /tmp/wp.phar --allow-root --path=/var/www/html transient delete tnbu_access_check
```

- [ ] **Step 10: コミット**

```bash
git add includes/class-tnbu-storage.php includes/class-tnbu-admin-interface.php tests/ languages/tiny-backup.pot languages/tiny-backup-ja.po languages/tiny-backup-ja.mo
git commit -m "$(cat <<'EOF'
保存先がWebから読める場合に管理画面で警告する

Tiny Backupの画面を開いたとき、保存先の公開チェック用ファイルを自サイトから
取得してみる。取得できればnginxの設定例とTNBU_BACKUP_DIRの案内を出す。
保護済みと判定不能は1日キャッシュし、公開状態はキャッシュしない。
TNBU_BACKUP_DIRが相対パスのときは既定の保存先を使う旨の注意を出す。
追加した文言の翻訳カタログも追従させる。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 6: アンインストールとreadme

**Files:**
- Modify: `uninstall.php`
- Modify: `readme.txt`

**Interfaces:**
- Consumes: `TNBU_Storage::OPTION_VERSION`（Task 4）、`TNBU_Storage::TRANSIENT_ACCESS_CHECK`（Task 5）

- [ ] **Step 1: uninstall.phpを直す**

`uninstall.php`の16行目以降（`// 定数を利用するためクラスを読み込み`から末尾まで）を次に置き換える。

```php
// 定数を利用するためクラスを読み込み
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-core.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-cron.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-tnbu-storage.php';

// cronスケジュールを解除
TNBU_Cron::unschedule_all();

// プラグインの設定と、保存形式のバージョン・公開チェックの結果を削除
delete_option( TNBU_Core::OPTION_KEY );
delete_option( TNBU_Storage::OPTION_VERSION );
delete_transient( TNBU_Storage::TRANSIENT_ACCESS_CHECK );

// 注: バックアップファイルは削除しません
// ユーザーが作成したバックアップは貴重なデータとしてwp-content/uploads/tiny-backup-datasに保持されます
// （wp-config.phpのTNBU_BACKUP_DIRで保存先を変えている場合はそのディレクトリ）
// それを守る.htaccessとindex.phpも残します。必要に応じて手動で削除してください
```

- [ ] **Step 2: readme.txtを直す**

`== Description ==`の`**General**`にある次の行を置き換える。

置き換え前:

```
- Backup files are stored in `wp-content/tiny-backup`
```

置き換え後:

```
- Backup files are stored in `wp-content/uploads/tiny-backup-datas`, protected by an `.htaccess` file and randomized file names
```

`== Frequently Asked Questions ==`の最初の2項目（`= Where are backups saved? =`から`= Are scheduled backups supported? =`の直前まで）を次に置き換える。

```
= Where are backups saved? =

Backups are saved to `wp-content/uploads/tiny-backup-datas`. The plugin protects this folder with an `.htaccess` file (Apache / LiteSpeed) and an empty `index.php`, and every backup file name includes a random string so that it cannot be guessed.

If your server does not read `.htaccess` files (for example nginx), Tiny Backup shows a warning on its settings page. In that case, block the folder in your server configuration. For nginx:

`location ^~ /wp-content/uploads/tiny-backup-datas/ { deny all; }`

= Can I change the destination directory? =

Yes. Add the following to `wp-config.php` with an absolute path, preferably outside the public web folder:

`define( 'TNBU_BACKUP_DIR', '/path/outside/public/folder/tiny-backup' );`

Notes:

- The path must be absolute and writable by the web server.
- Tiny Backup does not add `.htaccess` or `index.php` to a custom folder, so choose a folder that is not reachable from the web.
- Existing backups are not moved. Move them by hand if you want to keep them in the new folder.

```

- [ ] **Step 3: 全体の確認**

```bash
php -l uninstall.php && phpcs && tests/verify.sh
```

期待: `No syntax errors detected`、phpcsは指摘なし、`ALL OK`。

- [ ] **Step 4: コミット**

```bash
git add uninstall.php readme.txt
git commit -m "$(cat <<'EOF'
アンインストール処理とreadmeを保存先の保護に合わせる

アンインストール時に保存形式のバージョンと公開チェックの結果も削除する。
readmeの保存先の誤記を直し、保護の仕組み・nginxの設定例・
TNBU_BACKUP_DIRの使い方をFAQに載せる。readmeの日本語訳は、公開後に
GlotPressが新しいreadmeを取り込んでから追従させる。

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
EOF
)"
```

---

### Task 7: PRを作る

**Files:** なし

このTaskは実装担当に渡さない。最終レビューが済んだ後、コントローラーがブランチの仕上げとして行う。

- [ ] **Step 1: 全体を最後にもう一度確かめる**

```bash
git status && git log --oneline main..HEAD && phpcs && tests/verify.sh
```

期待: 作業ツリーがきれいで、設計書・計画書とTask 1〜6（とレビュー対応）のコミットが並ぶ。phpcsは指摘なし、`ALL OK`。

- [ ] **Step 2: pushしてPRを作る**

```bash
git push -u origin fix/protect-backup-dir
gh pr create --title "バックアップ保存先をWebからの直接ダウンロードから守る" --body "$(cat <<'EOF'
## 概要

`wp-content/uploads/tiny-backup-datas/`に置いたバックアップが、ファイル名を推測すればWebから直接ダウンロードできる問題を塞ぐ。設計は`docs/superpowers/specs/2026-09-26-backup-dir-protection-design.md`にある。

## 変更内容

- ファイル名の末尾に推測できない16桁の16進数のトークンを付ける（作業中の`.sql`と`.part`も同じ名前から作る）
- 既定の保存先に全拒否の`.htaccess`、空の`index.php`、公開チェック用のファイルを置く
- プラグインの更新後、最初のリクエストで既存のバックアップをトークン付きの名前に移行する（更新日時はそのまま）
- 失敗したバックアップが残した`.sql`と`.part`を1日より古ければ削除する。ダンプに失敗したときは平文の`.sql`をその場で削除する
- Tiny Backupの画面を開いたとき、保存先が実際にWebから読めるかを調べ、読めればnginxの設定例と`TNBU_BACKUP_DIR`の案内を出す
- `wp-config.php`の`TNBU_BACKUP_DIR`（絶対パス）で公開ディレクトリの外に保存できるようにする
- 自動ファイルバックアップの世代管理のglobが実際のファイル名に一致しておらず、古いファイルが一度も削除されていなかったのを直す
- readmeの保存先の誤記を直し、FAQに保護の仕組みと設定例を載せる。翻訳を追従させる

## 検証

wpdocker上で`tests/verify.sh`を実行し、すべて`OK`であることを確認した。

## 公開時の注意

- バージョンは1.5.0を想定する。Changelogは`/wp-plugin-publish`で書く
- readmeの日本語訳は、公開後にGlotPressが新しいreadmeを取り込んでから追従させる

🤖 Generated with [Claude Code](https://claude.com/claude-code)
EOF
)"
```

PRのURLをユーザーに報告する。
