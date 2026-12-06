<?php
require_once __DIR__ . '/../includes/init.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

// link z maila otwierany GET-em. no-referrer jak przy resecie hasła - token z adresu nie wyjdzie w Referer.
// CSRF nie grozi, bo akcja wymaga sekretnego tokenu z maila, którego obca strona nie zna.
// najpierw sprawdzenie, potem warunkowe zużycie tokenu - przy podwójnym kliknięciu drugie żądanie
// dostanie false z zuzyjToken i komunikat o nieważnym linku
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$userId = sprawdzToken($token, 'verify_email');

if ($userId === null || !zuzyjToken($token, 'verify_email')) {
    komunikat('blad', 'Link potwierdzający jest nieprawidłowy albo wygasł. Po zalogowaniu możesz wysłać nowy w profilu.');
} else {
    db()->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = :id')->execute(['id' => $userId]);
    komunikat('sukces', 'Dziękujemy! Adres e-mail został potwierdzony.');
}

przekieruj(zalogowany() ? 'konto/profil.php' : 'logowanie.php');
