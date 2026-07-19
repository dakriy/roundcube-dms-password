/**
 * Browser test for the Roundcube Settings → Password form, driving the dms driver
 * through the real HTTP flow: form POST → password plugin → dms.php →
 * postfix-accounts.cf → DMS reload → Dovecot.
 *
 * The closing assertion is the strongest one available: after changing the password,
 * log back into Roundcube with the NEW password. Roundcube authenticates against
 * Dovecot over IMAP, so a successful login proves the entire chain end to end.
 *
 * Runs inside the dms-pw-runner container. Nothing is installed on the host.
 */

const { chromium } = require('playwright');

const URL = process.env.RC_URL || 'http://roundcube-test';
const USER = process.env.RC_USER || 'alice@example.test';
const OLD = process.env.RC_OLD_PASS || 'initial-pw-alice';
const NEW = process.env.RC_NEW_PASS || 'browser-set-password';

// DMS_CONFIG_POLL=2; allow for detection plus the Postfix/Dovecot reload.
const RELOAD_WAIT = Number(process.env.RC_RELOAD_WAIT || 8000);

let passed = 0;
let failed = 0;

function check(desc, ok, detail = '') {
  if (ok) {
    passed++;
    console.log(`  \x1b[32m✓\x1b[0m ${desc}`);
  } else {
    failed++;
    console.log(`  \x1b[31m✗ ${desc}\x1b[0m`);
    if (detail) console.log(`      ${detail}`);
  }
}

function group(name) {
  console.log(`\n\x1b[1m${name}\x1b[0m`);
}

async function login(page, user, pass) {
  await page.goto(`${URL}/?_task=login`, { waitUntil: 'networkidle' });
  await page.fill('input[name=_user]', user);
  await page.fill('input[name=_pass]', pass);
  await page.click('button[type=submit]');
  await page.waitForLoadState('networkidle');
  return page.url();
}

/** Text + severity of whatever is currently in the message stack. */
async function message(page) {
  const els = await page.$$eval('#messagestack div', (nodes) =>
    nodes.map((n) => ({ cls: n.className, text: n.textContent.trim() }))
  ).catch(() => []);
  return els.length ? els[els.length - 1] : { cls: '', text: '' };
}

/** Fill the password form and click Save. */
async function fillAndSubmit(page, cur, next, confirm) {
  await page.goto(`${URL}/?_task=settings&_action=plugin.password`, { waitUntil: 'networkidle' });
  await page.fill('input[name=_curpasswd]', cur);
  await page.fill('input[name=_newpasswd]', next);
  await page.fill('input[name=_confpasswd]', confirm ?? next);
  await page.click('button.submit');
}

/** Submit and return the server's message-stack response. */
async function submitChange(page, cur, next, confirm) {
  await fillAndSubmit(page, cur, next, confirm);
  await page.waitForTimeout(3000);
  return message(page);
}

/**
 * Submit and return any visible client-side modal.
 *
 * Roundcube validates empty and mismatched fields in JS via rcmail.alert_dialog(),
 * which renders a .ui-dialog modal and never submits the form — so these cases
 * produce no message-stack entry and never reach the driver.
 */
async function submitExpectingDialog(page, cur, next, confirm) {
  await fillAndSubmit(page, cur, next, confirm);
  await page.waitForTimeout(1500);
  return page.$$eval('.ui-dialog', (els) =>
    els.filter((e) => e.offsetParent !== null).map((e) => e.textContent.trim()).join(' ')
  ).catch(() => '');
}

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext();
  const page = await context.newPage();

  try {
    // ------------------------------------------------------------ login

    group('Login and navigation');

    const landed = await login(page, USER, OLD);
    check('logs in with the current password', landed.includes('_task=mail'), `landed on ${landed}`);

    await page.click('#taskmenu a.settings');
    await page.waitForLoadState('networkidle');
    check('Settings opens', page.url().includes('_task=settings'), page.url());

    const tab = await page.$('#settingstabpluginpassword');
    check('Password tab appears in Settings', tab !== null);

    if (tab) {
      await tab.click();
      await page.waitForLoadState('networkidle');
    }

    // ------------------------------------------------------------ form

    group('Password form');

    await page.goto(`${URL}/?_task=settings&_action=plugin.password`, { waitUntil: 'networkidle' });

    check('current-password field present (password_confirm_current)',
      (await page.$('input[name=_curpasswd]')) !== null);
    check('new-password field present', (await page.$('input[name=_newpasswd]')) !== null);
    check('confirm-password field present', (await page.$('input[name=_confpasswd]')) !== null);

    // ------------------------------------------------------------ rejections

    group('Rejections — server side');

    let msg = await submitChange(page, 'definitely-not-the-password', 'rejected-password-1');
    check('wrong current password is rejected',
      /error|danger/.test(msg.cls), `class="${msg.cls}" text="${msg.text}"`);

    msg = await submitChange(page, OLD, 'short');
    check('password under 10 chars is rejected',
      /error|danger/.test(msg.cls), `class="${msg.cls}" text="${msg.text}"`);

    group('Rejections — client side (never reach the driver)');

    let dialog = await submitExpectingDialog(page, OLD, 'mismatch-password-a', 'mismatch-password-b');
    check('mismatched confirmation raises a modal',
      /do not match/i.test(dialog), `dialog="${dialog}"`);
    check('mismatch never posted to the server',
      (await message(page)).text === '', 'a server message appeared');

    dialog = await submitExpectingDialog(page, OLD, '', '');
    check('empty new password raises a modal', dialog !== '', `dialog="${dialog}"`);

    dialog = await submitExpectingDialog(page, '', 'some-new-password', 'some-new-password');
    check('empty current password raises a modal', dialog !== '', `dialog="${dialog}"`);

    // Nothing above should have changed the password.
    const stillOld = await login(page, USER, OLD);
    check('old password still works after failed attempts',
      stillOld.includes('_task=mail'), `landed on ${stillOld}`);

    // ------------------------------------------------------------ the change

    group('Successful change');

    msg = await submitChange(page, OLD, NEW);
    check('valid change reports success',
      /confirmation|success/.test(msg.cls), `class="${msg.cls}" text="${msg.text}"`);

    // ------------------------------------------------------------ proof

    group('End-to-end proof (Roundcube authenticates via Dovecot IMAP)');

    await page.goto(`${URL}/?_task=logout`, { waitUntil: 'networkidle' });
    await context.clearCookies();
    await page.waitForTimeout(RELOAD_WAIT);

    const withNew = await login(page, USER, NEW);
    check('logs in with the NEW password', withNew.includes('_task=mail'), `landed on ${withNew}`);

    await page.goto(`${URL}/?_task=logout`, { waitUntil: 'networkidle' });
    await context.clearCookies();

    const withOld = await login(page, USER, OLD);
    check('OLD password no longer works', !withOld.includes('_task=mail'), `landed on ${withOld}`);
  } catch (err) {
    failed++;
    console.log(`\n\x1b[31mUnexpected error: ${err.message}\x1b[0m`);
    console.log(err.stack);
  } finally {
    await browser.close();
  }

  console.log('\n' + '-'.repeat(60));
  console.log(failed === 0
    ? `\x1b[32mAll ${passed} browser checks passed.\x1b[0m`
    : `\x1b[31m${failed} failed\x1b[0m, ${passed} passed.`);

  process.exit(failed === 0 ? 0 : 1);
})();
