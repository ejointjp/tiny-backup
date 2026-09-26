<?php
/**
 * TNBU_BACKUP_DIR に相対パスを定義したときは既定の保存先を使う
 */
require_once __DIR__ . '/lib.php';

tnbu_check( '相対パスの定数: get_backup_dir() は既定の保存先', TNBU_Core::get_default_backup_dir() === TNBU_Core::get_backup_dir(), TNBU_Core::get_backup_dir() );
tnbu_check( '相対パスの定数: get_custom_backup_dir() は空', '' === TNBU_Core::get_custom_backup_dir() );
tnbu_check( '相対パスの定数: is_custom_backup_dir() は false', ! TNBU_Core::is_custom_backup_dir() );
tnbu_check( '相対パスの定数: has_invalid_backup_dir_constant() は true', TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_finish();
