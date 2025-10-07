<?php
/*
Plugin Name: Simple Backup for WP (DB Only - Minimal)
Description: シンプルなデータベースバックアップ（SQL）プラグイン。ファイル名テンプレート、圧縮形式、保存先を設定可能。
Version: 0.1.0
Author: Your Name
*/

if (!defined('ABSPATH')) {
	exit;
}

class Simple_Backup_for_WP_DB_Only {
	const OPTION_KEY = 'sbwp_settings';	// プラグインの設定を保存するためのオプションキー
	const NONCE_ACTION = 'sbwp_backup_now';	// バックアップ実行時のnonceアクション名
	const NONCE_NAME = 'sbwp_backup_now_nonce';	// バックアップ実行時のnonceフィールド名

	/**
	 * 設定の初期値（編集しやすいよう上部に集約）
	 * 必要に応じてここだけ変更すれば全体に反映されます。
	 */
	const DEFAULT_DB_FILENAME_TEMPLATE = '{db}-{date}-db';
	const DEFAULT_FILES_FILENAME_TEMPLATE = '{db}-{date}-files';
	const DEFAULT_DIR_SUFFIX = 'simple-backup-for-wp'; // wp-content直下にこのサブフォルダを作成

	// 圧縮・I/O のチューニング値（フィルタで上書き可能）
	const ZIP_LEVEL = 7; // 0-9（大きいほど高圧縮・低速）
	const DUMP_MAX_ALLOWED_PACKET = '256M'; // mysqldump用（空で無効化）
	const FILE_BATCH_SIZE = 1000; // 大規模ディレクトリ対応：バッチサイズ
	const PREVIEW_SAMPLE_SIZE = 1000; // 事前集計のサンプルサイズ

	/**
	 * 圧縮レベルを取得（フィルタ対応）
	 */
	private static function get_zip_level() {
		return (int) apply_filters('sbwp_zip_level', self::ZIP_LEVEL);
	}

	/**
	 * ファイル除外ルールを取得（フィルタ対応）
	 */
	private static function get_exclude_patterns() {
		$patterns = [
			'.DS_Store',
			'index.php', // wp-content/index.php
		];
		return apply_filters('sbwp_exclude_patterns', $patterns);
	}

	/**
	 * ファイルが除外対象かチェック（堅牢化版）
	 */
	private static function should_exclude_file($file_path, $base_root = null) {
		$patterns = self::get_exclude_patterns();
		$filename = basename($file_path);
		
		// ファイル名パターンチェック
		foreach ($patterns as $pattern) {
			if ($filename === $pattern) {
				return true;
			}
		}
		
		// wp-content/index.php の特別チェック
		if ($base_root && $filename === 'index.php') {
			$rel_path = ltrim(str_replace('\\', '/', substr($file_path, strlen($base_root))), '/');
			if ($rel_path === 'index.php') {
				return true;
			}
		}
		
		// バックアップディレクトリ除外（自己再帰防止強化）
		$opts = self::get_options();
		$backup_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		$real_backup_dir = realpath($backup_dir);
		$real_file_path = realpath($file_path);
		
		if ($real_backup_dir && $real_file_path) {
			// 正規化されたパスで比較（より安全）
			$normalized_backup = wp_normalize_path($real_backup_dir);
			$normalized_file = wp_normalize_path($real_file_path);
			
			if (strpos($normalized_file, $normalized_backup) === 0) {
				return true;
			}
		}
		
		return false;
	}

	/**
	 * シンボリックリンクの循環参照をチェック
	 */
	private static function is_symlink_cycle($path, $visited = []) {
		if (!is_link($path)) {
			return false;
		}
		
		$real_path = realpath($path);
		if ($real_path === false) {
			return false; // 破損リンク
		}
		
		// 既に訪問済みのパスかチェック
		if (in_array($real_path, $visited, true)) {
			return true; // 循環参照発見
		}
		
		$visited[] = $real_path;
		
		// ディレクトリの場合、さらに深くチェック
		if (is_dir($real_path)) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($real_path, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);
			
			foreach ($iterator as $item) {
				if (is_link($item)) {
					if (self::is_symlink_cycle($item, $visited)) {
						return true;
					}
				}
			}
		}
		
