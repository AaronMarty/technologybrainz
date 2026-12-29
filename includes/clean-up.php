<?php
/**
 * Deletes old submissions and CVs. A daily cron job on the server runs it:
 *   php includes/clean-up.php
 * The admin panel (Settings) turns it on or off and sets the periods.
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
    $settings = tb_clean_up_settings($pdo);
    [$cvs, $messages] = $settings['on'] ? tb_db_clean_up($pdo, $settings['cv_months'], $settings['message_months']) : [0, 0];
    // The admin panel shows this, and warns when it gets old.
    tb_settings_save($pdo, ['clean_up_last_run' => time() . ",$cvs,$messages"]);
} catch (Throwable $e) {
    error_log('clean-up: ' . $e->getMessage());
    fwrite(STDERR, 'Clean-up failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
