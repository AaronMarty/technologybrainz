<?php
/**
 * Database connection (MySQL / MariaDB via PDO) and the queries used by
 * form-handler.php and the admin panel. Settings are in config.php ('db').
 */

if (!defined('TB_FORMS')) {
    http_response_code(403);
    exit;
}

if (!empty($config['timezone'])) {
    date_default_timezone_set($config['timezone']);
}

/** Returns the shared PDO connection, or null when the database is turned off in config.php. */
function tb_db(array $config): ?PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $db = $config['db'] ?? [];
    if (empty($db['enabled'])) {
        return null;
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $db['host'] ?? 'localhost', (int) ($db['port'] ?? 3306), $db['name'] ?? '', $db['charset'] ?? 'utf8mb4');
    $pdo = new PDO($dsn, (string) ($db['username'] ?? ''), (string) ($db['password'] ?? ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
    // Store dates in the same time zone as PHP (config.php 'timezone').
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    tb_db_migrate($pdo);   // creates or updates the tables automatically
    return $pdo;
}

/* ---------------- Migrations ----------------
   Every change to the database is a numbered file in includes/migrations/
   (001_create_tables.sql, 002_add_something.sql, ... or .php). Pending files run
   automatically, in order, the first time the database is used after an upload.
   Applied files are recorded in the tb_migrations table, so each runs only once. */

/** Migration files in includes/migrations, sorted by number: [version => path]. */
function tb_migration_files(): array
{
    $files = [];
    $found = array_merge(glob(__DIR__ . '/migrations/[0-9][0-9][0-9]_*.sql') ?: [], glob(__DIR__ . '/migrations/[0-9][0-9][0-9]_*.php') ?: []);
    foreach ($found as $path) {
        $files[pathinfo($path, PATHINFO_FILENAME)] = $path;
    }
    ksort($files, SORT_STRING);
    return $files;
}

/** Versions already applied to this database. */
function tb_migrations_applied(PDO $pdo): array
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS tb_migrations (
        version    VARCHAR(150) NOT NULL,
        applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (version)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    return $pdo->query('SELECT version FROM tb_migrations')->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Runs every pending migration. Returns the versions applied in this call.
 * A database lock makes sure two visitors arriving at once can't run the same migration twice.
 */
function tb_db_migrate(PDO $pdo): array
{
    $files = tb_migration_files();
    if (!array_diff(array_keys($files), tb_migrations_applied($pdo))) {
        return [];   // up to date: the normal case
    }

    if ((int) $pdo->query("SELECT GET_LOCK('tb_migrations', 30)")->fetchColumn() !== 1) {
        throw new RuntimeException('Another request is updating the database. Please try again.');
    }
    $ran = [];
    try {
        $applied = tb_migrations_applied($pdo);   // read again inside the lock
        foreach ($files as $version => $path) {
            if (in_array($version, $applied, true)) {
                continue;
            }
            try {
                if (substr($path, -4) === '.php') {
                    $migration = require $path;           // a .php migration returns function (PDO $pdo) { ... }
                    $migration($pdo);
                } else {
                    foreach (tb_sql_statements((string) file_get_contents($path)) as $statement) {
                        $pdo->exec($statement);
                    }
                }
            } catch (Throwable $e) {
                throw new RuntimeException('Database migration ' . $version . ' failed: ' . $e->getMessage(), 0, $e);
            }
            $pdo->prepare('INSERT INTO tb_migrations (version) VALUES (?)')->execute([$version]);
            $ran[] = $version;
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('tb_migrations')");
    }
    return $ran;
}

/** Splits an SQL file into statements (each ends with ; at the end of a line). Comment lines are skipped. */
function tb_sql_statements(string $sql): array
{
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', $sql))));
}

/** For .php migrations: true if a table already has a column. */
function tb_db_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

/** Largest single query the server accepts (MySQL max_allowed_packet), in bytes. */
function tb_db_max_packet(PDO $pdo): int
{
    return (int) $pdo->query('SELECT @@max_allowed_packet')->fetchColumn();
}

/**
 * Saves a submission (and its CV, if any). Returns the new id.
 * If the CV is larger than the database allows, the submission is still saved
 * and the reason is kept in cv_note (the CV is still attached to the email).
 */
function tb_db_save_submission(PDO $pdo, array $row, ?array $cv): int
{
    $columns = ['form_type', 'source_page', 'name', 'email', 'phone', 'company', 'service', 'start_time',
        'position', 'portfolio', 'message', 'ip_address', 'user_agent', 'cv_note'];
    $values = [];
    foreach ($columns as $column) {
        $values[$column] = (string) ($row[$column] ?? '');
    }

    $storeCv = false;
    if ($cv) {
        $limit = tb_db_max_packet($pdo);
        // The file is sent inside one query; leave room for the rest of the query.
        if (strlen($cv['data']) + 64 * 1024 > $limit) {
            $values['cv_note'] = sprintf('CV (%s) was emailed but not stored: the database accepts files up to about %s. Ask your host to raise max_allowed_packet.',
                tb_format_bytes(strlen($cv['data'])), tb_format_bytes(max(0, $limit - 64 * 1024)));
        } else {
            $storeCv = true;
        }
    }

    $pdo->beginTransaction();
    try {
        $sql = 'INSERT INTO tb_submissions (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')';
        $pdo->prepare($sql)->execute($values);
        $id = (int) $pdo->lastInsertId();
        if ($storeCv) {
            $stmt = $pdo->prepare('INSERT INTO tb_cv_files (submission_id, file_name, mime_type, file_size, content) VALUES (?, ?, ?, ?, ?)');
            $stmt->bindValue(1, $id, PDO::PARAM_INT);
            $stmt->bindValue(2, $cv['name']);
            $stmt->bindValue(3, $cv['type']);
            $stmt->bindValue(4, strlen($cv['data']), PDO::PARAM_INT);
            $stmt->bindValue(5, $cv['data'], PDO::PARAM_LOB);
            $stmt->execute();
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function tb_db_set_email_status(PDO $pdo, int $id, string $status, string $error = ''): void
{
    $pdo->prepare('UPDATE tb_submissions SET email_status = ?, email_error = ? WHERE id = ?')
        ->execute([$status, substr($error, 0, 255), $id]);
}

const TB_KEEP_MAX_MONTHS = 120;

/** Saves settings: [name => value]. */
function tb_settings_save(PDO $pdo, array $values): void
{
    $stmt = $pdo->prepare('INSERT INTO tb_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    foreach ($values as $name => $value) {
        $stmt->execute([$name, $value]);
    }
}

/** What the daily clean-up does, as set in the admin panel. Without a saved setting: on, 12 months, and 6 for CVs. */
function tb_clean_up_settings(PDO $pdo): array
{
    $saved = $pdo->query('SELECT name, value FROM tb_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $last = array_map('intval', explode(',', $saved['clean_up_last_run'] ?? ''));
    return [
        'on'             => ($saved['clean_up_on'] ?? '1') === '1',
        'message_months' => (int) ($saved['clean_up_message_months'] ?? 12),
        'cv_months'      => (int) ($saved['clean_up_cv_months'] ?? 6),
        'last_run'       => count($last) === 3 ? ['at' => $last[0], 'cvs' => $last[1], 'messages' => $last[2]] : null,
    ];
}

/** How many [CVs, submissions] the clean-up would delete now. */
function tb_db_clean_up_due(PDO $pdo, int $cvMonths, int $messageMonths): array
{
    $count = function (string $table, int $months) use ($pdo): int {
        return (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE created_at < NOW() - INTERVAL $months MONTH")->fetchColumn();
    };
    return [$count('tb_cv_files', $cvMonths), $count('tb_submissions', $messageMonths)];
}

/**
 * Deletes CVs and submissions older than the given months (a CV goes with its submission),
 * and sign-in attempts after a day.
 * Returns the number of [CVs, submissions] deleted. includes/clean-up.php runs it every day.
 */
function tb_db_clean_up(PDO $pdo, int $cvMonths, int $messageMonths): array
{
    if ($cvMonths < 1 || $messageMonths < 1) {
        throw new InvalidArgumentException('The number of months to keep submissions and CVs must be 1 or more.');
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE tb_submissions s JOIN tb_cv_files c ON c.submission_id = s.id SET s.cv_note = ?
            WHERE c.created_at < NOW() - INTERVAL ' . $cvMonths . ' MONTH')
            ->execute(['CV deleted after ' . $cvMonths . ' months.']);
        $cvs = $pdo->exec('DELETE FROM tb_cv_files WHERE created_at < NOW() - INTERVAL ' . $cvMonths . ' MONTH');
        $messages = $pdo->exec('DELETE FROM tb_submissions WHERE created_at < NOW() - INTERVAL ' . $messageMonths . ' MONTH');
        $pdo->exec('DELETE FROM tb_login_attempts WHERE attempted_at < NOW() - INTERVAL 1 DAY');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return [$cvs, $messages];
}

function tb_format_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' MB';
    }
    return max(1, (int) round($bytes / 1024)) . ' KB';
}