		return false;
	}

	/**
	 * ファイルアクセス権限をチェック
	 */
	private static function can_access_file($file_path) {
		// ファイル存在チェック
		if (!file_exists($file_path)) {
			return false;
		}
		
		// 読み取り権限チェック
		if (!is_readable($file_path)) {
			return false;
		}
		
		// シンボリックリンクの循環参照チェック
		if (self::is_symlink_cycle($file_path)) {
			return false;
		}
		
		return true;
	}

	/**
	 * プラグインを初期化し、必要なフックを登録する
	 *
	 * @return void
	 */
	public static function init() {
		add_action('admin_menu', [__CLASS__, 'add_menu']);
		add_action('admin_init', [__CLASS__, 'register_settings']);
		add_action('admin_post_sbwp_backup_now', [__CLASS__, 'handle_backup_now']);
		add_action('admin_post_sbwp_download_backup', [__CLASS__, 'handle_download_backup']);
		add_action('admin_post_sbwp_delete_backup', [__CLASS__, 'handle_delete_backup']);
		add_action('admin_post_sbwp_delete_selected_backups', [__CLASS__, 'handle_delete_selected_backups']);
		add_action('admin_post_sbwp_reset_settings', [__CLASS__, 'handle_reset_settings']);
		add_action('admin_notices', [__CLASS__, 'show_admin_notices']);
		add_action('wp_ajax_sbwp_progress', [__CLASS__, 'ajax_progress']);
		add_action('wp_ajax_sbwp_start_backup', [__CLASS__, 'ajax_start_backup']);
		// Files list endpoint for selection UI
		add_action('wp_ajax_sbwp_list_wpcontent', [__CLASS__, 'ajax_list_wpcontent']);
		// Realtime options viewer
		add_action('wp_ajax_sbwp_get_options', [__CLASS__, 'ajax_get_options']);
		register_activation_hook(__FILE__, [__CLASS__, 'on_activate']);
	}

	public static function ajax_start_backup() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'forbidden'], 403);
		}
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if (!wp_verify_nonce($nonce, 'sbwp_start_backup')) {
			wp_send_json_error(['message' => 'bad_nonce'], 403);
		}
		self::set_progress(1, 'バックアップ開始', false, null);
		// 設定に応じてDB/ファイルのバックアップを実行
		$opts = self::get_options();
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
			self::set_progress($step_percent, 'データベースバックアップ開始', false, null);
			$res = self::perform_backup();
			if (is_wp_error($res)) { 
				$error = $res; 
			} else { 
				$last_result_path = $res;
				$step_percent = $total_steps > 1 ? (int) ($current_step / $total_steps * 100) : 100;
				self::set_progress($step_percent, 'データベースバックアップ完了', false, null);
			}
		}
		
		if (!empty($opts['backup_files'])) {
			$current_step++;
			$step_percent = $total_steps > 1 ? (int) (($current_step - 1) / $total_steps * 100) : 0;
			self::set_progress($step_percent, 'ファイルバックアップ開始', false, null);
			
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
				$fres = self::perform_files_backup_selected($selected);
			}
			if (is_wp_error($fres)) { 
				$error = $error ?: $fres; 
			} else { 
				$last_result_path = $fres;
				$step_percent = $total_steps > 1 ? (int) ($current_step / $total_steps * 100) : 100;
				self::set_progress($step_percent, 'ファイルバックアップ完了', false, null);
			}
		}
		$result = $error ? $error : ($last_result_path ?: '');
		if (is_wp_error($result)) {
			set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'error', 'text' => 'バックアップ失敗: ' . $result->get_error_message()], 60);
			self::set_progress(100, 'エラー: ' . $result->get_error_message(), true, null);
			wp_send_json_error(['message' => $result->get_error_message()]);
		}
		$dump_method = get_transient('sbwp_last_dump_method');
		$method_text = $dump_method ? " ({$dump_method})" : '';
		set_transient('sbwp_flash_'.get_current_user_id(), ['type' => 'success', 'text' => 'バックアップ完了: ' . $result . $method_text], 60);
		self::set_progress(100, '完了', true, null);
		wp_send_json_success(['path' => $result]);
	}

	protected static function set_progress($percent, $message, $done = false, $mbps = null) {
		$payload = [
			'percent' => max(0, min(100, (int) $percent)),
			'message' => (string) $message,
			'done' => (bool) $done,
			'speed' => $mbps === null ? null : (float) $mbps,
		];
		set_transient('sbwp_progress_' . get_current_user_id(), $payload, 300);
	}

	/**
	 * 処理メトリクスをログ出力（フィルタで有効/無効を制御可能）
	 */
	private static function log_metrics($scope, $bytes, $filesCount, $elapsedSec, array $extra = []) {
		if (!apply_filters('sbwp_log_metrics', true)) {
			return;
		}
		$scope = (string) $scope;
		$bytes = (float) $bytes;
		$filesCount = (int) $filesCount;
		$elapsedSec = (float) max(0.0, $elapsedSec);
		$avgMbps = $elapsedSec > 0 ? ($bytes / 1048576) / $elapsedSec : 0.0;
		$extraStr = '';
		if (!empty($extra)) {
			$kv = [];
			foreach ($extra as $k => $v) {
				$kv[] = $k . '=' . $v;
			}
			$extraStr = ' ' . implode(' ', $kv);
		}
		@error_log(sprintf(
			'SBWP(metrics:%s): size=%.1fMB files=%d time=%.2fs avg=%.2fMB/s%s',
			$scope,
			$bytes / 1048576,
			$filesCount,
			$elapsedSec,
			$avgMbps,
			$extraStr
		));
	}

	public static function ajax_progress() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error('forbidden');
		}
		$payload = get_transient('sbwp_progress_' . get_current_user_id());
		if (!is_array($payload)) {
			$payload = ['percent' => 0, 'message' => '待機中', 'done' => false, 'speed' => null];
		}
		wp_send_json($payload);
	}

	/**
	 * 現在のオプション値（wp_options/sbwp_settings）を返す（AJAX）
	 */
	public static function ajax_get_options() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => 'forbidden'], 403);
		}
		$nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
		if (!wp_verify_nonce($nonce, 'sbwp_get_options')) {
			wp_send_json_error(['message' => 'bad_nonce'], 403);
		}
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		// 出力用に最小限の整形（型の揺れを抑える）
		$out = [
			'target_dir' => (string) ($opts['target_dir'] ?? ''),
			'backup_db' => (int) (!empty($opts['backup_db'])),
			'backup_files' => (int) (!empty($opts['backup_files'])),
			'selected_items' => array_values(array_map('strval', (array) ($opts['selected_items'] ?? []))),
			// templates are fixed by code; not persisted
			'files_filename_template' => self::DEFAULT_FILES_FILENAME_TEMPLATE,
			'filename_template' => self::DEFAULT_DB_FILENAME_TEMPLATE,
			'updated_at' => current_time('Y-m-d H:i:s'),
		];
		wp_send_json_success($out);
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
				if (self::should_exclude_file($full_path, $base)) continue;
				if ($entry === basename(self::DEFAULT_DIR_SUFFIX)) continue; // 自プラグイン既定保存先はツリーから除外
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
	 * 選択された項目（wp-content配下のファイル/フォルダ）をZIPに固めて保存（AJAX）
	 */
	public static function ajax_create_file_backup() {
		wp_send_json_error(['message' => 'endpoint_removed'], 410);
	}

    /* removed: perform_files_backup_auto (自動対象は廃止し、選択必須に統一) */

	/**
	 * 選択項目に基づくファイルバックアップ
	 */
	private static function perform_files_backup_selected(array $items) {
		$opts = self::get_options();
		$backup_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		$ensure = self::ensure_directory($backup_dir);
		if (is_wp_error($ensure)) {
			return $ensure;
		}
		// 長時間処理に備えたランタイム保護
		if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
		if (function_exists('set_time_limit')) { @set_time_limit(0); }
		if (!class_exists('ZipArchive')) {
			return new WP_Error('sbwp_zip', 'ZIP拡張が使用できません');
		}
		$base = trailingslashit(WP_CONTENT_DIR);
		$zipTmpl = self::DEFAULT_FILES_FILENAME_TEMPLATE;
		$zipBase = self::replace_template_vars(strtr($zipTmpl, ['{db}' => (defined('DB_NAME')?DB_NAME:'wp')]));
		$zipPath = trailingslashit($backup_dir) . $zipBase . '.zip';
		$tmp = $zipPath . '.part';
		$zip = new ZipArchive();
		if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			return new WP_Error('sbwp_zip_open', 'ZIPファイルを作成できませんでした');
		}
		$addedAny = false;
		// 親指定があれば子重複を除去（親配下すべて含める仕様）
		// 注意：この処理は既に optimize_targets_by_parent で最適化済みだが、
		// 互換性のため残しておく（二重チェック）
		$items = array_values(array_unique($items));
		$compressed = self::optimize_targets_by_parent($items, $base);
		// CLI zip が使える場合は高速ルートを先に試す（成功時はここで完了）
		$cliOk = self::try_zip_with_cli($compressed, $zipPath);
		if ($cliOk === true) {
			self::set_progress(100, 'ファイル圧縮完了（CLI）', true, null);
			return $zipPath;
		}
		// 進捗・速度ログ用の事前集計（正確な集計）
		$totalFiles = 0; $totalBytes = 0;
		self::set_progress(5, 'ファイル一覧を収集中...', false, null);
		
		// 正確なファイル数とサイズを集計
		self::iterate_files_in_targets($compressed, $base, $backup_dir, function($absFile) use (&$totalFiles, &$totalBytes){
			$totalFiles++;
			$sz = @filesize($absFile);
			if ($sz !== false) { 
				$totalBytes += (int) $sz; 
			}
		});
		
		self::set_progress(10, "ファイル一覧収集完了: {$totalFiles} ファイル, " . self::format_file_size($totalBytes), false, null);
		// 追加処理（進捗更新）
		$startT = microtime(true); $lastT = $startT; $interval = (float) apply_filters('sbwp_speed_log_interval', 0.2);
		$writtenBytes = 0; $windowBytes = 0; $doneFiles = 0;
		self::set_progress(15, 'ファイル圧縮開始', false, null);
		self::iterate_files_in_targets($compressed, $base, $backup_dir, function($absFile) use ($zip, $base, &$addedAny, $totalFiles, $totalBytes, &$doneFiles, &$writtenBytes, &$windowBytes, &$lastT, $startT, $interval){
			// 追加
			self::zip_add_single_file($zip, $absFile, $base, $addedAny);
			$doneFiles++;
			$sz = @filesize($absFile); if ($sz !== false) { $writtenBytes += (int) $sz; $windowBytes += (int) $sz; }
			$now = microtime(true);
			if ($now - $lastT >= $interval) {
				$mbps = ($windowBytes / 1048576) / max(0.001, ($now - $lastT));
				if (apply_filters('sbwp_log_speed', true)) {
					@error_log(sprintf('SBWP(files): %.2f MB/s, files %d/%d, bytes %.1f/%.1f MB', $mbps, $doneFiles, max(1,$totalFiles), $writtenBytes/1048576, max(1,$totalBytes)/1048576));
				}
				// 10%から90%の範囲で進捗を表示（ファイル集計とZIP作成の完了分を考慮）
				$file_percent = $totalBytes > 0 ? (($writtenBytes / $totalBytes) * 80) : (($doneFiles / max(1,$totalFiles)) * 80);
				$percent = min(90, (int) (10 + $file_percent));
				$current_file = basename($absFile);
				$file_size = $sz !== false ? self::format_file_size($sz) : '不明';
				self::set_progress($percent, "ファイル圧縮中: {$current_file} ({$doneFiles}/{$totalFiles}) - {$file_size}", false, $mbps);
				$lastT = $now; $windowBytes = 0;
			}
		});
		self::set_progress(95, 'ZIPファイルを最終化中...', false, null);
		$zip->close();
		if (!$addedAny) { @unlink($tmp); return new WP_Error('sbwp_files_empty', '追加対象がありません'); }
		if (!@rename($tmp, $zipPath)) { @unlink($tmp); return new WP_Error('sbwp_zip_finalize', 'ZIPファイルのリネームに失敗しました'); }
		// 完了メトリクス
		$elapsed = max(0.001, microtime(true) - $startT);
		self::log_metrics('files', (float)$writtenBytes, (int)$doneFiles, (float)$elapsed, [
			'method' => 'php-zip'
		]);
		self::set_progress(100, 'ファイル圧縮完了', true, null);
		return $zipPath;
	}

	/**
	 * 可能ならzipコマンドで高速にZIPを作成（fallbackはZipArchive）
	 * 選択された targets（wp-content 相対）をまとめてZIPする。
	 */
	private static function try_zip_with_cli(array $targets, $destZipPath) {
		if (!function_exists('exec')) { return false; }
		@exec('command -v zip 2>/dev/null', $out, $code);
		if ($code !== 0 || empty($out)) { return false; }
		$zipBin = trim((string)$out[0]);
		$dir = WP_CONTENT_DIR;
		$relTargets = [];
		// 親優先最適化を適用
		$optimized_targets = self::optimize_targets_by_parent($targets, $dir);
		
		foreach ($optimized_targets as $rel) {
			$rel = ltrim((string)$rel, '/');
			if ($rel === '') continue;
			$full_path = $dir . '/' . $rel;
			if (self::should_exclude_file($full_path, $dir)) continue;
			$relTargets[] = escapeshellarg($rel);
		}
		if (empty($relTargets)) { return false; }
		$destTmp = $destZipPath . '.part';
		$parent = dirname($destTmp);
		if (!is_dir($parent)) { wp_mkdir_p($parent); }
		// zip -r -9 -q <destTmp> <targets...> (-x で除外)
		$exclude = self::get_exclude_patterns();
		$exclude[] = trim(str_replace(WP_CONTENT_DIR . '/', '', trailingslashit($parent)), '/').'/*';
		$excludeArgs = '';
		foreach ($exclude as $ex) {
			$excludeArgs .= ' -x ' . escapeshellarg($ex);
		}
		$cmd = 'cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg($zipBin) . ' -r -9 -q ' . escapeshellarg($destTmp) . ' ' . implode(' ', $relTargets) . $excludeArgs;
		@exec($cmd . ' 2>&1', $o2, $c2);
		if ((int)$c2 === 0 && file_exists($destTmp) && filesize($destTmp) > 0) {
			if (@rename($destTmp, $destZipPath)) { return true; }
			@unlink($destTmp);
		}
		return false;
	}

	/**
	 * 選択されたターゲット（ファイル/フォルダ）配下のファイルを走査し、コールバックに渡す
	 * 大規模ディレクトリ対応：安定ソート・逐次処理・メモリ節約・親優先最適化
	 */
	private static function iterate_files_in_targets(array $targets, $baseRoot, $backup_dir, callable $onFile) {
		$realBackupDir = realpath($backup_dir);
		$realBase = realpath($baseRoot);
		$batch_size = (int) apply_filters('sbwp_file_batch_size', self::FILE_BATCH_SIZE); // バッチサイズ（フィルタ対応）
		
		// 親優先ロジックに基づく最適化：重複する子パスを除去
		$optimized_targets = self::optimize_targets_by_parent($targets, $baseRoot);
		
		foreach ($optimized_targets as $rel) {
			$abs = $baseRoot . $rel;
			$realAbs = realpath($abs);
			if ($realAbs === false) { continue; }
			if ($realBackupDir && strpos(wp_normalize_path($realAbs), wp_normalize_path($realBackupDir)) === 0) { continue; }
			
			if (is_file($realAbs)) {
				if (self::should_exclude_file($realAbs, $realBase)) { continue; }
				if (!self::can_access_file($realAbs)) { continue; }
				$onFile($realAbs);
			} elseif (is_dir($realAbs)) {
				// ディレクトリアクセス権限チェック
				if (!is_readable($realAbs)) {
					if (apply_filters('sbwp_log_skipped_files', true)) {
						@error_log(sprintf('SBWP: Skipped unreadable directory: %s', $realAbs));
					}
					continue;
				}
				self::iterate_directory_optimized($realAbs, $realBase, $onFile, $batch_size);
			}
		}
	}

	/**
	 * 親優先ロジックに基づいてターゲットを最適化
	 * 親ディレクトリが選択されている場合、その子は不要
	 */
	private static function optimize_targets_by_parent(array $targets, $baseRoot) {
		$optimized = [];
		$processed = [];
		
		// パスを正規化してソート
		$normalized_targets = array_map(function($rel) {
			return ltrim(str_replace('\\', '/', $rel), '/');
		}, $targets);
		
		// 長いパスから短いパスへソート（親が先に処理されるように）
		usort($normalized_targets, function($a, $b) {
			$len_a = strlen($a);
			$len_b = strlen($b);
			if ($len_a === $len_b) {
				return strcmp($a, $b);
			}
			return $len_b - $len_a; // 長いパス（子）を先に
		});
		
		foreach ($normalized_targets as $rel) {
			$is_covered = false;
			
			// 既に処理済みのパス（親）に含まれているかチェック
			foreach ($processed as $parent) {
				if ($rel !== $parent && strpos($rel, $parent . '/') === 0) {
					$is_covered = true;
					break;
				}
			}
			
			if (!$is_covered) {
				$optimized[] = $rel;
				$processed[] = $rel;
			}
		}
		
		// 最適化結果をログ出力
		if (count($targets) !== count($optimized) && apply_filters('sbwp_log_optimization', true)) {
			@error_log(sprintf('SBWP: Target optimization: %d -> %d items (removed %d redundant child paths)', 
				count($targets), count($optimized), count($targets) - count($optimized)));
		}
		
		return $optimized;
	}

	/**
	 * ディレクトリを最適化して走査（大規模対応）
	 */
	private static function iterate_directory_optimized($dir, $baseRoot, callable $onFile, $batch_size = 1000) {
		$files = [];
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
			RecursiveIteratorIterator::LEAVES_ONLY // ファイルのみ（ディレクトリエントリは不要）
		);
		
		// シンボリックリンクの循環参照チェック用
		$visited_paths = [];
		
		// バッチ処理でメモリ節約（堅牢化版）
		$count = 0;
		$skipped_count = 0;
		foreach ($iterator as $path => $info) {
			$realPath = realpath($path);
			if ($realPath === false || is_dir($realPath)) { continue; }
			if (self::should_exclude_file($realPath, $baseRoot)) { continue; }
			
			// シンボリックリンクの循環参照チェック
			if (is_link($path)) {
				if (in_array($realPath, $visited_paths, true)) {
					$skipped_count++;
					if (apply_filters('sbwp_log_skipped_files', true)) {
						@error_log(sprintf('SBWP: Skipped circular symlink: %s', $path));
					}
					continue;
				}
				$visited_paths[] = $realPath;
			}
			
			// ファイルアクセス権限チェック
			if (!self::can_access_file($realPath)) {
				$skipped_count++;
				if (apply_filters('sbwp_log_skipped_files', true)) {
					@error_log(sprintf('SBWP: Skipped inaccessible file: %s', $realPath));
				}
				continue;
			}
			
			$files[] = $realPath;
			$count++;
			
			// バッチサイズに達したら処理
			if ($count >= $batch_size) {
				self::process_file_batch($files, $onFile);
				$files = [];
				$count = 0;
			}
		}
		
		// スキップされたファイル数をログ出力
		if ($skipped_count > 0 && apply_filters('sbwp_log_skipped_files', true)) {
			@error_log(sprintf('SBWP: Skipped %d inaccessible files in %s', $skipped_count, $dir));
		}
		
		// 残りのファイルを処理
		if (!empty($files)) {
			self::process_file_batch($files, $onFile);
		}
	}

	/**
	 * ファイルバッチを安定ソートして処理
	 */
	private static function process_file_batch(array $files, callable $onFile) {
		// 自然順序ソート（安定ソート）
		usort($files, function($a, $b) {
			return strnatcasecmp($a, $b);
		});
		
		// バッチ内のファイルを処理
		foreach ($files as $file) {
			$onFile($file);
		}
	}

	/**
	 * ディレクトリ配下を再帰でZipに追加
	 * $addedAny は参照更新用のフラグ
	 */
	private static function zip_add_directory_recursive(ZipArchive $zip, $absDir, $baseRoot, &$addedAny) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ($iterator as $path => $info) {
			$realPath = realpath($path);
			if ($realPath === false) continue;
			if (is_dir($realPath)) {
				// ディレクトリエントリは省略（ZipArchiveはファイル追加時に生成される）
				continue;
			}
			self::zip_add_single_file($zip, $realPath, $baseRoot, $addedAny);
		}
	}

	/** 1ファイルをZipに追加（堅牢化版） */
	private static function zip_add_single_file(ZipArchive $zip, $absFile, $baseRoot, &$addedAny) {
		$realBase = realpath($baseRoot);
		$realFile = realpath($absFile);
		if (!$realBase || !$realFile) return;
		
		// 除外チェック
		if (self::should_exclude_file($realFile, $realBase)) return;
		
		// ファイルアクセス権限チェック
		if (!self::can_access_file($realFile)) {
			if (apply_filters('sbwp_log_skipped_files', true)) {
				@error_log(sprintf('SBWP: Skipped inaccessible file in ZIP: %s', $realFile));
			}
			return;
		}
		
		$rel = ltrim(str_replace('\\', '/', substr($realFile, strlen($realBase))), '/');
		
		// ZIPに追加（エラーハンドリング付き）
		if ($zip->addFile($realFile, $rel)) {
			$zip->setCompressionName($rel, ZipArchive::CM_DEFLATE, self::get_zip_level());
			$addedAny = true;
		} else {
			if (apply_filters('sbwp_log_zip_errors', true)) {
				@error_log(sprintf('SBWP: Failed to add file to ZIP: %s', $realFile));
			}
		}
	}

	/**
	 * プラグインのデフォルト設定値を取得する
	 *
	 * @return array デフォルト設定の配列
	 */
	public static function defaults() {
		return [
			// filename_template is fixed by code to DEFAULT_DB_FILENAME_TEMPLATE
			'target_dir' => self::DEFAULT_DIR_SUFFIX,
			'backup_db' => 1,
			'backup_files' => 1,
			// files filename template is fixed by code to DEFAULT_FILES_FILENAME_TEMPLATE
			'selected_items' => ['uploads'],
		];
	}

	/**
	 * プラグイン有効化時の処理
	 * デフォルト設定を保存し、保存先ディレクトリを作成する
	 *
	 * @return void
	 */
	public static function on_activate() {
		$defaults = self::defaults();
		$opts = get_option(self::OPTION_KEY);
		if (!is_array($opts)) {
			$opts = [];
		}
		$opts = wp_parse_args($opts, $defaults);
		update_option(self::OPTION_KEY, $opts);
		// Ensure directory exists
		if (!empty($opts['target_dir'])) {
			wp_mkdir_p($opts['target_dir']);
		}
	}

	/**
	 * 管理画面にメニューページを追加する
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_management_page(
			'Simple Backup for WP',
			'Simple Backup for WP',
			'manage_options',
			'sbwp',
			[__CLASS__, 'render_page']
		);
	}

	/**
	 * 設定フィールドを登録する
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting('sbwp_settings_group', self::OPTION_KEY, [__CLASS__, 'sanitize_settings']);
		// 単一セクション（見出しなし）
		add_settings_section('sbwp_section_settings', '設定', '__return_false', 'sbwp');

		// 最上部: 横並びチェックボックス（DB/ファイル）
		add_settings_field('backup_toggles', 'バックアップ対象', [__CLASS__, 'field_backup_toggles'], 'sbwp', 'sbwp_section_settings');

		// ファイル設定: ファイル名テンプレート（固定のため表示なし）
		add_settings_field('files_selection', 'バックアップファイルの選択<br>（wp-content配下のみ対象）', [__CLASS__, 'field_files_selection'], 'sbwp', 'sbwp_section_settings');

		// 共通設定: 保存先ディレクトリ
		add_settings_field('target_dir', '保存先ディレクトリ', [__CLASS__, 'field_target_dir'], 'sbwp', 'sbwp_section_settings');
	}
	/**
	 * 設定の先頭に表示する横並びトグル（DB/ファイル）
	 */
	public static function field_backup_toggles() {
		$opts = self::get_options();
		$ckDb = !empty($opts['backup_db']);
		$ckFs = !empty($opts['backup_files']);
		?>
		<div style="display:flex; gap:18px; align-items:center;">
			<label style="display:flex; align-items:center; gap:6px;">
				<input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($ckDb, true); ?> /> データベースをバックアップ
			</label>
			<label style="display:flex; align-items:center; gap:6px;">
				<input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($ckFs, true); ?> /> ファイルをバックアップ
			</label>
		</div>
		<?php
	}

	/**
	 * 設定値をサニタイズして検証する
	 *
	 * @param array $input 入力された設定値
	 * @return array サニタイズされた設定値
	 */
	public static function sanitize_settings($input) {
		$defaults = self::defaults();
		$output = [];
		// filename templates are fixed by code; do not store in options
		$rel = isset($input['target_dir']) ? trim(wp_unslash($input['target_dir'])) : '';
		$rel = ltrim($rel, '/');
		$output['target_dir'] = ($rel !== '') ? $rel : self::DEFAULT_DIR_SUFFIX;
		// do not store files filename template
		// backup switches (checkboxes)
		$output['backup_db'] = !empty($input['backup_db']) ? 1 : 0;
		$output['backup_files'] = !empty($input['backup_files']) ? 1 : 0;
		// save selected items from settings form (if present)
		$sel = isset($input['selected_items']) && is_array($input['selected_items']) ? array_map('sanitize_text_field', $input['selected_items']) : [];
		$sel = array_values(array_filter(array_map(function($p){
			$p = ltrim((string)$p, '/');
			if ($p === '' || strpos($p, '..') !== false || strpos($p, "\0") !== false) return '';
			return $p;
		}, $sel)));
		$output['selected_items'] = $sel;
		return $output;
	}

	/**
	 * ファイルバックアップ対象選択（ツリーUI）
	 */
	public static function field_files_selection() {
		$sbwp_files_nonce = wp_create_nonce('sbwp_files_ops');
		?>
		<div id="sbwp-files-ui">
			<div style="max-height:360px; overflow:auto; border:1px solid #ccd0d4; border-radius:4px; padding:8px; background:#fff;">
				<ul id="sbwp-files-tree" style="list-style:none; margin:0; padding:0;"></ul>
			</div>

		</div>
		<script>
		(function(){
			var treeEl = document.getElementById('sbwp-files-tree');
			var settingsForm = document.getElementById('sbwp-settings-form');
			if (!treeEl) return;
			var selected = new Set();
			var formBackup = document.getElementById('sbwp-form');
			function compressSelected(list){
				// 親が含まれていれば子は保存しない（親配下すべて対象）
				var arr = Array.from(list);
				arr.sort();
				var out = [];
				arr.forEach(function(p){
					var isCovered = out.some(function(base){ return p !== base && p.indexOf(base + '/') === 0; });
					if (!isCovered) out.push(p);
				});
				return out;
			}
			// 初期選択（保存済み）
			try {
				var preset = <?php 
					$opts = self::get_options();
					$preset = isset($opts['selected_items']) && is_array($opts['selected_items']) ? array_values(array_map('strval', $opts['selected_items'])) : [];
					echo wp_json_encode($preset);
				?>;
				preset.forEach(function(p){ selected.add(p); });
			} catch(e) {}

			function apiList(path){
				var fd = new FormData();
				fd.append('action','sbwp_list_wpcontent');
				fd.append('nonce','<?php echo esc_js($sbwp_files_nonce); ?>');
				fd.append('path', path || '');
				return fetch(ajaxurl, { method:'POST', body: fd, credentials:'same-origin' })
					.then(function(r){ return r.json(); });
			}

			function makeItemLi(item){
				var li = document.createElement('li');
				li.style.margin = '2px 0';
				var cb = document.createElement('input'); cb.type='checkbox'; cb.dataset.rel = item.rel;
				cb.checked = selected.has(item.rel);
				cb.addEventListener('change', function(){
					if (cb.checked) selected.add(item.rel); else selected.delete(item.rel);
					// 親フォルダのトグルで配下も一括反映（2階層仕様）
					if (item.type === 'dir') {
						var descendants = li.querySelectorAll('ul input[type="checkbox"]');
						descendants.forEach(function(ch){
							ch.checked = cb.checked;
							var rel = ch.dataset.rel || '';
							if (rel) { if (cb.checked) selected.add(rel); else selected.delete(rel); }
						});
					}
				// 子の変更に合わせて親のチェック状態を更新
				var parentLi = li.parentElement && li.parentElement.parentElement ? li.parentElement.parentElement : null;
				if (parentLi && parentLi.tagName && parentLi.tagName.toLowerCase() === 'li') {
					var parentCb = parentLi.querySelector(':scope > input[type="checkbox"]');
					if (parentCb) {
						var childCbs = parentLi.querySelectorAll(':scope > ul input[type="checkbox"]');
						var allChecked = true; var anyChecked = false;
						childCbs.forEach(function(ch){ if (ch.checked) anyChecked = true; else allChecked = false; });
						if (allChecked) {
							parentCb.checked = true;
							if (parentCb.dataset.rel) selected.add(parentCb.dataset.rel);
						} else if (!anyChecked) {
							parentCb.checked = false;
							if (parentCb.dataset.rel) selected.delete(parentCb.dataset.rel);
						} else {
							parentCb.checked = false;
							if (parentCb.dataset.rel) selected.delete(parentCb.dataset.rel);
						}
					}
				}
				});
				var label = document.createElement('label'); label.style.marginLeft='6px'; label.style.cursor='pointer';
				label.textContent = item.name + (item.type==='dir'?'/' :'');
				li.appendChild(cb);
				li.appendChild(label);
				return li;
			}

			function renderTwoLevel(rootItems){
				treeEl.innerHTML = '';
				var ulRoot = document.createElement('ul');
				ulRoot.style.listStyle='none'; ulRoot.style.margin='0'; ulRoot.style.padding='0';
				rootItems.forEach(function(it){
					var li = makeItemLi(it);
					if (it.type === 'dir') {
						apiList(it.rel).then(function(j){
							if (!j || !j.success) return;
							var children = (j.data.items || []).filter(function(c){ return c.type === 'dir'; });
							if (children.length) {
								var ulChild = document.createElement('ul');
								ulChild.style.listStyle='none'; ulChild.style.margin='2px 0 0 14px'; ulChild.style.padding='2px 0 0 10px';
								children.forEach(function(ch){ ulChild.appendChild(makeItemLi(ch)); });
								li.appendChild(ulChild);
								// 親が既に選択されている場合は子にも反映
								var parentCb = li.querySelector(':scope > input[type="checkbox"]');
								if (parentCb && parentCb.checked) {
									ulChild.querySelectorAll('input[type="checkbox"]').forEach(function(ch){
										ch.checked = true;
										var rel = ch.dataset.rel || '';
										if (rel) selected.add(rel);
									});
								}
							}
						});
					}
					ulRoot.appendChild(li);
				});
				treeEl.appendChild(ulRoot);
			}

			// 「今すぐバックアップ」送信時に選択内容をhiddenで付与
			if (formBackup) {
				formBackup.addEventListener('submit', function(){
					Array.from(formBackup.querySelectorAll('input[name="sbwp_selected_items[]"]')).forEach(function(n){ n.remove(); });
					compressSelected(selected).forEach(function(rel){
						var h = document.createElement('input');
						h.type = 'hidden';
						h.name = 'sbwp_selected_items[]';
						h.value = rel;
						formBackup.appendChild(h);
					});
				});
			}

			// 設定保存時にも選択内容をhiddenで送信
			if (settingsForm) {
				settingsForm.addEventListener('submit', function(){
					Array.from(settingsForm.querySelectorAll('input[name="<?php echo esc_js(self::OPTION_KEY); ?>[selected_items][]"]')).forEach(function(n){ n.remove(); });
					compressSelected(selected).forEach(function(rel){
						var h = document.createElement('input');
						h.type = 'hidden';
						h.name = '<?php echo esc_js(self::OPTION_KEY); ?>[selected_items][]';
						h.value = rel;
						settingsForm.appendChild(h);
					});
				});
			}

			apiList('').then(function(j){ if (j && j.success) { renderTwoLevel(j.data.items||[]); } });
		})();
		</script>
		<?php
	}

	/**
	 * ファイルバックアップ用のファイル名テンプレート
	 */
	public static function field_files_filename_template() {
		?>
		<code>{db}-{date}-files.zip</code>
		<p class="description">固定: {db}-{date}-files.zip</p>
		<?php
	}

	/**
	 * データベースバックアップの有効/無効チェックボックス
	 */
	public static function field_backup_db_enabled() {
		$opts = self::get_options();
		$checked = !empty($opts['backup_db']);
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($checked, true); ?> /> データベースをバックアップ
		</label>
		<?php
	}

	/**
	 * ファイルバックアップの有効/無効チェックボックス
	 */
	public static function field_backup_files_enabled() {
		$opts = self::get_options();
		$checked = !empty($opts['backup_files']);
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($checked, true); ?> /> ファイルをバックアップ
		</label>
		<?php
	}

	/**
	 * 設定オプションを取得する（キャッシュ付き）
	 *
	 * @return array 設定オプションの配列
	 */
	private static function get_options() {
		static $opts = null;
		if ($opts === null) {
			$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		}
		return $opts;
	}

	/**
	 * ファイル名テンプレート設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_filename_template() {
		?>
		<code>{db}-{date}-db.zip</code>
		<p class="description">固定: {db}-{date}-db.zip</p>
		<?php
	}

	/**
	 * 圧縮形式設定フィールドを出力する
	 *
	 * @return void
	 */
