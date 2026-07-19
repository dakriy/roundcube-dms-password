<?php

// Roundcube `password` plugin configuration for the docker-mailserver driver.
// Mounted at /var/www/html/plugins/password/config.inc.php

// Custom driver: plugins/password/drivers/dms.php
$config['password_driver'] = 'dms';

// DMS account database, bind-mounted from the host's ./config/ directory.
// This is the source of truth — never point this at /etc/dovecot/userdb, which
// DMS regenerates and would silently revert.
$config['password_dms_file'] = '/dms-config/postfix-accounts.cf';

// Require the current password before allowing a change.
$config['password_confirm_current'] = true;

$config['password_minimum_length'] = 10;

// DMS keys accounts on the full user@domain. Built explicitly from local part (%l)
// and domain (%d) — note %u is already the whole username, so '%u@%d' would yield
// 'user@domain@domain' and match nothing.
$config['password_username_format'] = '%l@%d';

// Logging out other sessions is not applicable here.
$config['password_force_save'] = false;
