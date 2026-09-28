<?php
/**
 * Dropbox 連携クラス
 *
 * PKCE OAuth でユーザー所有の Dropbox にバックアップを保存する。
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dropbox 連携を受け持つクラス
 *
 * PKCE OAuth による接続・切断、トークンの暗号化保存と更新、
 * バックアップファイルのアップロード・一覧・削除を提供する。
 */
class TNBU_Dropbox {

	/** OAuth 認可エンドポイント */
	const AUTHORIZE_URL = 'https://www.dropbox.com/oauth2/authorize';
	/** OAuth トークン取得・更新エンドポイント */
	const TOKEN_URL = 'https://api.dropboxapi.com/oauth2/token';
	/** API v2 RPC エンドポイント */
	const API_URL = 'https://api.dropboxapi.com/2';
	/** API v2 アップロード（コンテンツ）エンドポイント */
	const CONTENT_URL = 'https://content.dropboxapi.com/2';

	/** 1チャンクで送信するサイズ（Dropboxは150MBが単一uploadの上限） */
	const CHUNK_SIZE = 8 * 1024 * 1024; // 8MB
	/** 単一 upload にするしきい値 */
	const SINGLE_UPLOAD_THRESHOLD = 140 * 1024 * 1024; // 140MB

	/** トークン保存オプションキー */
	const TOKEN_OPTION_KEY = 'tnbu_dropbox_tokens';
	/** PKCE verifier 一時保存トランジェントキー */
	const PKCE_TRANSIENT_KEY = 'tnbu_dropbox_pkce';
	/** OAuth state 一時保存トランジェントキー */
	const STATE_TRANSIENT_KEY = 'tnbu_dropbox_oauth_state';
	/** マルチサイトで、以前の接続を1回解除したかを記録するオプションキー */
	const MS_RESET_OPTION_KEY = 'tnbu_dropbox_ms_reset';

	/**
	 * フックを登録する
	 */
	public static function init() {
		add_action( 'admin_post_tnbu_dropbox_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_tnbu_dropbox_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_tnbu_dropbox_download', array( __CLASS__, 'handle_download' ) );
		add_action( 'admin_post_tnbu_dropbox_delete_selected', array( __CLASS__, 'handle_delete_selected' ) );
		// 設定画面読み込み時にコールバックを処理する（GET ?tnbu_dropbox_callback=1）
		add_action( 'admin_init', array( __CLASS__, 'maybe_handle_callback' ) );
		// マルチサイトでは、以前の接続を更新後の最初のリクエストで1回解除する（WP-Cronのイベントより先に走る）
		add_action( 'init', array( __CLASS__, 'maybe_reset_for_multisite' ) );
	}

	/**
	 * Dropbox 連携が有効か
	 * マスタースイッチ（dropbox_use）が ON で、かつ接続済みのとき true。
	 * チェックを外すだけならトークン・App key 等は残る（再オンで即復帰可能）。
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$opts = TNBU_Core::get_options();
		return ! empty( $opts['dropbox_use'] ) && self::is_connected();
	}

	/**
	 * 接続済み（refresh_token を保持している）か
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$tokens = self::get_tokens();
		return ! empty( $tokens['refresh_token'] );
	}

	/**
	 * 接続済みアカウントの表示用メールアドレスを取得
	 *
	 * @return string
	 */
	public static function get_connected_account_email() {
		$tokens = self::get_tokens();
		return isset( $tokens['account_email'] ) ? (string) $tokens['account_email'] : '';
	}

	/**
	 * リダイレクト URI（Dropbox App Console に登録してもらう URL）
	 * Dropbox はクエリ文字列付きの redirect_uri を厳格に弾くため、
	 * wp-admin のベース URL のみを使用する。code+state+transient で
	 * OAuth コールバックを判別する。
	 *
	 * @return string
	 */
	public static function get_redirect_uri() {
		return admin_url();
	}

	// ------------------------------------------------------------------
	// 接続フロー（PKCE OAuth）
	// ------------------------------------------------------------------

	/**
	 * 「Dropbox に接続」ボタンの処理
	 * code_verifier を生成・保存し、Dropbox の認可画面へリダイレクトする。
	 */
	public static function handle_connect() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tnbu_dropbox_connect_nonce'] ?? '' ) ), 'tnbu_dropbox_connect' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}

