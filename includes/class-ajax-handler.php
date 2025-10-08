<?php
/**
 * AJAXハンドラークラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class Simple_Backup_for_WP_Ajax_Handler {
	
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
		Simple_Backup_for_WP_Progress_Manager::set_progress(1, 'バックアップ開始', false, null);
		// 設定に応じてDB/ファイルのバックアップを実行
		$opts = Simple_Backup_for_WP_Core::get_options();
		$last_result_path = '';
		$error = null;
		$total_steps = 0;
		$current_step = 0;
		
		// 実行するバックアップの種類をカウント
		if (!empty($opts['backup_db'])) $total_steps++;
		if (!empty($opts['backup_files'])) $total_steps++;
		
		if (!empty($opts['backup_db'])) {
			$current_step++;
			$step_percent = $total_steps > 1 ? (int) (($current_step - 1) / $total_steps * 100) : 0;
			Simple_Backup_for_WP_Progress_Manager::set_progress($step_percent, 'データベースバックアップ開始', false, null);
			$res = Simple_Backup_for_WP_Database_Backup::perform_backup();
			if (is_wp_error($res)) { 
				$error = $res; 
			} else { 
				$last_result_path = $res;
				$step_percent = $total_steps > 1 ? (int) ($current_step / $total_steps * 100) : 100;
				Simple_Backup_for_WP_Progress_Manager::set_progress($step_percent, 'データベースバックアップ完了', false, null);
			}
		}
		
		if (!empty($opts['backup_files'])) {
			$current_step++;
			$step_percent = $total_steps > 1 ? (int) (($current_step - 1) / $total_steps * 100) : 0;
			Simple_Backup_for_WP_Progress_Manager::set_progress($step_percent, 'ファイルバックアップ開始', false, null);
			
			// ユーザーが選択した項目があればそれを優先、なければ自動スキャン
			$selected = isset($_POST['sbwp_selected_items']) ? (array) $_POST['sbwp_selected_items'] : [];
			$selected = array_map(function($p){ return ltrim((string) wp_unslash($p), '/'); }, $selected);
			$selected = array_values(array_filter(array_unique($selected), function($p){ return $p !== '' && strpos($p, "..") === false && strpos($p, "\0") === false; }));
			if (empty($selected) && !empty($opts['selected_items']) && is_array($opts['selected_items'])) {
				$selected = array_values(array_filter(array_map(function($p){ return ltrim((string)$p, '/'); }, $opts['selected_items'])));
			}
			if (empty($selected)) {
				$fres = new WP_Error('sbwp_files_none', 'ファイルバックアップ対象が選択されていません');
			} else {
				$fres = Simple_Backup_for_WP_File_Backup::perform_files_backup_selected($selected);
			}
			if (is_wp_error($fres)) { 
				$error = $error ?: $fres; 
			} else { 
				$last_result_path = $fres;
				$step_percent = $total_steps > 1 ? (int) ($current_step / $total_steps * 100) : 100;
				Simple_Backup_for_WP_Progress_Manager::set_progress($step_percent, 'ファイルバックアップ完了', false, null);
			}
		}
		$result = $error ? $error : ($last_result_path ?: '');
		if (is_wp_error($result)) {
			set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'error', 'text' => 'バックアップ失敗: ' . $result->get_error_message()], 60);
			Simple_Backup_for_WP_Progress_Manager::set_progress(100, 'エラー: ' . $result->get_error_message(), true, null);
			wp_send_json_error(['message' => $result->get_error_message()]);
		}
		$dump_method = get_transient('sbwp_last_dump_method');
		$method_text = $dump_method ? " ({$dump_method})" : '';
		set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'success', 'text' => 'バックアップ完了: ' . $result . $method_text], 60);
		Simple_Backup_for_WP_Progress_Manager::set_progress(100, '完了', true, null);
		wp_send_json_success(['path' => $result]);
	}

	/**
	 * プログレス取得のAJAX処理
	 */
	public static function ajax_progress() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error('forbidden');
		}
		$payload = Simple_Backup_for_WP_Progress_Manager::get_progress();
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
		$rel = isset($_POST['path']) ? (string) wp_unslash($_POST['path']) : '';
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
				if (Simple_Backup_for_WP_Utilities::should_exclude_file($full_path, $base)) continue;
				if ($entry === basename(Simple_Backup_for_WP_Core::DEFAULT_DIR_SUFFIX)) continue; // 自プラグイン既定保存先はツリーから除外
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
	 * バックアップ実行リクエストを処理する
	 * 権限チェック、nonce検証、バックアップ実行、リダイレクトを行う
	 *
	 * @return void
	 */
	public static function handle_backup_now() {
		if (!current_user_can('manage_options')) {
			wp_die(__('権限がありません。'));
		}
		check_admin_referer(Simple_Backup_for_WP_Core::NONCE_ACTION, Simple_Backup_for_WP_Core::NONCE_NAME);

		$result = Simple_Backup_for_WP_Database_Backup::perform_backup();
		
		
		$redirect = add_query_arg(['page' => 'sbwp'], admin_url('tools.php'));
		if (is_wp_error($result)) {
			$redirect = add_query_arg('sbwp_error', rawurlencode($result->get_error_message()), $redirect);
		} else {
			// 使用したダンプ方法を取得してメッセージに含める
			$dump_method = get_transient('sbwp_last_dump_method');
			$method_text = $dump_method ? " ({$dump_method})" : '';
			$label = is_string($result) && substr($result, -4) === '.zip' ? 'ファイルバックアップ完了' : 'バックアップ完了';
			// フラッシュ通知（ユーザー別）
			set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'success', 'text' => $label . ': ' . $result . $method_text], 60);
		}
		wp_safe_redirect($redirect);
		exit;
	}

	/**
	 * 設定をデフォルトに初期化する
	 *
	 * @return void
	 */
	public static function handle_reset_settings() {
		if (!current_user_can('manage_options')) {
			wp_die(__('権限がありません。'));
		}
		if (!wp_verify_nonce($_POST['sbwp_reset_nonce'] ?? '', 'sbwp_reset_settings')) {
			wp_die(__('セキュリティチェックに失敗しました。'));
		}
		$defaults = Simple_Backup_for_WP_Core::defaults();
		update_option(Simple_Backup_for_WP_Core::OPTION_KEY, $defaults);
		$redirect = add_query_arg(['page' => 'sbwp', 'sbwp_message' => '設定をリセットしました'], admin_url('tools.php'));
		wp_safe_redirect($redirect);
		exit;
	}

	/**
	 * バックアップファイルのダウンロードを処理する
	 *
	 * @return void
	 */
	public static function handle_download_backup() {
		if (!current_user_can('manage_options')) {
			wp_die(__('権限がありません。'));
		}

		$filename = $_GET['file'] ?? '';
		if (empty($filename)) {
			wp_die(__('ファイル名が指定されていません。'));
		}

		// ファイル名の検証
		if (!Simple_Backup_for_WP_Utilities::validate_backup_filename($filename)) {
			wp_die(__('無効なファイル名です。'));
		}

		// nonce検証
		if (!wp_verify_nonce($_GET['sbwp_download_nonce'] ?? '', 'sbwp_download_backup')) {
			wp_die(__('セキュリティチェックに失敗しました。'));
		}

		$opts = wp_parse_args(get_option(Simple_Backup_for_WP_Core::OPTION_KEY, []), Simple_Backup_for_WP_Core::defaults());
		$file_path = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/')) . $filename;

		// ファイルの存在確認
		if (!file_exists($file_path)) {
			wp_die(__('ファイルが見つかりません。'));
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path = realpath($file_path);
		$real_backup_dir = realpath(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/'));
		if (strpos($real_file_path, $real_backup_dir) !== 0) {
			wp_die(__('不正なファイルパスです。'));
		}

		// ファイルのダウンロード
		$file_size = filesize($file_path);
		$mime_type = Simple_Backup_for_WP_Utilities::get_mime_type($filename);

		header('Content-Type: ' . $mime_type);
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('Content-Length: ' . $file_size);
		header('Cache-Control: no-cache, must-revalidate');
		header('Expires: 0');

		readfile($file_path);
		exit;
	}

	/**
	 * バックアップファイルの削除を処理する
	 *
	 * @return void
	 */
	public static function handle_delete_backup() {
		if (!current_user_can('manage_options')) {
			wp_die(__('権限がありません。'));
		}

		$raw_filename = $_GET['file'] ?? '';
		
		// より適切なファイル名検証（sanitize_file_name()の代わり）
		$filename = Simple_Backup_for_WP_Utilities::validate_backup_filename($raw_filename);
		if (empty($filename)) {
			wp_die(__('ファイル名が指定されていません。'));
		}

		// nonce検証
		if (!wp_verify_nonce($_GET['sbwp_delete_nonce'] ?? '', 'sbwp_delete_backup')) {
			wp_die(__('セキュリティチェックに失敗しました。'));
		}

		$opts = wp_parse_args(get_option(Simple_Backup_for_WP_Core::OPTION_KEY, []), Simple_Backup_for_WP_Core::defaults());
		$file_path = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/')) . $filename;


		// ファイルの存在確認
		if (!file_exists($file_path)) {
			wp_die(__('ファイルが見つかりません。パス: ' . $file_path));
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path = realpath($file_path);
		$real_backup_dir = realpath(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/'));
		if (strpos($real_file_path, $real_backup_dir) !== 0) {
			wp_die(__('不正なファイルパスです。'));
		}


		// ファイルを削除
		if (unlink($file_path)) {
			$redirect = add_query_arg(['page' => 'sbwp', 'sbwp_message' => 'ファイルを削除しました: ' . $filename], admin_url('tools.php'));
		} else {
			$redirect = add_query_arg(['page' => 'sbwp', 'sbwp_error' => 'ファイルの削除に失敗しました: ' . $filename], admin_url('tools.php'));
		}

		wp_safe_redirect($redirect);
		exit;
	}

	/**
	 * 選択されたバックアップファイルを削除する
	 */
	public static function handle_delete_selected_backups() {
		if (!current_user_can('manage_options')) {
			wp_die(__('権限がありません。'));
		}
		if (!wp_verify_nonce($_POST['sbwp_delete_selected_nonce'] ?? '', 'sbwp_delete_selected_backups')) {
			wp_die(__('セキュリティチェックに失敗しました。'));
		}
		$files = isset($_POST['files']) && is_array($_POST['files']) ? array_map('sanitize_text_field', $_POST['files']) : [];
		$opts = wp_parse_args(get_option(Simple_Backup_for_WP_Core::OPTION_KEY, []), Simple_Backup_for_WP_Core::defaults());
		$base = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/'));
		$deleted = 0;
		foreach ($files as $filename) {
			if (!Simple_Backup_for_WP_Utilities::validate_backup_filename($filename)) {
				continue;
			}
			$path = $base . $filename;
			if (is_file($path) && strpos(realpath($path), realpath($base)) === 0 && @unlink($path)) {
				$deleted++;
			}
		}
		$redirect = add_query_arg(['page' => 'sbwp'], admin_url('tools.php'));
		$redirect = add_query_arg('sbwp_message', rawurlencode('選択削除: ' . $deleted . ' 件'), $redirect);
		wp_safe_redirect($redirect);
		exit;
	}
}
