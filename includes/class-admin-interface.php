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
		$opts = SBWP_Core::get_options();
		$ckDb = !empty($opts['backup_db']);
		$ckFs = !empty($opts['backup_files']);
		?>
		<div class="sbwp-backup-toggles">
			<label>
				<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($ckDb, true); ?> /> データベースをバックアップ
			</label>
			<label>
				<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($ckFs, true); ?> /> ファイルをバックアップ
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
		$defaults = SBWP_Core::defaults();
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
	 * ファイルバックアップ対象選択（ツリーUI）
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
		
		<!-- デバッグ情報（固定位置） -->
		<div id="sbwp-debug-info" style="position: fixed; top: 32px; right: 20px; width: 400px; max-height: 60vh; overflow-y: auto; padding: 15px; background: #f0f0f1; border: 1px solid #c3c4c7; border-radius: 4px; font-family: monospace; font-size: 12px; z-index: 9999; box-shadow: 0 2px 10px rgba(0,0,0,0.1);">
			<h4 style="margin-top: 0; color: #d63638;">🐛 デバッグ情報</h4>
			<div style="margin-bottom: 10px;">
				<strong>選択されたフォルダ:</strong> <span id="sbwp-selected-folders">なし</span>
			</div>
			<div>
				<strong>wp-options値:</strong><br>
				<pre id="sbwp-options-value" style="background: white; padding: 8px; border: 1px solid #ddd; border-radius: 3px; margin-top: 5px; white-space: pre-wrap; word-break: break-all; font-size: 11px;">なし</pre>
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
		$opts = SBWP_Core::get_options();
		$checked = !empty($opts['backup_db']);
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_db]" value="1" <?php checked($checked, true); ?> /> データベースをバックアップ
		</label>
		<?php
	}

	/**
	 * ファイルバックアップの有効/無効チェックボックス
	 */
	public static function field_backup_files_enabled() {
		$opts = SBWP_Core::get_options();
		$checked = !empty($opts['backup_files']);
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr(SBWP_Core::OPTION_KEY); ?>[backup_files]" value="1" <?php checked($checked, true); ?> /> ファイルをバックアップ
		</label>
		<?php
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
	 * 保存先ディレクトリ設定フィールドを出力する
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
		<p class="description">wp-content 配下の相対パスのみ入力してください（例: <?php echo esc_html(SBWP_Core::DEFAULT_DIR_SUFFIX); ?>）。</p>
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
			<h1>Simple Backup for WP</h1>

			<form id="sbwp-settings-form" class="sbwp-settings-form" method="post" action="options.php">
				<?php settings_fields('sbwp_settings_group'); ?>
				<?php do_settings_sections('sbwp'); ?>
				<?php /* ファイル選択はセクションフィールド側で描画 */ ?>
		<?php submit_button('設定を保存'); ?>
			</form>
			<form id="sbwp-reset-form" class="sbwp-reset-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="sbwp_reset_settings" />
				<?php wp_nonce_field('sbwp_reset_settings', 'sbwp_reset_nonce'); ?>
				<button type="submit" class="button button-secondary" onclick="return confirm('設定を初期状態に戻しますか？\nバックアップファイルは削除されません。');">設定をリセット</button>
			</form>


			<hr class="sbwp-divider" />
			
			<h2>バックアップ</h2>
			<form id="sbwp-form" class="sbwp-backup-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="sbwp_backup_now" />
				<?php wp_nonce_field(SBWP_Core::NONCE_ACTION, SBWP_Core::NONCE_NAME); ?>
				<?php submit_button('今すぐバックアップ', 'primary', 'submit', false, ['id' => 'sbwp-backup-button']); ?>
			</form>
			<div id="sbwp-progress-wrap" class="sbwp-progress-wrap">
				<div id="sbwp-progress-message" class="sbwp-progress-message">
					準備中...
				</div>
				<div class="sbwp-progress-container">
					<div class="sbwp-progress-bar-container">
						<div id="sbwp-progress-bar" class="sbwp-progress-bar">
							<div id="sbwp-progress-fill" class="sbwp-progress-fill"></div>
						</div>
						<div id="sbwp-progress-percent" class="sbwp-progress-percent">0%</div>
					</div>
					<div id="sbwp-progress-speed" class="sbwp-progress-speed">&nbsp;</div>
				</div>
			</div>



			<!-- バックアップファイル一覧 -->
			<div class="sbwp-backup-list">
				<h3>バックアップファイル一覧</h3>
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
			echo '<p>バックアップファイルはありません。</p>';
			return;
		}

		// ZIPファイルを検索
		$files = glob($backup_dir . '/*.zip');
		
		if (empty($files)) {
			echo '<p>バックアップファイルはありません。</p>';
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

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'選択したファイルを削除します。よろしいですか？\');" class="sbwp-backup-actions">';
		echo '<input type="hidden" name="action" value="sbwp_delete_selected_backups" />';
		echo wp_nonce_field('sbwp_delete_selected_backups', 'sbwp_delete_selected_nonce', true, false);
		echo '<table class="wp-list-table widefat striped sbwp-backup-table">';
		echo '<thead><tr>';
		echo '<th><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.sbwp-select-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>ファイル名</th>';
		echo '<th>更新日時</th>';
		echo '<th>サイズ</th>';
		echo '<th>ダウンロード</th>';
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
			echo '<td><a href="' . esc_url($download_url) . '" class="button button-small">ダウンロード</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div class="sbwp-backup-actions-buttons">';
		echo '<button type="submit" class="button button-secondary">選択したファイルを削除</button>';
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
				<p>設定を保存しました。</p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('sbwp-settings-saved').style.display='none';">
					<span class="screen-reader-text">この通知を非表示にする</span>
				</button>
			</div>
		<?php endif;
	}
}
