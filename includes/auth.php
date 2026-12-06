<?php
// Logowanie, sesja i kontrola dostępu.

const ROLA_OBYWATEL = 'citizen';
const ROLA_INSPEKTOR = 'inspector';
const ROLA_ADMIN = 'admin';
const ROLA_PRACOWNIK = 'staff';

// Uprawnienia z tabeli permissions - panel zaplecza pokazuje i wpuszcza według nich, a nie według nazwy roli.
const UPRAWNIENIA_PANELU = ['catalog.manage', 'users.manage', 'schedule.manage', 'reservation.manage_all', 'report.manage_all', 'audit.read'];

const SESJA_MAX_BEZCZYNNOSC = 30 * 60;  // wylogowanie po 30 min bez aktywności
const SESJA_ODNOWIENIE_ID = 15 * 60;     // nowy identyfikator sesji co 15 min

// Dane zalogowanego użytkownika wczytywane z bazy przy każdym żądaniu,
// więc zablokowanie konta albo zmiana roli działa od razu.
function aktualnyUzytkownik(): ?array
{
    // zapamiętane dla danego user_id, żeby nie pytać bazy kilka razy w jednym żądaniu
    static $pamiec = ['id' => null, 'dane' => null];

    $id = $_SESSION['user_id'] ?? null;

    if (!is_int($id)) {
        return null;
    }
    if ($pamiec['id'] === $id) {
        return $pamiec['dane'];
    }

    $zapytanie = db()->prepare(
        'SELECT id, first_name, last_name, email, phone, is_active, email_verified_at, created_at, password_hash
         FROM users WHERE id = :id LIMIT 1'
    );
    $zapytanie->execute(['id' => $id]);
    $wiersz = $zapytanie->fetch();

    // zmiana hasła (np. na innym urządzeniu) unieważnia wszystkie starsze sesje
    if (!$wiersz || (int) $wiersz['is_active'] !== 1
        || !hash_equals($_SESSION['odcisk_hasla'] ?? '', odciskHasla($wiersz['password_hash']))) {
        wylogujUzytkownika();
        return null;
    }
    unset($wiersz['password_hash']);

    $role = db()->prepare(
        'SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = :id'
    );
    $role->execute(['id' => $id]);
    $wiersz['roles'] = $role->fetchAll(PDO::FETCH_COLUMN);

    $uprawnienia = db()->prepare(
        'SELECT DISTINCT p.code FROM permissions p
         JOIN role_permissions rp ON rp.permission_id = p.id
         JOIN user_roles ur ON ur.role_id = rp.role_id
         WHERE ur.user_id = :id'
    );
    $uprawnienia->execute(['id' => $id]);
    $wiersz['uprawnienia'] = $uprawnienia->fetchAll(PDO::FETCH_COLUMN);

    $pamiec = ['id' => $id, 'dane' => $wiersz];
    return $wiersz;
}

function zalogowany(): bool
{
    return aktualnyUzytkownik() !== null;
}

function maRole(string ...$role): bool
{
    $uzytkownik = aktualnyUzytkownik();
    return $uzytkownik !== null && array_intersect($role, $uzytkownik['roles']) !== [];
}

function maUprawnienie(string ...$kody): bool
{
    $uzytkownik = aktualnyUzytkownik();
    return $uzytkownik !== null && array_intersect($kody, $uzytkownik['uprawnienia']) !== [];
}

// Czy użytkownik ma dostęp do jakiejkolwiek części panelu administracyjnego.
function maDostepDoPanelu(): bool
{
    return maUprawnienie(...UPRAWNIENIA_PANELU);
}

// Kontrola po stronie serwera - wystarczy jedno z podanych uprawnień.
function wymagajUprawnienia(string ...$kody): void
{
    wymagajLogowania();

    if (!maUprawnienie(...$kody)) {
        bladStrony(403, 'Nie masz uprawnień do tej strony.');
    }
}

function wymagajLogowania(): void
{
    if (!zalogowany()) {
        komunikat('blad', 'Zaloguj się, aby przejść dalej.');
        przekieruj('logowanie.php');
    }
}

// Kontrola po stronie serwera - samo ukrycie linku nic nie daje.
function wymagajRoli(string ...$role): void
{
    wymagajLogowania();

    if (!maRole(...$role)) {
        bladStrony(403, 'Nie masz uprawnień do tej strony.');
    }
}

function panelUzytkownika(): string
{
    if (maDostepDoPanelu()) {
        return 'admin/index.php';
    }
    if (maRole(ROLA_INSPEKTOR)) {
        return 'inspektor/index.php';
    }
    return 'konto/profil.php';
}

// Skrót hasha hasła trzymany w sesji - samego hasha do sesji nie wkładamy.
function odciskHasla(string $hash): string
{
    return hash_hmac('sha256', $hash, 'msygnalista-sesja');
}

