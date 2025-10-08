<?php
/**
 * プログレス管理クラス
 * 
 * @package Simple_Backup_for_WP
 */

if (!defined('ABSPATH')) {
	exit;
}

class Simple_Backup_for_WP_Progress_Manager {
	
	/**
	 * プログレス状態を設定する
	 */
	public static function set_progress($percent, $message, $done = false, $mbps = null) {
		$payload = [
			'percent' => max(0, min(100, (int) $percent)),
			'message' => (string) $message,
			'done' => (bool) $done,
			'speed' => $mbps === null ? null : (float) $mbps,
		];
		set_transient('sbwp_progress_' . get_current_user_id(), $payload, 300);
	}

	/**
	 * プログレス状態を取得する
	 */
	public static function get_progress() {
		$payload = get_transient('sbwp_progress_' . get_current_user_id());
		if (!is_array($payload)) {
			$payload = ['percent' => 0, 'message' => '待機中', 'done' => false, 'speed' => null];
		}
		return $payload;
	}

	/**
	 * プログレス状態をクリアする
	 */
	public static function clear_progress() {
		delete_transient('sbwp_progress_' . get_current_user_id());
	}
}
