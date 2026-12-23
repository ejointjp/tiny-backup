<?php
/**
 * マルチサイトでのWP-CLIコマンド（ms-env.shの一時的なマルチサイトで、メインサイトとサブサイトの両方で走らせる）
 *
 * DBバックアップはメインサイトでだけ作り、サブサイトでは終了コード1で断る
 */
require_once __DIR__ . '/lib.php';

$site    = is_main_site() ? 'メインサイト' : 'サブサイト';
$backups = trailingslashit( TNBU_Core::get_backup_dir() );
$before  = glob( $backups . '*.zip' );
$res     = WP_CLI::runcommand(
	'tiny-backup db --porcelain --url=' . home_url( '/' ),
	array(
		'return'     => 'all',
		'launch'     => true,
		'exit_error' => false,
	)
);
$created = array_values( array_diff( glob( $backups . '*.zip' ), $before ) );
if ( is_main_site() ) {
	tnbu_check( "{$site}: dbが成功する", 0 === $res->return_code && array( trim( $res->stdout ) ) === $created, $res->stdout . $res->stderr );
} else {
	tnbu_check( "{$site}: dbは終了コード1で理由を出す", 1 === $res->return_code && false !== strpos( $res->stderr, 'they can be run only on the main site.' ), $res->stdout . $res->stderr );
	tnbu_check( "{$site}: ZIPを作らない", array() === $created );
}
foreach ( $created as $f ) {
	unlink( $f );
}

tnbu_finish();