function zapamietajOdciskHasla(int $id): void
{
    $zapytanie = db()->prepare('SELECT password_hash FROM users WHERE id = :id');
    $zapytanie->execute(['id' => $id]);
    $_SESSION['odcisk_hasla'] = odciskHasla((string) $zapytanie->fetchColumn());
}

function zalogujUzytkownika(int $id): void
{
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['user_id'] = $id;
    zapamietajOdciskHasla($id);
    $_SESSION['ostatnia_aktywnosc'] = time();
    $_SESSION['odnowienie_id'] = time();
    csrfToken();
}

function wylogujUzytkownika(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $p['path'],
            'secure' => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'],
        ]);
    }

    session_destroy();
    session_start();
    session_regenerate_id(true);
}

function sprawdzWaznoscSesji(): void
{
    if (!isset($_SESSION['user_id'])) {
        return;
    }

    $teraz = time();

    if ($teraz - ($_SESSION['ostatnia_aktywnosc'] ?? 0) > SESJA_MAX_BEZCZYNNOSC) {
        wylogujUzytkownika();
        komunikat('blad', 'Sesja wygasła z powodu braku aktywności. Zaloguj się ponownie.');
        return;
    }

    if ($teraz - ($_SESSION['odnowienie_id'] ?? 0) > SESJA_ODNOWIENIE_ID) {
        session_regenerate_id(true);
        $_SESSION['odnowienie_id'] = $teraz;
    }

    $_SESSION['ostatnia_aktywnosc'] = $teraz;
}

// --- Walidacja danych konta (rejestracja i profil) ---

const HASLO_MIN = 8;
const HASLO_MAX = 72; // bcrypt bierze pod uwagę tylko 72 bajty

// Zwraca [poprawione dane, błędy]. Klucze błędów = nazwy pól formularza.
function walidujDaneOsobowe(array $dane): array
{
    $bledy = [];
    $wzorNazwy = "/^\p{L}[\p{L} '\-]*$/u";

    $imie = $dane['imie'] ?? '';
    if ($imie === '') {
        $bledy['imie'] = 'Podaj imię.';
    } elseif (mb_strlen($imie) < 2 || mb_strlen($imie) > 80 || !preg_match($wzorNazwy, $imie)) {
        $bledy['imie'] = 'Imię może zawierać tylko litery (2-80 znaków).';
    }

    $nazwisko = $dane['nazwisko'] ?? '';
    if ($nazwisko === '') {
        $bledy['nazwisko'] = 'Podaj nazwisko.';
    } elseif (mb_strlen($nazwisko) < 2 || mb_strlen($nazwisko) > 100 || !preg_match($wzorNazwy, $nazwisko)) {
        $bledy['nazwisko'] = 'Nazwisko może zawierać litery, spację i myślnik (2-100 znaków).';
    }

    $email = mb_strtolower($dane['email'] ?? '');
    if ($email === '') {
        $bledy['email'] = 'Podaj adres e-mail.';
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $bledy['email'] = 'Adres e-mail ma nieprawidłowy format.';
    }

    // telefon zapisujemy bez spacji i myślników, np. +48123456789
    $telefon = preg_replace('/[\s\-()]/', '', $dane['telefon'] ?? '');
    if ($telefon === '') {
        $bledy['telefon'] = 'Podaj numer telefonu.';
    } elseif (!preg_match('/^\+?[0-9]{9,15}$/', $telefon)) {
        $bledy['telefon'] = 'Numer telefonu powinien mieć 9-15 cyfr, np. 600 700 800 lub +48600700800.';
    }

    return [
        ['imie' => $imie, 'nazwisko' => $nazwisko, 'email' => $email, 'telefon' => $telefon],
        $bledy,
    ];
}

function walidujHaslo(string $haslo, string $powtorzenie, string $pole = 'haslo'): array
{
    $bledy = [];

    if ($haslo === '') {
        $bledy[$pole] = 'Podaj hasło.';
    } elseif (strlen($haslo) < HASLO_MIN || strlen($haslo) > HASLO_MAX) {
        $bledy[$pole] = 'Hasło musi mieć od ' . HASLO_MIN . ' do ' . HASLO_MAX . ' znaków.';
    } elseif (!preg_match('/\p{L}/u', $haslo) || !preg_match('/\d/', $haslo)) {
        $bledy[$pole] = 'Hasło musi zawierać co najmniej jedną literę i jedną cyfrę.';
    }

    if ($powtorzenie === '') {
        $bledy[$pole . '2'] = 'Powtórz hasło.';
    } elseif (!isset($bledy[$pole]) && !hash_equals($haslo, $powtorzenie)) {
        $bledy[$pole . '2'] = 'Hasła nie są takie same.';
    }

    return $bledy;
}