		$opts    = TNBU_Core::get_options( true );
		$app_key = isset( $opts['dropbox_app_key'] ) ? trim( (string) $opts['dropbox_app_key'] ) : '';
		if ( '' === $app_key ) {
			self::set_flash( 'error', __( 'Dropbox App key is not set.', 'tiny-backup' ) );
			wp_safe_redirect( self::settings_url() );
			exit;
		}

		// PKCE の code_verifier を生成（43〜128文字、URL-safe）
		$verifier  = self::generate_code_verifier();
		$challenge = self::code_challenge_s256( $verifier );
		$state     = wp_generate_password( 32, false );

		// ユーザー単位で保存（複数管理者の同時接続に備える）
		$uid = get_current_user_id();
		set_transient( self::PKCE_TRANSIENT_KEY . '_' . $uid, $verifier, 10 * MINUTE_IN_SECONDS );
		set_transient( self::STATE_TRANSIENT_KEY . '_' . $uid, $state, 10 * MINUTE_IN_SECONDS );

		$authorize_url = add_query_arg(
			array(
				'client_id'             => $app_key,
				'response_type'         => 'code',
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
				'token_access_type'     => 'offline', // refresh_token を必ず取得する
				'redirect_uri'          => self::get_redirect_uri(),
				'state'                 => $state,
			),
			self::AUTHORIZE_URL
		);

		// 認可画面は Dropbox のドメインなので wp_safe_redirect（同一ドメイン制約）は使えない
		wp_redirect( $authorize_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- 遷移先は自前で組み立てた Dropbox の認可 URL に限られる
		exit;
	}

