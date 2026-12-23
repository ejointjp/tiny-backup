<?php
/**
 * WP-CLIコマンドクラス（WP-CLIで動いているときだけ読み込む）
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 下のクラスと各メソッドのdocblockは、wp helpにそのまま表示されるため英語で書く

/**
 * Creates and lists Tiny Backup backups.
 *
 * Backups are saved to the same folder, with the same file names, as manual backups in Tools > Tiny Backup. If Dropbox is enabled in the settings, they are uploaded there too.
 *
 * Run these commands as the same user as the web server, so that you can also manage the backup files in Tools > Tiny Backup.
 *
 * ## EXAMPLES
 *
 *     # Back up the database.
 *     $ wp tiny-backup db
 *
 *     # Back up the items selected in the settings.
 *     $ wp tiny-backup files
 *
 *     # List backup files, newest first.
 *     $ wp tiny-backup list
 */
class TNBU_CLI_Command {

	/**
	 * Backs up the database.
	 *
	 * On multisite, the backup contains every site in the network, so it can be run only on the main site.
	 *
	 * ## OPTIONS
	 *
	 * [--porcelain]
	 * : Output only the path of the backup file. If Dropbox is set not to keep a copy on this server, the file no longer exists at that path.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp tiny-backup db
	 *
	 * @param array $args       位置引数（使わない）
	 * @param array $assoc_args オプション
	 */
	public function db( $args, $assoc_args ) {
		if ( ! TNBU_Core::is_db_backup_available() ) {
			WP_CLI::error( TNBU_Core::get_db_backup_unavailable_message() );
		}
		$porcelain = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain', false );
		if ( ! $porcelain ) {
			WP_CLI::log( __( 'Starting database backup', 'tiny-backup' ) );
		}
		$this->finish( TNBU_Database_Backup::perform_backup(), $porcelain );
	}

	/**
	 * Backs up files in the uploads folder.
	 *
	 * ## OPTIONS
	 *
	 * [<path>...]
	 * : "uploads", or files and folders under it, such as uploads/2026. Defaults to the items selected in the settings.
	 *
	 * [--porcelain]
	 * : Output only the path of the backup file. If Dropbox is set not to keep a copy on this server, the file no longer exists at that path.
	 *
	 * ## EXAMPLES
	 *
	 *     # Back up the items selected in the settings.
	 *     $ wp tiny-backup files
	 *
	 *     # Back up two folders.
	 *     $ wp tiny-backup files uploads/2025 uploads/2026
	 *
	 * @param array $args       バックアップする項目
	 * @param array $assoc_args オプション
	 */
	public function files( $args, $assoc_args ) {
		$items = empty( $args ) ? $this->get_saved_items() : array_map( array( $this, 'validate_item' ), $args );
		if ( empty( $items ) ) {
			WP_CLI::error( __( 'Nothing is selected for backup. Select at least one item from the uploads folder and try again.', 'tiny-backup' ) );
		}
		$porcelain = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain', false );
		if ( ! $porcelain ) {
			WP_CLI::log( __( 'Starting files backup', 'tiny-backup' ) );
		}
		$this->finish( TNBU_File_Backup::perform_files_backup_selected( $items ), $porcelain );
	}

	/**
	 * Lists backup files on this server, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp tiny-backup list --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       位置引数（使わない）
	 * @param array $assoc_args オプション
	 */
	public function list_( $args, $assoc_args ) {
		$files = glob( TNBU_Core::get_backup_dir() . '/*.zip' );
		$files = is_array( $files ) ? $files : array();
		usort(
			$files,
			function ( $a, $b ) {
				$diff = filemtime( $b ) - filemtime( $a );
				return 0 !== $diff ? $diff : strnatcasecmp( $a, $b );
			}
		);
		$format = WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		if ( empty( $files ) && 'table' === $format ) {
			WP_CLI::log( __( 'No backup files found', 'tiny-backup' ) );
			return;
		}
		$rows = array_map(
			function ( $file ) {
				return array(
					'name'     => basename( $file ),
					'size'     => TNBU_Utilities::format_file_size( filesize( $file ) ),
					'modified' => wp_date( 'Y-m-d H:i:s', filemtime( $file ) ),
				);
			},
			$files
		);
		WP_CLI\Utils\format_items( $format, $rows, array( 'name', 'size', 'modified' ) );
	}

	/**
	 * バックアップの結果を受けてDropboxへ送り、結果を出力する。失敗したら終了コード1で終える
	 *
	 * @param string|WP_Error $result    作ったファイルのパス、またはエラー
	 * @param bool            $porcelain パスだけを出力するか
	 */
	private function finish( $result, $porcelain ) {
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message */
			WP_CLI::error( sprintf( __( 'Backup failed: %s', 'tiny-backup' ), $result->get_error_message() ) );
		}
		if ( ! $porcelain && TNBU_Dropbox::is_enabled() ) {
			WP_CLI::log( __( 'Uploading to Dropbox', 'tiny-backup' ) );
		}
		$uploaded = TNBU_Dropbox::maybe_upload_and_cleanup( $result );
		if ( is_wp_error( $uploaded ) ) {
			WP_CLI::error(
				sprintf(
					/* translators: 1: backup file name, 2: error message */
					__( 'The backup file (%1$s) was saved on this server, but uploading it to Dropbox failed. Check the Dropbox connection, then try again. Error: %2$s', 'tiny-backup' ),
					basename( $result ),
					$uploaded->get_error_message()
				)
			);
		}
		if ( $porcelain ) {
			WP_CLI::line( $result );
			return;
		}
		// Dropboxへ送った後にこのサーバーから消す設定なら、もうないパスは出さず、ファイル名だけを出す
		clearstatcache( true, $result );
		/* translators: %s: backup file name */
		WP_CLI::success( sprintf( __( 'Backup completed: %s', 'tiny-backup' ), is_file( $result ) ? $result : basename( $result ) ) );
	}

	/**
	 * 管理画面で保存した対象を取得する
	 *
	 * @return array
	 */
	private function get_saved_items() {
		$opts  = TNBU_Core::get_options( true );
		$items = is_array( $opts['selected_items'] ) ? $opts['selected_items'] : array();
		return array_values(
			array_filter(
				array_map(
					function ( $item ) {
						return ltrim( (string) $item, '/' );
					},
					$items
				)
			)
		);
	}

	/**
	 * 引数で渡された項目を確かめる。使えなければ終了コード1で終える
	 * バックアップの処理は、ない項目をログに残して飛ばす。打ち間違いに気づけるよう、始める前に止める
	 *
	 * @param string $item 引数で渡された項目
	 * @return string 末尾のスラッシュを除いた項目
	 */
	private function validate_item( $item ) {
		$rel   = untrailingslashit( $item );
		$parts = explode( '/', $rel );
		if ( 'uploads' !== $parts[0] || array_intersect( array( '', '.', '..' ), $parts ) ) {
			/* translators: %s: path given on the command line */
			WP_CLI::error( sprintf( __( 'Cannot back up %s. Specify "uploads" or a path under it, such as uploads/2026.', 'tiny-backup' ), $item ) );
		}
		if ( ! file_exists( TNBU_Core::get_uploads_dir() . substr( $rel, strlen( 'uploads' ) ) ) ) {
			/* translators: %s: path given on the command line */
			WP_CLI::error( sprintf( __( '%s was not found. Check the path and try again.', 'tiny-backup' ), $item ) );
		}
		return $rel;
	}
}
