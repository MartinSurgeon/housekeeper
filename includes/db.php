<?php
declare(strict_types=1);

/** One shared PDO connection to MySQL. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            db_unavailable();
        }
    }
    return $pdo;
}

/** Run a prepared statement and return it. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/** Shown when MySQL is off or the database was never imported. */
function db_unavailable(): never
{
    http_response_code(503);
    if (str_ends_with($_SERVER['SCRIPT_NAME'] ?? '', 'api.php')) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'The database is not reachable. Ask a supervisor to check the server.']);
        exit;
    }
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Database not reachable</title>'
        . '<body style="font:17px/1.5 system-ui,sans-serif;max-width:34rem;margin:3rem auto;padding:0 1.25rem">'
        . '<h1 style="font-size:1.5rem">The app can\'t reach its database</h1>'
        . '<p>Start MySQL in the XAMPP control panel. If this is the first run, import '
        . '<code>database/schema.sql</code> in phpMyAdmin, then check the settings in '
        . '<code>includes/config.php</code>.</p>';
    exit;
}