function emailZajety(string $email, ?int $pominId = null): bool
{
    $zapytanie = db()->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
    $zapytanie->execute(['email' => $email, 'id' => $pominId ?? 0]);
    return $zapytanie->fetchColumn() !== false;
}

// --- Limit prób logowania ---

const LOGOWANIE_MAX_PROB = 5;       // błędne próby na jeden e-mail
const LOGOWANIE_MAX_PROB_IP = 20;   // błędne próby z jednego adresu IP
const LOGOWANIE_BLOKADA_MIN = 15;   // na ile minut

function adresIpBinarnie(): string
{
    $ip = inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: '';
    return $ip !== '' ? $ip : str_repeat("\0", 4);
}

// Liczy błędne próby z ostatnich 15 minut, ale tylko od ostatniego udanego logowania.
function zaDuzoProbLogowania(string $email): bool
{
    $zapytanie = db()->prepare(
        'SELECT
            (SELECT COUNT(*) FROM login_attempts a
              WHERE a.email = :email1 AND a.was_successful = 0
                AND a.attempted_at > NOW() - INTERVAL ' . LOGOWANIE_BLOKADA_MIN . ' MINUTE
                AND a.attempted_at >= COALESCE((SELECT MAX(s.attempted_at) FROM login_attempts s
                                                 WHERE s.email = :email2 AND s.was_successful = 1), \'1000-01-01\')
            ) AS na_email,
            (SELECT COUNT(*) FROM login_attempts
              WHERE ip_address = :ip AND was_successful = 0
                AND attempted_at > NOW() - INTERVAL ' . LOGOWANIE_BLOKADA_MIN . ' MINUTE
            ) AS na_ip'
    );
    $zapytanie->execute(['email1' => $email, 'email2' => $email, 'ip' => adresIpBinarnie()]);
    $wynik = $zapytanie->fetch();

    return $wynik['na_email'] >= LOGOWANIE_MAX_PROB || $wynik['na_ip'] >= LOGOWANIE_MAX_PROB_IP;
}

function zapiszProbeLogowania(string $email, bool $udana): void
{
    db()->prepare('INSERT INTO login_attempts (email, ip_address, was_successful) VALUES (:email, :ip, :udana)')
        ->execute(['email' => $email, 'ip' => adresIpBinarnie(), 'udana' => (int) $udana]);
}

// --- Jednorazowe linki z maili (reset hasła, potwierdzenie e-maila) ---

const TOKEN_RESET_MINUT = 60;
const TOKEN_POTWIERDZENIE_MINUT = 3 * 24 * 60;

// Tworzy nowy token (poprzednie tego rodzaju przestają działać) i zwraca go w postaci do linku.
function utworzToken(int $userId, string $cel): string
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $minut = $cel === 'reset_password' ? TOKEN_RESET_MINUT : TOKEN_POTWIERDZENIE_MINUT;

    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE account_tokens SET used_at = NOW() WHERE user_id = :id AND purpose = :cel AND used_at IS NULL')
        ->execute(['id' => $userId, 'cel' => $cel]);
    $pdo->prepare(
        'INSERT INTO account_tokens (user_id, purpose, token_hash, expires_at)
         VALUES (:id, :cel, :hash, NOW() + INTERVAL ' . $minut . ' MINUTE)'
    )->execute(['id' => $userId, 'cel' => $cel, 'hash' => hash('sha256', $token, true)]);
    $pdo->commit();

    return $token;
}

// Zwraca id użytkownika dla ważnego, nieużytego tokenu albo null. Niczego nie zmienia.
function sprawdzToken(string $token, string $cel): ?int
{
    if ($token === '' || strlen($token) > 100) {
        return null;
    }
    $zapytanie = db()->prepare(
        'SELECT t.user_id FROM account_tokens t JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = :hash AND t.purpose = :cel AND t.used_at IS NULL AND t.expires_at > NOW() AND u.is_active = 1'
    );
    $zapytanie->execute(['hash' => hash('sha256', $token, true), 'cel' => $cel]);
    $id = $zapytanie->fetchColumn();
    return $id === false ? null : (int) $id;
}

// Oznacza token jako zużyty. Zwraca false, gdy ktoś zdążył go użyć wcześniej (np. podwójne kliknięcie).
function zuzyjToken(string $token, string $cel): bool
{
    $zapytanie = db()->prepare(
        'UPDATE account_tokens SET used_at = NOW()
         WHERE token_hash = :hash AND purpose = :cel AND used_at IS NULL AND expires_at > NOW()'
    );
    $zapytanie->execute(['hash' => hash('sha256', $token, true), 'cel' => $cel]);
    return $zapytanie->rowCount() === 1;
}
