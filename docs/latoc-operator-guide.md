# LATOC operator guide

For the person who installs and looks after a LATOC site for their own church or
ministry, using only the portable ZIP. You need command-line access to the
server and should be comfortable with PHP, MySQL and a web server. The design
behind each rule is in the project's `docs/portable-latoc-installer.md`.

**This is an evaluation version.** Read "What this version does not do" before
you put real people on it. A ZIP whose name contains `UNAPPROVED-TEST` is an
automated test build: its content is not cleared for sharing or real use.

## What this version does not do

- **Restore does not preserve existing invitations.** `restore` builds a new,
  independent installation with new security keys. Accounts, campaigns, groups
  and reflections come back; every group invitation made before the restore
  stops working and has to be made again. Use `recover` only when the original
  site is gone: see "If the server or its files are lost".
- **Changing the security keys (salts) means entering provider keys again.**
  Scripture provider keys saved in wp-admin are encrypted with the salts. After a
  restore, or any change to `state/salts.json`, the page says the saved key
  cannot be read; enter it again. Everybody is also signed out, and existing
  invitations stop working. There is no supported command to change the salts.
- **No rewind in place.** `recover` and `restore` both need an empty folder and an
  empty database. No command puts an old backup over a running site.
- **No scheduled jobs.** Daily reminder emails are forced off, and WordPress's
  automatic updates and web cron are disabled. You update by installing a newer ZIP.
- **It stays private-looking on purpose.** Every page tells search engines not
  to index it and browsers not to store it.
- **FluentSMTP is included but cannot send in this version.** See "Email".

## What you need

- A Linux server or hosting account where you can run PHP 8.4 on the command
  line and in the web server **as the same user**, with `mysqli`, `fileinfo`,
  `exif`, `gd`, `openssl`, `zip` and `sodium`.
- MySQL 8 or a compatible MariaDB, the `mysql` and `mysqldump` clients, `tar`, `gzip`.
- Apache with `mod_rewrite` and `AllowOverride All` for the site, or another
  server set up to send unknown paths to `index.php`.
- A domain or subdomain used for nothing else, with a working HTTPS certificate.
- A **new, empty** database, database user and document root. The installer
  refuses anything that is not empty. It never adopts an existing site.

## 1. Check the package

```sh
sha256sum -c latoc-portable-VERSION.zip.sha256     # compare with the release page too
unzip latoc-portable-VERSION.zip && cd latoc-portable-VERSION
sha256sum -c --quiet SHA256SUMS && echo OK
```

Read `CONTENT-NOTICE.md` and `THIRD_PARTY_NOTICES.md`. Keep the unpacked folder:
the installer checks its own files and `bundle/` every time it runs.

## 2. Fetch WordPress and WP-CLI

`RELEASE.json` names the exact versions, addresses and checksums.

```sh
curl -fLo wp-cli.phar  "$(jq -r .wp_cli.url RELEASE.json)"
echo "$(jq -r .wp_cli.sha512 RELEASE.json)  wp-cli.phar" | sha512sum -c -
curl -fLo wordpress.tar.gz "$(jq -r .wordpress.url RELEASE.json)"
echo "$(jq -r .wordpress.archive_sha256 RELEASE.json)  wordpress.tar.gz" | sha256sum -c -
mkdir ../wordpress && tar -xzf wordpress.tar.gz -C ../wordpress --strip-components=1
mkdir ../tools && mv wp-cli.phar ../tools/
```

Keep `wp-cli.phar` in a folder of its own like this. The installer refuses it in
a folder that also contains the site.

Use `tar`, not `wp core download`: WP-CLI 2.11 shortens some long file names and
the installer then refuses the copy.

## 3. Make the private folders

Everything except `http` must be outside the web root:

```sh
umask 077
mkdir -p ~/latoc/{http,private/state,private/photos,private/backups}
chmod 755 ~/latoc/http
cp templates/config.example.json ~/latoc/private/installation.json
cp templates/mail.example.json   ~/latoc/private/mail.json
```

The web server must be able to pass through the folders above `http`.

## 4. Fill in the two private files

In `installation.json`, replace every value:

| Field | What to put |
|---|---|
| `installation_id` | A new random ID, for example from `uuidgen`. Never reuse one. |
| `url` | `https://` and your domain, no slash at the end. |
| `root`, `state`, `photos`, `backups` | The folders from step 3, full paths. |
| `core_source`, `bundle` | The unpacked WordPress folder and this package's `bundle/`. |
| `manifest_sha256` | `bundle_manifest_sha256` from `RELEASE.json`. |
| `php_bin`, `wp_cli` | Full paths to PHP 8.4 and `wp-cli.phar`. |
| `database` | Your new database, its user and password. |
| `administrator` | Your own login, email and a new password of at least 20 characters. |
| `mail_file` | The full path of the `mail.json` you just copied. |
| `http_basic` | Only if the whole site is behind a web-server password; otherwise remove it. |
| `apache_preamble_file` | Only if your host needs its own lines at the top of `.htaccess` (see Troubleshooting). |
| `protected_roots`, `protected_databases` | Other sites on this server that must never be touched, or `[]`. |

