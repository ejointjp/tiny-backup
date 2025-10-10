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

		// バックアップ実行前に設定を保存（変更された設定があれば保存する）
		if ( isset( $_POST['tnbu_backup_db'] ) || isset( $_POST['tnbu_backup_files'] ) ) {
			$current_opts = TNBU_Core::get_options();
			$updated_opts = $current_opts;

			// チェックボックスの状態を更新
			if ( isset( $_POST['tnbu_backup_db'] ) ) {
				$updated_opts['backup_db'] = ( sanitize_text_field( wp_unslash( $_POST['tnbu_backup_db'] ) ) === '1' ) ? 1 : 0;
			}
			if ( isset( $_POST['tnbu_backup_files'] ) ) {
				$updated_opts['backup_files'] = ( sanitize_text_field( wp_unslash( $_POST['tnbu_backup_files'] ) ) === '1' ) ? 1 : 0;
			}

			// 選択されたアイテムを更新（常に更新する、空でも）
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in array_map below
			$selected = isset( $_POST['tnbu_selected_items'] ) ? (array) wp_unslash( $_POST['tnbu_selected_items'] ) : array();
			$selected = array_map(
				function ( $p ) {
					return ltrim( (string) sanitize_text_field( $p ), '/' );
				},
				$selected
			);
			$selected = array_values(
				array_filter(
					array_unique( $selected ),
					function ( $p ) {
						return '' !== $p && false === strpos( $p, '..' ) && false === strpos( $p, "\0" );
					}
				)
			);
			// 空の配列でも保存する（選択を解除した場合のため）
			$updated_opts['selected_items'] = $selected;

			// 設定を保存
			update_option( TNBU_Core::OPTION_KEY, $updated_opts );

			/* translators: 1: DB backup enabled (0/1), 2: Files backup enabled (0/1) */
			TNBU_Progress_Manager::set_progress( sprintf( __( 'Settings saved: DB=%1$s, Files=%2$s', 'tiny-backup' ), $updated_opts['backup_db'], $updated_opts['backup_files'] ), false, null );
		}

		TNBU_Progress_Manager::set_progress( __( 'Backup started', 'tiny-backup' ), false, null );
		// 設定に応じてDB/ファイルのバックアップを実行（キャッシュを強制リフレッシュ）
		$opts              = TNBU_Core::get_options( true );
		$last_result_path  = '';
		$db_result_path    = '';
		$files_result_path = '';
		$error             = null;
		$total_steps       = 0;
		$current_step      = 0;

		// 実行するバックアップの種類をカウント
		if ( ! empty( $opts['backup_db'] ) ) {
			++$total_steps;
		}
		if ( ! empty( $opts['backup_files'] ) ) {
			++$total_steps;
		}

		/* translators: 1: whether DB backup is enabled (0/1), 2: whether Files backup is enabled (0/1) */
		TNBU_Progress_Manager::set_progress( sprintf( __( 'Checking backup settings: DB=%1$s, Files=%2$s', 'tiny-backup' ), $opts['backup_db'], $opts['backup_files'] ), false, null );

		if ( ! empty( $opts['backup_db'] ) ) {
			++$current_step;
			TNBU_Progress_Manager::set_progress( __( 'Starting database backup', 'tiny-backup' ), false, null );
			$res = TNBU_Database_Backup::perform_backup();
			if ( is_wp_error( $res ) ) {
				$error = $res;
				/* translators: %s: error message */
				TNBU_Progress_Manager::set_progress( sprintf( __( 'Database backup error: %s', 'tiny-backup' ), $res->get_error_message() ), false, null );
			} else {
				$db_result_path   = $res;
				$last_result_path = $res;
				TNBU_Progress_Manager::set_progress( __( 'Database backup completed', 'tiny-backup' ), false, null );
			}
		}

		if ( ! empty( $opts['backup_files'] ) ) {
			++$current_step;
			TNBU_Progress_Manager::set_progress( __( 'Starting files backup', 'tiny-backup' ), false, null );

			// ユーザーが選択した項目があればそれを優先、なければ自動スキャン
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in array_map below
			$selected = isset( $_POST['tnbu_selected_items'] ) ? (array) wp_unslash( $_POST['tnbu_selected_items'] ) : array();
			$selected = array_map(
				function ( $p ) {
					return ltrim( (string) sanitize_text_field( $p ), '/' );
				},
				$selected
			);
			$selected = array_values(
				array_filter(
					array_unique( $selected ),
					function ( $p ) {
						return '' !== $p && false === strpos( $p, '..' ) && false === strpos( $p, "\0" );
					}
				)
			);
			if ( empty( $selected ) && ! empty( $opts['selected_items'] ) && is_array( $opts['selected_items'] ) ) {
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

			/* translators: %d: number of selected items */
			TNBU_Progress_Manager::set_progress( sprintf( __( 'Selected files check: %d items', 'tiny-backup' ), count( $selected ) ), false, null );

			if ( empty( $selected ) ) {
				$fres = new WP_Error( 'tnbu_files_none', __( 'No file targets selected for backup', 'tiny-backup' ) );
			} else {
				$fres = TNBU_File_Backup::perform_files_backup_selected( $selected );
			}
			if ( is_wp_error( $fres ) ) {
				$error = $error ? $error : $fres;
				/* translators: %s: error message */
				TNBU_Progress_Manager::set_progress( sprintf( __( 'Files backup error: %s', 'tiny-backup' ), $fres->get_error_message() ), false, null );
			} else {
				$files_result_path = $fres;
				$last_result_path  = $fres;
				TNBU_Progress_Manager::set_progress( __( 'Files backup completed: ', 'tiny-backup' ), false, null );
			}
		}
		$result = $error ? $error : ( $last_result_path ? $last_result_path : '' );
		if ( is_wp_error( $result ) ) {
			set_transient(
				'tnbu_flash_' . get_current_user_id(),
				array(
					'type' => 'error',
					/* translators: %s: error message */
					'text' => sprintf( __( 'Backup failed: %s', 'tiny-backup' ), $result->get_error_message() ),
				),
				60
			);
			/* translators: %s: error message */
			TNBU_Progress_Manager::set_progress( sprintf( __( 'Error: %s', 'tiny-backup' ), $result->get_error_message() ), true, null );
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// バックアップ完了メッセージの作成
		$backup_files = array();
		if ( $db_result_path ) {
			$backup_files[] = basename( $db_result_path );
		}
		if ( $files_result_path ) {
			$backup_files[] = basename( $files_result_path );
		}

		$dump_method = get_transient( 'tnbu_last_dump_method' );
		$method_text = $dump_method ? " ({$dump_method})" : '';
		$files_text  = implode( ', ', $backup_files );
		/* translators: 1: backup file names, 2: dump method suffix e.g. (mysqldump) */
		set_transient(
			'tnbu_flash_' . get_current_user_id(),
			array(
				'type' => 'success',
				/* translators: 1: backup file names, 2: dump method suffix e.g. (mysqldump) */
				'text' => sprintf( __( 'Backup completed: %1$s%2$s', 'tiny-backup' ), $files_text, $method_text ),
			),
			60
		);
		TNBU_Progress_Manager::set_progress( __( 'Completed', 'tiny-backup' ), true, null );
		wp_send_json_success( array( 'path' => $result ) );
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
		$rel         = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$rel         = ltrim( $rel, '/' );
		$base        = trailingslashit( WP_CONTENT_DIR );
		$target      = $base . $rel;
		$real_base   = realpath( $base );
		$real_target = realpath( $target ) ? $target : $target; // 未存在でも操作しないのでOK
		if ( $real_base && $real_target && 0 !== strpos( wp_normalize_path( $real_target ), wp_normalize_path( $real_base ) ) ) {
			wp_send_json_error( array( 'message' => 'invalid_path' ), 400 );
		}
		if ( ! is_dir( $target ) ) {
			$target = $base; // ルート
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
				$relp    = ltrim( trim( $rel . '/' . $entry, '/' ) );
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

		$filename = sanitize_text_field( wp_unslash( $_GET['file'] ?? '' ) );
		if ( empty( $filename ) ) {
			wp_die( esc_html__( 'No file name specified.', 'tiny-backup' ) );
		}

		// ファイル名の検証
		if ( ! TNBU_Utilities::validate_backup_filename( $filename ) ) {
			wp_die( esc_html__( 'Invalid file name.', 'tiny-backup' ) );
		}

		// nonce検証
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['tnbu_download_nonce'] ?? '' ) ), 'tnbu_download_backup' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}

		$opts      = wp_parse_args( get_option( TNBU_Core::OPTION_KEY, array() ), TNBU_Core::defaults() );
		$file_path = trailingslashit( trailingslashit( WP_CONTENT_DIR ) . ltrim( $opts['target_dir'], '/' ) ) . $filename;

		// ファイルの存在確認
		if ( ! file_exists( $file_path ) ) {
			wp_die( esc_html__( 'File not found.', 'tiny-backup' ) );
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path  = realpath( $file_path );
		$real_backup_dir = realpath( trailingslashit( WP_CONTENT_DIR ) . ltrim( $opts['target_dir'], '/' ) );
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

		// WordPress Filesystem APIを使用してファイル送信
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem->exists( $file_path ) ) {
			wp_die( esc_html__( 'File not found.', 'tiny-backup' ) );
		}

		$file_content = $wp_filesystem->get_contents( $file_path );
		if ( false === $file_content ) {
			wp_die( esc_html__( 'File read error.', 'tiny-backup' ) );
		}

		// チャンクごとに出力
		$chunk_size  = 1024 * 1024; // 1MB
		$file_length = strlen( $file_content );
		for ( $i = 0; $i < $file_length; $i += $chunk_size ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download, escaping would corrupt the data
			echo substr( $file_content, $i, $chunk_size );
			flush();
		}
		exit;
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
		$files   = isset( $_POST['files'] ) && is_array( $_POST['files'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['files'] ) ) : array();
		$opts    = wp_parse_args( get_option( TNBU_Core::OPTION_KEY, array() ), TNBU_Core::defaults() );
		$base    = trailingslashit( trailingslashit( WP_CONTENT_DIR ) . ltrim( $opts['target_dir'], '/' ) );
		$deleted = 0;
		foreach ( $files as $filename ) {
			if ( ! TNBU_Utilities::validate_backup_filename( $filename ) ) {
				continue;
			}
			$path = $base . $filename;
			if ( is_file( $path ) && strpos( realpath( $path ), realpath( $base ) ) === 0 && wp_delete_file( $path ) ) {
				++$deleted;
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
