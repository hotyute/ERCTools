<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/Database.php';

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "pdo_mysql is required for the PHP compatibility check.\n");
    exit(1);
}
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
try {
    // An intentionally nonexistent driver exercises option evaluation without
    // opening a database connection or touching any application data.
    (new ERCHub\Database(['dsn' => 'erc_compat_missing_driver:test', 'username' => '', 'password' => '']))->pdo();
    throw new LogicException('The invalid test DSN unexpectedly connected.');
} catch (RuntimeException $exception) {
    if (!$exception->getPrevious() instanceof PDOException
        || $exception->getMessage() !== 'The hub cannot reach its database right now.') {
        throw $exception;
    }
} finally {
    restore_error_handler();
}
echo "Shared database options are PHP-compatible without deprecation warnings.\n";
