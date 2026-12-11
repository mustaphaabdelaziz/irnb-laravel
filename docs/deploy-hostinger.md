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

1. Create a database and a user for this club. Hostinger adds a prefix, for example
   `u123456789_irnb` / `u123456789_irnb`.
2. Choose a strong password and **write down all three** (database, user, password).

## 4. Create the club's subdomain and upload the website files

Each club gets its own address under the main domain, for example
`irnb.asiremsport.com`. The main domain stays free for other apps or a home page.

1. hPanel → **Domains → Subdomains**: type `irnb`, leave the folder as proposed,
   and **Create**. hPanel shows the folder, normally
   `domains/asiremsport.com/public_html/irnb`. In this guide it is called
   **the club folder**.
2. hPanel → **Files → File Manager** → open the club folder. Delete what is inside, if anything.
3. Upload `asirem-web-<version>.zip` there and **Extract** it.
   You now have `irnb/app`, `irnb/public`, `irnb/vendor`… and a file `irnb/.htaccess`.

That `.htaccess` sends every visitor to the `public` folder, so `.env`, the
database settings and the code can never be downloaded, neither from
`irnb.asiremsport.com` nor from `asiremsport.com/irnb`.

A new subdomain can take from a few minutes to a few hours before it opens.

## 5. Write the `.env` settings file

In File Manager, in the club folder, copy `.env.hostinger.example` to `.env`, open it and fill in:

```
APP_NAME=ASIREM
APP_ENV=production
APP_DEBUG=false
APP_URL=https://irnb.asiremsport.com

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=u123456789_irnb
DB_USERNAME=u123456789_irnb
DB_PASSWORD=the-password-from-step-3

SESSION_COOKIE=irnb_session
```

`APP_DEBUG=false` matters: debug pages show private data to anyone.

## 6. Run the setup commands (SSH)

hPanel → **Advanced → SSH Access**: turn SSH on and note the command shown
(like `ssh -p 65002 u123456789@1.2.3.4`). On Windows, open **PowerShell** and paste it.

```bash
cd ~/domains/asiremsport.com/public_html/irnb
php -v                          # must say 8.3 or newer
php artisan key:generate
php artisan asirem:server-check # every line must be ✓
```

If `php -v` shows an older version than hPanel, tell Claude: SSH sometimes uses
a different PHP than the website.

## 7. Import the club's data

1. Upload the backup zip from step 1 to `storage/app/import/` in the club folder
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

Open `https://irnb.asiremsport.com` and log in with the **same username and password
as on the desktop**. Compare with the desktop app:

- number of players, and a few players' photos
- the finance totals for this season
- one attendance month and one PDF (a receipt or a member card)

## 9. Turn on SSL and backups

- hPanel → **Security → SSL**: check that `irnb.asiremsport.com` has the free SSL,
  and install it if not (the site must open with `https://`).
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

On the PC: commit the change, then build the package. It is made from the last
commit, so uncommitted changes are not in it:

```bash
php deploy/hostinger/package.php D:/ASIREM-web
```

On the server:

1. Upload the new `asirem-web-<version>-<commit>.zip` to the club folder with File
   Manager, but **don't extract it there**: SSH does it in step 3.
2. Over SSH, back up and close the site for a moment:

```bash
cd ~/domains/asiremsport.com/public_html/irnb
mkdir -p ~/backups
U=$(grep '^DB_USERNAME=' .env | cut -d= -f2-); D=$(grep '^DB_DATABASE=' .env | cut -d= -f2-)
mysqldump -u "$U" -p --no-tablespaces "$D" > ~/backups/irnb-$(date +%F-%H%M).sql
tar czf ~/backups/irnb-files-$(date +%F-%H%M).tgz storage/app .env
php artisan down
```

3. Put the new code in place and bring the site back:

