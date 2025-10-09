<?php
/**
 * AJAXハンドラークラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class SBWP_Ajax_Handler {
	
	/**
	 * バックアップ開始のAJAX処理
	 */
	public static function ajax_start_backup() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'forbidden'], 403);
		}
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if (!wp_verify_nonce($nonce, 'sbwp_start_backup')) {
			wp_send_json_error(['message' => 'bad_nonce'], 403);
		}
		SBWP_Progress_Manager::set_progress(__('Backup started', 'simple-backup-for-wp'), false, null);
		// 設定に応じてDB/ファイルのバックアップを実行
		$opts = SBWP_Core::get_options();
		$last_result_path = '';
		$db_result_path = '';
		$files_result_path = '';
		$error = null;
		$total_steps = 0;
		$current_step = 0;
		
		// 実行するバックアップの種類をカウント
		if (!empty($opts['backup_db'])) $total_steps++;
		if (!empty($opts['backup_files'])) $total_steps++;
		
		/* translators: 1: whether DB backup is enabled (0/1), 2: whether Files backup is enabled (0/1) */
		SBWP_Progress_Manager::set_progress(sprintf(__('Checking backup settings: DB=%1$s, Files=%2$s', 'simple-backup-for-wp'), $opts['backup_db'], $opts['backup_files']), false, null);
		
		if (!empty($opts['backup_db'])) {
			$current_step++;
			SBWP_Progress_Manager::set_progress(__('Starting database backup', 'simple-backup-for-wp'), false, null);
			$res = SBWP_Database_Backup::perform_backup();
			if (is_wp_error($res)) { 
				$error = $res; 
			/* translators: %s: error message */
			SBWP_Progress_Manager::set_progress(sprintf(__('Database backup error: %s', 'simple-backup-for-wp'), $res->get_error_message()), false, null);
			} else { 
				$db_result_path = $res;
				$last_result_path = $res;
				SBWP_Progress_Manager::set_progress(__('Database backup completed', 'simple-backup-for-wp'), false, null);
			}
		}
		
		if (!empty($opts['backup_files'])) {
			$current_step++;
			SBWP_Progress_Manager::set_progress(__('Starting files backup', 'simple-backup-for-wp'), false, null);
			
		// ユーザーが選択した項目があればそれを優先、なければ自動スキャン
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Will be sanitized below
		$selected = isset($_POST['sbwp_selected_items']) ? (array) wp_unslash($_POST['sbwp_selected_items']) : [];
		$selected = array_map(function($p){ return ltrim((string) sanitize_text_field($p), '/'); }, $selected);
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Already sanitized above
		$selected = array_values(array_filter(array_unique($selected), function($p){ 
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Already sanitized above
			return $p !== '' && strpos($p, "..") === false && strpos($p, "\0") === false; 
		}));
			if (empty($selected) && !empty($opts['selected_items']) && is_array($opts['selected_items'])) {
				$selected = array_values(array_filter(array_map(function($p){ return ltrim((string)$p, '/'); }, $opts['selected_items'])));
			}
			
			/* translators: %d: number of selected items */
			SBWP_Progress_Manager::set_progress(sprintf(__('Selected files check: %d items', 'simple-backup-for-wp'), count($selected)), false, null);
			
			if (empty($selected)) {
				$fres = new WP_Error('sbwp_files_none', __('No file targets selected for backup', 'simple-backup-for-wp'));
			} else {
				$fres = SBWP_File_Backup::perform_files_backup_selected($selected);
			}
			if (is_wp_error($fres)) { 
				$error = $error ?: $fres; 
				/* translators: %s: error message */
				SBWP_Progress_Manager::set_progress(sprintf(__('Files backup error: %s', 'simple-backup-for-wp'), $fres->get_error_message()), false, null);
			} else { 
				$files_result_path = $fres;
				$last_result_path = $fres;
				SBWP_Progress_Manager::set_progress(__('Files backup completed', 'simple-backup-for-wp'), false, null);
			}
		}
		$result = $error ? $error : ($last_result_path ?: '');
		if (is_wp_error($result)) {
			/* translators: %s: error message */
			set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'error', 'text' => sprintf(__('Backup failed: %s', 'simple-backup-for-wp'), $result->get_error_message())], 60);
			/* translators: %s: error message */
			SBWP_Progress_Manager::set_progress(sprintf(__('Error: %s', 'simple-backup-for-wp'), $result->get_error_message()), true, null);
			wp_send_json_error(['message' => $result->get_error_message()]);
		}
		
		// バックアップ完了メッセージの作成
		$backup_files = [];
		if ($db_result_path) {
			$backup_files[] = basename($db_result_path);
		}
		if ($files_result_path) {
			$backup_files[] = basename($files_result_path);
		}
		
		$dump_method = get_transient('sbwp_last_dump_method');
		$method_text = $dump_method ? " ({$dump_method})" : '';
		$files_text = implode(', ', $backup_files);
		/* translators: 1: backup file names, 2: dump method suffix e.g. (mysqldump) */
		set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'success', 'text' => sprintf(__('Backup completed %1$s%2$s', 'simple-backup-for-wp'), $files_text, $method_text)], 60);
		SBWP_Progress_Manager::set_progress(__('Completed', 'simple-backup-for-wp'), true, null);
		wp_send_json_success(['path' => $result]);
	}

	/**
	 * バックアップ処理の進捗状況を取得するAJAX処理
	 */
	public static function ajax_progress() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error('forbidden');
		}
		$payload = SBWP_Progress_Manager::get_progress();
		wp_send_json($payload);
	}

	/**
	 * wp-content 配下の項目を列挙する（AJAX）
	 */
	public static function ajax_list_wpcontent() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'forbidden'], 403);
		}
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if (!wp_verify_nonce($nonce, 'sbwp_files_ops')) {
			wp_send_json_error(['message' => 'bad_nonce'], 403);
		}
		$rel = isset($_POST['path']) ? sanitize_text_field(wp_unslash($_POST['path'])) : '';
		$rel = ltrim($rel, '/');
		$base = trailingslashit(WP_CONTENT_DIR);
		$target = $base . $rel;
		$realBase = realpath($base);
		$realTarget = realpath($target) ?: $target; // 未存在でも操作しないのでOK
		if ($realBase && $realTarget && strpos(wp_normalize_path($realTarget), wp_normalize_path($realBase)) !== 0) {
			wp_send_json_error(['message' => 'invalid_path'], 400);
		}
		if (!is_dir($target)) {
			$target = $base; // ルート
		}
		$items = [];
		$dh = @opendir($target);
		if ($dh) {
			while (($entry = readdir($dh)) !== false) {
				if ($entry === '.' || $entry === '..') continue;
				// 除外チェック
				$full_path = $target . DIRECTORY_SEPARATOR . $entry;
				if (SBWP_Utilities::should_exclude_file($full_path, $base)) continue;
				if ($entry === basename(SBWP_Core::DEFAULT_DIR_SUFFIX)) continue; // 自プラグイン既定保存先はツリーから除外
				if ($entry === 'upgrade') continue; // upgradeフォルダは除外
				$full = $target . DIRECTORY_SEPARATOR . $entry;
				$type = is_dir($full) ? 'dir' : 'file';
				$relp = ltrim(trim($rel . '/' . $entry, '/'));
				$items[] = [
					'name' => $entry,
					'rel' => $relp,
					'type' => $type,
				];
			}
			closedir($dh);
		}
		// 自然順序ソート（安定ソート）
		usort($items, function($a, $b){
			if ($a['type'] === $b['type']) return strnatcasecmp($a['name'], $b['name']);
			return $a['type'] === 'dir' ? -1 : 1;
		});
		wp_send_json_success(['items' => $items]);
	}

	/**
	 * プラグインの設定を初期値にリセット
	 *
	 * @return void
	 */
	public static function handle_reset_settings() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission.', 'simple-backup-for-wp'));
		}
		if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sbwp_reset_nonce'] ?? '')), 'sbwp_reset_settings')) {
			wp_die(esc_html__('Security check failed.', 'simple-backup-for-wp'));
		}
		$defaults = SBWP_Core::defaults();
		update_option(SBWP_Core::OPTION_KEY, $defaults);
		set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'success', 'text' => __('Settings have been reset', 'simple-backup-for-wp')], 3);
		$redirect = add_query_arg(['page' => 'sbwp'], admin_url('tools.php'));
		wp_safe_redirect($redirect);
		exit;
	}

	/**
	 * バックアップファイルのダウンロードを処理する
	 * セキュリティチェック後にファイルをダウンロード
	 *
	 * @return void
	 */
	public static function handle_download_backup() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission.', 'simple-backup-for-wp'));
		}

		$filename = sanitize_text_field(wp_unslash($_GET['file'] ?? ''));
		if (empty($filename)) {
			wp_die(esc_html__('No file name specified.', 'simple-backup-for-wp'));
		}
	
		// ファイル名の検証
		if (!SBWP_Utilities::validate_backup_filename($filename)) {
			wp_die(esc_html__('Invalid file name.', 'simple-backup-for-wp'));
		}

		// nonce検証
		if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['sbwp_download_nonce'] ?? '')), 'sbwp_download_backup')) {
			wp_die(esc_html__('Security check failed.', 'simple-backup-for-wp'));
		}

		$opts = wp_parse_args(get_option(SBWP_Core::OPTION_KEY, []), SBWP_Core::defaults());
		$file_path = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/')) . $filename;

		// ファイルの存在確認
		if (!file_exists($file_path)) {
			wp_die(esc_html__('File not found.', 'simple-backup-for-wp'));
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path = realpath($file_path);
		$real_backup_dir = realpath(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/'));
		if (strpos($real_file_path, $real_backup_dir) !== 0) {
			wp_die(esc_html__('Invalid file path.', 'simple-backup-for-wp'));
		}

		// ファイルのダウンロード
		$file_size = filesize($file_path);
		$mime_type = SBWP_Utilities::get_mime_type($filename);

		header('Content-Type: ' . $mime_type);
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('Content-Length: ' . $file_size);
		header('Cache-Control: no-cache, must-revalidate');
		header('Expires: 0');

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Direct file output for download
		readfile($file_path);
		exit;
	}


	/**
	 * 選択されたバックアップファイルを削除する
	 */
	public static function handle_delete_selected_backups() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission.', 'simple-backup-for-wp'));
		}
		if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sbwp_delete_selected_nonce'] ?? '')), 'sbwp_delete_selected_backups')) {
			wp_die(esc_html__('Security check failed.', 'simple-backup-for-wp'));
		}
		$files = isset($_POST['files']) && is_array($_POST['files']) ? array_map('sanitize_text_field', wp_unslash($_POST['files'])) : [];
		$opts = wp_parse_args(get_option(SBWP_Core::OPTION_KEY, []), SBWP_Core::defaults());
		$base = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/'));
		$deleted = 0;
		foreach ($files as $filename) {
			if (!SBWP_Utilities::validate_backup_filename($filename)) {
				continue;
			}
			$path = $base . $filename;
			if (is_file($path) && strpos(realpath($path), realpath($base)) === 0 && wp_delete_file($path)) {
				$deleted++;
			}
		}
		// 一時的なメッセージを設定
		set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'success', 'text' => __('Selected files have been deleted', 'simple-backup-for-wp')], 3);
		
		$redirect = add_query_arg(['page' => 'sbwp'], admin_url('tools.php'));
		wp_safe_redirect($redirect);
		exit;
	}
}
