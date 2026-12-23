<?php
/**
 * cli.phpが別のプロセスで動かすコマンドに、設定の一部を環境変数（JSON）で渡す
 * 開発サイトに保存された設定とDropboxの接続は書き換えない
 */
WP_CLI::add_wp_hook(
	'option_tnbu_settings',
	function ( $value ) {
		return array_merge( (array) $value, (array) json_decode( (string) getenv( 'TNBU_TEST_SETTINGS' ), true ) );
	}
);
WP_CLI::add_wp_hook(
	'pre_option_tnbu_dropbox_tokens',
	function () {
		return 'b64:' . base64_encode( (string) json_encode( array( 'refresh_token' => 'tnbutest' ) ) );
	}
);
