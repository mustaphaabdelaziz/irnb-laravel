# Hostinger web deploy (MySQL) — design

Date: 2026-11-26 · Status: decisions agreed, waiting on the server check (§5) before P2

## 1. Goal

Run ASIREM as a website on **Hostinger Premium shared hosting** with **MySQL**, starting from a
club's desktop data. The desktop app keeps working on its own. The two are separate choices for a
club, with **no synchronisation**.

## 2. Owner decisions (2026-11-26)

| # | Question | Decision |
|---|----------|----------|
| 1 | Hosting | Hostinger **Premium** shared web hosting |
| 2 | Desktop after go-live | Desktop and web both stay in use, **separate, no sync** |
| 3 | Who imports | **Both**: `php artisan asirem:import-backup <zip>` over SSH **and** a superadmin button |
| 4 | How the zip reaches the server | **Both**: upload in the browser; if the zip is too big for the upload limit, put it in a fixed folder with File Manager and the page picks it up |
| 5 | Online backups | **Same zip as desktop**: a web backup is a `database.sqlite` + media + private zip that the desktop can restore too |
| 6 | Re-import over existing web data | **Auto-backup + confirm**: back up the online data first, then the user types the club name |

## 3. What exists vs the gap

- The desktop backup zip (`BackupService::writeArchive`) already holds everything: `database.sqlite`
  (VACUUM INTO), `media/`, `private/<root>/`, `manifest.json` (app, app_id, version,
  schema_signature, counts). **This zip is the transfer package in both directions.**
- `restore()` swaps the SQLite **file**. It cannot load into MySQL.
- Backups routes are `desktop` + `superadmin` only. Settings live in electron-store.
- **These also break on MySQL:**
  - `PreMergeBackup` (duplicate-player merge) calls `preMerge()`, which VACUUMs a SQLite path.
    Without a backup the merge refuses, so **merging duplicates fails on the web**.
  - `FinanceResetService::backup()` copies the SQLite file, so a finance reset on the web has no backup.
- Queued jobs: none implement `ShouldQueue`. Scheduler: nothing in `routes/console.php`. **No cron is
  needed** (the desktop backup "tick" stays desktop-only).
- MySQL compatibility was last swept on MariaDB 10.4 on 2026-11-05. Many features were added after
  that and only tested on SQLite.

## 4. Design

### 4.1 Core: `DatabaseCopier` (one class, both directions)

`copy(Connection $from, Connection $to, ProgressReporter $r): CopyReport`

1. The target schema is built by **migrations**, never by copying DDL. So MySQL gets the same column
   types, indexes and FKs as a fresh install.
2. Tables come from the target's schema, minus `migrations`. The order doesn't matter, because FK
   checks are off during the copy (`SET FOREIGN_KEY_CHECKS=0` / `PRAGMA foreign_keys=OFF`) and back on after.
3. Rows are copied in chunks of 500 by primary key, ids kept. Only columns present in **both** sides
   are copied. Extra columns are reported, never silently dropped.
4. Conversions SQLite → MySQL:
   - Empty-string or invalid dates are **reported**.
   - Text longer than the column is **reported** with table, id, column and length, and the copy
     stops before writing anything bad. Strict mode stays on.
   - Booleans become 0/1.
5. **Pre-flight checks on the source**, done before anything is written, to give a single list of problems:
   - orphan FKs: rows pointing at missing parents
   - values over the target column length
   - duplicates under MySQL's case-insensitive collation (utf8mb4_unicode_ci) on unique indexes
   - An orphan row is kept as it is: it is imported with FK checks off, and a warning lists it.
     **No row is ever dropped silently.**
6. After the copy: **row count per table must match**. AUTO_INCREMENT follows max(id) by itself on InnoDB.
   The report is shown, and written to `storage/logs/import-*.log`.

### 4.2 Import = restore on MySQL (P1 command, P2 button)

`asirem:import-backup {zip} {--fresh} {--dry-run}`

