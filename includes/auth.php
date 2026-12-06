<?php
// logowanie, sesja i kontrola dostępu.

// kody ról tak jak w kolumnie roles.code w bazie
const ROLA_OBYWATEL = 'citizen';
const ROLA_INSPEKTOR = 'inspector';
const ROLA_ADMIN = 'admin';
const ROLA_PRACOWNIK = 'staff';

// uprawnienia z tabeli permissions - panel zaplecza pokazuje i wpuszcza według nich, a nie według nazwy roli.
// dzięki temu pracownik obsługi i admin różnią się tylko wpisami w role_permissions, bez zmian w kodzie
const UPRAWNIENIA_PANELU = ['catalog.manage', 'users.manage', 'schedule.manage', 'reservation.manage_all', 'report.manage_all', 'audit.read'];

const SESJA_MAX_BEZCZYNNOSC = 30 * 60;  // wylogowanie po 30 min bez aktywności
const SESJA_ODNOWIENIE_ID = 15 * 60;     // nowy identyfikator sesji co 15 min (skradzione id szybciej przestaje działać)

// zwraca dane zalogowanego użytkownika (z listą ról i uprawnień) albo null.
// dane są wczytywane z bazy przy każdym żądaniu, a nie trzymane w sesji,
// więc zablokowanie konta albo zmiana roli działa od razu, a nie dopiero po ponownym logowaniu.
// przy okazji sprawdza odcisk hasła - po zmianie hasła stare sesje przestają działać
function aktualnyUzytkownik(): ?array
{
    // zapamiętane dla danego user_id, żeby nie pytać bazy kilka razy w jednym żądaniu
    // (static żyje do końca żądania; maRole/maUprawnienie wołają tę funkcję wielokrotnie)
    static $pamiec = ['id' => null, 'dane' => null];

    $id = $_SESSION['user_id'] ?? null;

    // zalogujUzytkownika zapisuje int, więc cokolwiek innego oznacza brak logowania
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

    // zmiana hasła (np. na innym urządzeniu) unieważnia wszystkie starsze sesje:
    // nowy hash ma nową sól, więc jego odcisk nie zgadza się z tym zapisanym w sesji przy logowaniu.
    // hash_equals porównuje w stałym czasie - zwykłe == kończy na pierwszym różnym znaku,
    // a po czasie odpowiedzi dałoby się zgadywać wartość znak po znaku
    if (!$wiersz || (int) $wiersz['is_active'] !== 1
        || !hash_equals($_SESSION['odcisk_hasla'] ?? '', odciskHasla($wiersz['password_hash']))) {
        wylogujUzytkownika();
        return null;
    }
    // hash nie jest potrzebny dalej, więc nie krąży po stronach
    unset($wiersz['password_hash']);

    // FETCH_COLUMN - zwykła lista kodów, np. ['citizen'], zamiast tablicy wierszy
    $role = db()->prepare(
        'SELECT r.code FROM roles r JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = :id'
    );
    $role->execute(['id' => $id]);
    $wiersz['roles'] = $role->fetchAll(PDO::FETCH_COLUMN);

    // uprawnienia ze wszystkich ról użytkownika; DISTINCT, bo dwie role mogą dawać to samo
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

// czy użytkownik ma którąkolwiek z podanych ról, np. maRole(ROLA_ADMIN, ROLA_PRACOWNIK).
// ...$role zbiera wszystkie argumenty w tablicę; array_intersect zwraca część wspólną
// z rolami użytkownika - niepusta znaczy, że co najmniej jedna rola pasuje
function maRole(string ...$role): bool
{
    $uzytkownik = aktualnyUzytkownik();
    return $uzytkownik !== null && array_intersect($role, $uzytkownik['roles']) !== [];
}

// to samo co maRole, tylko dla kodów uprawnień z role_permissions (wystarczy jedno z podanych)
function maUprawnienie(string ...$kody): bool
{
    $uzytkownik = aktualnyUzytkownik();
    return $uzytkownik !== null && array_intersect($kody, $uzytkownik['uprawnienia']) !== [];
}

// czy użytkownik ma dostęp do jakiejkolwiek części panelu administracyjnego.
// ... przed stałą rozpakowuje tablicę na osobne argumenty funkcji (spread)
function maDostepDoPanelu(): bool
{
    return maUprawnienie(...UPRAWNIENIA_PANELU);
}

// kontrola po stronie serwera na początku strony - wystarczy jedno z podanych uprawnień.
// niezalogowanego odsyła do logowania, zalogowanego bez uprawnienia kończy błędem 403
// (przekieruj i bladStrony mają typ never, więc dalszy kod strony się nie wykona)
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

// kontrola po stronie serwera - samo ukrycie linku w menu nic nie daje,
// bo adres strony można wpisać ręcznie
function wymagajRoli(string ...$role): void
{
    wymagajLogowania();

    if (!maRole(...$role)) {
        bladStrony(403, 'Nie masz uprawnień do tej strony.');
    }
}

// strona startowa po zalogowaniu: zaplecze, panel inspektora albo profil klienta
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

// skrót hasha hasła trzymany w sesji - samego hasha do sesji nie wkładamy
// (pliki sesji leżą na serwerze i nie powinno w nich być niczego, co pomaga łamać hasło).
// hash_hmac z kluczem daje 64 znaki hex; zmienia się przy każdej zmianie hasła
function odciskHasla(string $hash): string
{
    return hash_hmac('sha256', $hash, 'msygnalista-sesja');
}

// zapisuje w sesji odcisk aktualnego hasha; wołane przy logowaniu i po zmianie hasła w profilu,
// żeby bieżąca sesja została, a pozostałe (ze starym odciskiem) się wylogowały
function zapamietajOdciskHasla(int $id): void
{
    $zapytanie = db()->prepare('SELECT password_hash FROM users WHERE id = :id');
    $zapytanie->execute(['id' => $id]);
    $_SESSION['odcisk_hasla'] = odciskHasla((string) $zapytanie->fetchColumn());
}

// logowanie po sprawdzeniu hasła. session_regenerate_id(true) daje nowy identyfikator
// i usuwa starą sesję z serwera - jeśli ktoś wcześniej podrzucił ofierze znane sobie id
// (session fixation), po zalogowaniu to id jest już bezużyteczne
function zalogujUzytkownika(int $id): void
{
    session_regenerate_id(true);
    // czyścimy wszystko sprzed logowania (logowanie.php samo przenosi wybraną usługę)
    $_SESSION = [];
    $_SESSION['user_id'] = $id;
    zapamietajOdciskHasla($id);
    $_SESSION['ostatnia_aktywnosc'] = time();
    $_SESSION['odnowienie_id'] = time();
    // nowy token CSRF, bo stary zniknął razem z wyczyszczoną sesją
    csrfToken();
}

// czyści dane sesji, kasuje ciasteczko i niszczy sesję na serwerze
function wylogujUzytkownika(): void
{
    $_SESSION = [];

    // ciasteczko nadpisujemy pustym z datą w przeszłości - przeglądarka je usunie;
    // parametry muszą być te same co przy tworzeniu, inaczej przeglądarka uzna je za inne ciasteczko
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
    // od razu nowa, pusta sesja z nowym id - żeby po wylogowaniu dało się jeszcze
    // zapisać komunikat (np. "sesja wygasła") i token CSRF dla formularza logowania
    session_start();
    session_regenerate_id(true);
}

// wołane w init.php przy każdym żądaniu zalogowanego użytkownika:
// po 30 min bez aktywności wylogowuje, a co 15 min zmienia id sesji (to samo konto, nowe ciasteczko)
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

    // true = stary plik sesji jest usuwany, więc wykradzione wcześniej id przestaje działać
    if ($teraz - ($_SESSION['odnowienie_id'] ?? 0) > SESJA_ODNOWIENIE_ID) {
        session_regenerate_id(true);
        $_SESSION['odnowienie_id'] = $teraz;
    }

    $_SESSION['ostatnia_aktywnosc'] = $teraz;
}

