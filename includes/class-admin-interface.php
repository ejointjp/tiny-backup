<?php
/**
 * 管理画面インターフェースクラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class SBWP_Admin_Interface {

    /**
     * 管理画面のスタイルとスクリプトを読み込む
     */
    public static function enqueue_admin_assets() {
        $screen = get_current_screen();
        if ($screen->id === 'tools_page_sbwp') {
            wp_enqueue_style(
                'sbwp-style',
                plugin_dir_url(dirname(__FILE__)) . 'assets/css/admin.css',
                [],
                SBWP_Utilities::get_version()
            );
            wp_enqueue_script(
                'sbwp-admin',
                plugin_dir_url(dirname(__FILE__)) . 'assets/js/admin.js',
                [],
                SBWP_Utilities::get_version(),
                true
            );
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
		register_setting('sbwp_settings_group', SBWP_Core::OPTION_KEY, [__CLASS__, 'sanitize_settings']);
        // 単一セクション（見出しなし）
        add_settings_section('sbwp_section_settings', __('Settings', 'simple-backup-for-wp'), '__return_false', 'sbwp');

        // 最上部: 横並びチェックボックス（DB/ファイル）
        add_settings_field('backup_toggles', __('Backup targets', 'simple-backup-for-wp'), [__CLASS__, 'field_backup_toggles'], 'sbwp', 'sbwp_section_settings');

        // ファイル設定: ファイル名テンプレート（固定のため表示なし）
        add_settings_field('files_selection', __('Select backup items<br>(only under wp-content)', 'simple-backup-for-wp'), [__CLASS__, 'field_files_selection'], 'sbwp', 'sbwp_section_settings');

		// 共通設定: 保存先ディレクトリ（固定化のためUI非表示）
	}

	/**
	 * バックアップ対象のトグルボタンを表示
	 * データベースとファイルのバックアップ有効/無効を切り替え
	 */
	public static function field_backup_toggles() {
		$opts = SBWP_Core::get_options();
		$isDatabaseBackupEnabled = !empty($opts['backup_db']);
		$isFilesBackupEnabled = !empty($opts['backup_files']);
		?>
		<div class="sbwp-backup-toggles">
            <label>
				<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($isDatabaseBackupEnabled, true); ?> /> <?php echo esc_html(__('Backup database', 'simple-backup-for-wp')); ?>
            </label>
			<label>
				<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($isFilesBackupEnabled, true); ?> /> <?php echo esc_html(_x('Backup files', 'checkbox label', 'simple-backup-for-wp')); ?>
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
		$output = [];
		// filename templates are fixed by code; do not store in options
		$rel = isset($input['target_dir']) ? trim(wp_unslash($input['target_dir'])) : '';
		$rel = ltrim($rel, '/');
		$output['target_dir'] = ($rel !== '') ? $rel : SBWP_Core::DEFAULT_DIR_SUFFIX;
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
	 * ファイルバックアップ対象選択UIを表示
	 * wp-content配下のファイル・フォルダをツリー形式で選択可能
	 */
	public static function field_files_selection() {
		$sbwp_files_nonce = wp_create_nonce('sbwp_files_ops');
		$sbwp_ajax_nonce = wp_create_nonce('sbwp_start_backup');
		?>
		<div id="sbwp-files-ui" class="sbwp-file-related">
			<div class="sbwp-files-ui">
				<ul id="sbwp-files-tree" class="sbwp-files-tree"></ul>
			</div>
		</div>
		
		<script>
		// JavaScript変数をグローバルに設定
		window.sbwpFilesNonce = '<?php echo esc_js($sbwp_files_nonce); ?>';
		window.sbwpAjaxNonce = '<?php echo esc_js($sbwp_ajax_nonce); ?>';
		window.ajaxurl = '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
		window.sbwpOptionKey = '<?php echo esc_js(SBWP_Core::OPTION_KEY); ?>';
		window.sbwpPresetItems = <?php 
			$opts = SBWP_Core::get_options();
			$preset = isset($opts['selected_items']) && is_array($opts['selected_items']) ? array_values(array_map('strval', $opts['selected_items'])) : [];
			echo wp_json_encode($preset);
		?>;
		window.sbwpI18n = {
			pollingDoneCheck: <?php echo wp_json_encode(__('✓ ', 'simple-backup-for-wp')); ?>,
			networkError: <?php echo wp_json_encode(__('Network error occurred', 'simple-backup-for-wp')); ?>,
			backupFailed: <?php echo wp_json_encode(__('Backup failed', 'simple-backup-for-wp')); ?>,
			backingUp: <?php echo wp_json_encode(__('Backing up...', 'simple-backup-for-wp')); ?>,
			startingBackup: <?php echo wp_json_encode(__('Starting backup...', 'simple-backup-for-wp')); ?>
		};
		</script>
		<?php
	}

	/**
	 * バックアップファイルの保存先を設定するフィールドを出力
	 *
	 * @return void
	 */
	public static function field_target_dir() {
		$opts = SBWP_Core::get_options();
		?>
		<div class="sbwp-target-dir">
			<code><?php echo esc_html(trailingslashit(WP_CONTENT_DIR)); ?></code>
			<?php
				// 保存されている値は既に相対パスなので、そのまま使用
				$rel = !empty($opts['target_dir']) ? ltrim($opts['target_dir'], '/') : SBWP_Core::DEFAULT_DIR_SUFFIX;
			?>
			<input type="text" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[target_dir]" value="<?php echo esc_attr($rel); ?>" class="regular-text code" placeholder="<?php echo esc_attr(SBWP_Core::DEFAULT_DIR_SUFFIX); ?>" />
		</div>
        <p class="description"><?php echo esc_html(__('Enter a relative path under wp-content (e.g. ', 'simple-backup-for-wp') . SBWP_Core::DEFAULT_DIR_SUFFIX . ')'); ?></p>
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
		<div class="wrap sbwp-wrap">
            <h1><?php echo esc_html(__('Simple Backup for WP', 'simple-backup-for-wp')); ?></h1>

			<form id="sbwp-settings-form" class="sbwp-settings-form" method="post" action="options.php">
				<?php settings_fields('sbwp_settings_group'); ?>
				<?php do_settings_sections('sbwp'); ?>
				<?php /* ファイル選択はセクションフィールド側で描画 */ ?>
        <?php submit_button(__('Save Settings', 'simple-backup-for-wp')); ?>
			</form>
			<form id="sbwp-reset-form" class="sbwp-reset-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="sbwp_reset_settings" />
				<?php wp_nonce_field('sbwp_reset_settings', 'sbwp_reset_nonce'); ?>
                <button type="submit" class="button button-secondary" onclick="return confirm('<?php echo esc_js(__('Reset settings to defaults? Backup files will not be deleted.', 'simple-backup-for-wp')); ?>');"><?php echo esc_html(__('Reset settings', 'simple-backup-for-wp')); ?></button>
			</form>


			<hr class="sbwp-divider" />
			
            <h2><?php echo esc_html(__('Backup', 'simple-backup-for-wp')); ?></h2>
			<p>
                <button type="button" class="button button-primary" id="sbwp-backup-button"><?php echo esc_html(__('Run backup now', 'simple-backup-for-wp')); ?></button>
			</p>
			<?php
				$opts = wp_parse_args(get_option(SBWP_Core::OPTION_KEY, []), SBWP_Core::defaults());
				$save_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
			?>
            <p class="description"><?php echo esc_html(__('Backup destination: ', 'simple-backup-for-wp')); ?><code><?php echo esc_html($save_dir); ?></code></p>
			<div id="sbwp-progress-wrap" class="sbwp-progress-wrap">
				<div id="sbwp-progress-message" class="sbwp-progress-message">
					<div id="sbwp-progress-spinner" class="sbwp-progress-spinner"></div>
                    <span><?php echo esc_html(__('Preparing...', 'simple-backup-for-wp')); ?></span>
				</div>
			</div>



			<!-- バックアップファイル一覧 -->
			<div class="sbwp-backup-list">
				<h3><?php echo esc_html(_x('Backup files', 'section title', 'simple-backup-for-wp')); ?></h3>
				<?php self::render_backup_list(); ?>
			</div>

		</div>
		<?php
	}

	/**
	 * バックアップファイル一覧を表示する
	 *
	 * @return void
	 */
	public static function render_backup_list() {
		$opts = wp_parse_args(get_option(SBWP_Core::OPTION_KEY, []), SBWP_Core::defaults());
		$backup_dir = trailingslashit(WP_CONTENT_DIR) . ltrim($opts['target_dir'], '/');
		
		if (!is_dir($backup_dir)) {
			echo '<p>' . esc_html(__('No backup files found', 'simple-backup-for-wp')) . '</p>';
			return;
		}

		// ZIPファイルを検索
		$files = glob($backup_dir . '/*.zip');
		
		if (empty($files)) {
			echo '<p>' . esc_html(__('No backup files found', 'simple-backup-for-wp')) . '</p>';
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

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'' . esc_js(__('Delete the selected files. Are you sure?', 'simple-backup-for-wp')) . '\');" class="sbwp-backup-actions">';
		echo '<input type="hidden" name="action" value="sbwp_delete_selected_backups" />';
		wp_nonce_field('sbwp_delete_selected_backups', 'sbwp_delete_selected_nonce', true, false);
		echo '<table class="wp-list-table widefat striped sbwp-backup-table">';
		echo '<thead><tr>';
		echo '<th><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.sbwp-select-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>' . esc_html(__('File name', 'simple-backup-for-wp')) . '</th>';
		echo '<th>' . esc_html(__('Modified', 'simple-backup-for-wp')) . '</th>';
		echo '<th>' . esc_html(__('Size', 'simple-backup-for-wp')) . '</th>';
		echo '<th>' . esc_html(__('Download', 'simple-backup-for-wp')) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ($files as $file) {
			$filename = basename($file);
			$filesize = SBWP_Utilities::format_file_size(filesize($file));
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
			echo '<td><a href="' . esc_url($download_url) . '" class="button button-small">' . esc_html(__('Download', 'simple-backup-for-wp')) . '</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div class="sbwp-backup-actions-buttons">';
		echo '<button type="submit" class="button button-secondary">' . esc_html(__('Delete selected files', 'simple-backup-for-wp')) . '</button>';
		echo '</div>';
		echo '</form>';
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

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notice
		if (!empty($_GET['settings-updated']) && $_GET['settings-updated'] === 'true'): ?>
			<div class="notice notice-success is-dismissible" id="sbwp-settings-saved">
				<p><?php echo esc_html(__('Settings saved', 'simple-backup-for-wp')); ?></p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('sbwp-settings-saved').style.display='none';">
					<span class="screen-reader-text"><?php echo esc_html(__('Dismiss this notice', 'simple-backup-for-wp')); ?></span>
				</button>
			</div>
		<?php endif;
	}
}
