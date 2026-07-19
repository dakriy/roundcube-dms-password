<?php

/**
 * Unit tests for the DMS password driver.
 *
 * Runs against a synthetic fixture only — never a real postfix-accounts.cf.
 * Execute inside the roundcube image so the PHP version matches production:
 *
 *     tests/run.sh
 */

// Constants normally defined by plugins/password/password.php.
define('PASSWORD_CRYPT_ERROR', 1);
define('PASSWORD_ERROR', 2);
define('PASSWORD_CONNECT_ERROR', 3);
define('PASSWORD_CONSTRAINT_VIOLATION', 5);
define('PASSWORD_SUCCESS', 0);

// The driver is required unmodified: the code under test is the code that ships.
require __DIR__ . '/../plugin/drivers/dms.php';

/** Driver pointed at a fixture instead of the configured production path. */
class TestDriver extends rcube_dms_password
{
    public function __construct(private string $file) {}

    protected function config_file(): string
    {
        return $this->file;
    }
}

/** Simulates crypt() failing, which it signals by returning a short string like '*0'. */
class CryptFailDriver extends TestDriver
{
    protected function raw_crypt(string $password, string $salt): string
    {
        return '*0';
    }
}

// ---------------------------------------------------------------- harness

$passed = 0;
$failed = 0;
$current = '';

function group(string $name): void
{
    echo "\n\033[1m{$name}\033[0m\n";
}

function check(string $desc, bool $ok, string $detail = ''): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        echo "  \033[32m✓\033[0m {$desc}\n";
    } else {
        $failed++;
        echo "  \033[31m✗ {$desc}\033[0m\n";
        if ($detail !== '') {
            echo "      {$detail}\n";
        }
    }
}

/** Fresh copy of the fixture in a temp file. */
function fixture(): string
{
    $path = tempnam(sys_get_temp_dir(), 'dmsacct');
    copy(__DIR__ . '/fixtures/postfix-accounts.cf', $path);
    return $path;
}

function line_for(string $file, string $user): ?string
{
    foreach (explode("\n", file_get_contents($file)) as $line) {
        if (str_starts_with($line, $user . '|')) {
            return $line;
        }
    }
    return null;
}

/**
 * Extract the bare hash from a 'user|{SCHEME}hash' line.
 * Tolerates null so a broken driver fails an assertion instead of crashing the run.
 */
function hash_of(?string $line): string
{
    if ($line === null) {
        return '';
    }

    $parts = explode('|', $line, 2);
    return preg_replace('/^\{[A-Z0-9-]+\}/', '', $parts[1] ?? '');
}

const ALICE = 'alice@example.test';
const DAVE = 'dave@example.test';

// ---------------------------------------------------------------- correctness

group('Correctness');

$f = fixture();
$d = new TestDriver($f);
$rc = $d->save('old', 'brand-new-password', ALICE);
$line = line_for($f, ALICE);
$hash = hash_of($line);

check('existing SHA512-CRYPT account returns PASSWORD_SUCCESS', $rc === PASSWORD_SUCCESS, "got {$rc}");
check('line keeps {SHA512-CRYPT} prefix', str_contains($line, '|{SHA512-CRYPT}$6$'));
check('new hash round-trips under crypt()', crypt('brand-new-password', $hash) === $hash);
check('old password no longer validates', crypt('old', $hash) !== $hash);
unlink($f);

$f = fixture();
$before = line_for($f, DAVE);
$d = new TestDriver($f);
$rc = $d->save('old', 'legacy-upgrade-pw', DAVE);
$after = line_for($f, DAVE);

check('legacy {SSHA} account changes successfully', $rc === PASSWORD_SUCCESS);
check('legacy account was {SSHA} before', str_contains($before, '{SSHA}'));
check('legacy account upgraded to {SHA512-CRYPT}', str_contains($after, '|{SHA512-CRYPT}$6$'));
check('upgraded hash verifies', crypt('legacy-upgrade-pw', hash_of($after)) === hash_of($after));
unlink($f);

$f = fixture();
$d = new TestDriver($f);
$d->save('x', 'same-password-twice', ALICE);
$h1 = hash_of(line_for($f, ALICE));
$d->save('x', 'same-password-twice', ALICE);
$h2 = hash_of(line_for($f, ALICE));

check('same password twice yields different hashes (random salt)', $h1 !== $h2);
check('both hashes verify', crypt('same-password-twice', $h1) === $h1 && crypt('same-password-twice', $h2) === $h2);
unlink($f);

// ---------------------------------------------------------------- file integrity

group('File integrity');

$f = fixture();
$md5_before = md5_file($f);
$d = new TestDriver($f);
$rc = $d->save('x', 'no-such-account-pw', 'nobody@example.test');

check('unknown user returns PASSWORD_ERROR', $rc === PASSWORD_ERROR, "got {$rc}");
check('unknown user leaves file byte-identical', md5_file($f) === $md5_before);
unlink($f);