In `mail.json`, set `site_url` to the same address and leave `mode` as `blocked`.
Don't edit `installation.json` after installing: the installer pins it.

The three secrets you create are yours alone. Don't copy keys, passwords or
settings from another LATOC site.

## 5. Install

```sh
alias latoc='php /path/to/latoc-portable-VERSION/tools/installer.php'
latoc preflight --config=$HOME/latoc/private/installation.json
latoc install   --config=$HOME/latoc/private/installation.json
latoc verify    --config=$HOME/latoc/private/installation.json
latoc backup    --config=$HOME/latoc/private/installation.json --name=first
```

- `preflight` changes nothing. If it says `Refused:`, fix that one thing and run it again.
- If `install` stops part way, run the same command with `resume` in place of `install`.
- `verify` prints `Invitation key: ready` and a short **key id**. Write the id
  down. The id is not secret; the key itself is never printed.
- `backup` prints a manifest checksum. Keep it apart from the backup.

Then sign in at `/wp-login.php`. Polylang may open a setup page the first time;
leave it without changing anything, because the languages are already set up. The
landing and help pages are drafts: read them, put your own contact and privacy
details in, and publish them yourself under **Pages**.

## Your keys and where they live

| Secret | Where | If it is lost |
|---|---|---|
| Invitation key | `state/invite-key.json` | Invitations already handed out still work, but can't be shown again. The installer refuses to go on; it never makes a replacement by itself. |
| WordPress salts | `state/salts.json` | Everyone is signed out, invitations stop working and provider keys must be entered again. |
| Database and administrator passwords | `private/installation.json` | Reset with your host or `wp user update`. |
| Mail password | `private/mail.json` | Create a new one with your mail provider. |
| Scripture provider keys | Encrypted in the database | Enter them again. |

**A backup contains all of these.** Store backups encrypted and away from the
server, and never send one to anyone, including this project. Keep one more copy
of `invite-key.json` and `salts.json` in your password manager.

## Email

Nothing is sent until you change `mail.json`. People sign in with emailed codes,
so nobody can join before this works.

Create a sending account of your own with your mail provider (Brevo's SMTP relay
is one that fits) and set, keeping the file at mode 600:

```json
{
  "site_url": "https://latoc.example.test",
  "mode": "smtp",
  "recipient_policy": "allowlist",
  "approved_recipients": ["tester@example.test"],
  "host": "smtp.example.test", "port": 587, "encryption": "tls",
  "username": "REPLACE-WITH-YOUR-LOGIN", "password": "REPLACE-WITH-YOUR-SMTP-KEY",
  "from_email": "office@example.test", "from_name": "Your church", "reply_to": "office@example.test"
}
```

Run `verify`, then ask for a sign-in code for your own address. Only addresses in
`approved_recipients` receive anything. `"recipient_policy": "any"` is accepted
only while the whole site is behind a web-server password (`http_basic`). Ports
465 (`ssl`) and 587 (`tls`) are supported; there is no fallback to the server's
own mail.

FluentSMTP is installed but switched off, so that a later version can use it
without a new installation. In this version `delegated` mode sends nothing.
Leave the plugin inactive: `verify` refuses `smtp` mode while it is active.

## Bibles

- Vietnamese shows the public-domain Kinh Thánh 1925 text on the page.
- English opens the King James Version on Bible Gateway. No English Bible text
  is included.
- **Optional provider keys** go in wp-admin under **J-Life → Scripture**: API.Bible,
  Bible Brain and YouVersion. Only a network administrator sees the forms. A key
  is stored encrypted and never shown again; you can replace, test or remove each one.
- A key is not permission. Before you save an API.Bible key, make sure **your
  own** agreement covers NLT, NKJV and CSB: with a key, people can choose them.
  License notes inside the software describe J-Life's agreements, not yours. A
  version your key does not cover shows "could not be loaded" and a KJV link.
  English stays on KJV until a person chooses another version.

## Start a trial group

```sh
wpl() { php /path/to/tools/wp-cli.phar --path=$HOME/latoc/http --url=https://latoc.example.test "$@"; }
wpl jlife test-campaign create --user=YOUR-LOGIN --save-to=$HOME/latoc/private/join-link.txt
```

This makes a test campaign
that starts today and writes its join link to a private file. Anyone who should
join must be in `approved_recipients`. `wpl jlife test-campaign remove --dry-run
--user=YOUR-LOGIN` shows what removing it would delete.

## Look after the site

