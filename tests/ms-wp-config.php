<?php
/**
 * 検証用の一時的なマルチサイトのwp-config.php（ms-env.shがコンテナの/tmp/tnbutest-msへ置く）
 *
 * DBの接続情報はコンテナの環境変数から読む。wordpressユーザーにはDBを作る権限がないため、
 * 開発サイトと同じDBに別の接頭辞（tnbutestms_）でテーブルを作る。プラグインは開発サイトのディレクトリから読む。
 * wp core multisite-installが、下の「That's all」の行の前にマルチサイトの定数を書き足す
 */
define( 'DB_NAME', getenv( 'WORDPRESS_DB_NAME' ) ? getenv( 'WORDPRESS_DB_NAME' ) : 'wordpress' );
define( 'DB_USER', getenv( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'WORDPRESS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_PLUGIN_DIR', '/var/www/html/wp-content/plugins' );

$table_prefix = 'tnbutestms_';

/* That's all, stop editing! Happy publishing. */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
