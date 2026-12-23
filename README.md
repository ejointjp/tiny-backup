# Tiny Backup

![Tiny Backup](.wordpress-org/banner-1544x500.png)

A small backup plugin for WordPress. It saves your database and uploads folder as ZIP files, either with one click or on a schedule.

It only creates backups. It does not restore them, so you import the SQL file and copy the uploads back yourself.

[WordPress.org plugin page](https://wordpress.org/plugins/tiny-backup/) | [Support forum](https://wordpress.org/support/plugin/tiny-backup/) | [日本語](#日本語)

## Features

- Backs up the database (an SQL file in a ZIP) and the uploads folder separately. You can choose subfolders of uploads.
- Runs on separate daily, weekly, or monthly schedules for the database and files, and deletes old backups beyond the number you set.
- Can email the site administrator when a scheduled backup fails.
- Sends backups to your own Dropbox account if you turn it on. Otherwise, everything stays on your server.
- Creates and lists backups from the command line with WP-CLI.

## How backups are protected

A database backup contains email addresses and password hashes, so it must not be reachable from the web.

- Backups are stored in `wp-content/uploads/tiny-backup-datas/` with an `.htaccess` file that denies access.
- Every file name includes a random string.
- The settings page warns you if the folder can be read from the web, for example on nginx, and shows a configuration to block it.
- You can move backups outside the public folder by defining `TNBU_BACKUP_DIR` in `wp-config.php`.
- On multisite, only super admins can use the plugin.

## Requirements

- WordPress 6.0 or later
- PHP 7.4 or later

## Installation

In your WordPress admin, go to **Plugins > Add New** and search for "Tiny Backup". After activating it, open **Tools > Tiny Backup**.

## WP-CLI

```bash
wp tiny-backup db
wp tiny-backup files
wp tiny-backup list
```

Run `wp help tiny-backup` for the options.

## Development

The built files are not in this repository. To run the plugin from source, you need Node.js 24 and [pnpm](https://pnpm.io/) 12. Clone the repository into `wp-content/plugins/`, then build it:

```bash
git clone https://github.com/ejointjp/tiny-backup.git
cd tiny-backup
pnpm install
pnpm build
```

- `pnpm start` rebuilds when a file changes.
- `pnpm lint:all` checks the JavaScript and CSS.
- `phpcs` checks the PHP. It needs the [WordPress Coding Standards](https://github.com/WordPress/WordPress-Coding-Standards).
- `tests/verify.sh` runs the plugin in WordPress and checks the results. It is written for the author's Docker setup, which the comments at the top describe.

## Support

Please use the [support forum](https://wordpress.org/support/plugin/tiny-backup/) for questions, bug reports, and feature requests.

## License

[GPL-2.0-or-later](LICENSE)

## 日本語

WordPressのデータベースとuploadsフォルダーを、ZIPファイルに保存するプラグインです。手動でも、毎日、毎週、毎月の予定でも実行できます。

復元の機能はありません。戻すときは、SQLファイルの取り込みとuploadsのコピーを自分で行います。

管理画面の「プラグイン」の新規追加で「Tiny Backup」を検索すると、インストールできます。有効化したら「ツール」の「Tiny Backup」を開いてください。画面は日本語で使えます。

質問や不具合の報告は、[サポートフォーラム](https://wordpress.org/support/plugin/tiny-backup/)に書いてください。
