<?php
/**
 * 自動バックアップ（WP-Cron）クラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-Cron による自動バックアップを管理するクラス
 *
 * 設定に応じたスケジュールの登録・再登録、定期実行、世代数を超えた
 * 古いバックアップの削除、失敗時のメール通知を受け持つ。
 */
class TNBU_Cron {

	/** WP-Cron で使用するフック名 */
	const HOOK_DB    = 'tnbu_auto_backup_db';
	const HOOK_FILES = 'tnbu_auto_backup_files';

	/**
	 * フックを登録する
	 */
	public static function init() {
		add_action( self::HOOK_DB, array( __CLASS__, 'run_db_backup' ) );
		add_action( self::HOOK_FILES, array( __CLASS__, 'run_files_backup' ) );

		// 毎時チェックして、スケジュールが設定と合っているか確認
		add_action( 'admin_init', array( __CLASS__, 'maybe_reschedule' ) );
	}

	/**
	 * DB自動バックアップを実行
	 */
	public static function run_db_backup() {
		if ( ! TNBU_Core::is_db_backup_available() ) {
			// マルチサイトのサブサイトに以前の予定が残っていた。ダンプは作らず、次回以降の予定も消す
			// （WP-Cronは繰り返しの予定を、このフックを呼ぶ前に次回へ登録し直している）
			wp_clear_scheduled_hook( self::HOOK_DB );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron context, no admin UI available
			error_log( 'Tiny Backup: database backups run only on the main site of a multisite network. Removed the automatic database backup schedule on this site.' );
			return;
		}
		$opts = TNBU_Core::get_options( true );
		if ( empty( $opts['auto_backup_db_schedule'] ) ) {
			return;
		}

		$template  = TNBU_Core::DEFAULT_AUTO_DB_FILENAME_TEMPLATE;
		$base_name = TNBU_Utilities::replace_template_vars( $template );
		$abs_dir   = TNBU_Core::get_backup_dir();
		$dir_check = TNBU_Utilities::ensure_directory( $abs_dir );
		if ( is_wp_error( $dir_check ) ) {
			$error_msg = $dir_check->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron context, no admin UI available
			error_log( 'Tiny Backup auto DB backup failed: ' . $error_msg );
			self::notify_failure( 'database', 'server', $error_msg );
			return;
		}

		$result = TNBU_Database_Backup::perform_backup( $template );
		if ( is_wp_error( $result ) ) {
			$error_msg = $result->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Tiny Backup auto DB backup failed: ' . $error_msg );
			self::notify_failure( 'database', 'server', $error_msg );
			return;
		}

		// Dropbox が有効ならアップロード
		$dropbox_result = TNBU_Dropbox::maybe_upload_and_cleanup( $result );
		if ( is_wp_error( $dropbox_result ) ) {
			$error_msg = $dropbox_result->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Tiny Backup auto DB backup Dropbox upload failed: ' . $error_msg );
			self::notify_failure( 'database', 'dropbox', $error_msg );
			// アップロードに失敗してもローカルファイルは残るので、世代管理は継続
		}

		// 世代管理（ローカル）
		$max = self::get_db_max_generations();
		self::cleanup_old_backups( 'db-auto', $max );
		// Dropbox 側の世代管理（保存数は別設定）
		if ( TNBU_Dropbox::is_enabled() ) {
			TNBU_Dropbox::cleanup_old_remote( 'db-auto', self::get_db_max_dropbox() );
		}
	}