- **Weekly, and before any change:** `backup` with a new name; copy it off the
  server. Old backups are never deleted for you, so watch the disk space.
- **Monthly:** `verify`. It should name the same key id as before.
- **Security fixes** in WordPress or a plugin arrive only through a new LATOC
  ZIP. Watch the project's releases page.

### Install a newer version

Check and unpack the new ZIP as in step 1, then, with the **new** tools:

```sh
NEW=/path/to/latoc-portable-NEWVERSION; SHA=$(jq -r .application_commit $NEW/RELEASE.json)
mkdir ~/latoc/private/inputs-new && cp $NEW/bundle/* ~/latoc/private/inputs-new/
php $NEW/tools/installer.php stage --config=$HOME/latoc/private/installation.json \
  --inputs=$HOME/latoc/private/inputs-new --commit=$SHA \
  --output=$HOME/latoc/private/bundle-new --candidate=$HOME/latoc/private/candidate.json
php $NEW/tools/installer.php upgrade --config=$HOME/latoc/private/installation.json \
  --candidate=$HOME/latoc/private/candidate.json --deploy-sha=$SHA --deploy-ref=package \
  --backup-name=before-new --expect-url=https://latoc.example.test \
  --expect-installation=YOUR-INSTALLATION-ID --expect-php=8.4
```

It takes a backup first, closes the site while it works, and opens it again only
after its checks pass. Your data, invitations, keys and mail settings stay. If
it stops, the site stays closed: run the same `upgrade` command again. A ZIP with
a different WordPress version is refused; it needs a new installation.

### Go back

An upgrade can't be undone in place. The way back is `restore` of the backup it
took into a second, empty installation, with the **old** ZIP's tools and bundle
and mail blocked, then pointing the domain there. Invitations must be made again.

```sh
latoc restore --config=$HOME/latoc2/private/installation.json \
  --source=$HOME/latoc/private/backups/before-new --sha256=MANIFEST-CHECKSUM
```

Practise this once before real people depend on the site.

### If the server or its files are lost

`recover` rebuilds the **same** installation from a backup, on the same address,
in new empty folders and an empty database. It uses the backup's own keys, so
invitations keep working. It signs everyone out.

1. Make sure the old copy is gone or can never be reached again. Two running
   copies of one installation will go apart, and neither will notice.
2. Unpack the ZIP version the backup was made with, and fetch the same WordPress
   and WP-CLI (steps 1 to 3).
3. Copy `configuration.json` from the backup to your new
   `private/installation.json` and `mail.json` to `private/mail.json`, mode 600.
   Change only the paths and, if needed, the database host, user and password.
   Keep `installation_id`, `url`, the table prefix and `manifest_sha256`. Set
   `mode` in `mail.json` to `blocked`.
4. Give the new, empty database **the same name** as before. Saved Scripture
   provider keys are tied to it; with another name you must enter them again.
5. Point the domain at the new folder, then run:

```sh
latoc recover --config=$HOME/latoc3/private/installation.json \
  --source=/path/to/backup --sha256=MANIFEST-CHECKSUM \
  --expect-installation=YOUR-INSTALLATION-ID --expect-url=https://latoc.example.test
```

6. **Repeat what happened after the backup.** The site is back as it was that
   day. Invitations you revoked, accounts you deleted, and photos or consent
   people withdrew since then are back too. Put those right before you invite
   people in, then set up `mail.json` again and run `verify`.

If you think someone broke into the old site, don't use `recover`: its keys may
be known. Use `restore`, which makes new ones, and change every password.

The keep-safe list for this: the backup, its manifest checksum, and the ZIP.
After an upgrade, also keep the folder `bundle` points to (`private/bundle-new`
in the example above), because backups don't contain it.

## Troubleshooting

| What you see | What it means |
|---|---|
| `Unknown nonempty document root` | The host put a file there (often `.htaccess` or `index.html`). Remove a placeholder page. If your host needs its own `.htaccess` lines (cPanel uses them to choose the PHP version), copy exactly those into a private file and name it in `apache_preamble_file`. |
| `Unexpected/modified installed code` | A file in the site folder changed after installation, for example a host panel rewrote `.htaccess` or someone added a plugin. Find out what changed; put the original back. Don't edit the receipt. |
| `Web PHP`/probe errors or 404 on every page but the front | The site uses another PHP version, or `AllowOverride`/`mod_rewrite` is off. |
| `invitation key ... missing` or `malformed` | Put `state/invite-key.json` back from a backup or your password manager. |
| `Mail mode and FluentSMTP state disagree` | Deactivate FluentSMTP. |
| "Site closed" after a crash during `backup` | Check that no backup is running, look at the unfinished folder, then delete `state/maintenance`. |

When you ask for help, send the `Refused:` line and the versions from
`RELEASE.json`. Never send `private/`, `state/`, a backup or a screenshot with
people's names.
