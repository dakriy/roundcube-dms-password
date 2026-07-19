#!/usr/bin/env bash
# Run ONLY the browser test, bringing up a throwaway stack for it.
#
# The full integration suite (../integration/run.sh) already includes this stage;
# this script exists for iterating on the browser test alone.
#
# Everything runs in containers — no Node, npm, or browsers are installed on the host.
set -uo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"

INT=../integration
COMPOSE="docker compose -f ${INT}/docker-compose.test.yml"
USER_="${RC_USER:-erin@example.test}"
OLD="${RC_OLD_PASS:-initial-pw-erin}"
NEW="${RC_NEW_PASS:-browser-erin-password}"

cleanup () {
  $COMPOSE down -v --remove-orphans >/dev/null 2>&1
  docker run --rm -v "$(cd ${INT} && pwd)/dms-config:/d" alpine:3 \
    sh -c 'rm -rf /d/..?* /d/.[!.]* /d/*' >/dev/null 2>&1
  rmdir "${INT}/dms-config" 2>/dev/null
  echo "stack removed"
}
trap cleanup EXIT

echo "Building playwright runner (browsers ship in the base image)"
docker build -q -t dms-pw-runner . >/dev/null || { echo "build failed"; exit 1; }

echo "Seeding accounts and starting stack"
rm -rf "${INT}/dms-config" && mkdir -p "${INT}/dms-config"
$COMPOSE down -v --remove-orphans >/dev/null 2>&1

docker run --rm mailserver/docker-mailserver:15.1.0 sh -c '
  for u in alice bob carol; do
    printf "%s@example.test|%s\n" "$u" "$(doveadm pw -s SHA512-CRYPT -p "initial-pw-$u")"
  done
  for u in dave erin frank; do
    printf "%s@example.test|%s\n" "$u" "$(doveadm pw -s SSHA -p "initial-pw-$u")"
  done
' > "${INT}/dms-config/postfix-accounts.cf"

$COMPOSE up -d --wait >/dev/null 2>&1 || { echo "stack failed to start"; exit 1; }
docker exec dms-test chown root:33 /tmp/docker-mailserver/postfix-accounts.cf
docker exec dms-test chmod 664 /tmp/docker-mailserver/postfix-accounts.cf

docker run --rm --network dmspwtest_default -v "$PWD:/test:ro" \
  -e RC_USER="${USER_}" -e RC_OLD_PASS="${OLD}" -e RC_NEW_PASS="${NEW}" \
  dms-pw-runner node password_form_test.js
exit $?
