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