```bash
unzip -o -q asirem-web-*.zip && rm asirem-web-*.zip
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

`unzip -o` overwrites the code in place. The package holds no `.env` and no data,
so the settings, photos and documents stay. `~/backups` is outside `public_html`,
so nobody can download it. Delete old backups there once the site works.

If something goes wrong, `php artisan up` reopens the site, and the `.sql` file
can be loaded back in hPanel → **Databases → phpMyAdmin → Import**.

With several clubs, do steps 2 and 3 in each club folder (each with its own database).

## The installable app

Phones and computers can install the website as an app icon (the install link
is in the account menu and in Settings). It needs no extra setup, but:

- The site must be at the **root** of a domain or subdomain (for example
  `irnb.asiremsport.com`), because the app files are `/sw.js`, `/offline.html`
  and `/build/assets/`. A site in a sub-folder (`example.com/club`) will not work.
- After an update, installed apps get the new version the next time they open
  online. Nobody has to reinstall.
- The app only keeps the page scripts and styles, and an "offline" page. Club
  data is never stored on the phone.

To switch the offline helper off, replace `public/sw.js` with the version below
and redeploy. Each phone removes the helper the next time it opens online.

```js
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const key of await caches.keys()) await caches.delete(key);
        await self.registration.unregister();
        for (const client of await self.clients.matchAll({ type: 'window' })) client.navigate(client.url);
    })());
});
```

## Automatic updates from GitHub

Once this is set up, a new version goes online by itself when you push a
version tag, or when you click a button in GitHub. A push to `main` alone never
changes the website.

GitHub runs `.github/workflows/deploy-hostinger.yml`:

1. the test suite;
2. builds the package;
3. in each club folder (`deploy/hostinger/remote-deploy.sh`):
   - closes the site and backs up the database and `.env`;
   - swaps the code (`storage/` and `.env` stay);
   - migrates, rebuilds the caches, reopens the site and checks that `/login` loads.

**If any step fails, the previous code, database and `.env` are put back by
themselves** and the run turns red. The clubs after a failed one are not updated.

Backups of each deploy: `~/backups/deploys/<club>/<date>/` (the last 3 are kept).

### One-time setup

1. **A key for GitHub.** On the PC, in PowerShell (press Enter twice when asked
   for a passphrase):

   ```powershell
   ssh-keygen -t ed25519 -C asirem-deploy -f $HOME\.ssh\asirem-deploy
   Get-Content $HOME\.ssh\asirem-deploy.pub
   ```

2. **Give it to Hostinger.** hPanel → **Advanced → SSH Access → SSH keys → Add SSH key**:
   paste the line that `Get-Content` printed (it starts with `ssh-ed25519`).
   Test it from the PC. It must print the PHP version without asking a password.
   The IP and port are shown on the same hPanel page.

   ```powershell
   ssh -i $HOME\.ssh\asirem-deploy -p 65002 u741312568@THE-IP "php -v"
   ```

3. **Give the secrets to GitHub.** github.com → the repository → **Settings →
   Secrets and variables → Actions**.
   - Under **Secrets**, add:

     | Name | Value |
     |------|-------|
     | `HOSTINGER_SSH_KEY` | the whole content of `$HOME\.ssh\asirem-deploy` (no `.pub`), `-----BEGIN` and `-----END` lines included (`Get-Content $HOME\.ssh\asirem-deploy -Raw`) |
     | `HOSTINGER_HOST` | the IP from hPanel → SSH Access |
     | `HOSTINGER_PORT` | `65002` (or the port hPanel shows) |
     | `HOSTINGER_USER` | `u741312568` |

   - Under **Variables**, add `HOSTINGER_CLUBS` = `irnb`. With more clubs,
     list them separated by spaces: `irnb club2`.

4. **Optional: approve each deploy.** **Settings → Environments → production →
   Required reviewers** → add yourself. Each deploy then waits for your click.

### Put a new version online

- **With a tag**, on the PC, after committing and pushing `main`:

  ```bash
  git tag v3.16.0
  git push origin v3.16.0
  ```

  The number after `v` becomes the version shown in the app.
- **With the button**: github.com → **Actions → Deploy to Hostinger → Run workflow**.
  It deploys the branch chosen in the form (normally `main`). The form can update
  only some clubs, and can skip the tests for an urgent fix.

Follow the run in the **Actions** tab. A red run has already put the previous
version back. Open the failed step and send its last lines to Claude.

## Add another club

Each club is a separate copy of the app. It has its own subdomain, folder,
database and `.env`, so one club never sees another's data.

1. Step 2 is already done: PHP settings are shared by every subdomain of `asiremsport.com`.
2. Step 3: create a **new** database and user, for example `u123456789_club2`.
   Never reuse another club's database.
3. Step 4: create the subdomain (for example `club2`) and extract the same package in its folder.
4. Step 5: in its `.env`, use its own `APP_URL`, its own database lines, and its
   own `SESSION_COOKIE` (for example `club2_session`).
5. Steps 6 to 9 in its folder: `key:generate` gives it its own key, then import
   that club's backup.
6. Add its folder name to the `HOSTINGER_CLUBS` variable in GitHub, so that
   automatic updates reach it too.

Each copy uses about 14,000 files. Hostinger counts files ("inodes") per plan:
hPanel → **Websites → Dashboard → Resources Usage** shows how many are left.

## Email and two-step sign-in

Two-step sign-in sends codes by email, so the website must be able to send
mail first. Do these steps in order; never turn the switch on before step 3
works, or nobody (you included) can sign in from a new device.

1. **Create the mailbox.** hPanel → Emails → create `no-reply@asiremsport.com`
   with a strong password.
2. **Fill `.env`** on the server (File Manager or SSH):

   ```
   MAIL_MAILER=smtp
   MAIL_SCHEME=smtps
   MAIL_HOST=smtp.hostinger.com
   MAIL_PORT=465
   MAIL_USERNAME=no-reply@asiremsport.com
   MAIL_PASSWORD=the-mailbox-password
   MAIL_FROM_ADDRESS=no-reply@asiremsport.com
   TWO_FACTOR_ENABLED=false
   ```

   Then: `php artisan config:cache`
3. **Send a test email** (put your own address):

   ```
   php artisan tinker --execute="Mail::raw('ASIREM test', fn (\$m) => \$m->to('you@example.com')->subject('ASIREM test'));"
   ```

   Check the inbox and the spam folder. No mail = fix step 2 before going on.
4. **Give every user a real email** on the Users page. A user without one
   must link an authenticator app at their next sign-in.
5. **Turn it on.** First check that your own account has a real email (or a
   linked app). Then set `TWO_FACTOR_ENABLED=true` in `.env` and run
   `php artisan config:cache`. Keep your current session open and test a
   sign-in in a private/incognito window before you close it.

People already signed in stay signed in until they sign out or their
"remember me" ends.

Never change `APP_KEY` on a live site: linked authenticator apps would become
unreadable. If it must change, keep the old key in `APP_PREVIOUS_KEYS`.

Locked out (lost phone, no recovery codes)? On the Users page, «إعادة تعيين
الدخول بخطوتين» clears that user's two-step sign-in. After a stolen phone, use it and reset
the user's password too. If the email itself
breaks for everyone, set `TWO_FACTOR_ENABLED=false` and `config:cache`.
