<?php
/**
 * 単一サイトの権限（今までどおり管理者が使える）
 */
require_once __DIR__ . '/lib.php';

tnbu_check( '前提: 単一サイト', ! is_multisite() );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );
tnbu_check( '管理者は権限を満たす', current_user_can( TNBU_Core::get_capability() ) );
tnbu_check( '管理者は設定を保存できる（options.phpと同じ手順）', current_user_can( apply_filters( 'option_page_capability_tnbu_settings_group', 'manage_options' ) ) );
tnbu_check( '管理者には「設定」リンクを付ける', 1 === count( TNBU_Admin_Interface::add_plugin_action_links( array() ) ) );
tnbu_check( 'DBバックアップを実行できる', TNBU_Core::is_db_backup_available() );

tnbu_finish();
