<?php
// dołączany na początku każdej strony w public/ - ustawia błędy, strefę czasu, sesję,
// nagłówki bezpieczeństwa i ładuje resztę plików z includes/.

// przy złym typie argumentu TypeError zamiast cichej konwersji; działa tylko dla wywołań
// zapisanych w tym pliku (PHP liczy strict_types osobno dla każdego pliku)
declare(strict_types=1);

// błędy idą do pliku storage/logs/app.log, użytkownik nie widzi szczegółów technicznych
// (ścieżek, zapytań SQL), które mogłyby pomóc atakującemu
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/logs/app.log');
error_reporting(E_ALL);

// wszystkie godziny wizyt są czasem polskim; db.php bierze stąd przesunięcie dla MySQL
date_default_timezone_set('Europe/Warsaw');

// adres katalogu public, np. "/mSygnalista/public" albo "" gdy public jest głównym katalogiem serwera.
// liczymy ścieżkę skryptu względem public/ (np. "/admin/index.php") i odcinamy ją z końca SCRIPT_NAME -
// dzięki temu BASE_URL wychodzi dobrze także dla stron w podkatalogach admin/, konto/
$publicDir = realpath(__DIR__ . '/../public');
$skrypt = realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '';
$wzgledna = str_starts_with($skrypt, $publicDir) ? substr($skrypt, strlen($publicDir)) : '';
// na Windowsie realpath daje backslashe, a w URL muszą być zwykłe ukośniki
$wzgledna = str_replace('\\', '/', $wzgledna);
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
// gdy się nie da dopasować, awaryjnie bierzemy katalog bieżącego skryptu
define('BASE_URL', $wzgledna !== '' && str_ends_with($scriptName, $wzgledna)
    ? substr($scriptName, 0, -strlen($wzgledna))
    : rtrim(dirname($scriptName), '/'));
// sprzątamy zmienne pomocnicze, żeby nie wisiały w zasięgu globalnym każdej strony
unset($publicDir, $skrypt, $wzgledna, $scriptName);

// sesja: use_strict_mode - PHP odrzuca identyfikator sesji, którego sam nie wygenerował,
// więc nie da się podrzucić ofierze z góry znanego id (session fixation)
ini_set('session.use_strict_mode', '1');
// id sesji tylko z ciasteczka, nigdy z adresu URL (?PHPSESSID=...), gdzie łatwo by wyciekł
ini_set('session.use_only_cookies', '1');
// sesja na serwerze żyje co najmniej tyle, co limit bezczynności w aplikacji (30 min)
ini_set('session.gc_maxlifetime', '1800');
session_name('msygnalista');
// lifetime 0 - ciasteczko znika po zamknięciu przeglądarki; httponly - JS go nie odczyta (XSS nie ukradnie sesji);
// secure - tylko przez HTTPS, gdy strona działa po HTTPS; samesite Lax - przeglądarka nie dołącza
// ciasteczka do POST-ów wysyłanych z obcych stron (dodatkowa warstwa obok tokenu CSRF)
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

// nosniff - przeglądarka nie zgaduje typu pliku (np. nie potraktuje tekstu jak skryptu)
header('X-Content-Type-Options: nosniff');
// strony nie da się osadzić w ramce na innej stronie (ochrona przed clickjackingiem)
header('X-Frame-Options: DENY');
// pełny adres w Referer tylko w obrębie naszej strony, na zewnątrz nic nie wychodzi
header('Referrer-Policy: same-origin');
// wyłączamy dostęp do kamery, mikrofonu, lokalizacji i płatności - strona ich nie potrzebuje
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
// okno otwarte z obcej strony nie dostanie referencji do naszego (window.opener)
header('Cross-Origin-Opener-Policy: same-origin');

// CSP: skrypty tylko z naszego serwera (bez inline), CSS i fonty dodatkowo z cdnjs (Font Awesome).
// nawet jak ktoś wstrzyknie <script> do strony, przeglądarka go nie wykona, bo inline jest zabroniony.
// style-src-attr dla wysokości słupków wykresu w panelu admina.
// form-action 'self' - formularze mogą wysyłać dane tylko do nas; frame-ancestors 'none' to nowsza wersja X-Frame-Options
header("Content-Security-Policy: default-src 'self'; script-src 'self'; "
    . "style-src 'self' https://cdnjs.cloudflare.com; style-src-attr 'unsafe-inline'; "
    . "font-src 'self' https://cdnjs.cloudflare.com; img-src 'self' data:; connect-src 'self'; "
    . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

// HSTS - przeglądarka przez rok sama przechodzi na HTTPS (bez szansy na przechwycenie po HTTP).
// wysyłamy tylko po HTTPS, bo przez HTTP przeglądarka i tak ten nagłówek ignoruje
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000');
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

// nieobsłużony wyjątek (np. brak połączenia z bazą) - wpis do logu i zwykły komunikat.
// set_exception_handler łapie każdy wyjątek, którego nie złapał żaden try/catch, zamiast pokazać "Fatal error"
set_exception_handler(function (Throwable $ex): void {
    error_log(get_class($ex) . ': ' . $ex->getMessage() . ' w ' . $ex->getFile() . ':' . $ex->getLine());

    // gdy część strony już poszła do przeglądarki, nie da się zmienić kodu HTTP ani dołożyć nagłówka,
    // więc tylko dopisujemy krótki komunikat
    if (headers_sent()) {
        echo '<p>Wystąpił błąd. Spróbuj ponownie później.</p>';
        return;
    }
    bladStrony(500, 'Wystąpił nieoczekiwany błąd. Spróbuj ponownie później.');
});

// przy każdym żądaniu: wylogowanie po bezczynności i okresowa zmiana id sesji (auth.php)
sprawdzWaznoscSesji();
