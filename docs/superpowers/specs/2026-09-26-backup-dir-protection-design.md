# バックアップ保存先の保護

作成日: 2026年9月26日

## 背景

1.4.2までのTiny Backupは、バックアップを`wp-content/uploads/tiny-backup-datas/`に保存している。
このディレクトリにはWebからのアクセスを止める仕組みがなく、ファイル名を知っていれば誰でもダウンロードできる。

ローカル環境（Apache、1.4.0）で`wordpress-20260424-141907-db.sql.zip`にHEADリクエストを送ると、
`200 application/zip`が返ることを確認した。ディレクトリ一覧は403になるため、ファイル名が分からなければ取得はできない。

ところがファイル名は`{DB名}-{年月日}-{時分秒}-db.sql.zip`という形式で、ランダムな要素を含まない。
DB名は`wordpress`のような既定値であることが多く、日時は1日あたり86,400通りしかない。
自動バックアップは設定した時刻の直後に走るため、候補はさらに絞れる。

DBのダンプには、ユーザー名・メールアドレス・パスワードハッシュ・会員限定のコンテンツ・
他のプラグインが`wp_options`に保存した設定値が含まれる。漏れたときの影響は大きい。

本プラグインはwordpress.orgで公開しており（有効インストール10+）、利用者のサイトでも同じ状態にある。

## 現状

コードを確認した結果は次のとおり。

- 保存先の作成は`wp_mkdir_p()`だけで行っている（`TNBU_Core::on_activate()`と`TNBU_Utilities::ensure_directory()`）。
  `.htaccess`も`index.php`も置いていない
- ファイル名は`TNBU_Core`のテンプレート定数4種（`{db}-{date}-db`など）を
  `TNBU_Utilities::replace_template_vars()`で展開して作る
- DBバックアップの途中では、平文の`.sql`と作成中のZIP（`.sql.zip.part`）が同じ名前で保存先に置かれる。
  ファイルバックアップも`.zip.part`を経由する。さらにlibzipは`close()`の間、
  `x.zip.part.xe7yqu.part`という一時ファイルを同じディレクトリに作る（wordpress:latestイメージで実測）
- DBのダンプが失敗したとき、`perform_backup()`は`.sql`を削除せずに戻る。
  タイムアウトやメモリ不足で処理が止まったときは、どの作業ファイルも残る
- 一覧は`*.zip`しか表示しないため、残った`.sql`や`.part`は管理画面から見えず、削除もできない
- ダウンロードは必ずadmin-post経由で行っており、保存先の公開URLを組み立てる箇所はない。
  ファイル名を変えても既存の機能は壊れない
- Dropboxのトークンは`AUTH_KEY`などから作った鍵で暗号化してあり、ダンプだけでは復号できない
- 自動ファイルバックアップのローカル世代管理が動いていない。
  `TNBU_Cron::cleanup_old_backups()`のglob`*-files-auto.*.zip`は`…-files-auto.zip`に一致しない（PHPの`fnmatch()`で確認）。
  保存数を超えた古いファイルが削除されず、溜まり続ける
- プラグインの自動更新では`register_activation_hook`が走らない。既存サイトを直すには、更新後の最初のリクエストで動く移行処理が要る

## 方針

サーバーの種類によらず効く防御を土台にし、その上にサーバーごとの防御と検出を重ねる。

1. ファイル名に推測できないランダムな文字列を付ける。nginxを含むすべての環境で効く、いちばん重要な防御
2. Apache・LiteSpeedでは`.htaccess`でディレクトリ全体を閉じる。ディレクトリ一覧は`index.php`で防ぐ
3. `.htaccess`が効かない環境（nginxなど）は、管理画面での実アクセス検査で見つけて警告する
4. 公開ディレクトリの外に保存したい利用者のために、`wp-config.php`の定数で保存先を変えられるようにする
5. 既存のファイルは更新時に自動でリネームし、失敗の残骸は後片付けで削除する

## 設計

新しいクラス`TNBU_Storage`（`includes/class-tnbu-storage.php`）に、保存先の保護・移行・後片付け・公開チェックをまとめる。
既存のクラスへの変更は、呼び出しの差し替えと保存先の解決に限る。

### 1. ファイル名にランダムな文字列を付ける

テンプレート定数に`{token}`を加える。

