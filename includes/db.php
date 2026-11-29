<?php
function konfiguracja(): array
{
    static $config = null;
    return $config ??= require __DIR__ . '/../config/config.php';
}

// Jedno połączenie PDO na całe żądanie.
function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $config = konfiguracja();

        $pdo = new PDO(
            'mysql:host=' . $config['host'] . ';port=' . $config['port']
                . ';dbname=' . $config['database'] . ';charset=utf8mb4',
            $config['username'],
            $config['password'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        // baza liczy NOW() i CURDATE() w tej samej strefie co PHP (z uwzględnieniem czasu letniego)
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }

    return $pdo;
}
