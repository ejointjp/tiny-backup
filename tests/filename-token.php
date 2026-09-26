<?php
/**
 * ファイル名のトークンとテンプレートの展開
 */
require_once __DIR__ . '/lib.php';

$token = TNBU_Utilities::generate_filename_token();
tnbu_check( 'トークンは16桁の16進数', 1 === preg_match( '/^[0-9a-f]{16}$/', $token ), $token );
tnbu_check( 'トークンは毎回変わる', $token !== TNBU_Utilities::generate_filename_token() );

$db = preg_quote( DB_NAME, '/' );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_DB_FILENAME_TEMPLATE );
tnbu_check( 'DB: {db}-{date}-db-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-[0-9a-f]{16}$/", $name ), $name );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_FILES_FILENAME_TEMPLATE );
tnbu_check( 'ファイル: {db}-{date}-files-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-files-[0-9a-f]{16}$/", $name ), $name );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_AUTO_DB_FILENAME_TEMPLATE );
tnbu_check( '自動DB: {db}-{date}-db-auto-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-db-auto-[0-9a-f]{16}$/", $name ), $name );

$name = TNBU_Utilities::replace_template_vars( TNBU_Core::DEFAULT_AUTO_FILES_FILENAME_TEMPLATE );
tnbu_check( '自動ファイル: {db}-{date}-files-auto-{token}', 1 === preg_match( "/^{$db}-\d{8}-\d{6}-files-auto-[0-9a-f]{16}$/", $name ), $name );

tnbu_finish();
