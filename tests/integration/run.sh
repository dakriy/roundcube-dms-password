#!/usr/bin/env bash
# End-to-end integration test for the DMS password driver.
#
# Brings up a throwaway DMS 15.1.0 + Roundcube 1.7.2 stack, changes passwords through
# the driver exactly as production would, and verifies DMS picks up the change and
# actually authenticates with the new password over real IMAP and SMTP.
#
# Touches nothing outside this directory. Production is never contacted.
set -uo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"

COMPOSE="docker compose -f docker-compose.test.yml"
ACCT=/tmp/docker-mailserver/postfix-accounts.cf   # path inside the DMS container
DRV=/dms-config/postfix-accounts.cf               # same file, as roundcube sees it

PASSED=0
FAILED=0

pass () { PASSED=$((PASSED+1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
fail () { FAILED=$((FAILED+1)); printf '  \033[31m✗ %s\033[0m\n' "$1"; [ -n "${2:-}" ] && printf '      %s\n' "$2"; }
check () { if [ "$1" = "0" ]; then pass "$2"; else fail "$2" "${3:-}"; fi; }
group () { printf '\n\033[1m%s\033[0m\n' "$1"; }

cleanup () {
  group "Teardown"
  $COMPOSE down -v --remove-orphans >/dev/null 2>&1
  # dms-config holds root-owned files; remove them from inside a container.
  docker run --rm -v "$PWD/dms-config:/d" alpine:3 sh -c 'rm -rf /d/..?* /d/.[!.]* /d/*' >/dev/null 2>&1
  rmdir dms-config 2>/dev/null
  echo "  stack removed"
}
trap cleanup EXIT

# ---------------------------------------------------------------- bring up

group "Seed accounts (mirrors production's mixed-scheme state)"

# DMS refuses to start Dovecot until at least one account exists, so the account
# file is generated before the stack comes up — which also matches production,
# where postfix-accounts.cf already exists.
rm -rf dms-config && mkdir -p dms-config
$COMPOSE down -v --remove-orphans >/dev/null 2>&1

docker run --rm mailserver/docker-mailserver:15.1.0 sh -c '
  for u in alice bob carol; do
    printf "%s@example.test|%s\n" "$u" "$(doveadm pw -s SHA512-CRYPT -p "initial-pw-$u")"
  done
  for u in dave erin frank; do
    printf "%s@example.test|%s\n" "$u" "$(doveadm pw -s SSHA -p "initial-pw-$u")"
  done
' > dms-config/postfix-accounts.cf

COUNT=$(grep -c '@example.test|' dms-config/postfix-accounts.cf)
check "$([ "$COUNT" = "6" ] && echo 0 || echo 1)" "six accounts seeded" "found ${COUNT}"

SSHA_COUNT=$(grep -c '{SSHA}' dms-config/postfix-accounts.cf || true)
check "$([ "$SSHA_COUNT" = "3" ] && echo 0 || echo 1)" "three accounts are legacy {SSHA}" "found ${SSHA_COUNT}"

# ---------------------------------------------------------------- bring up

group "Bring up stack"
if ! $COMPOSE up -d --wait >/dev/null 2>&1; then
  fail "stack came up" "$($COMPOSE ps; docker logs dms-test 2>&1 | tail -20)"
  exit 1
fi
pass "DMS and Roundcube healthy"

# The deployment's permission step.
docker exec dms-test chown root:33 "${ACCT}"
docker exec dms-test chmod 664 "${ACCT}"
pass "applied chown root:33 / chmod 664"

# ---------------------------------------------------------------- wiring

group "Roundcube wiring"

docker exec roundcube-test test -f /var/www/html/plugins/password/drivers/dms.php
check $? "driver mounted at the path the plugin loads from"

# Mounting the drivers directory instead of the file would hide the bundled drivers,
# including the pwned/zxcvbn strength drivers password_strength_driver loads from here.
BUNDLED=$(docker exec roundcube-test sh -c 'ls /var/www/html/plugins/password/drivers/*.php | wc -l')
check "$([ "$BUNDLED" -gt 30 ] && echo 0 || echo 1)" \
  "bundled drivers still present alongside dms.php" "found only ${BUNDLED}"

for d in pwned.php zxcvbn.php sql.php; do
  docker exec roundcube-test test -f "/var/www/html/plugins/password/drivers/${d}"
  check $? "bundled driver ${d} not shadowed by the mount"
done

# The image merges ROUNDCUBEMAIL_PLUGINS into $config['plugins'] here.
docker exec roundcube-test grep -q "'password'" /var/www/html/config/config.docker.inc.php
check $? "password plugin enabled in roundcube's generated config"

docker exec roundcube-test grep -q "password_driver.*'dms'" /var/www/html/plugins/password/config.inc.php
check $? "plugin configured to use the dms driver"

docker exec roundcube-test test -r "${DRV}"
check $? "roundcube can read the DMS account file"

docker exec -u www-data roundcube-test test -w "${DRV}"
check $? "roundcube (uid 33) can WRITE the account file"

# ---------------------------------------------------------------- the loop

# change_password <user> <newpass> — drives the real driver as www-data.
change_password () {
  docker exec -u www-data roundcube-test php -r "
    define('PASSWORD_CRYPT_ERROR',1); define('PASSWORD_ERROR',2);
    define('PASSWORD_CONNECT_ERROR',3); define('PASSWORD_SUCCESS',0);
    require '/var/www/html/plugins/password/drivers/dms.php';
    class D extends rcube_dms_password {
      protected function config_file(): string { return '${DRV}'; }
    }
    exit((new D)->save('x', '$2', '$1'));
  " 2>&1
}

# Full verification loop for one account.
verify_account () {
  local user="$1" newpass="$2" label="$3"

  change_password "$user" "$newpass"
  check $? "${label}: driver reports success"

  docker exec dms-test grep -q "^${user}|{SHA512-CRYPT}\\\$6\\\$" "${ACCT}"
  check $? "${label}: line rewritten as {SHA512-CRYPT}"

  local n
  n=$(docker exec dms-test sh -c "grep -c '@example.test|' ${ACCT}")
  check "$([ "$n" = "6" ] && echo 0 || echo 1)" "${label}: still exactly six accounts" "found ${n}"

  # DMS_CONFIG_POLL=2 — give the change-detection loop time to reload.
  sleep 6

  docker exec dms-test doveadm auth test "$user" "$newpass" >/dev/null 2>&1
  check $? "${label}: doveadm accepts the NEW password"

  docker exec dms-test doveadm auth test "$user" "initial-pw-${user%%@*}" >/dev/null 2>&1
  if [ $? -ne 0 ]; then pass "${label}: doveadm rejects the OLD password"
  else fail "${label}: doveadm rejects the OLD password" "old password still works"; fi

  # Real IMAP session, not just doveadm.
  docker exec roundcube-test curl -s --max-time 15 \
    --url "imap://mailserver:143/INBOX" --user "${user}:${newpass}" >/dev/null 2>&1
  check $? "${label}: real IMAP login on 143 with new password"

  docker exec roundcube-test curl -s --max-time 15 \
    --url "imap://mailserver:143/INBOX" --user "${user}:wrong-password-here" >/dev/null 2>&1
  if [ $? -ne 0 ]; then pass "${label}: IMAP rejects a wrong password"
  else fail "${label}: IMAP rejects a wrong password" "wrong password authenticated"; fi

  # Real SMTP submission.
  docker exec roundcube-test sh -c "
    printf 'From: %s\nTo: %s\nSubject: integration test\n\nbody\n' '${user}' 'bob@example.test' |
    curl -s --max-time 15 --url 'smtp://mailserver:587' --mail-from '${user}' \
      --mail-rcpt 'bob@example.test' --user '${user}:${newpass}' --upload-file - \
      || curl -s --max-time 15 --url 'smtp://mailserver:25' --mail-from '${user}' \
        --mail-rcpt 'bob@example.test' --user '${user}:${newpass}' --upload-file -
  " >/dev/null 2>&1
  check $? "${label}: real SMTP submission with new password"
}

group "SHA512-CRYPT account (alice)"
verify_account "alice@example.test" "brand-new-alice-password" "alice"

group "Legacy {SSHA} account (dave) — upgrade path"
docker exec dms-test grep -q "^dave@example.test|{SSHA}" "${ACCT}"
check $? "dave starts as {SSHA}"
verify_account "dave@example.test" "brand-new-dave-password" "dave"

# ---------------------------------------------------------------- integrity

group "File integrity under DMS operations"

BEFORE=$(docker exec dms-test md5sum "${ACCT}" | cut -d' ' -f1)
change_password "nobody@example.test" "irrelevant-password" >/dev/null
RC=$?
check "$([ "$RC" = "2" ] && echo 0 || echo 1)" "unknown account returns PASSWORD_ERROR" "got ${RC}"
AFTER=$(docker exec dms-test md5sum "${ACCT}" | cut -d' ' -f1)
check "$([ "$BEFORE" = "$AFTER" ] && echo 0 || echo 1)" "unknown account left file byte-identical"

group "Ownership survives DMS admin operations"

OWN_BEFORE=$(docker exec dms-test stat -c '%u:%g %a' "${ACCT}")
docker exec dms-test setup email add temp@example.test temp-password-123 >/dev/null 2>&1
OWN_ADD=$(docker exec dms-test stat -c '%u:%g %a' "${ACCT}")
docker exec dms-test setup email del -y temp@example.test >/dev/null 2>&1
OWN_DEL=$(docker exec dms-test stat -c '%u:%g %a' "${ACCT}")

echo "      before=${OWN_BEFORE}  after-add=${OWN_ADD}  after-del=${OWN_DEL}"
check "$([ "$OWN_BEFORE" = "$OWN_ADD" ] && echo 0 || echo 1)" \
  "'setup email add' preserves root:33 664" "ownership changed to ${OWN_ADD} — record re-chown in DEPLOY.md"
check "$([ "$OWN_BEFORE" = "$OWN_DEL" ] && echo 0 || echo 1)" \
  "'setup email del' preserves root:33 664" "ownership changed to ${OWN_DEL} — record re-chown in DEPLOY.md"

# Driver still works after DMS rewrote the file.
change_password "bob@example.test" "post-admin-op-password" >/dev/null
check $? "driver still works after DMS admin operations"

# ---------------------------------------------------------------- browser

group "Browser: Settings → Password form"

# Playwright runs in its own container joined to this stack's network; nothing is
# installed on the host. erin is a legacy {SSHA} account, so the browser flow also
# exercises the upgrade path.
if ! docker build -q -t dms-pw-runner "${PWD}/../browser" >/dev/null 2>&1; then
  fail "playwright runner image built"
else
  pass "playwright runner image built"

  BROWSER_OUT=$(docker run --rm --network dmspwtest_default \
    -v "${PWD}/../browser:/test:ro" \
    -e RC_USER=erin@example.test \
    -e RC_OLD_PASS=initial-pw-erin \
    -e RC_NEW_PASS=browser-erin-password \
    dms-pw-runner node password_form_test.js 2>&1)
  BROWSER_RC=$?

  # Re-indent the child suite's output under this group.
  echo "$BROWSER_OUT" | sed 's/^/  /'
  check $BROWSER_RC "browser suite passed"

  docker exec dms-test grep -q "^erin@example.test|{SHA512-CRYPT}" "${ACCT}"
  check $? "browser change upgraded erin from {SSHA} to {SHA512-CRYPT}"
fi

# ---------------------------------------------------------------- summary

echo
printf -- '------------------------------------------------------------\n'
if [ "$FAILED" -eq 0 ]; then
  printf '\033[32mAll %s integration checks passed.\033[0m\n' "$PASSED"
else
  printf '\033[31m%s failed\033[0m, %s passed.\n' "$FAILED" "$PASSED"
fi

exit $([ "$FAILED" -eq 0 ] && echo 0 || echo 1)