1. Open the zip and check the manifest and identity, reusing the `restore()` rules.
2. Extract into a staging folder outside public. Run `assertHealthyDatabase` on the sqlite copy.
3. If the manifest's schema is older, **run migrations on the staged copy** (a temp sqlite
   connection), never on the desktop's file.
4. If the target has data: refuse unless `--fresh`. With `--fresh`, back up the online data first (§4.3).
5. `migrate:fresh` on the target, copy (§4.1), verify the counts.
6. Swap in the media and private roots (same staging + swap as `restore()`), then clear caches.
7. `--dry-run`: steps 1–3 + pre-flight only, nothing written.

### 4.3 Web backups (P2)

- `BackupService::writeArchive` on a non-SQLite connection does this instead of VACUUM INTO:
  1. create a temp sqlite file
  2. migrate it
  3. `DatabaseCopier` MySQL → sqlite
  4. zip in the identical format

  So `create`, `snapshot`, `preMerge` and the finance reset backup all work on the web, and **the
  desktop can restore a web backup**.
- `restore()` on non-SQLite = the import flow in §4.2 (no file swap, no relaunch).
- Backups page opens on the web too, for superadmin only:
  - The destination is fixed: `storage/app/backups`, outside public.
  - Settings move from electron-store to a JSON file on the web (desktop unchanged).
  - **Download** button.
  - **Upload a zip** to restore or import.
  - **"Pick from import folder"** lists zips in `storage/app/import`.
  - The confirm word is the **club name** (decision 6). An automatic snapshot is taken first.
- Desktop-only parts stay desktop-only: choose folder, reveal in Explorer, the scheduled tick, relaunch.

### 4.4 Deploy kit (P3)

- `docs/deploy-hostinger.md`: the owner's step-by-step guide (hPanel, PHP version, extensions, DB,
  upload, `.env`, document root, first import, switch day, what to back up).
- `asirem:server-check`: PHP version (also the SSH CLI version, since it can differ from hPanel's),
  extensions (`pdo_mysql`, `pdo_sqlite`, `zip`, `gd`, `mbstring`, `intl`, `fileinfo`), writable
  folders, upload/post/time/memory limits, DB connection, timezone.
- A root `.htaccess` that sends requests to `public/`, for when the domain can't point at `public/`
  directly. An example production `.env`.
- Built assets (`npm run build`) are uploaded, because Premium has no Node.

## 5. Open item: server check (owner)

**The server-side import and the "same zip" web backups need `pdo_sqlite` (+ `zip`) on Hostinger.**
Hostinger's documentation doesn't say whether it is enabled. Owner to check: hPanel → Websites → Manage → PHP
Configuration → PHP extensions → `pdo_sqlite`, `sqlite3`, `zip`, `pdo_mysql`, `gd`, `intl`. Also
note the PHP version (must be 8.3+), and whether SSH is offered (Advanced → SSH Access).

Fallback if `pdo_sqlite` can't be enabled: run the conversion on the PC (`asirem:import-backup` into
local MariaDB, then `mysqldump`, then phpMyAdmin import), and web backups become MySQL dump + media (web-only).

## 6. Packages

| Pkg | Content | Branch |
|-----|---------|--------|
| P1 | `DatabaseCopier` + pre-flight + `asirem:import-backup` + dry run on private MariaDB with real data + MySQL suite sweep and fixes | `feat/mysql-import` |
| P2 | Web backups (create/download/upload/import/restore on MySQL), preMerge + finance reset backups on MySQL, club-name confirm | `feat/web-backups` |
| P3 | `asirem:server-check`, deploy guide, `.htaccess`, `.env.production.example` | `feat/hostinger-kit` |

Tests: the copier and import are tested SQLite → SQLite in the normal suite. Each package also runs on
private MariaDB (`DB_CONNECTION=mysql …`, see memory `mysql-dashboard-pipes`). The desktop must stay
unaffected: no change to the SQLite restore path, beyond routing by driver.