$f = fixture();
$orig = explode("\n", file_get_contents($f));
$d = new TestDriver($f);
$d->save('x', 'only-alice-changes', ALICE);
$now = explode("\n", file_get_contents($f));

check('line count unchanged', count($orig) === count($now), count($orig) . ' vs ' . count($now));

$diff = [];
foreach ($orig as $i => $l) {
    if ($l !== ($now[$i] ?? null)) {
        $diff[] = $i;
    }
}
check('exactly one line changed', count($diff) === 1, 'changed indexes: ' . implode(',', $diff));
check('the changed line is the target account', ($diff[0] ?? -1) === 0);
check('all six accounts still present', substr_count(file_get_contents($f), '@example.test|') === 6);
check('trailing newline preserved', str_ends_with(file_get_contents($f), "\n"));
check('no double trailing newline', !str_ends_with(file_get_contents($f), "\n\n"));
unlink($f);

// ftruncate ordering: a long line replaced by a shorter one must leave no tail.
$f = fixture();
$padded = "longacct@example.test|{SSHA}" . str_repeat('A', 4000) . "\n" . file_get_contents($f);
file_put_contents($f, $padded);
$size_before = filesize($f);
$d = new TestDriver($f);
$d->save('x', 'shrink-the-file', 'longacct@example.test');
clearstatcache();

check('file shrinks when long line is replaced', filesize($f) < $size_before);
check('no leftover garbage after truncation', !str_contains(file_get_contents($f), 'AAAA'));
check('shrunken file still parses to 7 accounts', substr_count(file_get_contents($f), '@example.test|') === 7);
unlink($f);

$f = fixture();
$inode_before = fileinode($f);
$perms_before = fileperms($f);
$d = new TestDriver($f);
$d->save('x', 'inode-preservation', ALICE);
clearstatcache();

check('inode preserved (in-place rewrite, not rename)', fileinode($f) === $inode_before);
check('permissions preserved', fileperms($f) === $perms_before);
unlink($f);

// ---------------------------------------------------------------- hostile input

group('Hostile input');

$nasty = [
    'pipe'            => 'has|pipe|chars',
    'colon'           => 'has:colon:chars',
    'newline'         => "has\nnewline",
    'crlf'            => "has\r\ncrlf",
    'null byte'       => "has\0null",
    'leading space'   => '   leading spaces',
    'trailing space'  => 'trailing spaces   ',
    'multibyte utf-8' => 'pässwörd-日本語-🔐',
    '200 chars'       => str_repeat('x', 200),
    'shell metachars' => '$(rm -rf /); `whoami`; --',
];

foreach ($nasty as $label => $pw) {
    $f = fixture();
    $d = new TestDriver($f);
    $rc = $d->save('x', $pw, ALICE);
    $content = file_get_contents($f);
    $line = line_for($f, ALICE);
    $h = $line !== null ? hash_of($line) : '';

    $ok = $rc === PASSWORD_SUCCESS
        && substr_count($content, '@example.test|') === 6
        && count(explode("\n", $content)) === 7
        && $h !== ''
        && crypt($pw, $h) === $h;

    check("password with {$label}: one well-formed line, hash verifies", $ok, "rc={$rc}");
    unlink($f);
}

// Prefix collision. This needs one account to be a STRICT prefix of another —
// 'ab@x' vs 'abc@x' would not exercise it, since the '@' already differs. The
// longer account is placed FIRST so an unanchored match hits the wrong line.
$f = fixture();
file_put_contents($f, "ab@example.test.au|{SSHA}OTHERACCOUNT\nab@example.test|{SSHA}TARGET\n");
$d = new TestDriver($f);
$rc = $d->save('x', 'prefix-collision-pw', 'ab@example.test');
$content = file_get_contents($f);

check('prefix collision: exact account updated', $rc === PASSWORD_SUCCESS
    && str_contains($content, 'ab@example.test|{SHA512-CRYPT}$6$'));
check('prefix collision: longer account left untouched',
    str_contains($content, 'ab@example.test.au|{SSHA}OTHERACCOUNT'), $content);
unlink($f);

// A username carrying a separator or newline must never reach the file.
//
// Verified by mutation testing: the anchored '$username . "|"' match and the
// strpbrk() guard are complementary. Removing either alone leaves forgery blocked
// by the other; removing BOTH lets a crafted username corrupt the file. Since
// "rejected" and "not found" both surface as PASSWORD_ERROR, these assertions pin
// down the outcome that matters — that no forged line ever appears in the file.
$f = fixture();
$md5_before = md5_file($f);
$d = new TestDriver($f);

foreach (['inject|fake@example.test', "inject\nfake@example.test", "inject\rfake@example.test", ''] as $bad) {
    $rc = $d->save('x', 'injection-attempt', $bad);
    check('malformed username ' . json_encode($bad) . ' rejected', $rc === PASSWORD_ERROR, "got {$rc}");
}
check('no malformed username altered the file', md5_file($f) === $md5_before);
check('no forged account line appeared', substr_count(file_get_contents($f), '@example.test|') === 6);
unlink($f);

