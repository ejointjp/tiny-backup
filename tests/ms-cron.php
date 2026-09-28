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
