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