// The forgery attempt that anchoring specifically defeats: a username crafted to
// look like the start of an existing line.
$f = fixture();
$md5_before = md5_file($f);
$existing = line_for($f, ALICE);
$d = new TestDriver($f);
$rc = $d->save('x', 'forge-attempt-pw', $existing);

check('username shaped like a full existing line does not match', $rc === PASSWORD_ERROR, "got {$rc}");
check('forgery attempt left file untouched', md5_file($f) === $md5_before);
unlink($f);

// Regex/glob metacharacters in a username must not produce a false match.
$f = fixture();
$md5_before = md5_file($f);
$d = new TestDriver($f);
$rc = $d->save('x', 'metachar-pw', '.*@example.test');

check('regex metacharacter username does not false-match', $rc === PASSWORD_ERROR, "got {$rc}");
check('file untouched after metachar attempt', md5_file($f) === $md5_before);
unlink($f);

// ---------------------------------------------------------------- length cap

group('Password length cap (DoS guard)');

$max = rcube_dms_password::MAX_PASSWORD_LENGTH;

$f = fixture();
$rc = (new TestDriver($f))->save('x', str_repeat('x', $max), ALICE);
check("exactly {$max} bytes is accepted", $rc === PASSWORD_SUCCESS, "got {$rc}");
check('hash verifies at the boundary',
    crypt(str_repeat('x', $max), hash_of(line_for($f, ALICE))) === hash_of(line_for($f, ALICE)));
unlink($f);

$f = fixture();
$md5_before = md5_file($f);
$rc = (new TestDriver($f))->save('x', str_repeat('x', $max + 1), ALICE);
check(($max + 1) . ' bytes is rejected', $rc === PASSWORD_CONSTRAINT_VIOLATION, "got {$rc}");
check('over-length attempt leaves file byte-identical', md5_file($f) === $md5_before);
unlink($f);

// The DoS payload from the security review: this must return immediately rather
// than spending minutes inside crypt().
$f = fixture();
$start = microtime(true);
$rc = (new TestDriver($f))->save('x', str_repeat('x', 1000000), ALICE);
$elapsed = microtime(true) - $start;
check('1MB password rejected', $rc === PASSWORD_CONSTRAINT_VIOLATION, "got {$rc}");
check('1MB password rejected in under 0.1s (never reaches crypt)', $elapsed < 0.1,
    'took ' . round($elapsed, 3) . 's');
unlink($f);

// Byte-counted, not character-counted, so multibyte input cannot smuggle in a
// longer string than the cap allows.
$f = fixture();
$multibyte = str_repeat('é', 200); // 400 bytes, 200 characters
$rc = (new TestDriver($f))->save('x', $multibyte, ALICE);
check('multibyte string over the byte cap is rejected (400 bytes / 200 chars)',
    $rc === PASSWORD_CONSTRAINT_VIOLATION, "got {$rc}");
unlink($f);

// ---------------------------------------------------------------- guard rails

group('Guard rails');

$d = new TestDriver('/nonexistent');
$salts = [];
$valid_chars = true;

for ($i = 0; $i < 200; $i++) {
    $s = $d->salt();
    $salts[$s] = true;
    if (strlen($s) !== rcube_dms_password::SALT_LENGTH || strspn($s, rcube_dms_password::SALT_ALPHABET) !== strlen($s)) {
        $valid_chars = false;
    }
}

check('salt has correct length and alphabet', $valid_chars);
check('salts are not repeated across 200 calls', count($salts) > 190, count($salts) . ' unique');

$f = fixture();
$md5_before = md5_file($f);
$d = new CryptFailDriver($f);
$rc = $d->save('x', 'crypt-will-fail', ALICE);

check('crypt() failure returns PASSWORD_CRYPT_ERROR', $rc === PASSWORD_CRYPT_ERROR, "got {$rc}");
check('crypt() failure leaves file untouched', md5_file($f) === $md5_before);
check('failure string never written as a hash', !str_contains(file_get_contents($f), '*0'));
check('hash() returns null on crypt failure', (new CryptFailDriver($f))->hash('anything') === null);
unlink($f);

$d = new TestDriver('/nonexistent/path/postfix-accounts.cf');
check('unreadable file returns PASSWORD_CONNECT_ERROR', $d->save('x', 'y-password', ALICE) === PASSWORD_CONNECT_ERROR);

// ---------------------------------------------------------------- summary

echo "\n" . str_repeat('-', 60) . "\n";
echo $failed === 0
    ? "\033[32mAll {$passed} checks passed.\033[0m\n"
    : "\033[31m{$failed} failed\033[0m, {$passed} passed.\n";

exit($failed === 0 ? 0 : 1);
