<?php
/**
 * Deletes old submissions and CVs. A daily cron job on the server runs it:
 *   php includes/clean-up.php
 * The periods are in config.php ('keep_messages_months' and 'keep_cvs_months').
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('TB_FORMS', true);
$config = require __DIR__ . '/../config.php';
require __DIR__ . '/db.php';

try {
    $pdo = tb_db($config);
    if (!$pdo) {
        exit(0);   // the database is turned off, so nothing is kept
    }
    [$cvs, $messages] = tb_db_clean_up($pdo, (int) ($config['keep_cvs_months'] ?? 6), (int) ($config['keep_messages_months'] ?? 12));
    if ($cvs || $messages) {
        echo date('Y-m-d H:i') . " deleted $cvs CVs and $messages submissions" . PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Clean-up failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
