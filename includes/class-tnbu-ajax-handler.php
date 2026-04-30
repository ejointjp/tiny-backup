<?php
/**
 * AJAXハンドラークラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TNBU_Ajax_Handler {

	/**
	 * バックアップ開始のAJAX処理
	 */
	public static function ajax_start_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'tnbu_start_backup' ) ) {
			wp_send_json_error( array( 'message' => 'bad_nonce' ), 403 );
		}

		// バックアップ種別を取得（'db' or 'files'）
		$backup_type = isset( $_POST['backup_type'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_type'] ) ) : '';
		if ( ! in_array( $backup_type, array( 'db', 'files' ), true ) ) {
			wp_send_json_error( array( 'message' => 'invalid_backup_type' ), 400 );
		}

		TNBU_Progress_Manager::set_progress( __( 'Backup started', 'tiny-backup' ), false, null );

		$result_path = '';
		$error       = null;

		if ( 'db' === $backup_type ) {
			TNBU_Progress_Manager::set_progress( __( 'Starting database backup', 'tiny-backup' ), false, null );
			$res = TNBU_Database_Backup::perform_backup();
			if ( is_wp_error( $res ) ) {
				$error = $res;
				/* translators: %s: error message */
				TNBU_Progress_Manager::set_progress( sprintf( __( 'Database backup error: %s', 'tiny-backup' ), $res->get_error_message() ), false, null );
			} else {
				$result_path = $res;
				TNBU_Progress_Manager::set_progress( __( 'Database backup completed', 'tiny-backup' ), false, null );
			}
		}

		if ( 'files' === $backup_type ) {
			TNBU_Progress_Manager::set_progress( __( 'Starting files backup', 'tiny-backup' ), false, null );

			// POSTから選択アイテムを取得、なければ保存済み設定から取得
			$selected = self::sanitize_selected_items_from_post();
			if ( empty( $selected ) ) {
				$opts = TNBU_Core::get_options( true );
				if ( ! empty( $opts['selected_items'] ) && is_array( $opts['selected_items'] ) ) {
					$selected = array_values(
						array_filter(
							array_map(
								function ( $p ) {
									return ltrim( (string) $p, '/' );
								},
								$opts['selected_items']
							)
						)
					);
				}
			}

			if ( empty( $selected ) ) {
				$error = new WP_Error( 'tnbu_files_none', __( 'No file targets selected for backup', 'tiny-backup' ) );
				TNBU_Progress_Manager::set_progress( $error->get_error_message(), false, null );
			} else {
				$fres = TNBU_File_Backup::perform_files_backup_selected( $selected );
				if ( is_wp_error( $fres ) ) {
					$error = $fres;
					/* translators: %s: error message */
					TNBU_Progress_Manager::set_progress( sprintf( __( 'Files backup error: %s', 'tiny-backup' ), $fres->get_error_message() ), false, null );
				} else {
					$result_path = $fres;
					TNBU_Progress_Manager::set_progress( __( 'Files backup completed', 'tiny-backup' ), false, null );
				}
			}
		}

		if ( $error ) {
			set_transient(
				'tnbu_flash_' . get_current_user_id(),
				array(
					'type' => 'error',
					/* translators: %s: error message */
					'text' => sprintf( __( 'Backup failed: %s', 'tiny-backup' ), $error->get_error_message() ),
				),
				60
			);
			/* translators: %s: error message */
			TNBU_Progress_Manager::set_progress( sprintf( __( 'Error: %s', 'tiny-backup' ), $error->get_error_message() ), true, null );
			wp_send_json_error( array( 'message' => $error->get_error_message() ) );
		}

		// Dropbox が有効ならアップロード（成功・失敗問わずローカルバックアップ自体は完了している）
		$result_basename = basename( $result_path );
		$dropbox_result  = TNBU_Dropbox::maybe_upload_and_cleanup( $result_path );
		if ( is_wp_error( $dropbox_result ) ) {
			set_transient(
				'tnbu_flash_' . get_current_user_id(),
				array(
					'type' => 'error',
					'text' => sprintf(
						/* translators: 1: backup file name, 2: error message */
						__( 'Backup completed (%1$s) but Dropbox upload failed: %2$s', 'tiny-backup' ),
						$result_basename,
						$dropbox_result->get_error_message()
					),
				),
				60
			);
			TNBU_Progress_Manager::set_progress(
				sprintf(
					/* translators: %s: error message */
					__( 'Dropbox upload error: %s', 'tiny-backup' ),
					$dropbox_result->get_error_message()
				),
				true,
				null
			);
			wp_send_json_error( array( 'message' => $dropbox_result->get_error_message() ) );
		}

		/* translators: %s: backup file name */
		set_transient(
			'tnbu_flash_' . get_current_user_id(),
			array(
				'type' => 'success',
				/* translators: %s: backup file name */
				'text' => sprintf( __( 'Backup completed: %s', 'tiny-backup' ), $result_basename ),
			),
			60
		);
		TNBU_Progress_Manager::set_progress( __( 'Completed', 'tiny-backup' ), true, null );
		wp_send_json_success( array( 'path' => $result_path ) );
	}

	/**
	 * バックアップ処理の進捗状況を取得するAJAX処理
	 */
	public static function ajax_progress() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'forbidden' );
		}
		$payload = TNBU_Progress_Manager::get_progress();
		wp_send_json( $payload );
	}

	/**
	 * wp-content 配下の項目を列挙する（AJAX）
	 */
	public static function ajax_list_wpcontent() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'tnbu_files_ops' ) ) {
			wp_send_json_error( array( 'message' => 'bad_nonce' ), 403 );
		}
		$rel   = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$rel   = ltrim( $rel, '/' );
		$base  = trailingslashit( WP_CONTENT_DIR . '/uploads' );

		// 1階層のみ表示。pathが空以外の場合は許可しない
		if ( '' !== $rel ) {
			wp_send_json_error( array( 'message' => 'depth_limit' ), 400 );
		}

		$target      = $base;
		$real_base   = realpath( $base );
		$real_target = realpath( $target ) ? $target : $target;
		if ( $real_base && $real_target && 0 !== strpos( wp_normalize_path( $real_target ), wp_normalize_path( $real_base ) ) ) {
			wp_send_json_error( array( 'message' => 'invalid_path' ), 400 );
		}
		$items = array();
		$dh    = @opendir( $target );
		if ( $dh ) {
			while ( false !== ( $entry = readdir( $dh ) ) ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				// 除外チェック
				$full_path = $target . DIRECTORY_SEPARATOR . $entry;
				if ( TNBU_Utilities::should_exclude_file( $full_path, $base ) ) {
					continue;
				}
				if ( basename( TNBU_Core::DEFAULT_DIR_SUFFIX ) === $entry ) {
					continue; // 自プラグイン既定保存先はツリーから除外
				}
				if ( 'upgrade' === $entry ) {
					continue; // upgradeフォルダは除外
				}
				$full    = $target . DIRECTORY_SEPARATOR . $entry;
				$type    = is_dir( $full ) ? 'dir' : 'file';
				$relp    = 'uploads/' . $entry;
				$items[] = array(
					'name' => $entry,
					'rel'  => $relp,
					'type' => $type,
				);
			}
			closedir( $dh );
		}
		// 自然順序ソート（安定ソート）
		usort(
			$items,
			function ( $a, $b ) {
				if ( $a['type'] === $b['type'] ) {
					return strnatcasecmp( $a['name'], $b['name'] );
				}
				return 'dir' === $a['type'] ? -1 : 1;
			}
		);
		wp_send_json_success( array( 'items' => $items ) );
	}

	/**
	 * プラグインの設定を初期値にリセット
	 *
	 * @return void
	 */
	public static function handle_reset_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tnbu_reset_nonce'] ?? '' ) ), 'tnbu_reset_settings' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}
		$defaults = TNBU_Core::defaults();
		update_option( TNBU_Core::OPTION_KEY, $defaults );
		set_transient(
			'tnbu_flash_' . get_current_user_id(),
			array(
				'type' => 'success',
				'text' => __( 'Settings have been reset.', 'tiny-backup' ),
			),
			3
		);
		$redirect = add_query_arg( array( 'page' => 'tnbu' ), admin_url( 'tools.php' ) );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * バックアップファイルのダウンロードを処理する
	 * セキュリティチェック後にファイルをダウンロード
	 *
	 * @return void
	 */
	public static function handle_download_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}

		// nonce検証（入力処理の前に実行）
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['tnbu_download_nonce'] ?? '' ) ), 'tnbu_download_backup' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}

		$filename = sanitize_text_field( wp_unslash( $_GET['file'] ?? '' ) );
		if ( empty( $filename ) ) {
			wp_die( esc_html__( 'No file name specified.', 'tiny-backup' ) );
		}

		// ファイル名の検証
		if ( ! TNBU_Utilities::validate_backup_filename( $filename ) ) {
			wp_die( esc_html__( 'Invalid file name.', 'tiny-backup' ) );
		}

		$backup_dir = TNBU_Core::get_backup_dir();
		$file_path  = trailingslashit( $backup_dir ) . $filename;

		// ファイルの存在確認
		if ( ! file_exists( $file_path ) ) {
			wp_die( esc_html__( 'File not found.', 'tiny-backup' ) );
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path  = realpath( $file_path );
		$real_backup_dir = realpath( $backup_dir );
		if ( strpos( $real_file_path, $real_backup_dir ) !== 0 ) {
			wp_die( esc_html__( 'Invalid file path.', 'tiny-backup' ) );
		}

		// ダウンロード
		$file_size = filesize( $file_path );
		$mime_type = TNBU_Utilities::get_mime_type( $filename );

		// タイムアウト設定（長時間のダウンロード用）
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Large file downloads require unlimited execution time
			@set_time_limit( 0 );
		}

		// ヘッダー送信
		header( 'Content-Type: ' . $mime_type );
		header( 'Content-Disposition: attachment; filename="' . wp_basename( $filename ) . '"' );
		header( 'Content-Length: ' . (string) $file_size );
		header( 'Cache-Control: private, no-cache, must-revalidate' );
		header( 'Pragma: no-cache' );

		// ストリーミングでファイル送信（メモリ節約）
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Binary file streaming for download, WP_Filesystem::get_contents() would load entire file into memory
		readfile( $file_path );
		exit;
	}


	/**
	 * POSTデータから選択アイテムをサニタイズして取得する
	 *
	 * @return array サニタイズ済みの選択アイテム配列
	 */
	private static function sanitize_selected_items_from_post() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in array_map below
		$selected = isset( $_POST['tnbu_selected_items'] ) ? (array) wp_unslash( $_POST['tnbu_selected_items'] ) : array();
		$selected = array_map(
			function ( $p ) {
				return ltrim( (string) sanitize_text_field( $p ), '/' );
			},
			$selected
		);
		return array_values(
			array_filter(
				array_unique( $selected ),
				function ( $p ) {
					return '' !== $p && false === strpos( $p, '..' ) && false === strpos( $p, "\0" );
				}
			)
		);
	}

	/**
	 * 選択されたバックアップファイルを削除する
	 */
	public static function handle_delete_selected_backups() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tnbu_delete_selected_nonce'] ?? '' ) ), 'tnbu_delete_selected_backups' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}
		$files = isset( $_POST['files'] ) && is_array( $_POST['files'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['files'] ) ) : array();
		$base  = trailingslashit( TNBU_Core::get_backup_dir() );
		foreach ( $files as $filename ) {
			if ( ! TNBU_Utilities::validate_backup_filename( $filename ) ) {
				continue;
			}
			$path = $base . $filename;
			if ( is_file( $path ) && strpos( realpath( $path ), realpath( $base ) ) === 0 ) {
				wp_delete_file( $path );
			}
		}
		// 一時的なメッセージを設定
		set_transient(
			'tnbu_flash_' . get_current_user_id(),
			array(
				'type' => 'success',
				'text' => __( 'Selected files have been deleted.', 'tiny-backup' ),
			),
			3
		);

		$redirect = add_query_arg( array( 'page' => 'tnbu' ), admin_url( 'tools.php' ) );
		wp_safe_redirect( $redirect );
		exit;
	}
}