| 定数 | 変更後 |
|---|---|
| `DEFAULT_DB_FILENAME_TEMPLATE` | `{db}-{date}-db-{token}` |
| `DEFAULT_FILES_FILENAME_TEMPLATE` | `{db}-{date}-files-{token}` |
| `DEFAULT_AUTO_DB_FILENAME_TEMPLATE` | `{db}-{date}-db-auto-{token}` |
| `DEFAULT_AUTO_FILES_FILENAME_TEMPLATE` | `{db}-{date}-files-auto-{token}` |

できるファイル名は`wordpress-20260926-120000-db-3f9a1c0b7e2d4a61.sql.zip`のようになる。

`TNBU_Utilities::generate_filename_token()`を新設し、`replace_template_vars()`が`{token}`をその戻り値に置き換える。
トークンは16桁の16進数（小文字）で、`wp_rand( 0, 15 )`を16回呼んで作る。
`wp_rand()`は`random_int()`を使う暗号論的な乱数で、エントロピーは64ビットになる。

英数字ではなく16進数を使うのは、トークンに`auto`という並びが現れないようにするためである。
英数字だと、手動バックアップのトークンがたまたま`auto`で始まったとき、
ローカルの世代管理や、Dropbox側の`db-auto`による部分一致で自動バックアップと誤認される余地が残る。

中間ファイル（`.sql`、`.part`）も同じ名前から作るため、あわせて推測できなくなる。
同じ秒に2回バックアップしたとき、先のファイルが上書きされる問題も起きなくなる。

世代管理のglobは`'/*-' . $type . '-*.zip'`（`*-db-auto-*.zip`、`*-files-auto-*.zip`）に変える。
手動バックアップの名前には`-db-auto-`や`-files-auto-`が現れないため、誤って消すことはない。
これでfiles-autoの世代管理のバグも直る。旧形式の名前は移行処理でトークン付きに変わるため、このglobで拾える。

### 2. 保存先に保護ファイルを置く

既定の保存先（`TNBU_BACKUP_DIR`を使っていないとき）に、次の3つを置く。
すでにあるファイルは上書きしない。

`.htaccess`はApache 2.2と2.4の両方で全拒否になる書き方にする。

```apache
# Tiny Backup: deny web access to backup files.
<IfModule mod_authz_core.c>
	Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
	Order deny,allow
	Deny from all
</IfModule>
```

`index.php`はディレクトリ一覧を防ぐためのもので、中身は次の2行だけにする。

```php
<?php
// Silence is golden.
```

`tnbu-access-check.txt`は公開チェック（6章）で取得を試みるファイルで、中身は目印の文字列`tiny-backup-access-check`だけにする。

書き込みは`file_put_contents()`で行う。バックアップ本体と同じく、PHPから直接ファイルを扱う。
`WP_Filesystem`はFTP方式の環境で認証情報を求めるため、WP-Cronから使えない。
phpcsの指摘は`phpcs:ignore`に理由を書いて抑える。

### 3. 保存先の準備を1か所にまとめる

`TNBU_Storage::ensure_backup_dir()`を新設する。戻り値は`true|WP_Error`。

1. `TNBU_Utilities::ensure_directory()`で保存先を作り、書き込めるか確かめる。失敗したらその`WP_Error`を返す
2. 既定の保存先なら、保護ファイルを置く（2章）
3. 作業ファイルの後片付けをする（4章）

呼び出し元は次の4か所。

- `TNBU_Database_Backup::perform_backup()`（`ensure_directory()`の呼び出しを置き換える）
- `TNBU_File_Backup::perform_files_backup_selected()`（同上）
- `TNBU_Core::on_activate()`（`wp_mkdir_p()`を置き換える）
- 管理画面の通知処理（6章）。保護ファイルを手で消されても、画面を開けば戻る

`TNBU_Cron`の`run_db_backup()`と`run_files_backup()`にある`ensure_directory()`は、
失敗をメールで知らせるための事前確認なので残す。その後に呼ぶ`perform_*()`の中で`ensure_backup_dir()`が走る。

### 4. 作業ファイルの後片付け

`TNBU_Storage`の非公開メソッドで、保存先の直下を`scandir()`で調べ、次の両方を満たすファイルを`wp_delete_file()`で削除する。

- 名前が次の正規表現に一致する（旧形式と新形式の両方を含む）

  ```
  /^.+-\d{8}-\d{6}-(?:db|files)(?:-auto)?(?:-[0-9a-f]{16})?(?:\.sql|(?:\.sql)?\.zip\.part(?:\.[A-Za-z0-9]{6}(?:\.part)?)?)$/
  ```

- 最終更新が1日（`DAY_IN_SECONDS`）より前

