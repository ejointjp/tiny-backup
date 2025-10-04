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
	const OPTION_KEY = 'sbwp_settings';
	const NONCE_ACTION = 'sbwp_backup_now';
	const NONCE_NAME = 'sbwp_backup_now_nonce';

	/**
	 * プラグインを初期化し、必要なフックを登録する
	 *
	 * @return void
	 */
	public static function init() {
		add_action('admin_menu', [__CLASS__, 'add_menu']);
		add_action('admin_init', [__CLASS__, 'register_settings']);
		add_action('admin_post_sbwp_backup_now', [__CLASS__, 'handle_backup_now']);
		register_activation_hook(__FILE__, [__CLASS__, 'on_activate']);
	}

	/**
	 * プラグインのデフォルト設定値を取得する
	 *
	 * @return array デフォルト設定の配列
	 */
	public static function defaults() {
		$upload = wp_upload_dir();
		$default_dir = trailingslashit($upload['basedir']) . 'simple-backup-for-wp';
		return [
			'filename_template' => '{db}-{date}',
			'compression' => 'none', // none|zip|gzip
			'target_dir' => $default_dir,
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
			'sbwp-db-backup',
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
		add_settings_section('sbwp_main', '設定', '__return_false', 'sbwp-db-backup');

		add_settings_field('filename_template', 'ファイル名テンプレート', [__CLASS__, 'field_filename_template'], 'sbwp-db-backup', 'sbwp_main');
		add_settings_field('compression', '圧縮形式', [__CLASS__, 'field_compression'], 'sbwp-db-backup', 'sbwp_main');
		add_settings_field('target_dir', '保存先ディレクトリ', [__CLASS__, 'field_target_dir'], 'sbwp-db-backup', 'sbwp_main');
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
		$fname = isset($input['filename_template']) ? sanitize_text_field($input['filename_template']) : $defaults['filename_template'];
		$fname = trim($fname);
		if ($fname === '') {
			$fname = $defaults['filename_template'];
		}
		$output['filename_template'] = $fname;
		$compression = isset($input['compression']) ? sanitize_text_field($input['compression']) : $defaults['compression'];
		$output['compression'] = in_array($compression, ['none', 'zip', 'gzip'], true) ? $compression : 'none';
		$dir = isset($input['target_dir']) ? trim(wp_unslash($input['target_dir'])) : $defaults['target_dir'];
		if ($dir === '') {
			$dir = $defaults['target_dir'];
		}
		$dir = wp_normalize_path($dir);
		$output['target_dir'] = $dir;
		return $output;
	}

	/**
	 * ファイル名テンプレート設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_filename_template() {
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		?>
		<input id="sbwp_filename_template" type="text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[filename_template]" value="<?php echo esc_attr($opts['filename_template']); ?>" class="regular-text" />
		<span id="sbwp_filename_suffix" style="margin-left:6px;color:#666;">.sql</span>
		<p class="description">使用可能な変数: <br><b>{db}</b> ... データベース名, <br><b>{date}</b> ... 日時(Ymd-His)<br>例: {db}-{date}-db → mydb-20251003-123045-db.sql</p>
		<?php
	}

	/**
	 * 圧縮形式設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_compression() {
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		?>
		<select id="sbwp_compression" name="<?php echo esc_attr(self::OPTION_KEY); ?>[compression]">
			<option value="none" <?php selected($opts['compression'], 'none'); ?>>なし (.sql)</option>
			<option value="gzip" <?php selected($opts['compression'], 'gzip'); ?>>GZip (.gz)</option>
			<option value="zip" <?php selected($opts['compression'], 'zip'); ?>>ZIP (.zip)</option>
		</select>
		<?php
	}

	/**
	 * 保存先ディレクトリ設定フィールドを出力する
	 *
	 * @return void
	 */
	public static function field_target_dir() {
		$opts = wp_parse_args(get_option(self::OPTION_KEY, []), self::defaults());
		?>
		<input type="text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[target_dir]" value="<?php echo esc_attr($opts['target_dir']); ?>" class="regular-text code" />
		<p class="description">例: wp-content/uploads/simple-backup-for-wp</p>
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
		$screen = get_current_screen();
		?>
		<div class="wrap">
			<h1>データベースバックアップ</h1>
			<?php if (!empty($_GET['sbwp_message'])): ?>
				<div class="notice notice-success"><p><?php echo esc_html(wp_unslash($_GET['sbwp_message'])); ?></p></div>
			<?php endif; ?>
			<?php if (!empty($_GET['sbwp_error'])): ?>
				<div class="notice notice-error"><p><?php echo esc_html(wp_unslash($_GET['sbwp_error'])); ?></p></div>
			<?php endif; ?>
			

			<form method="post" action="options.php" style="margin-top:1em;">
				<?php settings_fields('sbwp_settings_group'); ?>
				<?php do_settings_sections('sbwp-db-backup'); ?>
				<?php submit_button('設定を保存'); ?>
			</form>

			<script>
			(function(){
				function updateSuffix(){
					var sel = document.getElementById('sbwp_compression');
					var span = document.getElementById('sbwp_filename_suffix');
					if(!sel || !span) return;
					var ext = '.sql';
					if (sel.value === 'gzip') ext = '.sql.gz';
					if (sel.value === 'zip') ext = '.zip';
					span.textContent = ext;
				}
				document.addEventListener('DOMContentLoaded', updateSuffix);
				var selEl = document.getElementById('sbwp_compression');
				if (selEl) selEl.addEventListener('change', updateSuffix);
			})();
			</script>

			<hr />
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:1em;">
				<input type="hidden" name="action" value="sbwp_backup_now" />
				<?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME); ?>
				<?php submit_button('今すぐバックアップ', 'primary', 'submit', false); ?>
			</form>

			<!-- デバッグエリア（ページ下部） -->
			<div style="margin-top: 40px;">
				<h3>🔧 デバッグ情報</h3>
				<div style="font-family: monospace; font-size: 12px;">
					<p><strong>タイムゾーン設定:</strong> <?php echo esc_html(get_option('timezone_string', 'UTC')); ?></p>
					<p><strong>GMTオフセット:</strong> <?php echo esc_html(get_option('gmt_offset', '0')); ?> 時間</p>
					<p><strong>現在時刻 (WordPress):</strong> <?php echo esc_html(current_time('Y-m-d H:i:s T')); ?></p>
					<p><strong>現在時刻 (サーバー):</strong> <?php echo esc_html(date('Y-m-d H:i:s T')); ?></p>
					<hr style="margin: 10px 0;">
					<p><strong>mysqldump利用可能:</strong> <?php echo function_exists('exec') && !in_array('exec', explode(',', ini_get('disable_functions'))) ? '✅ はい' : '❌ いいえ'; ?></p>
					<p><strong>推奨ダンプ方法:</strong> <?php echo function_exists('exec') && !in_array('exec', explode(',', ini_get('disable_functions'))) ? 'mysqldump' : 'PHPダンプ'; ?></p>
					<?php 
					$can_exec = function_exists('exec') && !in_array('exec', explode(',', ini_get('disable_functions')));
					if ($can_exec): 
					?>
					<p><strong>mysqldumpコマンド確認:</strong> <?php 
						$mysqldump_check = @exec('which mysqldump 2>&1', $check_output, $check_code);
						echo ($check_code === 0 && !empty($mysqldump_check)) ? '✅ 見つかりました: ' . esc_html($mysqldump_check) : '❌ 見つかりません';
					?></p>
					<?php endif; ?>
					<?php 
					$last_dump_method = get_transient('sbwp_last_dump_method');
					$last_dump_error = get_transient('sbwp_last_dump_error');
					$last_dump_command = get_transient('sbwp_last_dump_command');
					if ($last_dump_method): 
					?>
					<p><strong>最後に使用した方法:</strong> <span style="color: #0073aa; font-weight: bold;"><?php echo esc_html($last_dump_method); ?></span></p>
					<?php if ($last_dump_command): ?>
					<p><strong>使用されたコマンド:</strong> <code><?php echo esc_html($last_dump_command); ?></code></p>
					<?php endif; ?>
					<?php if ($last_dump_error): ?>
					<p><strong>mysqldumpエラー:</strong></p>
					<div style="background: #fef2f2; padding: 8px; border-left: 3px solid #d63638; margin: 5px 0; font-size: 11px; white-space: pre-wrap; max-height: 200px; overflow-y: auto;"><?php echo esc_html($last_dump_error); ?></div>
					<?php endif; ?>
					<?php endif; ?>
				</div>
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
		$redirect = add_query_arg(['page' => 'sbwp-db-backup'], admin_url('tools.php'));
		if (is_wp_error($result)) {
			$redirect = add_query_arg('sbwp_error', rawurlencode($result->get_error_message()), $redirect);
		} else {
			// 使用したダンプ方法を取得してメッセージに含める
			$dump_method = get_transient('sbwp_last_dump_method');
			$method_text = $dump_method ? " ({$dump_method}使用)" : '';
			$redirect = add_query_arg('sbwp_message', rawurlencode('バックアップ完了: ' . $result . $method_text), $redirect);
		}
		wp_safe_redirect($redirect);
		exit;
	}


	/**
	 * ファイル名テンプレート内の変数を実際の値に置換する
	 * WordPressのcurrent_time()関数を使用してタイムゾーン設定を確実に適用
	 *
	 * @param string $template テンプレート文字列
	 * @return string 置換された文字列
	 */
	protected static function replace_template_vars($template) {
		// WordPressのcurrent_time()関数を使用（タイムゾーン設定を自動適用）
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
		$dir_check = self::ensure_directory($opts['target_dir']);
		if (is_wp_error($dir_check)) {
			return $dir_check;
		}

		$base_filename = self::replace_template_vars($opts['filename_template']);
		// remove known extensions if user accidentally included them
		$base_filename = preg_replace('/\.(sql|sql\.gz|zip)$/i', '', $base_filename);
		$base_path = trailingslashit($opts['target_dir']);
		$sql_path = $base_path . $base_filename . '.sql';

		// 使用したダンプ方法を記録
		$dump_method = '';
		$dump_error = '';

		// 1) export SQL via mysqldump if available, fallback to PHP dumper
		$dump_result = self::dump_database_with_mysqldump($sql_path);
		if (is_wp_error($dump_result)) {
			$dump_error = $dump_result->get_error_message();
			$php_dump = self::dump_database_with_php($sql_path);
			if (is_wp_error($php_dump)) {
				return $dump_result; // mysqldumpのエラーを返す（詳細がわかりやすい）
			}
			$dump_method = 'PHPダンプ';
		} else {
			$dump_method = 'mysqldump';
		}

		// ダンプ方法とエラー情報を一時的に保存（リダイレクト後に表示するため）
		set_transient('sbwp_last_dump_method', $dump_method, 300); // 5分間保存
		if ($dump_error) {
			set_transient('sbwp_last_dump_error', $dump_error, 300); // 5分間保存
		}
		// 使用されたコマンドも保存
		if ($dump_method === 'mysqldump') {
			set_transient('sbwp_last_dump_command', 'mysqldump', 300);
		} else {
			set_transient('sbwp_last_dump_command', 'PHPダンプ', 300);
		}

		$final_path = $sql_path;
		$compression = $opts['compression'];
		if ($compression === 'gzip') {
			$gz_path = $base_path . $base_filename . '.sql.gz';
			$gz = gzopen($gz_path, 'wb9');
			if (!$gz) {
				@unlink($sql_path);
				return new WP_Error('sbwp_gzip', 'GZipファイルを作成できませんでした');
			}
			$in = fopen($sql_path, 'rb');
			if (!$in) {
				gzclose($gz);
				@unlink($sql_path);
				return new WP_Error('sbwp_gzip_read', '一時SQLファイルを開けませんでした');
			}
			while (!feof($in)) {
				$data = fread($in, 1024 * 512);
				if ($data === false) break;
				gzwrite($gz, $data);
			}
			fclose($in);
			gzclose($gz);
			@unlink($sql_path);
			$final_path = $gz_path;
		} elseif ($compression === 'zip') {
			if (!class_exists('ZipArchive')) {
				@unlink($sql_path);
				return new WP_Error('sbwp_zip', 'ZIP拡張が使用できません');
			}
			$zip_path = $base_path . $base_filename . '.zip';
			$zip = new ZipArchive();
			if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
				@unlink($sql_path);
				return new WP_Error('sbwp_zip_open', 'ZIPファイルを作成できませんでした');
			}
			$zip->addFile($sql_path, basename($sql_path));
			$zip->close();
			@unlink($sql_path);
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

		foreach ($tables as $table) {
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
		$parts[] = escapeshellarg($db_name);
		$command = implode(' ', $parts) . ' > ' . escapeshellarg($sql_path);

		@exec($command . ' 2>&1', $output, $code);
		if ((int) $code !== 0 || !file_exists($sql_path) || filesize($sql_path) === 0) {
			return new WP_Error('sbwp_dump', 'mysqldumpに失敗しました: ' . implode("\n", (array) $output));
		}
		return true;
	}
}

Simple_Backup_for_WP_DB_Only::init();


