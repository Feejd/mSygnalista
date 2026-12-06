<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/zgloszenia.php';

// załączniki leżą poza katalogiem public - jedyna droga do nich prowadzi przez ten plik.
// wpuszczamy inspektora (czy ma dostęp do konkretnej sprawy, sprawdza niżej zgloszenieDlaPracownika)
// albo osobę z uprawnieniem report.manage_all; niezalogowany trafi do logowania, reszta dostaje 403
if (!maRole(ROLA_INSPEKTOR)) {
    wymagajUprawnienia('report.manage_all');
}

// FILTER_VALIDATE_INT z min_range 1 - tekst, liczba ujemna czy tablica dają false, czyli id 0
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

$zapytanie = db()->prepare(
    'SELECT id, report_id, storage_key, original_name, mime_type, size_bytes FROM report_attachments WHERE id = :id'
);
$zapytanie->execute(['id' => $id]);
$plik = $zapytanie->fetch();

// brak pliku i brak dostępu dają ten sam błąd 404 - nie zdradzamy, że załącznik istnieje,
// więc zgadywaniem kolejnych id nie da się sprawdzić, czy do cudzej sprawy są pliki.
// typ spoza białej listy też odpada, bo niżej idzie do nagłówka Content-Type
if (!$plik || zgloszenieDlaPracownika((int) $plik['report_id']) === null || !isset(ZALACZNIKI_TYPY[$plik['mime_type']])) {
    bladStrony(404, 'Nie znaleziono pliku.');
}

$katalog = realpath(ZALACZNIKI_KATALOG);
$sciezka = realpath(ZALACZNIKI_KATALOG . '/' . $plik['storage_key']);

// ochrona przed ../ w kluczu - plik musi leżeć w katalogu załączników.
// realpath zamienia ścieżkę na prawdziwą (rozwiązuje ../ i dowiązania) albo daje false, gdy pliku nie ma.
// gdyby storage_key zawierał np. ../../config/config.php, wynik nie zaczynałby się od katalogu załączników.
// separator na końcu, żeby nie przeszedł sąsiedni katalog o nazwie zaczynającej się tak samo.
// brak pliku na dysku to błąd po naszej stronie - trafia do logu, a użytkownik widzi to samo 404
if ($sciezka === false || $katalog === false || !str_starts_with($sciezka, $katalog . DIRECTORY_SEPARATOR) || !is_file($sciezka)) {
    error_log('Brak pliku załącznika #' . $plik['id']);
    bladStrony(404, 'Nie znaleziono pliku.');
}

// każde pobranie dowodu zostaje w logu audytu (kto i który plik)
zapiszAudyt('report.attachment_download', 'report_attachments', (int) $plik['id'],
    'Pobranie załącznika do zgłoszenia #' . $plik['report_id']);

// w nazwie zostają tylko litery, cyfry, kropka, myślnik i podkreślnik - cudzysłów albo znak nowej linii
// z oryginalnej nazwy mógłby rozbić nagłówek HTTP
$nazwa = preg_replace('/[^\w.\-]+/u', '_', $plik['original_name']);

// attachment wymusza pobranie zamiast otwarcia w przeglądarce. filename to bezpieczna nazwa ASCII,
// filename* (RFC 5987) podaje oryginalną nazwę zakodowaną w UTF-8 dla przeglądarek, które to rozumieją.
// CSP sandbox: gdyby plik jednak otworzył się w karcie, działa jak w izolowanej ramce bez skryptów,
// a nosniff z init.php nie pozwala przeglądarce zgadywać innego typu niż podany.
// no-store - dowód ze zgłoszenia nie zostaje w pamięci podręcznej przeglądarki ani serwerów pośrednich
header('Content-Type: ' . $plik['mime_type']);
header('Content-Length: ' . filesize($sciezka));
header("Content-Disposition: attachment; filename=\"zalacznik-{$plik['id']}." . ZALACZNIKI_TYPY[$plik['mime_type']]
    . "\"; filename*=UTF-8''" . rawurlencode($nazwa));
header('Content-Security-Policy: sandbox');
header('Cache-Control: private, no-store');
readfile($sciezka);