書き込み中のファイルは更新日時が新しく、DBダンプの`.sql`もZIPにし終えればすぐ消えるため、実行中のバックアップのファイルは対象にならない。
名前の正規表現で絞るので、`TNBU_BACKUP_DIR`で共有のディレクトリを指定された場合でも、ほかのツールのファイルは消さない。

あわせて、`TNBU_Database_Backup::perform_backup()`でダンプが失敗したときは、戻る前に`.sql`を削除する。

### 5. 既存サイトの移行

`TNBU_Storage::init()`で`init`アクションに`maybe_migrate()`を登録する。
`init`で判定するのは、管理画面を開かずWP-Cronだけで動いているサイトでも移行を走らせるためである。

`maybe_migrate()`は、オプション`tnbu_storage_version`が`TNBU_Storage::STORAGE_VERSION`（1）未満のときに次を行う。

1. 既定の保存先が存在しなければ、手順2〜4を飛ばす（旧形式のファイルは既定の保存先にしかない）
2. 保護ファイルを置く（2章）
3. 作業ファイルの後片付けをする（4章）
4. 旧形式の名前のファイルをリネームする
5. `tnbu_storage_version`を1にする。途中で失敗しても更新する。リクエストのたびに再試行させないためである

旧形式の名前は次の正規表現で見分ける。1番目のグループの後ろに`-{トークン}`を挿入する。

```
/^(.+-\d{8}-\d{6}-(?:db|files)(?:-auto)?)(\.sql\.zip|\.zip|\.sql|(?:\.sql)?\.zip\.part(?:\.[A-Za-z0-9]{6}(?:\.part)?)?)$/
```

新形式の名前はこの正規表現に一致しない。トークンにハイフンが含まれないため、`-{8桁}-{6桁}-db`の直後に拡張子が来る形にならない。

リネームには`rename()`を使う。同じディレクトリ内の名前の変更なので更新日時は変わらず、一覧の並び順も保たれる。
移動先が万一存在したときは、トークンを作り直す。

Dropbox上のコピーは旧形式の名前のまま残る。Dropboxは非公開であり、世代管理の`db-auto`・`files-auto`による部分一致も旧形式の名前に一致するため、影響はない。

### 6. 公開チェックと警告

`TNBU_Storage::get_public_access_status()`は次のいずれかを返す。

- `exposed`: チェック用ファイルをWebから取得できた
- `protected`: 取得できなかった
- `unknown`: 自サイトへのリクエストに失敗した
- `skipped`: `TNBU_BACKUP_DIR`を使っている、またはチェック用ファイルがない

判定は次のとおり。

1. `TNBU_BACKUP_DIR`を使っていれば`skipped`。独自の保存先は公開URLと対応づけられないため調べない
2. チェック用ファイルがなければ`skipped`
3. transient`tnbu_access_check`に`protected`か`unknown`が残っていれば、それを返す
4. `wp_upload_dir()['baseurl']`から`…/tiny-backup-datas/tnbu-access-check.txt`のURLを作り、
   キャッシュ回避のクエリ（`nocache=時刻`）を付けて`wp_remote_get()`で取得する。
   タイムアウトは5秒、リダイレクトは3回まで追う（`redirection => 3`）。
   http→httpsやwwwへの転送があっても実際のファイルを確かめるため。判定は本文の目印で行うので、
   ログイン画面などへの転送は誤検知しない。
   `sslverify`はWordPress本体のループバック検査と同じく`apply_filters( 'https_local_ssl_verify', false )`にする
5. 応答コードが200で、本文に目印の文字列が含まれていれば`exposed`。`WP_Error`なら`unknown`。それ以外は`protected`
6. `protected`と`unknown`はtransientに1日保存する。`exposed`は保存しない。
   サーバー側で対策すれば、次に画面を開いたときに警告が消える

本文の目印まで確かめるのは、WAFやCDNが独自のエラーページを200で返す場合に誤検知しないためである。

`TNBU_Admin_Interface::show_admin_notices()`（Tiny Backupの画面でだけ動く）で、次の順に通知を出す。

1. `TNBU_Storage::ensure_backup_dir()`を呼ぶ。`WP_Error`ならそのメッセージをエラー通知として出す
   （文言は既存の`Cannot write to backup directory: %s`）
2. `TNBU_BACKUP_DIR`が定義されているのに絶対パスでなければ、既定の保存先を使っている旨を警告として出す
3. 公開チェックが`exposed`なら、エラー通知として次の内容を出す
   - バックアップファイルがWebからダウンロードできる状態であること
   - このサーバーでは`.htaccess`による保護が効いていないこと（nginxなど）。ファイル名はランダムにしてあるが、次のどちらかで閉じてほしいこと
   - nginxの設定例（パスは`baseurl`から求める）

     ```nginx
     location ^~ /wp-content/uploads/tiny-backup-datas/ {
         deny all;
     }
     ```

   - `wp-config.php`に`define( 'TNBU_BACKUP_DIR', '/path/outside/public/folder/tiny-backup' );`を書き、公開ディレクトリの外に保存する方法