	/**
	 * ファイル自動バックアップを実行
	 */
	public static function run_files_backup() {
		$opts = TNBU_Core::get_options( true );
		if ( empty( $opts['auto_backup_files_schedule'] ) ) {
			return;
		}

		$abs_dir   = TNBU_Core::get_backup_dir();
		$dir_check = TNBU_Utilities::ensure_directory( $abs_dir );
		if ( is_wp_error( $dir_check ) ) {
			$error_msg = $dir_check->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Tiny Backup auto files backup failed: ' . $error_msg );
			self::notify_failure( 'files', 'server', $error_msg );
			return;
		}

		$selected = ! empty( $opts['selected_items'] ) && is_array( $opts['selected_items'] )
			? array_values(
				array_filter(
					array_map(
						function ( $p ) {
							return ltrim( (string) $p, '/' );
						},
						$opts['selected_items']
					)
				)
			)
			: array();

		if ( empty( $selected ) ) {
			$error_msg = 'No targets selected';
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Tiny Backup auto files backup skipped: ' . $error_msg );
			self::notify_failure( 'files', 'server', $error_msg );
			return;
		}

		$template = TNBU_Core::DEFAULT_AUTO_FILES_FILENAME_TEMPLATE;
		$result   = TNBU_File_Backup::perform_files_backup_selected( $selected, $template );
		if ( is_wp_error( $result ) ) {
			$error_msg = $result->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Tiny Backup auto files backup failed: ' . $error_msg );
			self::notify_failure( 'files', 'server', $error_msg );
			return;
		}

		// Dropbox が有効ならアップロード
		$dropbox_result = TNBU_Dropbox::maybe_upload_and_cleanup( $result );
		if ( is_wp_error( $dropbox_result ) ) {
			$error_msg = $dropbox_result->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Tiny Backup auto files backup Dropbox upload failed: ' . $error_msg );
			self::notify_failure( 'files', 'dropbox', $error_msg );
		}

		// 世代管理（ローカル）
		$max = self::get_files_max_generations();
		self::cleanup_old_backups( 'files-auto', $max );
		// Dropbox 側の世代管理（保存数は別設定）
		if ( TNBU_Dropbox::is_enabled() ) {
			TNBU_Dropbox::cleanup_old_remote( 'files-auto', self::get_files_max_dropbox() );
		}
	}

	/**
	 * 設定変更時にスケジュールを再登録する
	 */
	public static function maybe_reschedule() {
		$opts = TNBU_Core::get_options( true );

		// DB スケジュール（マルチサイトのサブサイトでは空として同期し、以前の予定を消す）
		self::sync_schedule(
			self::HOOK_DB,
			TNBU_Core::is_db_backup_available() ? ( $opts['auto_backup_db_schedule'] ?? '' ) : '',
			$opts['auto_backup_db_time'] ?? '03:00',
			$opts['auto_backup_db_day_of_week'] ?? '0',
			$opts['auto_backup_db_day'] ?? '1'
		);

		// ファイル スケジュール
		self::sync_schedule(
			self::HOOK_FILES,
			$opts['auto_backup_files_schedule'] ?? '',
			$opts['auto_backup_files_time'] ?? '03:00',
			$opts['auto_backup_files_day_of_week'] ?? '0',
			$opts['auto_backup_files_day'] ?? '1'
		);
	}