	/**
	 * Dropbox からの戻り（認可コード受け取り）を処理する
	 * Dropbox は wp-admin/ にリダイレクトしてくる:
	 *   /wp-admin/?code=...&state=...
	 * 進行中の OAuth フロー（state transient 有り）かつ state 一致のときだけ処理する。
	 */
	public static function maybe_handle_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state is validated below
		if ( empty( $_GET['code'] ) || empty( $_GET['state'] ) ) {
			return;
		}
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			return;
		}
		// 進行中の OAuth フローが無ければ無視（誤発火対策）
		$uid_check            = get_current_user_id();
		$expected_state_check = get_transient( self::STATE_TRANSIENT_KEY . '_' . $uid_check );
		if ( empty( $expected_state_check ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state is validated below
		$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state is validated below
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

		$uid            = $uid_check;
		$expected_state = $expected_state_check;
		$verifier       = get_transient( self::PKCE_TRANSIENT_KEY . '_' . $uid );
		delete_transient( self::STATE_TRANSIENT_KEY . '_' . $uid );
		delete_transient( self::PKCE_TRANSIENT_KEY . '_' . $uid );

		if ( empty( $expected_state ) || ! hash_equals( (string) $expected_state, $state ) ) {
			self::set_flash( 'error', __( 'Dropbox connection failed: invalid state.', 'tiny-backup' ) );
			wp_safe_redirect( self::settings_url() );
			exit;
		}
		if ( empty( $verifier ) ) {
			self::set_flash( 'error', __( 'Dropbox connection failed: PKCE verifier missing.', 'tiny-backup' ) );
			wp_safe_redirect( self::settings_url() );
			exit;
		}

		$opts    = TNBU_Core::get_options( true );
		$app_key = isset( $opts['dropbox_app_key'] ) ? trim( (string) $opts['dropbox_app_key'] ) : '';

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'code'          => $code,
					'grant_type'    => 'authorization_code',
					'client_id'     => $app_key,
					'redirect_uri'  => self::get_redirect_uri(),
					'code_verifier' => $verifier,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			self::set_flash(
				'error',
				sprintf(
				/* translators: %s: error message */
					__( 'Dropbox connection failed: %s', 'tiny-backup' ),
					$response->get_error_message()
				)
			);
			wp_safe_redirect( self::settings_url() );
			exit;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) || empty( $body['refresh_token'] ) ) {
			$err = isset( $body['error_description'] ) ? $body['error_description'] : ( isset( $body['error'] ) ? $body['error'] : __( 'unknown error', 'tiny-backup' ) );
			self::set_flash(
				'error',
				sprintf(
				/* translators: %s: error message */
					__( 'Dropbox connection failed: %s', 'tiny-backup' ),
					$err
				)
			);
			wp_safe_redirect( self::settings_url() );
			exit;
		}

		$access_token  = (string) $body['access_token'];
		$refresh_token = (string) $body['refresh_token'];
		$expires_in    = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 14400;

		// 接続済みアカウントのメールアドレスを取得（表示用）
		$account_email = self::fetch_account_email( $access_token );

		self::save_tokens(
			array(
				'access_token'  => $access_token,
				'refresh_token' => $refresh_token,
				'expires_at'    => time() + $expires_in - 60, // 60秒バッファ
				'account_email' => $account_email,
			)
		);

		self::set_flash( 'success', __( 'Connected to Dropbox.', 'tiny-backup' ) );
		wp_safe_redirect( self::settings_url() );
		exit;
	}

	/**
	 * 切断（保存トークンを破棄）
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tnbu_dropbox_disconnect_nonce'] ?? '' ) ), 'tnbu_dropbox_disconnect' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}
		delete_option( self::TOKEN_OPTION_KEY );

		self::set_flash( 'success', __( 'Disconnected from Dropbox.', 'tiny-backup' ) );
		wp_safe_redirect( self::settings_url() );
		exit;
	}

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

	// ------------------------------------------------------------------
	// アップロード／一覧／削除
	// ------------------------------------------------------------------

	/**
	 * ローカルファイルを Dropbox にアップロードする
	 *
	 * @param string $local_path アップロード元のローカル絶対パス
	 * @param string $remote_name Dropbox 上の保存ファイル名（拡張子込み、ディレクトリなし）
	 * @return true|WP_Error
	 */
	public static function upload_file( $local_path, $remote_name ) {
		if ( ! is_file( $local_path ) ) {
			return new WP_Error( 'tnbu_dropbox_local_missing', __( 'Local backup file not found for upload.', 'tiny-backup' ) );
		}

		$access_token = self::get_valid_access_token();
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$remote_path = self::build_remote_path( $remote_name );
		$size        = filesize( $local_path );

		if ( $size <= self::SINGLE_UPLOAD_THRESHOLD ) {
			return self::upload_single( $access_token, $local_path, $remote_path );
		}
		return self::upload_chunked( $access_token, $local_path, $remote_path );
	}

	/**
	 * バックアップ完了後の Dropbox 連携処理（共通エントリポイント）
	 * - is_enabled() でなければ何もしない（true 返却）
	 * - アップロード成功後、keep_local が false ならローカルファイルを削除する
	 *
	 * @param string $local_path  ローカルバックアップファイルの絶対パス
	 * @return true|WP_Error true: スキップまたは成功 / WP_Error: アップロード失敗
	 */
	public static function maybe_upload_and_cleanup( $local_path ) {
		if ( ! self::is_enabled() ) {
			return true;
		}
		if ( ! is_string( $local_path ) || '' === $local_path || ! is_file( $local_path ) ) {
			return true;
		}
		TNBU_Progress_Manager::set_progress( __( 'Uploading to Dropbox', 'tiny-backup' ), false, null );
		$result = self::upload_file( $local_path, basename( $local_path ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		TNBU_Progress_Manager::set_progress( __( 'Dropbox upload completed', 'tiny-backup' ), false, null );

		$opts = TNBU_Core::get_options();
		if ( empty( $opts['dropbox_keep_local'] ) ) {
			wp_delete_file( $local_path );
		}
		return true;
	}

	/**
	 * 単一 upload（〜150MB）
	 *
	 * @param string $access_token Dropbox API の有効なアクセストークン
	 * @param string $local_path   アップロード元のローカルファイルパス
	 * @param string $remote_path  Dropbox 上の保存先パス
	 * @return true|WP_Error
	 */
	private static function upload_single( $access_token, $local_path, $remote_path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading binary backup for upload
		$body = file_get_contents( $local_path );
		if ( false === $body ) {
			return new WP_Error( 'tnbu_dropbox_read', __( 'Failed to read local backup file.', 'tiny-backup' ) );
		}
		$response = wp_remote_post(
			self::CONTENT_URL . '/files/upload',
			array(
				'timeout' => 600,
				'headers' => array(
					'Authorization'   => 'Bearer ' . $access_token,
					'Content-Type'    => 'application/octet-stream',
					'Dropbox-API-Arg' => self::json_header_arg(
						array(
							'path'       => $remote_path,
							'mode'       => 'overwrite',
							'autorename' => false,
							'mute'       => true,
						)
					),
				),
				'body'    => $body,
			)
		);
		return self::check_api_response( $response, 'upload' );
	}

	/**
	 * 分割 upload（150MB超〜数十GB）
	 * upload_session/start → append_v2 → finish
	 *
	 * @param string $access_token Dropbox API の有効なアクセストークン
	 * @param string $local_path   アップロード元のローカルファイルパス
	 * @param string $remote_path  Dropbox 上の保存先パス
	 * @return true|WP_Error
	 */
	private static function upload_chunked( $access_token, $local_path, $remote_path ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- 数十GBのバックアップをチャンク単位で送るため、ファイル全体をメモリに載せる WP_Filesystem ではなくストリームを直接扱う
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 開けない場合は警告を出さず戻り値で判定する
		$fp = @fopen( $local_path, 'rb' );
		if ( ! $fp ) {
			return new WP_Error( 'tnbu_dropbox_read', __( 'Failed to open local backup file.', 'tiny-backup' ) );
		}

		// 1) start: 最初のチャンクを送信してセッションIDを取得
		$first_chunk = fread( $fp, self::CHUNK_SIZE );
		if ( false === $first_chunk ) {
			fclose( $fp );
			return new WP_Error( 'tnbu_dropbox_read', __( 'Failed to read local backup file.', 'tiny-backup' ) );
		}
		$start_response = wp_remote_post(
			self::CONTENT_URL . '/files/upload_session/start',
			array(
				'timeout' => 300,
				'headers' => array(
					'Authorization'   => 'Bearer ' . $access_token,
					'Content-Type'    => 'application/octet-stream',
					'Dropbox-API-Arg' => self::json_header_arg( array( 'close' => false ) ),
				),
				'body'    => $first_chunk,
			)
		);
		$check          = self::check_api_response( $start_response, 'upload_session/start' );
		if ( is_wp_error( $check ) ) {
			fclose( $fp );
			return $check;
		}
		$start_body = json_decode( wp_remote_retrieve_body( $start_response ), true );
		$session_id = isset( $start_body['session_id'] ) ? (string) $start_body['session_id'] : '';
		if ( '' === $session_id ) {
			fclose( $fp );
			return new WP_Error( 'tnbu_dropbox_session', __( 'Dropbox upload session could not be created.', 'tiny-backup' ) );
		}
		$offset = strlen( $first_chunk );
		$size   = filesize( $local_path );

		// 2) append_v2: 残りを順次送信（最後のチャンクは finish に回す）
		while ( ! feof( $fp ) ) {
			$chunk = fread( $fp, self::CHUNK_SIZE );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			// 進捗（おおよそ）
			TNBU_Progress_Manager::set_progress(
				sprintf(
					/* translators: 1: uploaded bytes, 2: total bytes */
					__( 'Uploading to Dropbox: %1$s / %2$s', 'tiny-backup' ),
					size_format( $offset ),
					size_format( $size )
				),
				false,
				null
			);

			$is_last = feof( $fp );
			if ( $is_last ) {
				// 最後のチャンクは finish で送信
				$finish_response = wp_remote_post(
					self::CONTENT_URL . '/files/upload_session/finish',
					array(
						'timeout' => 600,
						'headers' => array(
							'Authorization'   => 'Bearer ' . $access_token,
							'Content-Type'    => 'application/octet-stream',
							'Dropbox-API-Arg' => self::json_header_arg(
								array(
									'cursor' => array(
										'session_id' => $session_id,
										'offset'     => $offset,
									),
									'commit' => array(
										'path'       => $remote_path,
										'mode'       => 'overwrite',
										'autorename' => false,
										'mute'       => true,
									),
								)
							),
						),
						'body'    => $chunk,
					)
				);
				fclose( $fp );
				return self::check_api_response( $finish_response, 'upload_session/finish' );
			}

			$append_response = wp_remote_post(
				self::CONTENT_URL . '/files/upload_session/append_v2',
				array(
					'timeout' => 300,
					'headers' => array(
						'Authorization'   => 'Bearer ' . $access_token,
						'Content-Type'    => 'application/octet-stream',
						'Dropbox-API-Arg' => self::json_header_arg(
							array(
								'cursor' => array(
									'session_id' => $session_id,
									'offset'     => $offset,
								),
								'close'  => false,
							)
						),
					),
					'body'    => $chunk,
				)
			);
			$append_check    = self::check_api_response( $append_response, 'upload_session/append_v2' );
			if ( is_wp_error( $append_check ) ) {
				fclose( $fp );
				return $append_check;
			}
			$offset += strlen( $chunk );
		}

		// ループ内で finish せずに抜けた場合（空の最終チャンク）
		$finish_response = wp_remote_post(
			self::CONTENT_URL . '/files/upload_session/finish',
			array(
				'timeout' => 600,
				'headers' => array(
					'Authorization'   => 'Bearer ' . $access_token,
					'Content-Type'    => 'application/octet-stream',
					'Dropbox-API-Arg' => self::json_header_arg(
						array(
							'cursor' => array(
								'session_id' => $session_id,
								'offset'     => $offset,
							),
							'commit' => array(
								'path'       => $remote_path,
								'mode'       => 'overwrite',
								'autorename' => false,
								'mute'       => true,
							),
						)
					),
				),
				'body'    => '',
			)
		);
		fclose( $fp );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return self::check_api_response( $finish_response, 'upload_session/finish' );
	}

	/**
	 * Dropbox 上のバックアップ保存フォルダ内のファイル一覧を取得する
	 *
	 * @return array|WP_Error 各要素は array{ name, path, size, server_modified } / 失敗時は WP_Error
	 */
	public static function list_files() {
		$access_token = self::get_valid_access_token();
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$response = wp_remote_post(
			self::API_URL . '/files/list_folder',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						// App folder 型ならルート＝Apps/<AppName>/ にスコープされ、
						// その配下のサイト別フォルダを参照する
						'path'      => self::get_remote_folder(),
						'recursive' => false,
					)
				),
			)
		);

		// フォルダ未作成（path/not_found）はエラー扱いせず空配列で返す
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 409 === $code ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( isset( $body['error']['.tag'] ) && 'path' === $body['error']['.tag'] ) {
				return array();
			}
		}

		$check = self::check_api_response( $response, 'list_folder' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$body  = json_decode( wp_remote_retrieve_body( $response ), true );
		$files = array();
		if ( isset( $body['entries'] ) && is_array( $body['entries'] ) ) {
			foreach ( $body['entries'] as $entry ) {
				if ( isset( $entry['.tag'] ) && 'file' === $entry['.tag'] ) {
					$files[] = array(
						'name'            => isset( $entry['name'] ) ? (string) $entry['name'] : '',
						'path'            => isset( $entry['path_lower'] ) ? (string) $entry['path_lower'] : '',
						'size'            => isset( $entry['size'] ) ? (int) $entry['size'] : 0,
						'server_modified' => isset( $entry['server_modified'] ) ? (string) $entry['server_modified'] : '',
					);
				}
			}
		}
		return $files;
	}

	/**
	 * Dropbox 上のファイルを削除する
	 *
	 * @param string $remote_path フルパス（例: /TinyBackup/foo.zip）
	 * @return true|WP_Error
	 */
	public static function delete_file( $remote_path ) {
		$access_token = self::get_valid_access_token();
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}
		$response = wp_remote_post(
			self::API_URL . '/files/delete_v2',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'path' => $remote_path ) ),
			)
		);
		return self::check_api_response( $response, 'delete_v2' );
	}

	/**
	 * Dropbox 上のファイルの一時ダウンロード URL を取得する（4時間有効）
	 *
	 * @param string $remote_path 対象ファイルの Dropbox 上のパス
	 * @return string|WP_Error
	 */
	public static function get_temporary_link( $remote_path ) {
		$access_token = self::get_valid_access_token();
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}
		$response = wp_remote_post(
			self::API_URL . '/files/get_temporary_link',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'path' => $remote_path ) ),
			)
		);
		$check    = self::check_api_response( $response, 'get_temporary_link' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['link'] ) ) {
			return new WP_Error( 'tnbu_dropbox_link', __( 'Dropbox did not return a download link.', 'tiny-backup' ) );
		}
		return (string) $body['link'];
	}

	/**
	 * Dropbox 上のファイルダウンロードをハンドルする
	 * 一時 URL を取得して 302 リダイレクトする
	 */
	public static function handle_download() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['tnbu_dropbox_download_nonce'] ?? '' ) ), 'tnbu_dropbox_download' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}
		$file = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		if ( '' === $file || ! TNBU_Utilities::validate_backup_filename( $file ) ) {
			wp_die( esc_html__( 'Invalid file name.', 'tiny-backup' ) );
		}
		$remote_path = self::build_remote_path( $file );
		$link        = self::get_temporary_link( $remote_path );
		if ( is_wp_error( $link ) ) {
			wp_die( esc_html( $link->get_error_message() ) );
		}
		// Dropbox の一時 URL は外部ドメインなので wp_redirect を使用
		// （wp_safe_redirect は同一ドメイン制約のため不可）
		wp_redirect( $link ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- 遷移先は Dropbox API が返した一時ダウンロード URL に限られる
		exit;
	}

	/**
	 * Dropbox 上のファイル削除（チェックボックス選択）
	 */
	public static function handle_delete_selected() {
		if ( ! current_user_can( TNBU_Core::get_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'tiny-backup' ) );
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tnbu_dropbox_delete_nonce'] ?? '' ) ), 'tnbu_dropbox_delete_selected' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'tiny-backup' ) );
		}
		$files = isset( $_POST['files'] ) && is_array( $_POST['files'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['files'] ) ) : array();
		$ok    = 0;
		$ng    = 0;
		foreach ( $files as $filename ) {
			if ( ! TNBU_Utilities::validate_backup_filename( $filename ) ) {
				continue;
			}
			$result = self::delete_file( self::build_remote_path( $filename ) );
			if ( is_wp_error( $result ) ) {
				++$ng;
			} else {
				++$ok;
			}
		}
		self::set_flash(
			0 === $ng ? 'success' : 'error',
			0 === $ng
				? __( 'Selected Dropbox files have been deleted.', 'tiny-backup' )
				: sprintf(
					/* translators: 1: deleted count, 2: failed count */
					__( 'Dropbox deletion: %1$d succeeded, %2$d failed.', 'tiny-backup' ),
					$ok,
					$ng
				)
		);
		wp_safe_redirect( self::settings_url() );
		exit;
	}

	/**
	 * 名前パターンに合う古いファイルを最大世代数を超える分だけ削除する
	 * （server_modified の新しい順で残す）
	 *
	 * @param string $name_substring 'db-auto' または 'files-auto' を含むファイルのみ対象
	 * @param int    $max            残す世代数。これを超えた古いものを削除する
	 * @return void
	 */
	public static function cleanup_old_remote( $name_substring, $max ) {
		$files = self::list_files();
		if ( is_wp_error( $files ) ) {
			return;
		}
		$matched = array();
		foreach ( $files as $f ) {
			if ( false !== strpos( $f['name'], $name_substring ) ) {
				$matched[] = $f;
			}
		}
		if ( count( $matched ) <= $max ) {
			return;
		}
		usort(
			$matched,
			function ( $a, $b ) {
				return strcmp( $b['server_modified'], $a['server_modified'] );
			}
		);
		$to_delete = array_slice( $matched, $max );
		foreach ( $to_delete as $f ) {
			self::delete_file( $f['path'] );
		}
	}

	// ------------------------------------------------------------------
	// アクセストークン管理（暗号化保存・自動リフレッシュ）
	// ------------------------------------------------------------------

	/**
	 * 有効なアクセストークンを取得する（必要なら refresh）
	 *
	 * @return string|WP_Error
	 */
	private static function get_valid_access_token() {
		$tokens = self::get_tokens();
		if ( empty( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'tnbu_dropbox_not_connected', __( 'Dropbox is not connected.', 'tiny-backup' ) );
		}
		// まだ有効なら使う
		if ( ! empty( $tokens['access_token'] ) && ! empty( $tokens['expires_at'] ) && time() < (int) $tokens['expires_at'] ) {
			return (string) $tokens['access_token'];
		}
		// refresh
		$opts    = TNBU_Core::get_options();
		$app_key = isset( $opts['dropbox_app_key'] ) ? trim( (string) $opts['dropbox_app_key'] ) : '';
		if ( '' === $app_key ) {
			return new WP_Error( 'tnbu_dropbox_no_appkey', __( 'Dropbox App key is not set.', 'tiny-backup' ) );
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 30,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => (string) $tokens['refresh_token'],
					'client_id'     => $app_key,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			$err = isset( $body['error_description'] ) ? $body['error_description'] : ( isset( $body['error'] ) ? $body['error'] : 'unknown' );
			return new WP_Error(
				'tnbu_dropbox_refresh',
				sprintf(
				/* translators: %s: error message */
					__( 'Dropbox token refresh failed: %s', 'tiny-backup' ),
					$err
				)
			);
		}
		$tokens['access_token'] = (string) $body['access_token'];
		$tokens['expires_at']   = time() + ( isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 14400 ) - 60;
		// Dropbox は refresh のときに refresh_token を返さない（既存を継続使用）
		self::save_tokens( $tokens );
		return $tokens['access_token'];
	}

	/**
	 * 接続済みアカウントのメールアドレスを取得（表示用）
	 *
	 * @param string $access_token Dropbox API の有効なアクセストークン
	 * @return string
	 */
	private static function fetch_account_email( $access_token ) {
		$response = wp_remote_post(
			self::API_URL . '/users/get_current_account',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				// Dropbox の RPC は本文 null（"null" 文字列）を要求する
				'body'    => 'null',
			)
		);
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return isset( $body['email'] ) ? (string) $body['email'] : '';
	}

	/**
	 * 保存済みトークンを取得する（復号）
	 *
	 * @return array
	 */
	private static function get_tokens() {
		$blob = get_option( self::TOKEN_OPTION_KEY, '' );
		if ( ! is_string( $blob ) || '' === $blob ) {
			return array();
		}
		$decrypted = self::decrypt( $blob );
		if ( '' === $decrypted ) {
			return array();
		}
		$data = json_decode( $decrypted, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * トークンを暗号化保存する
	 *
	 * @param array $tokens access_token / refresh_token / expires_at を含む配列
	 */
	private static function save_tokens( array $tokens ) {
		$encrypted = self::encrypt( wp_json_encode( $tokens ) );
		update_option( self::TOKEN_OPTION_KEY, $encrypted, false );
	}

	/**
	 * 暗号化（AES-256-CBC、AUTH_KEY 派生）
	 *
	 * @param string $plain 暗号化する平文
	 * @return string base64エンコード済みの「IV+暗号文」
	 */
	private static function encrypt( $plain ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			// openssl がない環境では base64 のみ（PoC レベル。WP標準環境は OK）
			return 'b64:' . base64_encode( (string) $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- トークンをオプションへ保存するためのエンコードで、コードの難読化ではない
		}
		$key    = self::derive_key();
		$iv     = openssl_random_pseudo_bytes( 16 );
		$cipher = openssl_encrypt( (string) $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return '';
		}
		return 'enc:' . base64_encode( $iv . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- IV+暗号文をオプションへ保存するためのエンコードで、コードの難読化ではない
	}

	/**
	 * 復号
	 *
	 * @param string $blob encrypt() が返した接頭辞付きの文字列
	 * @return string
	 */
	private static function decrypt( $blob ) {
		if ( 0 === strpos( $blob, 'b64:' ) ) {
			$decoded = base64_decode( substr( $blob, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- encrypt() が保存した値を戻すためのデコード
			return false === $decoded ? '' : $decoded;
		}
		if ( 0 !== strpos( $blob, 'enc:' ) ) {
			return '';
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $blob, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- encrypt() が保存した IV+暗号文を戻すためのデコード
		if ( false === $raw || strlen( $raw ) < 17 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$cipher = substr( $raw, 16 );
		$key    = self::derive_key();
		$plain  = openssl_decrypt( $cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}

	/**
	 * 暗号鍵を WP の AUTH_KEY 等から派生させる
	 * これらが定義されていない（テスト環境など）場合は site_url にフォールバック
	 *
	 * @return string 32バイトの鍵
	 */
	private static function derive_key() {
		$material = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'NONCE_KEY' ) as $name ) {
			if ( defined( $name ) ) {
				$material .= constant( $name );
			}
		}
		if ( '' === $material ) {
			$material = site_url() . ABSPATH;
		}
		return hash( 'sha256', 'tnbu-dropbox|' . $material, true );
	}

	// ------------------------------------------------------------------
	// 補助
	// ------------------------------------------------------------------

	/**
	 * Dropbox 上の保存先フォルダ名（先頭スラッシュ付き）
	 * 同一の Dropbox App を複数サイトで共有してもファイル名が衝突しないよう、
	 * デフォルトは home_url() から派生したサイトホスト名を使用する。
	 *
	 * @return string 例: '/example.com'。空にすると App folder 直下
	 */
	private static function get_remote_folder() {
		$opts   = TNBU_Core::get_options();
		$folder = isset( $opts['dropbox_remote_folder'] ) ? trim( (string) $opts['dropbox_remote_folder'] ) : '';
		$folder = trim( $folder, "/ \t\n\r\0\x0B" );
		if ( '' === $folder ) {
			return '';
		}
		return '/' . $folder;
	}

	/**
	 * Dropbox 上の保存パス（フォルダ + ファイル名）
	 *
	 * @param string $remote_name 保存するファイル名
	 * @return string
	 */
	private static function build_remote_path( $remote_name ) {
		$folder      = self::get_remote_folder();
		$remote_name = ltrim( $remote_name, '/' );
		return ( '' === $folder ? '' : $folder ) . '/' . $remote_name;
	}

	/**
	 * 既定の Dropbox 保存先フォルダ名を生成する
	 * home_url() のホスト＋パス＋ポートを区切り文字で連結してサニタイズしたもの。
	 * 例:
	 *   - https://example.com         → 'example.com'
	 *   - https://example.com/blog    → 'example.com-blog'
	 *   - http://localhost:8000       → 'localhost-8000'
	 *
	 * @return string
	 */
	public static function default_remote_folder() {
		$parts = wp_parse_url( home_url() );
		$host  = isset( $parts['host'] ) ? (string) $parts['host'] : 'wp-site';
		$path  = isset( $parts['path'] ) ? trim( (string) $parts['path'], '/' ) : '';
		$port  = isset( $parts['port'] ) ? (int) $parts['port'] : 0;

		$name = $host;
		if ( '' !== $path ) {
			$name .= '-' . str_replace( '/', '-', $path );
		}
		if ( $port > 0 ) {
			$name .= '-' . $port;
		}
		// Dropbox の禁止文字（< > : " / \ | ? * 制御文字）を除去
		$name = preg_replace( '#[<>:"/\\\\|?*\x00-\x1F]#', '', $name );
		// 連続するハイフンを単一化、両端のハイフン除去
		$name = preg_replace( '/-+/', '-', (string) $name );
		$name = trim( $name, '-' );
		return '' !== $name ? $name : 'wp-site';
	}

	/**
	 * Dropbox-API-Arg ヘッダ用の JSON 文字列を生成
	 * （非ASCIIは \uXXXX エスケープが必須）
	 *
	 * @param array $arg ヘッダに載せる引数の連想配列
	 * @return string
	 */
	private static function json_header_arg( array $arg ) {
		// JSON_UNESCAPED_UNICODE を「使わない」：ヘッダ送信のため非ASCIIをエスケープする
		return wp_json_encode( $arg );
	}

	/**
	 * APIレスポンスをチェックして WP_Error/true に正規化する
	 *
	 * @param array|WP_Error $response wp_remote_*() の戻り値
	 * @param string         $endpoint ログ用のエンドポイント名
	 * @return true|WP_Error
	 */
	private static function check_api_response( $response, $endpoint ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		$body = wp_remote_retrieve_body( $response );
		$msg  = '';
		$json = json_decode( $body, true );
		if ( is_array( $json ) ) {
			if ( isset( $json['error_summary'] ) ) {
				$msg = (string) $json['error_summary'];
			} elseif ( isset( $json['error_description'] ) ) {
				$msg = (string) $json['error_description'];
			} elseif ( isset( $json['error'] ) ) {
				$msg = is_string( $json['error'] ) ? $json['error'] : wp_json_encode( $json['error'] );
			}
		}
		if ( '' === $msg ) {
			$msg = mb_substr( (string) $body, 0, 200 );
		}
		return new WP_Error(
			'tnbu_dropbox_api',
			sprintf(
				/* translators: 1: endpoint name, 2: HTTP status code, 3: error message */
				__( 'Dropbox API error (%1$s, HTTP %2$d): %3$s', 'tiny-backup' ),
				$endpoint,
				$code,
				$msg
			)
		);
	}

	/**
	 * PKCE: code_verifier を生成（43〜128文字、URL-safe）
	 *
	 * @return string
	 */
	private static function generate_code_verifier() {
		$bytes = random_bytes( 64 );
		// URL-safe Base64（パディング除去）
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE（RFC 7636）が要求する URL-safe Base64
	}

	/**
	 * PKCE: code_challenge（S256）
	 *
	 * @param string $verifier generate_code_verifier() が生成した code_verifier
	 * @return string
	 */
	private static function code_challenge_s256( $verifier ) {
		$hash = hash( 'sha256', $verifier, true );
		return rtrim( strtr( base64_encode( $hash ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE（RFC 7636）が要求する URL-safe Base64
	}

	/**
	 * 設定画面 URL
	 *
	 * @return string
	 */
	private static function settings_url() {
		return admin_url( 'tools.php?page=tnbu' );
	}

	/**
	 * 一時メッセージ保存（管理画面側で表示）
	 *
	 * @param string $type 'success' or 'error'
	 * @param string $text 管理画面に表示するメッセージ
	 */
	private static function set_flash( $type, $text ) {
		set_transient(
			'tnbu_flash_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
			),
			60
		);
	}
}