`^~`を付けるのは、`\.php$`や静的ファイル用の正規表現の`location`に横取りされないようにするためである。

`unknown`のときは何も出さない。ループバックが通らないのは環境の性質であってエラーではなく、
ローカルのDocker環境などでは常にこうなるため、警告を出すと誤報が続く。

### 7. `TNBU_BACKUP_DIR`定数

`TNBU_Core`に次のメソッドを加え、`get_backup_dir()`を書き換える。

- `get_default_backup_dir()`: これまでの`get_backup_dir()`の中身（`uploads/tiny-backup-datas`）
- `get_custom_backup_dir()`: `TNBU_BACKUP_DIR`が定義され、空でなく、`path_is_absolute()`を満たせば、末尾のスラッシュを除いた値を返す。それ以外は空文字列
- `is_custom_backup_dir()`: `get_custom_backup_dir()`が空でなければtrue
- `has_invalid_backup_dir_constant()`: `TNBU_BACKUP_DIR`が定義されて空でないのに絶対パスでなければtrue
- `get_backup_dir()`: `get_custom_backup_dir()`が空でなければそれを、空なら`get_default_backup_dir()`を返す

相対パスを受け付けないのは、リクエストの種類ごとにカレントディレクトリが変わり、保存先が定まらないためである。

独自の保存先には保護ファイルを書かない。利用者が既存のディレクトリ（たとえば`wp-content`そのものや、その親）を指定したとき、
全拒否の`.htaccess`を置くとサイト全体が表示できなくなるからである。
独自の保存先は公開ディレクトリの外を指定する前提とし、readmeでそう案内する。
ランダムなファイル名と後片付けは、独自の保存先でも同じように働く。

定数を使っていても、既定の保存先はファイルバックアップの対象から外す。
`TNBU_Utilities::should_exclude_file()`が、`get_backup_dir()`と`get_default_backup_dir()`の両方を除外するようにする。
こうしないと、`uploads`全体を選んだときに、既定の保存先に残っている古いバックアップがファイルバックアップのZIPに入る。

既定の保存先にある既存のバックアップは、定数を設定しても自動では移動しない。readmeで手動での移動を案内する。

### 8. アンインストール

`uninstall.php`で、オプション`tnbu_storage_version`とtransient`tnbu_access_check`も削除する。
バックアップファイルは従来どおり残し、それを守る`.htaccess`と`index.php`も残す。

保存先を`wp-content/tiny-backup`と書いている古いコメントを、実際の保存先に直す。

### 9. readmeと翻訳

readme.txtは次を直す。

- Descriptionの保存先の誤記（`wp-content/tiny-backup`）を`wp-content/uploads/tiny-backup-datas`に直す
- FAQ「Where are backups saved?」を書き直し、保存先・保護ファイル・ランダムなファイル名・nginxでの設定例を載せる
- FAQ「Can I change the destination directory?」を書き直し、`TNBU_BACKUP_DIR`の使い方と注意点（絶対パス、公開ディレクトリの外、保護ファイルは置かないこと、既存ファイルは移動しないこと）を載せる

Changelogは公開の作業で書く（`/wp-plugin-publish`）。

表示文字列を追加・変更したら、`languages/tiny-backup.pot`、`tiny-backup-ja.po`、`tiny-backup-ja.mo`を更新する。
readmeを変えた分は`languages/readme/tiny-backup-ja.po`も更新する。手順と訳の書き方は`/wp-translate-ja`に従う。

## エラー処理

- 保護ファイルが書けない、リネームできない、後片付けで削除できない場合は、`error_log()`に残して処理を続ける。
  既存のcronの処理と同じく`phpcs:ignore`に理由を書く。
  保護ファイルはバックアップのたびと管理画面を開くたびに再試行し、公開状態は公開チェックで分かる
- リネームに失敗した旧形式のファイルは、新しい世代管理のglobに一致しないため、自動では削除されなくなる。
  `.htaccess`が効く環境では守られ、効かない環境では公開チェックで警告が出る
- 公開チェックの`unknown`はエラーとして扱わない（6章）

## 既知の制約

