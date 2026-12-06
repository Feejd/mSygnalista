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

    // pełny adres strony do linków w mailach (bez / na końcu)
    'adres_strony' => 'http://localhost:8888/mSygnalista-sklep/public',

    // SMTP do wysyłki maili (np. Brevo: smtp-relay.brevo.com, port 587).
    // Puste 'host' = tryb pokazowy: maile nie wychodzą, treść widać w panelu admina (Maile).
    'smtp' => [
        'host' => '',
        'port' => 587,
        'szyfrowanie' => 'tls',      // tls (STARTTLS, port 587) albo ssl (port 465)
        'uzytkownik' => '',
        'haslo' => '',
        'nadawca_email' => '',       // adres potwierdzony u dostawcy SMTP
        'nadawca_nazwa' => 'mSygnalista',
    ],
];
