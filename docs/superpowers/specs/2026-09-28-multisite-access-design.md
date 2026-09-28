# マルチサイトでのバックアップの権限とDBダンプの範囲

作成日: 2026年9月28日

## 背景

Tiny Backupの権限チェックは`manage_options`だけで行っている。マルチサイトではサブサイトの管理者もこの権限を持つ。
プラグインがそのサイトで有効（ネットワーク有効化を含む）なら、サブサイトの管理者は「ツール > Tiny Backup」から
DBバックアップを作ってダウンロードできる。

DBのダンプ（`TNBU_Database_Backup::dump_database_with_php()`）は、`SHOW TABLES`で得た全テーブルを書き出す。
マルチサイトでは、他サイトの`wp_N_*`と、ネットワークで共有する`wp_users` / `wp_usermeta`
（全ユーザーのメールアドレスとパスワードハッシュ）が入る。同じDBにあるWordPress以外のテーブルも入る。
つまりサブサイトの管理者が、ネットワーク全体のデータと、同じDBに同居するデータを持ち出せる。

`tiny-backup.php`に`Network:`ヘッダーはなく、readmeもマルチサイト対応をうたっていない。

## 現状

コードを確認した結果は次のとおり。

### 権限チェックの箇所

いずれも`current_user_can( 'manage_options' )`か、この権限を求めるメニュー登録である。

- `TNBU_Admin_Interface`の`add_menu()`（`add_management_page()`）と`render_page()`
- `TNBU_Ajax_Handler`のAJAXの3本（`ajax_start_backup()`・`ajax_progress()`・`ajax_list_wpcontent()`）
- `TNBU_Ajax_Handler`のadmin-postの2本（`handle_download_backup()`・`handle_delete_selected_backups()`）
- `TNBU_Dropbox`の5本（`handle_connect()`・`maybe_handle_callback()`・`handle_disconnect()`・`handle_download()`・`handle_delete_selected()`）
- 設定の保存はoptions.php経由で、コアが既定の`manage_options`で確かめる

### 権限チェックを直すだけでは塞がらない経路

1. 自動バックアップ（WP-Cron）。設定はサイトごとのオプション（`tnbu_settings`）にあり、予定もサイトごとに登録される。
   修正前にサブサイトの管理者が自動DBバックアップを設定していると、修正後もそのサイトのWP-Cronでダンプが作られ続ける
2. Dropbox。トークン（`tnbu_dropbox_tokens`）もサイトごとのオプションにある。修正前にサイトの管理者がつないだDropboxへ、
   自動バックアップが送られ続ける。メインサイトの、スーパー管理者でない管理者がつないでいた場合は、
   ネットワーク全体のDBがその人のDropboxへ送られる
3. `TNBU_BACKUP_DIR`。定数なので全サイトで保存先を共有する。サブサイトの画面の一覧に、
   メインサイトや他サイトのバックアップも並び、ダウンロードできる

### その他

- ダンプの中身は、どのサイトで作っても同じになる。`SHOW TABLES`はサイトを区別しない
- ダンプはテーブルごとに`DROP TABLE IF EXISTS`を含む。同じDBに同居する別のWordPressのテーブルまで入ると、
  このバックアップを復元したときに、それらを古い内容で上書きしてしまう
- 3faa050で、ファイルバックアップの対象はアップロード先（`wp_get_upload_dir()`のbasedir）を基準にするようになった。
  サブサイトでは`uploads/sites/N`が対象になる

## 方針

ユーザーと決めた内容は次のとおり。

1. マルチサイトでは、Tiny Backupのすべての機能をスーパー管理者（`manage_network_options`）だけに許す。
   単一サイトは今までどおり`manage_options`
2. マルチサイトのDBバックアップ（手動・自動）は、メインネットワークのメインサイトでだけ実行する。
   ダンプの中身はどのサイトで作っても同じなので、使える機能は減らない
