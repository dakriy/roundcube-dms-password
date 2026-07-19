<?php

/**
 * Concurrency test: many simultaneous password changes against one file.
 *
 * Without flock, a read-modify-write race silently drops writes — the last writer
 * wins with a copy of the file it read before the others committed. This asserts
 * every write survives and the file is never corrupted.
 */

$accounts = [
    'alice@example.test',
    'bob@example.test',
    'carol@example.test',
    'dave@example.test',
    'erin@example.test',
    'frank@example.test',
];

$rounds = 6;
$failed = 0;
$passed = 0;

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

echo "\n\033[1mConcurrency\033[0m\n";

for ($round = 1; $round <= $rounds; $round++) {
    $file = tempnam(sys_get_temp_dir(), 'dmsconc');
    copy(__DIR__ . '/fixtures/postfix-accounts.cf', $file);

    // Launch one process per account, all writing the same file at once.
    $procs = [];
    $expected = [];

    foreach ($accounts as $i => $user) {
        $pw = "concurrent-pw-{$round}-{$i}";
        $expected[$user] = $pw;

        $procs[$user] = proc_open(
            ['php', __DIR__ . '/concurrency_worker.php', $file, $user, $pw],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        foreach ($pipes as $p) {
            fclose($p);
        }
    }

    $exits = [];
    foreach ($procs as $user => $proc) {
        $exits[$user] = proc_close($proc);
    }

    $content = file_get_contents($file);
    $lines = explode("\n", $content);

    $all_success = !array_filter($exits, fn($e) => $e !== 0);
    $line_count_ok = count($lines) === count($accounts) + 1;
    $account_count_ok = substr_count($content, '@example.test|') === count($accounts);

    // The real assertion: every concurrent write survived, none was clobbered.
    $all_verified = true;
    $lost = [];

    foreach ($expected as $user => $pw) {
        $line = null;
        foreach ($lines as $l) {
            if (str_starts_with($l, $user . '|')) {
                $line = $l;
                break;
            }
        }

        if ($line === null) {
            $all_verified = false;
            $lost[] = "{$user}: line missing";
            continue;
        }

        $hash = preg_replace('/^\{[A-Z0-9-]+\}/', '', explode('|', $line, 2)[1]);
        if (crypt($pw, $hash) !== $hash) {
            $all_verified = false;
            $lost[] = "{$user}: password did not survive";
        }
    }

    $ok = $all_success && $line_count_ok && $account_count_ok && $all_verified;
    check(
        "round {$round}: " . count($accounts) . ' concurrent writers, all writes survive',
        $ok,
        implode('; ', $lost) ?: ($line_count_ok ? '' : 'line count ' . count($lines))
    );

    unlink($file);
}

echo "\n" . str_repeat('-', 60) . "\n";
echo $failed === 0
    ? "\033[32mAll {$passed} concurrency checks passed.\033[0m\n"
    : "\033[31m{$failed} failed\033[0m, {$passed} passed.\n";

exit($failed === 0 ? 0 : 1);
