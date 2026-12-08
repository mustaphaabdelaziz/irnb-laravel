# Put ASIREM online on Hostinger (Premium web hosting)

This guide moves a club from the desktop app to a website on Hostinger, with a
MySQL database. The desktop app keeps working on its own: the two are not
synchronised. The website starts from a copy of the desktop data.

You need:

- the Hostinger Premium plan, with a domain connected to it
- the desktop app, on the computer with the club's real data
- the website package `asirem-web-<version>.zip` (prepared on the PC, see step 4)
- about one hour the first time

> **Your desktop data stays safe.** Nothing in this guide changes the desktop
> app or its data. The website only ever reads a *copy* (a backup zip).

---

## 1. Make the backup zip on the desktop

1. Open the desktop app → **Backups** → **Create backup**.
2. Copy the new `…-backup-….zip` to a USB stick **and** to Google Drive.

This zip holds the whole database, every photo and every document. Keep it
private: it contains the players' personal data.

## 2. Prepare PHP in hPanel

hPanel → **Websites** → your site → **Manage**, then:

1. **Advanced → PHP Configuration → PHP version**: choose **8.3** (or newer).
2. Same page → **PHP extensions**: make sure these are ticked:
   `pdo_mysql`, `pdo_sqlite`, `sqlite3`, `zip`, `mbstring`, `gd`, `intl`,
   `fileinfo`, `openssl`, `dom`, `zlib`.
3. Same page → **PHP options**: set
   - `upload_max_filesize` and `post_max_size`: the biggest allowed (256M if offered)
   - `max_execution_time`: 300
   - `memory_limit`: 512M (or the biggest allowed)

## 3. Create the MySQL database

hPanel → **Databases → Management**:

1. Create a database and a user. Hostinger adds a prefix, for example
   `u123456789_asirem` / `u123456789_admin`.
2. Choose a strong password and **write down all three** (database, user, password).

## 4. Upload the website files

1. hPanel → **Files → File Manager** → open `domains/<your-domain>/public_html`.
2. Delete what is inside (Hostinger's default page), unless it is a site you still use.
3. Upload `asirem-web-<version>.zip` there and **Extract** it.
   You now have `public_html/app`, `public_html/public`, `public_html/vendor`… and
   a file `public_html/.htaccess`.

That `.htaccess` sends every visitor to the `public` folder, so `.env`, the
database settings and the code can never be downloaded.

## 5. Write the `.env` settings file

In File Manager, in `public_html`, copy `.env.hostinger.example` to `.env`, open it and fill in:

```
APP_NAME=ASIREM
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=u123456789_asirem
DB_USERNAME=u123456789_admin
DB_PASSWORD=the-password-from-step-3
```

`APP_DEBUG=false` matters: debug pages show private data to anyone.

## 6. Run the setup commands (SSH)

hPanel → **Advanced → SSH Access**: turn SSH on and note the command shown
(like `ssh -p 65002 u123456789@1.2.3.4`). On Windows, open **PowerShell** and paste it.

```bash
cd ~/domains/your-domain.com/public_html
php -v                          # must say 8.3 or newer
php artisan key:generate
php artisan asirem:server-check # every line must be ✓
```

If `php -v` shows an older version than hPanel, tell Claude: SSH sometimes uses
a different PHP than the website.

## 7. Import the club's data

1. Upload the backup zip from step 1 to `public_html/storage/app/import/`
   with File Manager (create the `import` folder if needed).
2. Over SSH:

```bash
php artisan asirem:import-backup storage/app/import/THE-BACKUP-NAME.zip
```

It checks the backup, creates the tables, copies every row, compares the
number of rows in every table, and puts the photos in place. The last line
must say **"every count checked"**.

If it stops, nothing is half-done: read the message (it names the table and
row) and send it to Claude.

3. **Delete the zip** from `storage/app/import` afterwards.
4. Make the site fast:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## 8. Check the website

Open `https://your-domain.com` and log in with the **same username and password
as on the desktop**. Compare with the desktop app:

- number of players, and a few players' photos
- the finance totals for this season
- one attendance month and one PDF (a receipt or a member card)

## 9. Turn on SSL and backups

- hPanel → **Security → SSL**: install the free SSL (the site must open with `https://`).
- hPanel → **Files → Backups**: Hostinger keeps automatic copies. The website's own
  **Backups** page also makes zips you can download and open in the desktop app.

---

## Import again later (replace the website's data)

Do this only if you want the website to become a fresh copy of the desktop again.
**Everything typed on the website since the last import is replaced.**

```bash
php artisan asirem:import-backup storage/app/import/NEW-BACKUP.zip --fresh
```

A backup of the website's current data is saved first in `storage/app/backups/`
(the command prints its name). If the import fails, the old data is put back
by itself.

## Update the website to a new version

1. Make a backup first: website → **Backups → Create backup** → download it.
2. Upload the new `asirem-web-<version>.zip` to `public_html` and extract it over
   the old files (your `.env` and `storage` folder are kept).
3. Over SSH: `php artisan migrate --force` then the three `cache` commands of step 7.