3. DBのダンプは、テーブル接頭辞（`$wpdb->base_prefix`）で始まるテーブルだけを対象にする。単一サイトにも適用する
4. マルチサイトでは、更新後に1回だけ、全サイトのDropbox接続を解除する
5. readmeのFAQに2項目を足す。Changelogはリリース時（`/wp-plugin-publish`）に書く

1と2で、経路1（自動バックアップ）はサブサイトでダンプを作らなくなり、経路3（`TNBU_BACKUP_DIR`）は
一覧もダウンロードもスーパー管理者だけになる。経路2（Dropbox）は4で閉じる。
修正後にDropboxへ接続できるのはスーパー管理者だけなので、1回解除すれば以後は安全になる。

### 採らなかった案

- メインサイトだけで動かす。いちばん単純だが、サブサイトのファイルバックアップ（3faa050の`uploads/sites/N`対応）が使えなくなる
- ファイルは各サイトの管理者、DBはスーパー管理者に分ける。`TNBU_BACKUP_DIR`の共有を解くため、
  サイトごとの保存先の分割と、一覧・ダウンロードの絞り込みが要る
- DBを自サイトのテーブルに絞る。`wp_users`を含められないので単体では復元できない。
  メインサイトは接頭辞が共有テーブルと同じで、自サイトの分だけを切り出せない
- Dropboxの接続者を記録し、スーパー管理者がつないだ接続にだけ送る。修正前の接続には記録がないので
  結局つなぎ直しが要り、コードと文言が増える

## 設計

### 1. 権限を1つの関数にまとめる

`TNBU_Core::get_capability()`を新設する。

```php
public static function get_capability() {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}
```

`manage_network_options`はどのロールにも入っておらず、マルチサイトではスーパー管理者だけが持つ。
`is_super_admin()`で直接判定せず、コアのネットワーク設定の画面と同じく権限で確かめる。

「権限チェックの箇所」に挙げた箇所は、すべてこの関数に置き換える。あわせて次の3か所を変える。

- 設定の保存: `option_page_capability_tnbu_settings_group`フィルターで`get_capability()`を返す。
  画面を開けない人がoptions.phpへ直接送っても保存させない
- プラグイン一覧の「設定」リンク（`add_plugin_action_links()`）: 権限がなければ付けない。
  押しても開けないページへのリンクを出さない
- AJAXの権限エラーの文言（`TNBU_Ajax_Handler::forbidden_message()`）: マルチサイトでは、
  スーパー管理者としてログインするよう案内する。今の「管理者としてログインして」では、
  サブサイトの管理者が次に何をすればいいか分からない

### 2. マルチサイトのDBバックアップはメインサイトだけで実行する

`TNBU_Core::is_db_backup_available()`を新設する。

```php
public static function is_db_backup_available() {
	return ! is_multisite() || is_main_site( null, get_main_network_id() );
}
```

複数ネットワークの構成でも、DBは全ネットワークで1つである。スーパー管理者はネットワークごとに決まるので、
メインネットワークのメインサイトに限れば、DBバックアップを取れるのはメインネットワークのスーパー管理者だけになる。

この関数がfalseを返すサイト（サブサイト）では、次のようにする。

- 画面: 「データベースのバックアップ」のボタンと、自動バックアップの「データベース」の行を出さない。
  代わりに、理由とメインサイトで実行することを1文で示す（自動バックアップの説明の中と、ボタンの下の2か所）
- AJAX（`ajax_start_backup()`）: `backup_type`が`db`なら、同じ文言でエラーを返す。古い画面や直接の送信に備える
- 自動バックアップ: `TNBU_Cron::maybe_reschedule()`はDBのスケジュールを空として同期する。
  既存の予定は消え、新しい予定は登録しない。`TNBU_Cron::run_db_backup()`は何もせず、
  `wp_clear_scheduled_hook()`で予定を消して、その旨をログに1行残す。WP-Cronは繰り返しの予定を、
  フックを呼ぶ前に次回へ登録し直すので、フックの中で消せば次回も走らない。
  管理画面を開かないサイトでも、修正前の予定はこれで止まる
