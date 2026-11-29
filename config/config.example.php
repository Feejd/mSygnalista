<?php
// Skopiuj ten plik jako config.php i wpisz dane swojego serwera.
// config.php nie trafia do repozytorium (.gitignore).
return [
    'host' => '127.0.0.1',
    'port' => 8889,          // MAMP: 8889, XAMPP: 3306
    'database' => 'msygnalista',
    'username' => 'root',
    'password' => '',
    // losowy ciąg do skrótów w limitach (np. wynik: php -r "echo bin2hex(random_bytes(32));")
    'sekret' => 'zmien-na-losowy-ciag',
];