- 旧バージョンのバックアップが動いている最中に移行が走ると、作業ファイルの名前が変わるため、そのバックアップは失敗する。
  プラグインの更新とバックアップの実行が重なったときだけ起きる。失敗は通常どおり画面やメールで知らされる
- 公開チェックは自サイトへのリクエストに頼る。ループバックが通らない環境では、nginxでも警告が出ない。
  その場合もファイル名はランダムなので、総当たりは事実上できない
- アップロードを外部のストレージやCDNに出していて、`baseurl`が別のホストを指す環境では、
  元のサーバーが公開していても`protected`と判定することがある
- nginxで対策するまでの間、ファイル名が漏れればファイルは取得できる。ダウンロードのURL（admin-postのクエリ）はアクセスログやブラウザの履歴に残る
- `TNBU_BACKUP_DIR`を公開ディレクトリの中に向けた場合は保護ファイルがないため、守りはランダムなファイル名だけになる
- WAFやボット対策、CDNの独自の応答が403・503・チャレンジ画面を返す環境では、実際には公開されていても`protected`と判定することがある。
  また公開チェック用ファイルは`.txt`なので、拡張子ごとに扱いを変えるサーバー設定では、バックアップのZIPと判定が食い違うことがある

## 範囲外

今回は手を付けないもの。

- readmeの「No external services」（Dropbox連携の追加後は正しくない）と「Email notifications on success and/or failure」（実際は失敗時のみ）の誤り
- 使われていない`target_dir`オプションと`TNBU_Admin_Interface::field_target_dir()`
- `TNBU_Cron::run_db_backup()`で使われていない`$base_name`
- `should_exclude_file()`の前方一致がディレクトリ境界を見ていないこと（`tiny-backup-datas2`も一致する）
- IIS向けの`web.config`、OpenLiteSpeed向けのリライトによる拒否。いずれも公開チェックの警告で拾う

## 検証

自動テストはないため、wpdocker（Apache、`http://localhost:8080`、リポジトリを直接マウント）で確かめる。
WP-CLIは`wordpress:cli`イメージを同じボリューム・ネットワークで使うか、コンテナ内で`wp-load.php`を読み込むPHPスクリプトを`www-data`で実行する。

1. 移行: 既定の保存先に旧形式の名前のダミーファイルを置く。
   最終のZIP（DB・ファイル・自動の各種）、2日前の`.sql`と`.sql.zip.part.abc123.part`、1時間前の`.sql`を用意し、
   `tnbu_storage_version`を削除してからリクエストを送る。
   保護ファイルができ、古い作業ファイルが消え、残りがトークン付きにリネームされ、更新日時が変わらず、オプションが1になることを確かめる
2. 直接アクセス: リネーム後のZIP、チェック用ファイル、ディレクトリへのリクエストがすべて403になることを確かめる
3. 手動バックアップ: DBとファイルのバックアップを実行し、トークン付きの名前になること、一覧に出ること、admin-post経由でダウンロードできることを確かめる
4. 世代管理: 保存数を2にして`TNBU_Cron::run_db_backup()`と`run_files_backup()`を3回ずつ実行し、それぞれ2つだけ残ることを確かめる（files-autoのバグの修正確認）
5. 公開チェック: `.htaccess`の中身を一時的に空にして（ファイルは残るので再作成されない）、transientを消してから`exposed`と警告の表示を確かめる。
   中身を戻し、transientを消して`protected`になることを確かめる。
   コンテナ内から`localhost:8080`には届かないため、検証用のスクリプトで`http_api_curl`にフックし、接続先を`127.0.0.1:80`へ差し替える
6. 定数: 検証用のスクリプトで`TNBU_BACKUP_DIR`を定義してからWordPressを読み込み、
   独自の保存先に保存されること、保護ファイルが置かれないこと、既定の保存先がファイルバックアップから外れること、
   公開チェックが`skipped`になることを確かめる。相対パスを定義したときに既定の保存先が使われ、警告が出ることも確かめる
7. 静的検査: 変更したPHPに`php -l`をかけ、`.phpcs.xml.dist`でphpcsを通す

## 公開時の作業

`/wp-plugin-publish`で行う。ここでは内容の目安だけ書いておく。

- バージョンは1.5.0を想定する（定数と警告という機能追加を含むため）
- Changelogには、セキュリティ修正であること、既存のバックアップが自動でリネームされること、files-autoの世代管理の修正、定数と警告の追加を書く
- Upgrade Noticeで、すぐに更新するよう促す
- 脆弱性データベース（WPScan、Patchstackなど）への届け出や、利用者への告知をするかは別途決める