/* removed: field_compression - compression is fixed to zip */

	/**
	 * 保存先ディレクトリ設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_target_dir() {
		$opts = self::get_options();
		?>
		<div style="display:flex;align-items:center;gap:6px;max-width:100%;">
			<code style="white-space:nowrap;"><?php echo esc_html(trailingslashit(WP_CONTENT_DIR)); ?></code>
			<?php
				$base = trailingslashit(WP_CONTENT_DIR);
				$rel = '';
				$stored = wp_normalize_path($opts['target_dir']);
				$base_n = wp_normalize_path($base);
				if (strpos($stored, $base_n) === 0) {
					$rel = ltrim(substr($stored, strlen($base_n)), '/');
				}
				if ($rel === '') {
					$rel = self::DEFAULT_DIR_SUFFIX;
				}
			?>
			<input type="text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[target_dir]" value="<?php echo esc_attr($rel); ?>" class="regular-text code" placeholder="<?php echo esc_attr(self::DEFAULT_DIR_SUFFIX); ?>" />
		</div>
		<p class="description">wp-content 配下の相対パスのみ入力してください（例: <?php echo esc_html(self::DEFAULT_DIR_SUFFIX); ?>）。</p>
		<?php
	}

	/**
	 * 管理画面のメインページをレンダリングする
	 *
	 * @return void
	 */
	public static function render_page() {
		if (!current_user_can('manage_options')) {
			return;
		}

		?>
		<div class="wrap">
			<h1>Simple Backup for WP</h1>

			<form id="sbwp-settings-form" method="post" action="options.php" style="margin-top:1em;">
				<?php settings_fields('sbwp_settings_group'); ?>
				<?php do_settings_sections('sbwp'); ?>
				<?php /* ファイル選択はセクションフィールド側で描画 */ ?>
		<?php submit_button('設定を保存'); ?>
		<?php $sbwp_opts_nonce = wp_create_nonce('sbwp_get_options'); ?>
		<div style="margin-top:12px;">
			<h3 style="margin:10px 0 6px;">現在のオプション値</h3>
			<pre id="sbwp-options-view" style="max-height:200px; overflow:auto; background:#f6f7f7; padding:8px; border:1px solid #ccd0d4; border-radius:4px;"></pre>
			<button type="button" class="button" id="sbwp-refresh-options">最新表示</button>
		</div>
			</form>
			<form id="sbwp-reset-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;">
				<input type="hidden" name="action" value="sbwp_reset_settings" />
				<?php wp_nonce_field('sbwp_reset_settings', 'sbwp_reset_nonce'); ?>
				<button type="submit" class="button button-secondary" onclick="return confirm('設定を初期状態に戻しますか？\nバックアップファイルは削除されません。');">設定をリセット</button>
			</form>

			<script>
			(function(){
				function updateSuffix(){
					var span = document.getElementById('sbwp_filename_suffix');
					if(!span) return;
					span.textContent = '.zip';
				}
				document.addEventListener('DOMContentLoaded', updateSuffix);
				// options realtime viewer
				function refreshOptions(){
					var pre = document.getElementById('sbwp-options-view');
					if (!pre) return;
					var url = ajaxurl + '?action=sbwp_get_options&nonce=<?php echo esc_js($sbwp_opts_nonce); ?>&_=' + Date.now();
					fetch(url, {credentials:'same-origin'})
						.then(function(r){ return r.json(); })
						.then(function(j){ pre.textContent = j && j.success ? JSON.stringify(j.data, null, 2) : 'error'; })
						.catch(function(){ pre.textContent = 'error'; });
				}
				document.addEventListener('DOMContentLoaded', refreshOptions);
				var btn = document.getElementById('sbwp-refresh-options');
				if (btn) btn.addEventListener('click', refreshOptions);
			})();
			</script>

			<hr style="margin-block: 2rem;" />
			
			<h2>バックアップ</h2>
			<form id="sbwp-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:1em;">
				<input type="hidden" name="action" value="sbwp_backup_now" />
				<?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME); ?>
				<?php submit_button('今すぐバックアップ', 'primary', 'submit', false); ?>
			</form>
			<?php $sbwp_ajax_nonce = wp_create_nonce('sbwp_start_backup'); ?>
			<div id="sbwp-progress-wrap" style="margin-top:12px;display:none;">
				<div id="sbwp-progress-message" style="margin-bottom:8px;padding:8px 12px;background:#f0f6fc;border:1px solid #c3d9ff;border-radius:4px;color:#1e3a8a;font-size:13px;min-height:20px;">
					準備中...
				</div>
				<div style="display:flex;align-items:center;gap:8px;">
					<div style="flex:1;min-width:240px;display:flex;align-items:center;gap:8px;">
						<div id="sbwp-progress-bar" style="position:relative;height:12px;background:#e5e5ea;border-radius:6px;overflow:hidden;flex:1;">
							<div id="sbwp-progress-fill" style="height:100%;width:0%;background:linear-gradient(90deg, #007cba, #005a87);transition:width .3s ease;"></div>
						</div>
						<div id="sbwp-progress-percent" style="min-width:56px;text-align:right;color:#333;font-size:12px;font-weight:bold;">0%</div>
					</div>
					<div id="sbwp-progress-speed" style="min-width:90px;text-align:left;color:#666;font-size:12px;">&nbsp;</div>
				</div>
			</div>
			<script>
			(function(){
				var form = document.getElementById('sbwp-form');
				if (!form) return;
				var btn = form.querySelector('input[type="submit"],button[type="submit"],.button-primary');
				var wrap = document.getElementById('sbwp-progress-wrap');
				var fill = document.getElementById('sbwp-progress-fill');
				var percent = document.getElementById('sbwp-progress-percent');
				var speed = document.getElementById('sbwp-progress-speed');
				var message = document.getElementById('sbwp-progress-message');
				var timer = null; var lastShown = 0;
				function poll(){
					var url = ajaxurl + '?action=sbwp_progress&_=' + Date.now();
					fetch(url, {credentials:'same-origin'})
					.then(function(r){return r.json();})
					.then(function(j){
						if (!j) return;
						var p = (j.percent||0); var done = !!j.done; var msg = j.message||''; var mbps = j.speed;
						if (p < lastShown) p = lastShown; // 後退防止
						lastShown = p;
						fill.style.width = p + '%';
						percent.textContent = p + '%';
						speed.textContent = (mbps!=null) ? (mbps.toFixed(1)+' MB/s') : '\u00a0';
						if (message && msg) {
							message.textContent = msg;
						}
						if (done) {
							clearInterval(timer); timer = null;
							btn.disabled = false;
							setTimeout(function(){ window.location.reload(); }, 1200);
						}
					})
					.catch(function(){ /* ignore */ });
				}
				form.addEventListener('submit', function(ev){
					ev.preventDefault();
					if (btn) btn.disabled = true;
					if (wrap) wrap.style.display = 'block';
					lastShown = 0; fill.style.width = '0%'; percent.textContent = '0%'; speed.textContent = '\u00a0';
					if (message) message.textContent = 'バックアップを開始しています...';
					if (timer) { clearInterval(timer); timer = null; }
					timer = setInterval(poll, 500);
					var fd = new FormData();
					fd.append('action','sbwp_start_backup');
					fd.append('nonce','<?php echo esc_js($sbwp_ajax_nonce); ?>');
					fetch(ajaxurl, {method:'POST', body: fd, credentials:'same-origin'})
					.then(function(r){ return r.json(); })
					.then(function(j){
						if (!j || (j.success!==true)) {
							// エラー時は即ポーリング終了
							if (timer) { clearInterval(timer); timer = null; }
							btn.disabled = false;
						}
					})
					.catch(function(){ if (timer) { clearInterval(timer); timer = null; } btn.disabled=false; });
				});
			})();
			</script>



			<!-- バックアップファイル一覧 -->
			<div style="margin-top: 40px;">
			<h3 style="font-size: 1rem;">バックアップファイル一覧</h3>
				<?php self::render_backup_list(); ?>
			</div>

		</div>
		<?php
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
		check_admin_referer(self::NONCE_ACTION, self::NONCE_NAME);

		$result = self::perform_backup();
		
		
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
		$defaults = self::defaults();
		update_option(self::OPTION_KEY, $defaults);
		$redirect = add_query_arg(['page' => 'sbwp', 'sbwp_message' => '設定をリセットしました'], admin_url('tools.php'));
		wp_safe_redirect($redirect);
		exit;
	}


	/**
	 * ファイル名テンプレート内の変数を実際の値に置換する
	 *
	 * @param string $template テンプレート文字列
	 * @return string 置換された文字列
	 */
	protected static function replace_template_vars($template) {
		$date = current_time('Ymd-His');
		$db = defined('DB_NAME') ? DB_NAME : 'wp';
		$replaced = strtr($template, [
			'{date}' => $date,
			'{db}' => $db,
		]);
		return $replaced;
	}

	/**
	 * 指定されたディレクトリが存在し、書き込み可能かチェックする
	 * 存在しない場合は作成を試行する
	 *
	 * @param string $dir チェックするディレクトリパス
	 * @return true|WP_Error 成功時はtrue、失敗時はWP_Error
	 */
	protected static function ensure_directory($dir) {
		if (!file_exists($dir)) {
			wp_mkdir_p($dir);
		}
		if (!is_dir($dir) || !is_writable($dir)) {
			return new WP_Error('sbwp_dir', '保存先ディレクトリに書き込みできません: ' . $dir);
		}
		return true;
	}

	/**
	 * データベースのバックアップを実行する
	 * mysqldumpまたはPHPによるダンプを実行し、指定された圧縮形式で保存する
	 *
	 * @return string|WP_Error 成功時はファイルパス、失敗時はWP_Error
	 */
	public static function perform_backup() {
		global $wpdb;
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		$abs_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		$dir_check = self::ensure_directory($abs_dir);
		if (is_wp_error($dir_check)) {
			return $dir_check;
		}

		$base_filename = self::replace_template_vars(self::DEFAULT_DB_FILENAME_TEMPLATE);
		// remove known extensions if user accidentally included them
		$base_filename = preg_replace('/\.(sql\.gz|zip)$/i', '', $base_filename);
		$base_path = trailingslashit($abs_dir);
		$sql_path = $base_path . $base_filename . '.sql';
		$sql_size = 0;
		if (file_exists($sql_path)) { $sql_size = (int) @filesize($sql_path); }
		

		// 使用したダンプ方法を記録
		$dump_method = '';

		// 1) export SQL via mysqldump if available, fallback to PHP dumper
		$dump_result = self::dump_database_with_mysqldump($sql_path);
		if (is_wp_error($dump_result)) {
			$php_dump = self::dump_database_with_php($sql_path);
			if (is_wp_error($php_dump)) {
				return $dump_result; // mysqldumpのエラーを返す（詳細がわかりやすい）
			}
			$dump_method = 'PHPdump';
		} else {
			$dump_method = 'mysqldump';
		}

		// ダンプ方法を一時的に保存（リダイレクト後に表示するため）
		set_transient('sbwp_last_dump_method', $dump_method, 300); // 5分間保存

		$final_path = $sql_path;
		$compression = 'zip';
		if ($compression === 'zip') {
			if (function_exists('ignore_user_abort')) { @ignore_user_abort(true); }
			if (function_exists('set_time_limit')) { @set_time_limit(0); }
			if (!class_exists('ZipArchive')) {
				@unlink($sql_path);
				return new WP_Error('sbwp_zip', 'ZIP拡張が使用できません');
			}
			$zip_path = $base_path . $base_filename . '.zip';
			$tmp_path = $zip_path . '.part';
			$zStart = microtime(true);
			$zip = new ZipArchive();
			if ($zip->open($tmp_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
				@unlink($sql_path);
				return new WP_Error('sbwp_zip_open', 'ZIPファイルを作成できませんでした');
			}
			$zip->addFile($sql_path, basename($sql_path));
			$zip->setCompressionIndex(0, ZipArchive::CM_DEFLATE, self::get_zip_level());
			$zip->close();
			@unlink($sql_path);
			if (!@rename($tmp_path, $zip_path)) {
				@unlink($tmp_path);
				return new WP_Error('sbwp_zip_rename', 'ZIPファイルのリネームに失敗しました');
			}
			$bytes = @filesize($zip_path);
			$elapsed = max(0.001, microtime(true) - $zStart);
			self::log_metrics('db-zip', (float)$bytes, 1, (float)$elapsed, [ 'method' => 'php-zip' ]);
			$final_path = $zip_path;
		}

		return $final_path;
	}

	/**
	 * PHPのみでデータベースをダンプする（mysqldumpが使えない環境向けフォールバック）
	 *
	 * @param string $sql_path 出力先SQLファイルパス
	 * @return true|WP_Error 成功時はtrue、失敗時はWP_Error
	 */
	protected static function dump_database_with_php($sql_path) {
		global $wpdb;
		$handle = @fopen($sql_path, 'wb');
		if (!$handle) {
			return new WP_Error('sbwp_phpdump_open', 'SQLファイルを書き出せませんでした');
		}
		$site = site_url();
		$header = "-- Simple Backup for WP PHP dump\n";
		$header .= "-- Site: {$site}\n";
		$header .= "-- Generation Time: " . current_time('Y-m-d H:i:s') . "\n";
		$header .= "-- Timezone: " . get_option('timezone_string', 'UTC') . "\n\n";
		fwrite($handle, $header);

		$tables = $wpdb->get_col('SHOW TABLES');
		if (empty($tables)) {
			fclose($handle);
			return new WP_Error('sbwp_phpdump_tables', 'テーブルが見つかりませんでした');
		}

		$total_tables = count($tables);
		$current_table = 0;

		foreach ($tables as $table) {
			$current_table++;
			$table_percent = (int) (($current_table - 1) / $total_tables * 100);
			self::set_progress($table_percent, "テーブル構造をダンプ中: {$table} ({$current_table}/{$total_tables})", false, null);

			// DROP + CREATE
			fwrite($handle, "\n--\n-- Table structure for table `{$table}`\n--\n\n");
			fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
			$create = $wpdb->get_row("SHOW CREATE TABLE `{$table}`", ARRAY_N);
			if (!empty($create[1])) {
				fwrite($handle, $create[1] . ";\n\n");
			}

			// Data
			fwrite($handle, "--\n-- Dumping data for table `{$table}`\n--\n");
			$batch_size = 500;
			$offset = 0;
			$columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
			$column_list = '`' . implode('`, `', array_map('esc_sql', $columns)) . '`';
			
			// テーブルの総行数を取得（進捗計算用）
			$total_rows = $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
			$processed_rows = 0;
			
			$batch_count = 0;
			while (true) {
				$rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` LIMIT %d OFFSET %d", $batch_size, $offset), ARRAY_A);
				if (empty($rows)) {
					break;
				}
				
				$values_sql_parts = [];
				foreach ($rows as $row) {
					$vals = [];
					foreach ($columns as $col) {
						$val = array_key_exists($col, $row) ? $row[$col] : null;
						if (is_null($val)) {
							$vals[] = 'NULL';
						} elseif (is_numeric($val) && !preg_match('/^0[0-9]+$/', (string) $val)) {
							$vals[] = (string) $val;
						} else {
							$vals[] = "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $val) . "'";
						}
					}
					$values_sql_parts[] = '(' . implode(', ', $vals) . ')';
				}
				$insert_sql = "INSERT INTO `{$table}` ({$column_list}) VALUES\n" . implode(",\n", $values_sql_parts) . ";\n";
				fwrite($handle, $insert_sql);
				$offset += $batch_size;
				$processed_rows += count($rows);
				$batch_count++;
				
				// バッチごとに進捗を更新（より頻繁に）
				if ($batch_count % 5 === 0 || $processed_rows >= $total_rows) {
					$table_progress = $total_rows > 0 ? (($processed_rows / $total_rows) * 100) : 100;
					$overall_percent = (int) ((($current_table - 1) + ($table_progress / 100)) / $total_tables * 100);
					self::set_progress($overall_percent, "テーブルデータをダンプ中: {$table} ({$processed_rows}/{$total_rows} 行)", false, null);
				}
			}
		}

		fclose($handle);
		if (!file_exists($sql_path) || filesize($sql_path) === 0) {
			return new WP_Error('sbwp_phpdump_empty', 'PHPダンプに失敗しました（空ファイル）');
		}
		return true;
	}

	/**
	 * mysqldumpコマンドを使用してデータベースをダンプする
	 *
	 * @param string $sql_path 出力先SQLファイルパス
	 * @return true|WP_Error 成功時はtrue、失敗時はWP_Error
	 */
	protected static function dump_database_with_mysqldump($sql_path) {
		// Validate exec availability
		if (!function_exists('escapeshellarg') || !function_exists('exec')) {
			return new WP_Error('sbwp_exec', 'サーバーでコマンド実行が許可されていません');
		}
		// Build mysqldump command
		$db_host = defined('DB_HOST') ? DB_HOST : 'localhost';
		$db_name = defined('DB_NAME') ? DB_NAME : '';
		$db_user = defined('DB_USER') ? DB_USER : '';
		$db_pass = defined('DB_PASSWORD') ? DB_PASSWORD : '';

		$host = $db_host;
		$port = '';
		if (strpos($db_host, ':') !== false) {
			list($host_part, $port_part) = explode(':', $db_host, 2);
			$host = $host_part;
			$port = $port_part;
		}

		$cmd = 'mysqldump';
		$parts = [];
		$parts[] = $cmd;
		$parts[] = '-h' . escapeshellarg($host);
		if ($port !== '') {
			$parts[] = '-P' . escapeshellarg($port);
		}
		$parts[] = '-u' . escapeshellarg($db_user);
		if ($db_pass !== '') {
			$parts[] = '-p' . escapeshellarg($db_pass);
		}
		$parts[] = '--single-transaction';
		$parts[] = '--quick';
		$parts[] = '--hex-blob';
		$maxpkt = apply_filters('sbwp_dump_max_allowed_packet', self::DUMP_MAX_ALLOWED_PACKET);
		if (is_string($maxpkt) && $maxpkt !== '') {
			$parts[] = '--max-allowed-packet=' . escapeshellarg($maxpkt);
		}
		$parts[] = escapeshellarg($db_name);
		$command = implode(' ', $parts) . ' > ' . escapeshellarg($sql_path);

		@exec($command . ' 2>&1', $output, $code);
		if ((int) $code !== 0 || !file_exists($sql_path) || filesize($sql_path) === 0) {
			return new WP_Error('sbwp_dump', 'mysqldumpに失敗しました: ' . implode("\n", (array) $output));
		}
		return true;
	}


	/**
	 * 管理画面に通知メッセージを表示する
	 *
	 * @return void
	 */
	public static function show_admin_notices() {
		$screen = get_current_screen();
		if ($screen->id !== 'tools_page_sbwp') {
			return;
		}

		// Settings API のメッセージ出力
		settings_errors('sbwp_settings_messages');

		// フラッシュメッセージ（ユーザー別）
		$flash = get_transient('sbwp_flash_'.get_current_user_id());
		if (is_array($flash) && !empty($flash['text'])) {
			$cls = ($flash['type'] ?? 'success') === 'success' ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr($cls) . ' is-dismissible"><p>' . esc_html($flash['text']) . '</p></div>';
			delete_transient('sbwp_flash_'.get_current_user_id());
		}

		if (!empty($_GET['sbwp_error'])): ?>
			<div class="notice notice-error is-dismissible" id="sbwp-error">
				<p><?php echo esc_html(wp_unslash($_GET['sbwp_error'])); ?></p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('sbwp-error').style.display='none';">
					<span class="screen-reader-text">この通知を非表示にする</span>
				</button>
			</div>
		<?php endif; ?>

		<?php if (!empty($_GET['settings-updated']) && $_GET['settings-updated'] === 'true'): ?>
			<div class="notice notice-success is-dismissible" id="sbwp-settings-saved">
				<p>設定が保存されました。</p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('sbwp-settings-saved').style.display='none';">
					<span class="screen-reader-text">この通知を非表示にする</span>
				</button>
			</div>
		<?php endif;
		// After rendering, remove message/flags from URL so they don't persist on reload
		echo '<script>(function(){try{var u=new URL(window.location);u.searchParams.delete("sbwp_error");u.searchParams.delete("settings-updated");u.searchParams.delete("sbwp_auto_backup");window.history.replaceState({},"",u);}catch(e){}})();</script>';
	}

	/**
	 * バックアップファイル一覧を表示する
	 *
	 * @return void
	 */
	public static function render_backup_list() {
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		$backup_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		
		if (!is_dir($backup_dir)) {
			echo '<p>バックアップディレクトリが存在しません。</p>';
			return;
		}

		// ZIPファイルを検索
		$files = glob($backup_dir . '/*.zip');
		
		if (empty($files)) {
			echo '<p>バックアップファイルが見つかりません。</p>';
			return;
		}


		// ファイルを更新日時でソート（新しい順）- 大規模対応で安定ソート
		usort($files, function($a, $b) {
			$time_a = filemtime($a);
			$time_b = filemtime($b);
			if ($time_a === $time_b) {
				// 同じ時刻の場合はファイル名で自然順序ソート
				return strnatcasecmp($a, $b);
			}
			return $time_b - $time_a;
		});

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'選択したファイルを削除します。よろしいですか？\');" style="margin:8px 0;">';
		echo '<input type="hidden" name="action" value="sbwp_delete_selected_backups" />';
		echo wp_nonce_field('sbwp_delete_selected_backups', 'sbwp_delete_selected_nonce', true, false);
		echo '<table class="wp-list-table widefat striped" style="width:100%; table-layout:auto;">';
		echo '<thead><tr>';
		echo '<th style="width:24px;"><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.sbwp-select-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>ファイル名</th>';
		echo '<th>更新日時</th>';
		echo '<th>サイズ</th>';
		echo '<th>ダウンロード</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ($files as $file) {
			$filename = basename($file);
			$filesize = self::format_file_size(filesize($file));
			$filetime = wp_date('Y-m-d H:i:s', filemtime($file));
			$download_url = wp_nonce_url(
				admin_url('admin-post.php?action=sbwp_download_backup&file=' . rawurlencode($filename)),
				'sbwp_download_backup',
				'sbwp_download_nonce'
			);
			echo '<tr>';
			echo '<td><input type="checkbox" class="sbwp-select-file" name="files[]" value="' . esc_attr($filename) . '" /></td>';
			echo '<td><code>' . esc_html($filename) . '</code></td>';
			echo '<td>' . esc_html($filetime) . '</td>';
			echo '<td>' . esc_html($filesize) . '</td>';
			echo '<td><a href="' . esc_url($download_url) . '" class="button button-small">ダウンロード</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div style="margin-top:8px;">';
		echo '<button type="submit" class="button button-secondary">選択したファイルを削除</button>';
		echo '</div>';
		echo '</form>';
	}

	/**
	 * ファイルサイズを人間が読みやすい形式にフォーマットする
	 *
	 * @param int $size ファイルサイズ（バイト）
	 * @return string フォーマットされたサイズ
	 */
	private static function format_file_size($size) {
		$units = ['B', 'KB', 'MB', 'GB'];
		$unit_index = 0;
		
		while ($size >= 1024 && $unit_index < count($units) - 1) {
			$size /= 1024;
			$unit_index++;
		}
		
		return round($size, 2) . ' ' . $units[$unit_index];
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
		if (!self::validate_backup_filename($filename)) {
			wp_die(__('無効なファイル名です。'));
		}

		// nonce検証
		if (!wp_verify_nonce($_GET['sbwp_download_nonce'] ?? '', 'sbwp_download_backup')) {
			wp_die(__('セキュリティチェックに失敗しました。'));
		}

		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		$file_path = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/')) . $filename;

		// ファイルの存在確認
		if (!file_exists($file_path)) {
			wp_die(__('ファイルが見つかりません。'));
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path = realpath($file_path);
		$real_backup_dir = realpath($opts['target_dir']);
		if (strpos($real_file_path, $real_backup_dir) !== 0) {
			wp_die(__('不正なファイルパスです。'));
		}

		// ファイルのダウンロード
		$file_size = filesize($file_path);
		$mime_type = self::get_mime_type($filename);

		header('Content-Type: ' . $mime_type);
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('Content-Length: ' . $file_size);
		header('Cache-Control: no-cache, must-revalidate');
		header('Expires: 0');

		readfile($file_path);
		exit;
	}

	/**
	 * ファイル名からMIMEタイプを取得する
	 *
	 * @param string $filename ファイル名
	 * @return string MIMEタイプ
	 */
	private static function get_mime_type($filename) {
		$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
		
		switch ($extension) {
			case 'sql':
				return 'application/sql';
			case 'zip':
				return 'application/zip';
			default:
				return 'application/octet-stream';
		}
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
		$filename = self::validate_backup_filename($raw_filename);
		if (empty($filename)) {
			wp_die(__('ファイル名が指定されていません。'));
		}

		// nonce検証
		if (!wp_verify_nonce($_GET['sbwp_delete_nonce'] ?? '', 'sbwp_delete_backup')) {
			wp_die(__('セキュリティチェックに失敗しました。'));
		}

		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		$file_path = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/')) . $filename;


		// ファイルの存在確認
		if (!file_exists($file_path)) {
			wp_die(__('ファイルが見つかりません。パス: ' . $file_path));
		}

		// ファイルがバックアップディレクトリ内にあることを確認（ディレクトリトラバーサル攻撃対策）
		$real_file_path = realpath($file_path);
		$real_backup_dir = realpath($opts['target_dir']);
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

/* removed: handle_delete_all_backups no longer used */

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
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		$base = trailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/'));
		$deleted = 0;
		foreach ($files as $filename) {
			if (!self::validate_backup_filename($filename)) {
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

	/**
	 * バックアップファイル名を検証する
	 *
	 * @param string $filename ファイル名
	 * @return string|false 検証されたファイル名、無効な場合はfalse
	 */
	private static function validate_backup_filename($filename) {
		if (empty($filename)) {
			return false;
		}
		
		// 危険な文字をチェック
		if (strpos($filename, '..') !== false || 
			strpos($filename, '/') !== false || 
			strpos($filename, '\\') !== false ||
			strpos($filename, chr(0)) !== false) {
			return false;
		}
		
		// 許可された拡張子のみ
		$allowed_extensions = ['.zip'];
		$has_valid_extension = false;
		foreach ($allowed_extensions as $ext) {
			if (substr($filename, -strlen($ext)) === $ext) {
				$has_valid_extension = true;
				break;
			}
		}
		
		if (!$has_valid_extension) {
			return false;
		}
		
		return $filename;
	}


}

Simple_Backup_for_WP_DB_Only::init();
