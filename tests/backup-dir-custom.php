<?php
/**
 * TNBU_BACKUP_DIR に絶対パスを定義したときの保存先の解決
 */
require_once __DIR__ . '/lib.php';

$default = TNBU_Core::get_default_backup_dir();

tnbu_check( '絶対パスの定数: get_backup_dir() は定数の値（末尾スラッシュなし）', '/tmp/tnbu-custom-backup' === TNBU_Core::get_backup_dir(), TNBU_Core::get_backup_dir() );
tnbu_check( '絶対パスの定数: get_custom_backup_dir() も同じ', '/tmp/tnbu-custom-backup' === TNBU_Core::get_custom_backup_dir() );
tnbu_check( '絶対パスの定数: is_custom_backup_dir() は true', TNBU_Core::is_custom_backup_dir() );
tnbu_check( '絶対パスの定数: has_invalid_backup_dir_constant() は false', ! TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_check( '絶対パスの定数: get_default_backup_dir() は変わらない', $default === trailingslashit( wp_upload_dir()['basedir'] ) . 'tiny-backup-datas' );

// 既定の保存先に残った古いバックアップはファイルバックアップの対象外
wp_mkdir_p( $default );
$legacy = $default . '/tnbutest-20200101-000000-db.sql.zip';
file_put_contents( $legacy, 'dummy' );
tnbu_check( '絶対パスの定数: 既定の保存先のファイルは should_exclude_file() で除外', TNBU_Utilities::should_exclude_file( $legacy, trailingslashit( WP_CONTENT_DIR ) ) );
unlink( $legacy );

tnbu_finish();
