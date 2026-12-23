<?php
/**
 * WP-CLIコマンド（wp tiny-backup db / files / list）
 *
 * 別のプロセスでコマンドを実行し、標準出力・標準エラー出力・終了コードを確かめる
 */
require_once __DIR__ . '/lib.php';

/**
 * wp tiny-backupを別のプロセスで実行する
 * 開発サイトの設定に左右されないよう、対象は検証用のフォルダーにし、Dropboxへは送らない
 *
 * @param string $args     tiny-backupの後ろの引数
 * @param array  $settings 既定から変える設定
 * @return object stdout・stderr・return_codeを持つオブジェクト
 */
function tnbu_cli( $args, array $settings = array() ) {
	$settings += array(
		'selected_items' => array( 'uploads/tnbutest-cli-a' ),
		'dropbox_use'    => false,
	);
	putenv( 'TNBU_TEST_SETTINGS=' . wp_json_encode( $settings ) );
	return WP_CLI::runcommand(
		'tiny-backup ' . $args . ' --require=' . __DIR__ . '/require-cli-settings.php',
		array(
			'return'     => 'all',
			'launch'     => true,
			'exit_error' => false,
		)
	);
}

/**
 * ZIP内の名前を並べ替えて返す
 *
 * @param string $path ZIPのパス
 * @return array
 */
function tnbu_cli_zip_names( $path ) {
	$names = array();
	$zip   = new ZipArchive();
	if ( is_file( $path ) && true === $zip->open( $path ) ) {
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$names[] = $zip->getNameIndex( $i );
		}
		$zip->close();
	}
	sort( $names );
	return $names;
}

$backup_dir = trailingslashit( TNBU_Core::get_backup_dir() );
$db         = preg_quote( DB_NAME, '/' );
$uploads    = trailingslashit( TNBU_Core::get_uploads_dir() );
$before     = glob( $backup_dir . '*.zip' );

wp_mkdir_p( $uploads . 'tnbutest-cli-a' );
wp_mkdir_p( $uploads . 'tnbutest-cli-b' );
file_put_contents( $uploads . 'tnbutest-cli-a/a.txt', 'a' );
file_put_contents( $uploads . 'tnbutest-cli-b/b.txt', 'b' );

// DB
$res  = tnbu_cli( 'db --porcelain' );
$path = trim( $res->stdout );
tnbu_check( 'db --porcelain: 終了コード0', 0 === $res->return_code, $res->stderr );
tnbu_check( 'db --porcelain: 保存先のパスだけを出す', 1 === preg_match( '/^' . preg_quote( $backup_dir, '/' ) . $db . '-\d{8}-\d{6}-db-[0-9a-f]{16}\.sql\.zip$/', $path ), $res->stdout );
tnbu_check( 'db --porcelain: ZIPができている', 1 === count( tnbu_cli_zip_names( $path ) ) );

$res = tnbu_cli( 'db' );
tnbu_check( 'db: 終了コード0でSuccessを出す', 0 === $res->return_code && false !== strpos( $res->stdout, 'Success: ' ), $res->stdout . $res->stderr );
tnbu_check( 'db: 保存したパスを出す', false !== strpos( $res->stdout, $backup_dir ), $res->stdout );

// ファイル
$res  = tnbu_cli( 'files --porcelain' );
$path = trim( $res->stdout );
tnbu_check( 'files: 終了コード0', 0 === $res->return_code, $res->stderr );
tnbu_check( 'files: 名前は手動バックアップと同じ形', 1 === preg_match( '/^' . preg_quote( $backup_dir, '/' ) . $db . '-\d{8}-\d{6}-files-[0-9a-f]{16}\.zip$/', $path ), $res->stdout );
tnbu_check( 'files: パスを省くと設定で選んだ項目を入れる', array( 'uploads/tnbutest-cli-a/a.txt' ) === tnbu_cli_zip_names( $path ), implode( ', ', tnbu_cli_zip_names( $path ) ) );

$res = tnbu_cli( 'files uploads/tnbutest-cli-b/ --porcelain' );
tnbu_check( 'files <path>: 渡した項目だけを入れる（末尾のスラッシュは無視）', array( 'uploads/tnbutest-cli-b/b.txt' ) === tnbu_cli_zip_names( trim( $res->stdout ) ), $res->stdout . $res->stderr );