- 設定の保存: 「データベース」の行を出さないので、保存すると`auto_backup_db_schedule`は空になる（`sanitize_settings()`の既定）

ファイルバックアップは今までどおり各サイトで使える（使えるのはスーパー管理者だけ）。

### 3. ダンプの対象を接頭辞のテーブルに絞る

`dump_database_with_php()`のテーブル一覧の取得を次のように変える。

```php
$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) );
```

単一サイトでは`base_prefix`は`prefix`と同じ値になる。マルチサイトでは全サイトのテーブル（`wp_N_*`）と共有テーブルが対象になる。
DBバックアップはメインサイトでしか走らないので、ネットワーク全体を1つのダンプにする。

PHPの`strpos()`で絞らず`LIKE`を使うのは、`lower_case_table_names`で大文字と小文字を区別しないサーバーでも、
MySQL自身の比較に合わせるためである。

既知の限界: 別のサイトの接頭辞がこちらの接頭辞で始まる場合（`wp_`と`wp_shop_`など）、そのテーブルも含まれる。
接頭辞だけでは区別できないので、readmeのFAQで触れる。

### 4. マルチサイトではDropbox接続を1回だけ解除する

`TNBU_Dropbox::maybe_reset_for_multisite()`を新設し、`init`で呼ぶ。

- 単一サイトでは何もしない
- マルチサイトで、オプション`tnbu_dropbox_ms_reset`がなければ、`tnbu_dropbox_tokens`を削除し、`tnbu_dropbox_ms_reset`を保存する
- トークンがあったときだけ、解除したことをログに1行残す
- App keyや保存先のフォルダー名など、`tnbu_settings`の設定は残す。スーパー管理者は「Dropboxに接続」を押し直せば戻れる

WP-Cronのリクエストでも`init`はイベントより先に走るので、修正前の接続へ送られる前に解除できる。
管理画面を開かないサイトでも、更新後の最初のリクエストで解除される。

`uninstall.php`は`tnbu_dropbox_ms_reset`も削除する。

### 5. 文言と翻訳

追加する文言は次の2つ。

- サブサイトでの説明とAJAXのエラー:
  `Database backups include every site in the network, so they can be run only on the main site.`
- マルチサイト用の権限エラー（単一サイトは今の文言のまま）:
  `You do not have permission to manage backups. Log in as a super admin and try again.`

どちらもPHPの文言で、JSの文字列は変わらない。`/wp-translate-ja`で`languages/`の.pot / .po / .moを追従させる。

### 6. readme

FAQに次の2項目を足し、`languages/readme/tiny-backup-ja.po`の訳も`/wp-translate-ja`で追従させる。

- Does Tiny Backup work on WordPress Multisite?: スーパー管理者だけが使えること。DBバックアップはネットワーク全体を含むため、
  メインサイトでだけ実行すること。ファイルバックアップはそのサイトのアップロード先が対象になること
- Which database tables are backed up?: テーブル接頭辞で始まるテーブルだけであること。
  同じDBにある別のサイトやアプリのテーブルは含まないこと。接頭辞が前方一致する場合の限界

Changelogはリリース時に書く。そのときに載せる要点は次のとおり。

- Security: マルチサイトで、サブサイトの管理者がネットワーク全体のDBのバックアップを取得できた。
  マルチサイトではスーパー管理者だけが使えるようにし、DBバックアップはメインサイトでだけ実行する
- マルチサイトでは、更新時にDropbox接続を1回解除するので、つなぎ直しが要る（Upgrade Noticeにも書く）
- DBのバックアップは、テーブル接頭辞で始まるテーブルだけを含むようになった

## テスト

`tests/verify.sh`（wpdocker上で実行）に検証を足す。

### 単一サイト（既存の環境）

- 接頭辞のないテーブル（`tnbutest_other`）を作ってDBバックアップを取り、ダンプに含まれないことと、
  接頭辞の付いた`options`テーブルは含まれることを確かめる。終わったらテーブルとバックアップを消す
