<?php
declare(strict_types=1);

/**
 * PROVIDED — do not modify.
 * PDO connector. Uses SQLite by default (deterministic tests), MySQL if DB_DRIVER=mysql.
 */

/**
 * Return a PDO connection. A FRESH connection per request avoids stale
 * read snapshots between the test runner and the web server.
 */
function db(): PDO
{
    $driver = getenv('DB_DRIVER') ?: 'sqlite';

    if ($driver === 'mysql') {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $name = getenv('DB_NAME') ?: 'a5db';
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') ?: '';
        return new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    // sqlite (default) — fresh connection per request
    $path = getenv('DB_PATH') ?: sys_get_temp_dir() . '/itcs333_a5.sqlite';
    $fresh = !file_exists($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if ($fresh) {
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $schema = file_get_contents(__DIR__ . '/../schema.sql');
        $pdo->exec($schema);
        $seed = file_get_contents(__DIR__ . '/../seed.sql');
        $pdo->exec($seed);
    }
    return $pdo;
}