$res = tnbu_cli( 'files uploads/tnbutest-cli-a uploads/tnbutest-cli-b --porcelain' );
tnbu_check( 'files <path> <path>: 複数の項目を入れる', array( 'uploads/tnbutest-cli-a/a.txt', 'uploads/tnbutest-cli-b/b.txt' ) === tnbu_cli_zip_names( trim( $res->stdout ) ), $res->stdout . $res->stderr );

// 失敗するときはZIPを作らず、終了コード1を返す
$count   = count( glob( $backup_dir . '*.zip' ) );
$invalid = array(
	'uploads/tnbutest-cli-none'                        => 'ないパス',
	'uploads/tnbutest-cli-a uploads/tnbutest-cli-none' => '一部がないパス',
	'uploads/../plugins'                               => '..を含むパス',
	'plugins'                                          => 'uploadsの外',
	'uploads-other'                                    => 'uploadsで始まる別の名前',
);
foreach ( $invalid as $args => $label ) {
	$res = tnbu_cli( "files $args --porcelain" );
	tnbu_check( "files: {$label}は終了コード1", 1 === $res->return_code && '' === $res->stdout && 1 === preg_match( '/^Error: /m', $res->stderr ), $res->stdout . $res->stderr );
}
$res = tnbu_cli( 'files --porcelain', array( 'selected_items' => array() ) );
tnbu_check( 'files: 設定で何も選んでいなければ終了コード1', 1 === $res->return_code && '' === $res->stdout && 1 === preg_match( '/^Error: /m', $res->stderr ), $res->stdout . $res->stderr );
tnbu_check( 'files: 失敗したときはZIPを作らない', count( glob( $backup_dir . '*.zip' ) ) === $count );

// Dropboxへの送信に失敗したら、ファイルは残し、終了コード1を返す（App keyが空なので、通信する前に失敗する）
$res = tnbu_cli(
	'files',
	array(
		'dropbox_use'        => true,
		'dropbox_app_key'    => '',
		'dropbox_keep_local' => false,
	)
);
tnbu_check( 'Dropboxへの送信に失敗したら終了コード1', 1 === $res->return_code && false !== strpos( $res->stderr, __( 'Dropbox App key is not set.', 'tiny-backup' ) ), $res->stdout . $res->stderr );
tnbu_check( 'Dropboxへの送信に失敗してもファイルは残る', count( glob( $backup_dir . '*.zip' ) ) === $count + 1 );

// 一覧
touch( $backup_dir . 'tnbutest-cli-old.zip', time() - DAY_IN_SECONDS * 3650 );
$res   = tnbu_cli( 'list --format=json' );
$items = json_decode( $res->stdout, true );
$names = is_array( $items ) ? wp_list_pluck( $items, 'name' ) : array();
$all   = array_map( 'basename', glob( $backup_dir . '*.zip' ) );
tnbu_check( 'list: 終了コード0', 0 === $res->return_code, $res->stderr );
tnbu_check( 'list: 保存先のZIPをすべて出す', array() === array_diff( $all, $names ) && count( $all ) === count( $names ), $res->stdout );
tnbu_check( 'list: 新しい順に並べる', 'tnbutest-cli-old.zip' === end( $names ), (string) end( $names ) );
tnbu_check( 'list: 名前・大きさ・日時を出す', is_array( $items ) && array( 'name', 'size', 'modified' ) === array_keys( $items[0] ), $res->stdout );
$res = tnbu_cli( 'list --format=count' );
tnbu_check( 'list --format=count: 件数だけを出す', (string) count( $all ) === trim( $res->stdout ), $res->stdout );

// 後始末（この検証で増えたZIPだけを消す）
foreach ( array_diff( glob( $backup_dir . '*.zip' ), $before ) as $f ) {
	unlink( $f );
}
unlink( $uploads . 'tnbutest-cli-a/a.txt' );
unlink( $uploads . 'tnbutest-cli-b/b.txt' );
rmdir( $uploads . 'tnbutest-cli-a' );
rmdir( $uploads . 'tnbutest-cli-b' );

tnbu_finish();
