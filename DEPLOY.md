# Deploying

Adding the driver to an existing docker-mailserver + Roundcube stack. See `README.md` for how it
works and the notes on the drivers mount.

### 1. Clone the repo beside the compose file that defines your `roundcube` service

Compose resolves relative volume paths against the directory holding the compose file, so the
clone goes there. If DMS and Roundcube share one compose file — the usual setup — that is your
DMS directory.

```sh
cd /path/to/compose-dir
git clone https://github.com/dakriy/roundcube-dms-password.git
```

If Roundcube runs from its own compose file, clone beside that one instead and use an absolute
path for the `/dms-config` mount in step 3. Either way Roundcube must run on the same host as
DMS, since it needs to write DMS's `postfix-accounts.cf`.

### 2. Let Roundcube write the account file

```sh
chown root:33 config/postfix-accounts.cf   # 33 = www-data
chmod 664     config/postfix-accounts.cf
```

### 3. Add to the `roundcube` service in `docker-compose.yml`

```yaml
    environment:
      # Replaces the plugin list, so repeat the image defaults.
      ROUNDCUBEMAIL_PLUGINS: archive,zipdownload,password
    volumes:
      - ./config/:/dms-config/
      - ./roundcube-dms-password/plugin/drivers/dms.php:/var/www/html/plugins/password/drivers/dms.php:ro
      - ./roundcube-dms-password/plugin/config.inc.php:/var/www/html/plugins/password/config.inc.php:ro
```

### 4. Apply

```sh
docker compose up -d roundcube
```

Only the webmail container restarts; mail delivery is unaffected. Settings → Password appears
on next login.

## Updating

```sh
cd /path/to/compose-dir/roundcube-dms-password && git pull
cd .. && docker compose up -d --force-recreate roundcube
```

`--force-recreate` is required. `docker compose up -d` leaves the container alone when the
compose config hasn't changed, and `git pull` replaces files rather than editing them in place —
which orphans a single-file bind mount, leaving the container serving the old code while the
host file looks updated.
