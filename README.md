# roundcube-dms-password

A [Roundcube](https://roundcube.net/) `password` plugin driver that lets mailbox users change
their own password on a [docker-mailserver](https://github.com/docker-mailserver/docker-mailserver)
(DMS) install using the file-based account provisioner.

No LDAP, no database, no extra service, no second credential — users change the same password
their mail clients use, from the webmail they are already logged into.

## Why this exists

DMS stores accounts in `config/postfix-accounts.cf`, one per line:

```
user@example.com|{SHA512-CRYPT}$6$...
```

Roundcube ships a `password` plugin with 29 drivers, and none of them can write that file:

- **`dovecot_passwdfile`** — the closest fit, but it hardcodes `:` as the field separator
  (`explode(':', $line)` / `implode(':', $line)`) with no configuration option. DMS uses `|`,
  so it never matches a line.
- **`chpasswd`** — drives the system `chpasswd(8)` for Unix accounts, unrelated to virtual
  mailboxes.
- **`ldap` / `ldap_exop`** — fine, if you have already moved to an LDAP backend.

The DMS maintainers have acknowledged the gap since
[#758](https://github.com/docker-mailserver/docker-mailserver/issues/758): changing a password
means verifying the old one and hashing the new one, which was assumed to require Dovecot
binaries inside the webmail container.

It doesn't. PHP's native `crypt()` produces SHA512-CRYPT hashes that Dovecot verifies, and
Roundcube has already validated the current password before a driver's `save()` is called. That
makes the driver about 100 lines.

> **A trap worth knowing:** DMS also generates `/etc/dovecot/userdb`, which *is*
> colon-separated, so pointing `dovecot_passwdfile` at it looks like it works. It doesn't —
> `check-for-changes.sh` regenerates that file from `postfix-accounts.cf`, so the change is
> silently reverted. `postfix-accounts.cf` is the source of truth.

## Requirements

- docker-mailserver with `ACCOUNT_PROVISIONER=FILE` (the default). Developed against **15.1.0**.
- Roundcube with the bundled `password` plugin. Developed against **1.7.2**.
- PHP 8 in the Roundcube container (for `crypt()` with `$6$` and `str_starts_with`).

## Install

### 1. Clone the repo beside the compose file that defines your `roundcube` service

Compose resolves relative volume paths against the directory holding the compose file, so the
clone goes there. If DMS and Roundcube share one compose file — the usual setup — that is your
DMS directory. Roundcube must run on the same host as DMS either way, since it needs to write
DMS's `postfix-accounts.cf`.

```sh
cd /path/to/compose-dir
git clone https://github.com/dakriy/roundcube-dms-password.git
```

The two files that get mounted are:

```
plugin/drivers/dms.php   → plugins/password/drivers/dms.php
plugin/config.inc.php    → plugins/password/config.inc.php
```

### 2. Give Roundcube write access to the account file

Roundcube runs as `www-data` (uid 33) and DMS ships `postfix-accounts.cf` as
`-rw-r--r-- root:root`:

```sh
chown root:33 config/postfix-accounts.cf
chmod 664     config/postfix-accounts.cf
```

DMS's own `setup email add`, `del`, and `update` all preserve this ownership (verified in the
integration suite), so there is no re-chown step after admin operations.

### 3. Wire up the Roundcube container

```yaml
services:
  roundcube:
    environment:
      # The variable REPLACES the plugin list, so repeat the image defaults.
      ROUNDCUBEMAIL_PLUGINS: archive,zipdownload,password
    volumes:
      - ./config/:/dms-config/
      - ./roundcube-dms-password/plugin/drivers/dms.php:/var/www/html/plugins/password/drivers/dms.php:ro
      - ./roundcube-dms-password/plugin/config.inc.php:/var/www/html/plugins/password/config.inc.php:ro
```

`./config/` is the directory DMS mounts at `/tmp/docker-mailserver/`. Bind mounts land over
paths inside a named volume, so these win even when the webroot is a volume.

The driver is mounted as a **single file**, not by mounting the whole `drivers/` directory —
that would hide Roundcube's 33 bundled drivers, including `pwned` and `zxcvbn`, which
`password_strength_driver` loads from the same directory.

One consequence: a single-file bind mount is bound to that file's inode, and `git pull` replaces
files rather than editing them in place. After updating, recreate the container (see
`DEPLOY.md`) — otherwise the host file changes while the container keeps serving the old code.

### 4. Restart the webmail container

Only Roundcube restarts; mail delivery is unaffected. DMS picks up password changes on its own
(`DMS_CONFIG_POLL`, 2s by default) and reloads Postfix and Dovecot — no restart needed.

## Configuration

```php
$config['password_driver']          = 'dms';
$config['password_dms_file']        = '/dms-config/postfix-accounts.cf';
$config['password_confirm_current'] = true;
$config['password_minimum_length']  = 10;   // rendered to users under the form
$config['password_username_format'] = '%l@%d';
```

`%l@%d` is deliberate. `%u` is already the full username, so `'%u@%d'` yields
`user@domain@domain` and matches no account.

## How it works

- Hashes with `crypt($password, '$6$'.$salt.'$')` — SHA512-CRYPT, 16-char salt from
  `random_int()`.
- Always writes `{SHA512-CRYPT}`, so legacy `{SSHA}` accounts are **upgraded in place** the
  first time their owner changes their password. The existing hash is never read.
- Matches the account line anchored on `"$username|"`, so `ab@example.com` cannot match
  `ab@example.com.au`.
- Rewrites the file **in place** (`r+`, `ftruncate`, `rewind`, `fwrite`) rather than
  write-temp-and-rename. A rename creates a new inode owned by the webserver user, silently
  discarding the `root:33` ownership on the next change.
- Holds `flock(LOCK_EX)` for the whole read-modify-write. Without it, simultaneous changes
  silently drop one another.
- Treats a non-`$6$` result from `crypt()` as failure. `crypt()` signals errors by returning a
  short string like `*0` rather than throwing, and writing that unchecked would replace a hash
  with a constant.
- **Caps passwords at 256 bytes** (`MAX_PASSWORD_LENGTH`), checked before hashing. SHA512-CRYPT
  rehashes the password on each of its 5000 rounds, so cost grows worse than linearly —
  0.003s at 100 chars, 0.27s at 10K, 15s at 100K, over five minutes at 1MB. Since Roundcube
  will accept a multi-megabyte form field and PHP's `max_execution_time` is often `0` in the
  webmail container, an authenticated user could otherwise pin a CPU core indefinitely.

## Tests

Everything runs in containers. Nothing is installed on the host — no PHP, Node, npm, or
browsers.

```sh
tests/run.sh              # unit + concurrency (fixture only, no stack)
tests/integration/run.sh  # full DMS + Roundcube stack, incl. the browser suite
tests/browser/run.sh      # browser suite alone, for iterating on it
```

| Suite | Checks | What it covers |
|---|---|---|
| Unit | 59 | Correctness, file integrity, hostile input, guard rails |
| Concurrency | 6 rounds | Six simultaneous writers per round |
| Integration | 38 | Real DMS + Roundcube stack, including a 16-check browser run |

The unit suite runs inside the Roundcube image so `crypt()` matches production exactly. It
covers passwords containing `|`, `:`, newlines, null bytes and multibyte UTF-8; usernames that
are prefixes of other accounts; and assertions that a failed change leaves the file
byte-identical, preserves the inode and permissions, and leaves no truncation garbage.

The integration suite proves the full chain against real services: driver writes the file → DMS
detects and reloads → `doveadm auth test` → **real IMAP login** → **real SMTP submission**, for
both `{SHA512-CRYPT}` and legacy `{SSHA}` accounts.

The browser suite drives Chromium via Playwright through the actual Settings → Password form,
separating server-side rejections from Roundcube's client-side modals. Its closing assertion
logs out and logs back in with the **new** password — since Roundcube authenticates over IMAP,
that single login proves browser → plugin → driver → file → DMS reload → Dovecot.

The suites are mutation-tested: removing `flock`, `ftruncate`, the anchored username match, the
`crypt()` guard, or the length cap each makes them fail, so the assertions are load-bearing
rather than decorative. (Removing the length cap makes the suite hang — which is the DoS itself,
reproduced.)

## Limitations

- Users must be able to log into webmail to change their password. **Forgotten** passwords
  still need an admin — this replaces routine rotation, not account recovery.
- Pinned in practice to DMS's file provisioner. After a DMS upgrade, re-run the integration
  suite against the new image tag before assuming the format and poll behaviour are unchanged.

## License

MIT. `dms.php` follows the structure of Roundcube's bundled drivers, which are GPL-3.0; if you
redistribute it as part of Roundcube, treat it accordingly.