- `get_capability()`が`manage_options`を返し、`is_db_backup_available()`がtrueを返すこと
- `maybe_reset_for_multisite()`がトークンを消さないこと。開発サイトのDropbox接続を壊さないよう、
  オプションの元の値を退避してから試し、最後に戻す

### マルチサイト（一時的な環境）

wpdockerのコンテナ内に一時的なマルチサイトを作り、検証が終わったら消す。

- WordPressのコア（`wp-admin`・`wp-includes`・直下のPHPファイル）を`/tmp/tnbutest-ms`にコピーする
- `wp-config.php`は、DBの接続情報をコンテナの環境変数から読み、接頭辞を`tnbutestms_`、
  `WP_PLUGIN_DIR`を開発サイトのプラグインディレクトリにする。`wordpress`ユーザーにはDBを作る権限がないため、
  開発サイトと同じDB（`wordpress`）に別の接頭辞で作る
- `wp core multisite-install`でサブディレクトリ型のネットワークを作る。サブサイトを1つと、
  サブサイトの管理者、メインサイトのスーパー管理者でない管理者を作り、プラグインをネットワーク有効化する
- 最初と最後に、`tnbutestms_`で始まるテーブルと`/tmp/tnbutest-ms`を削除する。前回の検証が途中で止まった残りもこれで消える。
  テーブルの削除は接頭辞を固定した検証ケースで行い、開発サイト（`iim_`）のテーブルには触れない

検証ケースは次のとおり。

- 権限とメニュー: スーパー管理者は、メインサイトでもサブサイトでも`get_capability()`を満たし、メニューが登録される。
  サブサイトの管理者とメインサイトの管理者は満たさず、メニューも登録されない
- 入口: サブサイトの管理者とメインサイトの管理者は、有効なnonceを付けても、AJAXの3本・admin-postの2本・Dropboxの5本のどれでも拒否される
  （AJAXは権限エラーの文言、ほかは`wp_die()`）。Dropboxのコールバックは外部へのリクエストを送らない。
  AJAXは403で返すが、WP-CLIの中ではヘッダーが送信済みでステータスコードを確かめられないため、応答の本文で確かめる。
  ハンドラーが途中でexitした（リダイレクトやダウンロードまで進んだ）ときは、検証を失敗にする
- 設定の保存と「設定」リンク: `option_page_capability_tnbu_settings_group`が`manage_network_options`を返す。
  「設定」リンクはスーパー管理者にだけ付く
- DB（メインサイト）: スーパー管理者のDBバックアップが成功し、ダンプに`tnbutestms_users`と`tnbutestms_2_posts`が入る。
  ダンプのテーブルはすべて`tnbutestms_`で始まり、同じDBにある開発サイトのテーブルは入らない
- DB（サブサイト）: スーパー管理者でもAJAXのDBバックアップは説明の文言で拒否される。ファイルバックアップは成功する
- 自動バックアップ（サブサイト）: DBのスケジュールを設定しても、`maybe_reschedule()`はDBの予定を登録しない。
  修正前の予定が残っていても、`run_db_backup()`はダンプを作らずに予定を消す
- Dropbox: トークンのあるサイトで`maybe_reset_for_multisite()`を呼ぶと、トークンが消えて`tnbu_dropbox_ms_reset`が保存される。
  つなぎ直した後にもう一度呼んでも、トークンは消えない

## 対象外

- すでに持ち出されたダンプへの対処。パスワードの変更などの呼びかけは、リリース時のChangelogとUpgrade Noticeで扱う
- メインネットワーク以外のネットワークでは、スーパー管理者でもDBバックアップを取れない（そのネットワークのメインサイトでも出さない）
- `uninstall.php`がサブサイトのオプションを消さない既存の制限
- 1.2.0以前に保存された`uploads`以外の項目（`plugins`など）のファイルバックアップ。
  マルチサイトではスーパー管理者しか設定できなくなるので、権限の問題としてはこの変更で閉じる