// --- walidacja danych konta (rejestracja i profil) ---

const HASLO_MIN = 8;
const HASLO_MAX = 72; // bcrypt (PASSWORD_DEFAULT) bierze pod uwagę tylko 72 bajty, reszta byłaby ignorowana

// sprawdza imię, nazwisko, e-mail i telefon z formularza.
// zwraca [poprawione dane, błędy] - dane już znormalizowane (e-mail małymi literami, telefon bez spacji),
// klucze błędów = nazwy pól formularza, więc poleFormularza() pokaże błąd pod właściwym polem
function walidujDaneOsobowe(array $dane): array
{
    $bledy = [];
    // \p{L} to dowolna litera Unicode (też ą, ś, ż), flaga /u każe traktować tekst jako UTF-8;
    // pierwszy znak musi być literą, dalej mogą być spacje, apostrof i myślnik (np. O'Neil, Nowak-Kowalska)
    $wzorNazwy = "/^\p{L}[\p{L} '\-]*$/u";

    // mb_strlen liczy znaki, a nie bajty - "Łucja" ma 5 znaków, choć w UTF-8 zajmuje więcej bajtów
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

    // e-mail zawsze małymi literami, żeby Jan@x.pl i jan@x.pl nie były dwoma kontami;
    // 254 to maksymalna długość adresu według standardu
    $email = mb_strtolower($dane['email'] ?? '');
    if ($email === '') {
        $bledy['email'] = 'Podaj adres e-mail.';
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $bledy['email'] = 'Adres e-mail ma nieprawidłowy format.';
    }

    // telefon zapisujemy bez spacji, myślników i nawiasów, np. +48123456789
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

// sprawdza hasło i jego powtórzenie; zwraca tablicę błędów (pusta = w porządku).
// $pole to nazwa pola w formularzu (np. 'haslo_nowe' w profilu), błąd powtórzenia trafia pod $pole . '2'
function walidujHaslo(string $haslo, string $powtorzenie, string $pole = 'haslo'): array
{
    $bledy = [];

    // tu celowo strlen (bajty), bo limit 72 dotyczy bajtów - polska litera to 2 bajty
    if ($haslo === '') {
        $bledy[$pole] = 'Podaj hasło.';
    } elseif (strlen($haslo) < HASLO_MIN || strlen($haslo) > HASLO_MAX) {
        $bledy[$pole] = 'Hasło musi mieć od ' . HASLO_MIN . ' do ' . HASLO_MAX . ' znaków.';
    } elseif (!preg_match('/\p{L}/u', $haslo) || !preg_match('/\d/', $haslo)) {
        $bledy[$pole] = 'Hasło musi zawierać co najmniej jedną literę i jedną cyfrę.';
    }

    // zgodność sprawdzamy tylko, gdy samo hasło jest poprawne - nie ma sensu dawać dwóch błędów naraz
    if ($powtorzenie === '') {
        $bledy[$pole . '2'] = 'Powtórz hasło.';
    } elseif (!isset($bledy[$pole]) && !hash_equals($haslo, $powtorzenie)) {
        $bledy[$pole . '2'] = 'Hasła nie są takie same.';
    }

    return $bledy;
}

// czy e-mail ma już inne konto. $pominId - przy edycji profilu pomijamy własne konto;
// przy rejestracji leci 0, a takiego id w bazie nie ma, więc nic nie jest pomijane
function emailZajety(string $email, ?int $pominId = null): bool
{
    $zapytanie = db()->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
    $zapytanie->execute(['email' => $email, 'id' => $pominId ?? 0]);
    return $zapytanie->fetchColumn() !== false;
}

// --- limit prób logowania ---

const LOGOWANIE_MAX_PROB = 5;       // błędne próby na jeden e-mail (zgadywanie hasła do jednego konta)
const LOGOWANIE_MAX_PROB_IP = 20;   // błędne próby z jednego adresu IP (sprawdzanie wielu kont naraz)
const LOGOWANIE_BLOKADA_MIN = 15;   // na ile minut

// adres IP klienta w postaci binarnej do kolumny VARBINARY(16): inet_pton daje 4 bajty dla IPv4
// i 16 dla IPv6, więc obie wersje mieszczą się w jednej kolumnie. przy dziwnym adresie
// (inet_pton zwraca false) zapisujemy 0.0.0.0, żeby INSERT się nie wywrócił
function adresIpBinarnie(): string
{
    $ip = inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: '';
    return $ip !== '' ? $ip : str_repeat("\0", 4);
}

// czy logowanie ma być teraz zablokowane dla tego e-maila albo tego IP.
// liczy błędne próby z ostatnich 15 minut, przy czym dla e-maila tylko od ostatniego udanego logowania -
// właściciel, który w końcu wpisał dobre hasło, nie zostaje zablokowany przez swoje wcześniejsze pomyłki.
// oba liczniki w jednym zapytaniu (dwa podzapytania). :email1 i :email2 to ta sama wartość, ale przy
// wyłączonej emulacji PDO nie pozwala użyć tego samego nazwanego parametru dwa razy
function zaDuzoProbLogowania(string $email): bool
{
    // stała LOGOWANIE_BLOKADA_MIN jest liczbą z kodu, nie od użytkownika, więc doklejenie jej do SQL jest bezpieczne;
    // COALESCE z bardzo starą datą na wypadek, gdy udanego logowania jeszcze nie było (MAX zwraca wtedy NULL)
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

// zapisuje każdą próbę logowania (udaną też - od niej liczy się nowe okno dla e-maila)
function zapiszProbeLogowania(string $email, bool $udana): void
{
    db()->prepare('INSERT INTO login_attempts (email, ip_address, was_successful) VALUES (:email, :ip, :udana)')
        ->execute(['email' => $email, 'ip' => adresIpBinarnie(), 'udana' => (int) $udana]);
}

// --- jednorazowe linki z maili (reset hasła, potwierdzenie e-maila) ---

const TOKEN_RESET_MINUT = 60;
const TOKEN_POTWIERDZENIE_MINUT = 3 * 24 * 60;

// tworzy nowy token dla użytkownika i celu ('reset_password' albo 'verify_email'), zwraca go w postaci do linku.
// poprzednie niewykorzystane tokeny tego rodzaju przestają działać - ważny jest tylko link z ostatniego maila.
// w bazie zapisujemy tylko SHA-256 tokenu: kto wykradnie zawartość tabeli, nie zbuduje z niej działającego linku.
// zwykłe SHA-256 wystarcza (bez password_hash), bo token to 256 losowych bitów - nie da się go zgadnąć
// słownikiem, a stały skrót pozwala szukać tokenu zwykłym WHERE token_hash = ...
function utworzToken(int $userId, string $cel): string
{
    // random_bytes - kryptograficznie bezpieczny generator (rand/mt_rand są przewidywalne);
    // base64 w wersji do URL: + i / zamienione na - i _, bez znaków = na końcu
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $minut = $cel === 'reset_password' ? TOKEN_RESET_MINUT : TOKEN_POTWIERDZENIE_MINUT;

    // transakcja: unieważnienie starych i dodanie nowego dzieją się razem albo wcale
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE account_tokens SET used_at = NOW() WHERE user_id = :id AND purpose = :cel AND used_at IS NULL')
        ->execute(['id' => $userId, 'cel' => $cel]);
    // $minut pochodzi ze stałych, więc można go dokleić do INTERVAL; true w hash() = 32 surowe bajty do kolumny BINARY(32)
    $pdo->prepare(
        'INSERT INTO account_tokens (user_id, purpose, token_hash, expires_at)
         VALUES (:id, :cel, :hash, NOW() + INTERVAL ' . $minut . ' MINUTE)'
    )->execute(['id' => $userId, 'cel' => $cel, 'hash' => hash('sha256', $token, true)]);
    $pdo->commit();

    return $token;
}

// zwraca id użytkownika dla ważnego, nieużytego tokenu albo null. niczego nie zmienia,
// więc można go wołać przy samym wyświetleniu formularza (np. reset-hasla.php przed wpisaniem hasła).
// token z adresu hashujemy tak samo jak przy zapisie i szukamy skrótu; konto musi być aktywne
function sprawdzToken(string $token, string $cel): ?int
{
    // pusty albo podejrzanie długi napis odrzucamy od razu, bez pytania bazy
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

// oznacza token jako zużyty. zwraca false, gdy ktoś zdążył go użyć wcześniej (np. podwójne kliknięcie).
// warunek used_at IS NULL jest w samym UPDATE, więc baza wykonuje sprawdzenie i zapis naraz:
// z dwóch równoczesnych żądań tylko jedno zmieni wiersz (rowCount() === 1), drugie dostanie 0
function zuzyjToken(string $token, string $cel): bool
{
    $zapytanie = db()->prepare(
        'UPDATE account_tokens SET used_at = NOW()
         WHERE token_hash = :hash AND purpose = :cel AND used_at IS NULL AND expires_at > NOW()'
    );
    $zapytanie->execute(['hash' => hash('sha256', $token, true), 'cel' => $cel]);
    return $zapytanie->rowCount() === 1;
}