	/**
	 * 個別フックのスケジュールを設定と同期させる
	 *
	 * @param string $hook     WP-Cronフック名
	 * @param string $schedule 'daily' | 'weekly' | 'monthly' | ''
	 * @param string $time     時刻（'00:00'〜'23:30'）
	 * @param string $dow      曜日（'0'〜'6'、weeklyのみ）
	 * @param string $day      日付（'1'〜'28'、monthlyのみ）
	 */
	private static function sync_schedule( $hook, $schedule, $time, $dow, $day ) {
		// スケジュールの設定値からハッシュを生成（変更検知用）
		$desired_hash = md5( $schedule . $time . $dow . $day );
		$hash_key     = 'tnbu_schedule_hash_' . $hook;
		$saved_hash   = get_option( $hash_key, '' );

		// 設定が変わっていなければ何もしない
		if ( $desired_hash === $saved_hash ) {
			return;
		}

		// 既存スケジュールをクリア
		$timestamp = wp_next_scheduled( $hook );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $hook );
		}

		// 無効なら解除のみ
		if ( '' === $schedule ) {
			update_option( $hash_key, $desired_hash, false );
			return;
		}

		// 次回実行時刻を計算
		$time_parts = explode( ':', $time );
		$hour       = (int) ( $time_parts[0] ?? 3 );
		$minute     = (int) ( $time_parts[1] ?? 0 );
		$next_run   = self::calculate_next_run( $schedule, $hour, $minute, (int) $dow, (int) $day );

		// WP-Cron の recurrence を取得
		$recurrence = self::get_wp_recurrence( $schedule );

		wp_schedule_event( $next_run, $recurrence, $hook );
		update_option( $hash_key, $desired_hash, false );
	}

	/**
	 * 次回実行のUNIXタイムスタンプを計算する
	 *
	 * @param string $schedule 'daily' | 'weekly' | 'monthly'
	 * @param int    $hour     時 (0-23)
	 * @param int    $minute   分 (0 or 30)
	 * @param int    $dow      曜日 (0=日〜6=土、weeklyのみ)
	 * @param int    $day      日付 (1-28、monthlyのみ)
	 * @return int UNIXタイムスタンプ
	 */
	private static function calculate_next_run( $schedule, $hour, $minute, $dow, $day ) {
		// WordPress のタイムゾーンを使用
		$timezone = wp_timezone();
		$now      = new DateTimeImmutable( 'now', $timezone );

		switch ( $schedule ) {
			case 'every_minute':
				// デバッグ用: 次の分に実行
				return $now->modify( '+1 minute' )->setTime(
					(int) $now->format( 'G' ),
					(int) $now->format( 'i' ) + 1,
					0
				)->getTimestamp();

			case 'daily':
				$candidate = $now->setTime( $hour, $minute, 0 );
				if ( $candidate <= $now ) {
					$candidate = $candidate->modify( '+1 day' );
				}
				break;

			case 'weekly':
				// PHP の曜日: 0=日, 1=月, ..., 6=土
				$current_dow = (int) $now->format( 'w' );
				$diff        = $dow - $current_dow;
				if ( $diff < 0 ) {
					$diff += 7;
				}
				$candidate = $now->modify( "+{$diff} days" )->setTime( $hour, $minute, 0 );
				if ( $candidate <= $now ) {
					$candidate = $candidate->modify( '+7 days' );
				}
				break;

			case 'monthly':
				$candidate = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), $day )->setTime( $hour, $minute, 0 );
				if ( $candidate <= $now ) {
					$candidate = $candidate->modify( '+1 month' );
				}
				// 月末を超えた場合の補正（例: 31日→28日の月）
				if ( (int) $candidate->format( 'j' ) !== $day ) {
					$candidate = $candidate->modify( 'last day of this month' )->setTime( $hour, $minute, 0 );
				}
				break;

			default:
				return $now->getTimestamp() + HOUR_IN_SECONDS;
		}

		return $candidate->getTimestamp();
	}

	/**
	 * スケジュール文字列をWP-Cronのrecurrenceに変換
	 *
	 * @param string $schedule 'daily' | 'weekly' | 'monthly'
	 * @return string WP-Cronのrecurrence
	 */
	private static function get_wp_recurrence( $schedule ) {
		switch ( $schedule ) {
			case 'every_minute':
				return 'tnbu_every_minute';
			case 'daily':
				return 'daily';
			case 'weekly':
				return 'weekly';
			case 'monthly':
				return 'tnbu_monthly';
			default:
				return 'daily';
		}
	}

	/**
	 * WP-Cron にカスタムスケジュール（monthly）を追加
	 *
	 * @param array $schedules 既存のスケジュール
	 * @return array 更新されたスケジュール
	 */
	public static function add_cron_schedules( $schedules ) {
		$schedules['tnbu_monthly'] = array(
			'interval' => 30 * DAY_IN_SECONDS,
			'display'  => __( 'Once Monthly', 'tiny-backup' ),
		);
		if ( defined( 'TNBU_CRON_DEBUG' ) && TNBU_CRON_DEBUG ) {
			$schedules['tnbu_every_minute'] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => 'Every Minute (debug)',
			);
		}
		return $schedules;
	}

	/**
	 * 古い自動バックアップファイルを削除する（世代管理）
	 *
	 * @param string $type 'db-auto' or 'files-auto'
	 * @param int    $max  保持する最大世代数
	 */
	private static function cleanup_old_backups( $type, $max ) {
		$backup_dir = TNBU_Core::get_backup_dir();
		if ( ! is_dir( $backup_dir ) ) {
			return;
		}

		// 名前は「{db}-{date}-db-auto-{token}.sql.zip」「{db}-{date}-files-auto-{token}.zip」。
		// 手動バックアップには「-db-auto-」「-files-auto-」が現れないので誤って消さない
		$files = glob( $backup_dir . '/*-' . $type . '-*.zip' );
		if ( empty( $files ) || count( $files ) <= $max ) {
			return;
		}

		// 更新日時でソート（新しい順）
		usort(
			$files,
			function ( $a, $b ) {
				return filemtime( $b ) - filemtime( $a );
			}
		);

		// 古いファイルを削除
		$to_delete = array_slice( $files, $max );
		foreach ( $to_delete as $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * DB保持世代数を取得
	 *
	 * @return int
	 */
	private static function get_db_max_generations() {
		$opts = TNBU_Core::get_options();
		$max  = isset( $opts['auto_backup_db_max_generations'] ) ? (int) $opts['auto_backup_db_max_generations'] : TNBU_Core::DEFAULT_AUTO_DB_MAX_FILES;
		return max( 1, min( 100, $max ) );
	}

	/**
	 * ファイル保持世代数を取得
	 *
	 * @return int
	 */
	private static function get_files_max_generations() {
		$opts = TNBU_Core::get_options();
		$max  = isset( $opts['auto_backup_files_max_generations'] ) ? (int) $opts['auto_backup_files_max_generations'] : TNBU_Core::DEFAULT_AUTO_FILES_MAX_FILES;
		return max( 1, min( 100, $max ) );
	}

	/**
	 * Dropbox 上の DB 保存数を取得
	 *
	 * @return int
	 */
	private static function get_db_max_dropbox() {
		$opts = TNBU_Core::get_options();
		$max  = isset( $opts['auto_backup_db_max_dropbox'] ) ? (int) $opts['auto_backup_db_max_dropbox'] : TNBU_Core::DEFAULT_AUTO_DB_MAX_FILES;
		return max( 1, min( 100, $max ) );
	}

	/**
	 * Dropbox 上のファイル保存数を取得
	 *
	 * @return int
	 */
	private static function get_files_max_dropbox() {
		$opts = TNBU_Core::get_options();
		$max  = isset( $opts['auto_backup_files_max_dropbox'] ) ? (int) $opts['auto_backup_files_max_dropbox'] : TNBU_Core::DEFAULT_AUTO_FILES_MAX_FILES;
		return max( 1, min( 100, $max ) );
	}

	/**
	 * 自動バックアップの失敗をメール通知する
	 * 失敗箇所（サーバ／Dropbox）と原因をまとめて1通だけ送る。
	 *
	 * @param string $type  'database' or 'files'
	 * @param string $stage 'server' or 'dropbox'
	 * @param string $error エラーメッセージ
	 */
	private static function notify_failure( $type, $stage, $error ) {
		$opts = TNBU_Core::get_options();
		if ( empty( $opts['auto_backup_email_failure'] ) ) {
			return;
		}

		$type_label  = ( 'database' === $type )
			? __( 'Database', 'tiny-backup' )
			: _x( 'Files', 'auto backup setting', 'tiny-backup' );
		$stage_label = ( 'dropbox' === $stage )
			? __( 'Dropbox', 'tiny-backup' )
			: __( 'Server', 'tiny-backup' );

		$site_name = get_bloginfo( 'name' );
		/* translators: 1: site name, 2: backup type (Database/Files) */
		$subject = sprintf( __( '[%1$s] Backup failed (%2$s)', 'tiny-backup' ), $site_name, $type_label );

		/* translators: %s: backup type */
		$body = sprintf( __( 'Backup type: %s', 'tiny-backup' ) . "\n", $type_label );
		/* translators: %s: failure stage (Server/Dropbox) */
		$body .= sprintf( __( 'Failure stage: %s', 'tiny-backup' ) . "\n", $stage_label );
		/* translators: %s: site URL */
		$body .= sprintf( __( 'Site: %s', 'tiny-backup' ) . "\n", home_url() );
		/* translators: %s: date and time */
		$body .= sprintf( __( 'Time: %s', 'tiny-backup' ) . "\n", wp_date( 'Y-m-d H:i:s' ) );
		$body .= "\n";
		/* translators: %s: error message */
		$body .= sprintf( __( 'Error: %s', 'tiny-backup' ) . "\n", $error );
		$body .= "\n";
		/* translators: %s: settings page URL */
		$body .= sprintf( __( 'Settings: %s', 'tiny-backup' ) . "\n", admin_url( 'tools.php?page=tnbu' ) );

		wp_mail( get_option( 'admin_email' ), $subject, $body );
	}

	/**
	 * 全スケジュールを解除する（プラグイン無効化時）
	 */
	public static function unschedule_all() {
		$hooks = array( self::HOOK_DB, self::HOOK_FILES );
		foreach ( $hooks as $hook ) {
			$timestamp = wp_next_scheduled( $hook );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, $hook );
			}
			// ハッシュもクリア
			delete_option( 'tnbu_schedule_hash_' . $hook );
		}
	}
}
