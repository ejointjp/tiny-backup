<?php
/**
 * TNBU_BACKUP_DIRに既定の保存先と同じパスを定義したときの解決
 */
require_once __DIR__ . '/lib.php';

tnbu_check( '既定と同じ定数: is_custom_backup_dir()はfalse', ! TNBU_Core::is_custom_backup_dir() );
tnbu_check( '既定と同じ定数: get_custom_backup_dir()は空', '' === TNBU_Core::get_custom_backup_dir(), TNBU_Core::get_custom_backup_dir() );
tnbu_check( '既定と同じ定数: get_backup_dir()は既定の保存先と一致', TNBU_Core::get_default_backup_dir() === TNBU_Core::get_backup_dir(), TNBU_Core::get_backup_dir() );
tnbu_check( '既定と同じ定数: has_invalid_backup_dir_constant()はfalse', ! TNBU_Core::has_invalid_backup_dir_constant() );
tnbu_finish();
