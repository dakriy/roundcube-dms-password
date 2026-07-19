<?php

/**
 * Worker for the concurrency test. Changes one account's password in a shared file.
 * Invoked as: php concurrency_worker.php <file> <username> <password>
 */

define('PASSWORD_CRYPT_ERROR', 1);
define('PASSWORD_ERROR', 2);
define('PASSWORD_CONNECT_ERROR', 3);
define('PASSWORD_CONSTRAINT_VIOLATION', 5);
define('PASSWORD_SUCCESS', 0);

require __DIR__ . '/../plugin/drivers/dms.php';

class WorkerDriver extends rcube_dms_password
{
    public function __construct(private string $file) {}

    protected function config_file(): string
    {
        return $this->file;
    }
}

[, $file, $user, $pass] = $argv;

exit((new WorkerDriver($file))->save('x', $pass, $user));
