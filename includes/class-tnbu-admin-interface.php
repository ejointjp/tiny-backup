<?php
/**
 * 管理画面インターフェースクラス
 *
 * @package Tiny_Backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TNBU_Admin_Interface {

	/**
	 * 管理画面のスタイルとスクリプトを読み込む
	 */
	public static function enqueue_admin_assets() {
		$screen = get_current_screen();
		if ( 'tools_page_tnbu' === $screen->id ) {
			wp_enqueue_style(
				'tnbu-style',
				plugin_dir_url( __DIR__ ) . 'assets/css/admin.css',
				array(),
				TNBU_Utilities::get_version()
			);
			wp_enqueue_script(
				'tnbu-admin',
				plugin_dir_url( __DIR__ ) . 'assets/js/admin.js',
				array( 'wp-i18n' ),
				TNBU_Utilities::get_version(),
				true
			);
			// JS翻訳の設定（wp.i18n用）
			if ( function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations(
					'tnbu-admin',
					'tiny-backup',
					plugin_dir_path( __DIR__ ) . 'languages'
				);
			}
			// インラインスクリプトでJavaScript変数を設定
			$tnbu_files_nonce = wp_create_nonce( 'tnbu_files_ops' );
			$tnbu_ajax_nonce  = wp_create_nonce( 'tnbu_start_backup' );
			$opts             = TNBU_Core::get_options();
			$preset           = isset( $opts['selected_items'] ) && is_array( $opts['selected_items'] ) ? array_values( array_map( 'strval', $opts['selected_items'] ) ) : array();
			$inline_script    = sprintf(
				'window.tnbuFilesNonce = %s;' . "\n" .
				'window.tnbuAjaxNonce = %s;' . "\n" .
				'window.ajaxurl = %s;' . "\n" .
				'window.tnbuOptionKey = %s;' . "\n" .
				'window.tnbuPresetItems = %s;',
				wp_json_encode( $tnbu_files_nonce ),
				wp_json_encode( $tnbu_ajax_nonce ),
				wp_json_encode( admin_url( 'admin-ajax.php' ) ),
				wp_json_encode( TNBU_Core::OPTION_KEY ),
				wp_json_encode( $preset )
			);
			wp_add_inline_script( 'tnbu-admin', $inline_script, 'before' );
		}
	}

	/**
	 * 管理画面にメニューページを追加する
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_management_page(
			'Tiny Backup',
			'Tiny Backup',
			'manage_options',
			'tnbu',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * プラグイン一覧画面にアクションリンクを追加する
	 *
	 * @param array $links 既存のアクションリンク
	 * @return array 更新されたアクションリンク
	 */
	public static function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'tools.php?page=tnbu' ) ),
			esc_html__( 'Settings', 'tiny-backup' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}


	/**
	 * 設定フィールドを登録する
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting( 'tnbu_settings_group', TNBU_Core::OPTION_KEY, array( __CLASS__, 'sanitize_settings' ) );
		// 単一セクション（見出しなし）
		add_settings_section( 'tnbu_section_settings', __( 'Settings', 'tiny-backup' ), '__return_false', 'tnbu' );

		// 最上部: 横並びチェックボックス（DB/ファイル）
		add_settings_field( 'backup_toggles', __( 'Backup targets', 'tiny-backup' ), array( __CLASS__, 'field_backup_toggles' ), 'tnbu', 'tnbu_section_settings' );

		// ファイル設定: ファイル名テンプレート（固定のため表示なし）
		add_settings_field(
			'files_selection',
			__( 'Select backup items', 'tiny-backup' ) . '<br>' . __( 'only under wp-content', 'tiny-backup' ),
			array( __CLASS__, 'field_files_selection' ),
			'tnbu',
			'tnbu_section_settings'
		);

		// 共通設定: 保存先ディレクトリ（固定化のためUI非表示）
	}

	/**
	 * バックアップ対象のトグルボタンを表示
	 * データベースとファイルのバックアップ有効/無効を切り替え
	 */
	public static function field_backup_toggles() {
		$opts                    = TNBU_Core::get_options();
		$is_db_backup_enabled    = ! empty( $opts['backup_db'] );
		$is_files_backup_enabled = ! empty( $opts['backup_files'] );
		?>
		<div class="tnbu-backup-toggles">
			<label>
				<input type="checkbox" name="<?php echo esc_attr( TNBU_Core::OPTION_KEY ); ?>[backup_db]" value="1" <?php checked( $is_db_backup_enabled, true ); ?> /> <?php echo esc_html( __( 'Backup database', 'tiny-backup' ) ); ?>
			</label>
			<label>
				<input type="checkbox" name="<?php echo esc_attr( TNBU_Core::OPTION_KEY ); ?>[backup_files]" value="1" <?php checked( $is_files_backup_enabled, true ); ?> /> <?php echo esc_html( _x( 'Backup files', 'checkbox label', 'tiny-backup' ) ); ?>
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
	public static function sanitize_settings( $input ) {
		$output = array();
		// filename templates are fixed by code; do not store in options
		$rel                  = isset( $input['target_dir'] ) ? trim( wp_unslash( $input['target_dir'] ) ) : '';
		$rel                  = ltrim( $rel, '/' );
		$output['target_dir'] = ( '' !== $rel ) ? $rel : TNBU_Core::DEFAULT_DIR_SUFFIX;
		// do not store files filename template
		// backup switches (checkboxes)
		$output['backup_db']    = ! empty( $input['backup_db'] ) ? 1 : 0;
		$output['backup_files'] = ! empty( $input['backup_files'] ) ? 1 : 0;
		// save selected items from settings form (if present)
		$sel                      = isset( $input['selected_items'] ) && is_array( $input['selected_items'] ) ? array_map( 'sanitize_text_field', $input['selected_items'] ) : array();
		$sel                      = array_values(
			array_filter(
				array_map(
					function ( $p ) {
						$p = ltrim( (string) $p, '/' );
						if ( '' === $p || false !== strpos( $p, '..' ) || false !== strpos( $p, "\0" ) ) {
							return '';
						}
						return $p;
					},
					$sel
				)
			)
		);
		$output['selected_items'] = $sel;
		return $output;
	}

	/**
	 * ファイルバックアップ対象選択UIを表示
	 * wp-content配下のファイル・フォルダをツリー形式で選択可能
	 */
	public static function field_files_selection() {
		?>
		<div id="tnbu-files-ui" class="tnbu-file-related">
			<div class="tnbu-files-ui">
				<ul id="tnbu-files-tree" class="tnbu-files-tree"></ul>
			</div>
		</div>
		<?php
	}

	/**
	 * バックアップファイルの保存先を設定するフィールドを出力
	 *
	 * @return void
	 */
	public static function field_target_dir() {
		$opts = TNBU_Core::get_options();
		?>
		<div class="tnbu-target-dir">
			<code><?php echo esc_html( trailingslashit( WP_CONTENT_DIR ) ); ?></code>
			<?php
				// 保存されている値は既に相対パスなので、そのまま使用
				$rel = ! empty( $opts['target_dir'] ) ? ltrim( $opts['target_dir'], '/' ) : TNBU_Core::DEFAULT_DIR_SUFFIX;
			?>
			<input type="text" name="<?php echo esc_attr( TNBU_Core::OPTION_KEY ); ?>[target_dir]" value="<?php echo esc_attr( $rel ); ?>" class="regular-text code" placeholder="<?php echo esc_attr( TNBU_Core::DEFAULT_DIR_SUFFIX ); ?>" />
		</div>
		<p class="description"><?php echo esc_html( __( 'Enter a relative path under wp-content (e.g. ', 'tiny-backup' ) . TNBU_Core::DEFAULT_DIR_SUFFIX . ')' ); ?></p>
		<?php
	}

	/**
	 * 管理画面のメインページをレンダリングする
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		?>
		<div class="wrap tnbu-wrap">
			<h1><?php echo 'Tiny Backup'; ?></h1>

			<form id="tnbu-settings-form" class="tnbu-settings-form" method="post" action="options.php">
				<?php settings_fields( 'tnbu_settings_group' ); ?>
				<?php do_settings_sections( 'tnbu' ); ?>
				<?php /* ファイル選択はセクションフィールド側で描画 */ ?>
				<?php submit_button( __( 'Save Settings', 'tiny-backup' ) ); ?>
			</form>
			<form id="tnbu-reset-form" class="tnbu-reset-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tnbu_reset_settings" />
				<?php wp_nonce_field( 'tnbu_reset_settings', 'tnbu_reset_nonce' ); ?>
				<button type="submit" class="button button-secondary" onclick="return confirm('<?php echo esc_js( __( 'Reset settings to defaults? Backup files will not be deleted.', 'tiny-backup' ) ); ?>');"><?php echo esc_html( __( 'Reset settings', 'tiny-backup' ) ); ?></button>
			</form>


			<hr class="tnbu-divider" />
			
			<h2><?php echo esc_html( __( 'Backup', 'tiny-backup' ) ); ?></h2>
			<p>
				<button type="button" class="button button-primary" id="tnbu-backup-button"><?php echo esc_html( __( 'Run backup now', 'tiny-backup' ) ); ?></button>
			</p>
			<?php
				$save_dir = TNBU_Core::get_backup_dir();
			?>
			<p class="description"><?php echo esc_html( __( 'Backup destination: ', 'tiny-backup' ) ); ?><code><?php echo esc_html( $save_dir ); ?></code></p>
			<div id="tnbu-progress-wrap" class="tnbu-progress-wrap">
				<div id="tnbu-progress-message" class="tnbu-progress-message">
					<div id="tnbu-progress-spinner" class="tnbu-progress-spinner"></div>
					<span><?php echo esc_html( __( 'Preparing', 'tiny-backup' ) . '...' ); ?></span>
				</div>
			</div>



			<!-- バックアップファイル一覧 -->
			<div class="tnbu-backup-list">
				<h3><?php echo esc_html( _x( 'Backup files', 'section title', 'tiny-backup' ) ); ?></h3>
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
		$backup_dir = TNBU_Core::get_backup_dir();

		if ( ! is_dir( $backup_dir ) ) {
			echo '<p>' . esc_html( __( 'No backup files found', 'tiny-backup' ) ) . '</p>';
			return;
		}

		// ZIPファイルを検索
		$files = glob( $backup_dir . '/*.zip' );

		if ( empty( $files ) ) {
			echo '<p>' . esc_html( __( 'No backup files found', 'tiny-backup' ) ) . '</p>';
			return;
		}

		// ファイルを更新日時でソート（新しい順）- 大規模対応で安定ソート
		usort(
			$files,
			function ( $a, $b ) {
				$time_a = filemtime( $a );
				$time_b = filemtime( $b );
				if ( $time_b === $time_a ) {
					// 同じ時刻の場合はファイル名で自然順序ソート
					return strnatcasecmp( $a, $b );
				}
				return $time_b - $time_a;
			}
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Delete the selected files. Are you sure?', 'tiny-backup' ) ) . '\');" class="tnbu-backup-actions">';
		echo '<input type="hidden" name="action" value="tnbu_delete_selected_backups" />';
		wp_nonce_field( 'tnbu_delete_selected_backups', 'tnbu_delete_selected_nonce' );
		echo '<table class="wp-list-table widefat striped tnbu-backup-table">';
		echo '<thead><tr>';
		echo '<th><input type="checkbox" onclick="var c=this.checked;document.querySelectorAll(\'.tnbu-select-file\').forEach(function(el){el.checked=c;});" /></th>';
		echo '<th>' . esc_html( __( 'File name', 'tiny-backup' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Modified', 'tiny-backup' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Size', 'tiny-backup' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Download', 'tiny-backup' ) ) . '</th>';
		echo '</tr></thead>';
		echo '<tbody>';

		foreach ( $files as $file ) {
			$filename     = basename( $file );
			$filesize     = TNBU_Utilities::format_file_size( filesize( $file ) );
			$filetime     = wp_date( 'Y-m-d H:i:s', filemtime( $file ) );
			$download_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=tnbu_download_backup&file=' . rawurlencode( $filename ) ),
				'tnbu_download_backup',
				'tnbu_download_nonce'
			);
			echo '<tr>';
			echo '<td><input type="checkbox" class="tnbu-select-file" name="files[]" value="' . esc_attr( $filename ) . '" /></td>';
			echo '<td><code>' . esc_html( $filename ) . '</code></td>';
			echo '<td>' . esc_html( $filetime ) . '</td>';
			echo '<td>' . esc_html( $filesize ) . '</td>';
			echo '<td><a href="' . esc_url( $download_url ) . '" class="button button-small">' . esc_html( __( 'Download', 'tiny-backup' ) ) . '</a></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<div class="tnbu-backup-actions-buttons">';
		echo '<button type="submit" class="button button-secondary">' . esc_html( __( 'Delete selected files', 'tiny-backup' ) ) . '</button>';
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
		if ( 'tools_page_tnbu' !== $screen->id ) {
			return;
		}

		// Settings API のメッセージ出力
		settings_errors( 'tnbu_settings_messages' );

		// フラッシュメッセージ（ユーザー別）
		$flash = get_transient( 'tnbu_flash_' . get_current_user_id() );
		if ( is_array( $flash ) && ! empty( $flash['text'] ) ) {
			$cls = ( $flash['type'] ?? 'success' ) === 'success' ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr( $cls ) . ' is-dismissible"><p>' . esc_html( $flash['text'] ) . '</p></div>';
			delete_transient( 'tnbu_flash_' . get_current_user_id() );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Settings API auto-generated parameter, display only
		if ( ! empty( $_GET['settings-updated'] ) && 'true' === $_GET['settings-updated'] ) :
			?>
			<div class="notice notice-success is-dismissible" id="tnbu-settings-saved">
				<p><?php echo esc_html( __( 'Settings saved.', 'tiny-backup' ) ); ?></p>
				<button type="button" class="notice-dismiss" onclick="document.getElementById('tnbu-settings-saved').style.display='none';">
					<span class="screen-reader-text"><?php echo esc_html( __( 'Dismiss this notice', 'tiny-backup' ) ); ?></span>
				</button>
			</div>
			<?php
		endif;
	}
}
