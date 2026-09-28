<?php
/**
 * AJAXハンドラークラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 管理画面からの非同期リクエストを処理するクラス
 *
 * バックアップの開始・進捗取得・wp-content の一覧取得に加え、
 * admin-post 経由のダウンロードと一括削除を受け持つ。
 */
class TNBU_Ajax_Handler {

	/**
	 * バックアップ開始のAJAX処理
	 */
	public static function ajax_start_backup() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_send_json_error( array( 'message' => self::forbidden_message() ), 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'tnbu_start_backup' ) ) {
			wp_send_json_error( array( 'message' => self::expired_message() ), 403 );
		}

		// バックアップ種別を取得（'db' or 'files'）
		$backup_type = isset( $_POST['backup_type'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_type'] ) ) : '';
		if ( ! in_array( $backup_type, array( 'db', 'files' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown backup type. Reload the page and try again.', 'tiny-backup' ) ), 400 );
		}
		// マルチサイトのサブサイトでは、古い画面や直接の送信でもDBのダンプを作らない
		if ( 'db' === $backup_type && ! TNBU_Core::is_db_backup_available() ) {
			wp_send_json_error( array( 'message' => TNBU_Core::get_db_backup_unavailable_message() ), 403 );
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
				$error = new WP_Error( 'tnbu_files_none', __( 'Nothing is selected for backup. Select at least one item from the uploads folder and try again.', 'tiny-backup' ) );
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

		// 失敗は画面がその場で通知する。フラッシュメッセージには残さない
		// （残すと、次に画面を開いたときに設定の保存結果などと並んで古い失敗が出る）
		if ( $error ) {
			/* translators: %s: error message */
			TNBU_Progress_Manager::set_progress( sprintf( __( 'Error: %s', 'tiny-backup' ), $error->get_error_message() ), true, null );
			wp_send_json_error(
				array(
					/* translators: %s: error message */
					'message' => sprintf( __( 'Backup failed: %s', 'tiny-backup' ), $error->get_error_message() ),
				)
			);
		}

		// Dropbox が有効ならアップロード（成功・失敗問わずローカルバックアップ自体は完了している）
		$result_basename = basename( $result_path );
		$dropbox_result  = TNBU_Dropbox::maybe_upload_and_cleanup( $result_path );
		if ( is_wp_error( $dropbox_result ) ) {
			TNBU_Progress_Manager::set_progress(
				sprintf(
					/* translators: %s: error message */
					__( 'Dropbox upload error: %s', 'tiny-backup' ),
					$dropbox_result->get_error_message()
				),
				true,
				null
			);
			// アップロードに失敗してもローカルのファイルは消さないので、失敗ではなく警告として返す
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: 1: backup file name, 2: error message */
						__( 'The backup file (%1$s) was saved on this server, but uploading it to Dropbox failed. Check the Dropbox connection, then try again. Error: %2$s', 'tiny-backup' ),
						$result_basename,
						$dropbox_result->get_error_message()
					),
					'type'    => 'warning',
				)
			);
		}

		/* translators: %s: backup file name */
		$completed = sprintf( __( 'Backup completed: %s', 'tiny-backup' ), $result_basename );
		set_transient(
			'tnbu_flash_' . get_current_user_id(),
			array(
				'type' => 'success',
				'text' => $completed,
			),
			60
		);
		TNBU_Progress_Manager::set_progress( __( 'Completed', 'tiny-backup' ), true, null );
		wp_send_json_success(
			array(
				'path'    => $result_path,
				'message' => $completed,
			)
		);
	}

	/**
	 * バックアップ処理の進捗状況を取得するAJAX処理
	 */
	public static function ajax_progress() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_send_json_error( array( 'message' => self::forbidden_message() ), 403 );
		}
		$payload = TNBU_Progress_Manager::get_progress();
		wp_send_json( $payload );
	}

	/**
	 * アップロード先（wp_upload_dir()のbasedir）直下の項目を列挙する（AJAX）
	 */
	public static function ajax_list_wpcontent() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_send_json_error( array( 'message' => self::forbidden_message() ), 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'tnbu_files_ops' ) ) {
			wp_send_json_error( array( 'message' => self::expired_message() ), 403 );
		}
		$rel  = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$rel  = ltrim( $rel, '/' );
		$base = trailingslashit( TNBU_Core::get_uploads_dir() );

		// 1階層のみ表示。pathが空以外の場合は許可しない
		if ( '' !== $rel ) {
			wp_send_json_error( array( 'message' => __( 'This folder cannot be listed. Reload the page and try again.', 'tiny-backup' ) ), 400 );
		}

		$target      = $base;
		$real_base   = realpath( $base );
		$real_target = realpath( $target );
		if ( ! $real_base || ! $real_target ) {
			wp_send_json_error( array( 'message' => self::uploads_unreadable_message() ) );
		}
		// 両方とも実パス（シンボリックリンクを解決したパス）にそろえてから比べる。
		// 末尾にスラッシュを付けて、uploads-fooのような隣のフォルダーを配下と取り違えないようにする
		if ( 0 !== strpos( trailingslashit( wp_normalize_path( $real_target ) ), trailingslashit( wp_normalize_path( $real_base ) ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not read the uploads folder. Reload the page and try again.', 'tiny-backup' ) ), 400 );
		}
		$items = array();
		$dh    = @opendir( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 読み取り権限のないディレクトリでは警告が出るため抑制し、戻り値で成否を判定する
		if ( ! $dh ) {
			wp_send_json_error( array( 'message' => self::uploads_unreadable_message() ) );
		}
		// continue が増分式を実行する for 形式にして、条件式での代入を避けている
		for ( $entry = readdir( $dh ); false !== $entry; $entry = readdir( $dh ) ) {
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
			// アップロード先がどこにあっても、relはuploads/から始める（バックアップ時にアップロード先で解決する）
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
	 * バックアップファイルのダウンロードを処理する
	 * セキュリティチェック後にファイルをダウンロード
	 *
	 * @return void
	 */
	public static function handle_download_backup() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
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
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- 下の array_map でサニタイズしている。nonce は唯一の呼び出し元 ajax_start_backup() で検証済み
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

	/**
	 * nonceの検証に失敗したときに返す文言
	 * 画面を開いたまま時間が経つか、ログインし直すとnonceが無効になる
	 *
	 * @return string 翻訳済みの文言
	 */
	private static function expired_message() {
		return __( 'This page has expired. Reload the page and try again.', 'tiny-backup' );
	}

	/**
	 * uploadsフォルダーがない、または読み取れないときに返す文言
	 *
	 * @return string 翻訳済みの文言
	 */
	private static function uploads_unreadable_message() {
		return __( 'Could not read the uploads folder. Make sure the folder exists and the web server can read it, then reload the page.', 'tiny-backup' );
	}

	/**
	 * 選択されたバックアップファイルを削除する
	 */
	public static function handle_delete_selected_backups() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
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
