<?php
/**
 * 定数なしのときの保存先の解決
 */
require_once __DIR__ . '/lib.php';

$upload_dir = wp_upload_dir();
$default    = trailingslashit( $upload_dir['basedir'] ) . 'tiny-backup-datas';

tnbu_check( '定数なし: get_default_backup_dir() は uploads/tiny-backup-datas', TNBU_Core::get_default_backup_dir() === $default, TNBU_Core::get_default_backup_dir() );
tnbu_check( '定数なし: get_backup_dir() は既定の保存先', TNBU_Core::get_backup_dir() === $default, TNBU_Core::get_backup_dir() );
tnbu_check( '定数なし: get_custom_backup_dir() は空', '' === TNBU_Core::get_custom_backup_dir() );
tnbu_check( '定数なし: is_custom_backup_dir() は false', ! TNBU_Core::is_custom_backup_dir() );
tnbu_check( '定数なし: has_invalid_backup_dir_constant() は false', ! TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_finish();
