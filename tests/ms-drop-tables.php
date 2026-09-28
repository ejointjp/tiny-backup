<?php
/**
 * 一時的なマルチサイトのテーブル（接頭辞tnbutestms_）を消す（ms-env.shが開発サイトで実行する）
 *
 * 接頭辞は固定し、開発サイトのテーブルには触れない。一時的なマルチサイトの中からは実行しない
 */
global $wpdb;
$prefix = 'tnbutestms_';
if ( $wpdb->base_prefix === $prefix ) {
	echo "NG 一時的なマルチサイトの中では実行しない\n";
	exit( 1 );
}
$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
foreach ( $tables as $table ) {
	if ( 0 === strpos( $table, $prefix ) ) {
		$wpdb->query( "DROP TABLE `{$table}`" );
	}
}
echo 'dropped ' . count( $tables ) . "\n";
