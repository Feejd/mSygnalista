<?php
// bezpieczne wypisanie tekstu w HTML (ochrona przed XSS) - każdy tekst od użytkownika lub z bazy idzie przez e().
// ENT_QUOTES zamienia też ' i ", więc tekst nie wyrwie się z atrybutu typu value="...";
// ENT_SUBSTITUTE zamienia błędne bajty UTF-8 na znak zastępczy, zamiast zwrócić pusty napis
function e(?string $tekst): string
{
    return htmlspecialchars($tekst ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// adres względem katalogu public, działa też z podkatalogów (konto/, admin/) - BASE_URL liczy init.php
function url(string $sciezka = ''): string
{
    return BASE_URL . '/' . ltrim($sciezka, '/');
}

// przekierowanie i natychmiastowy koniec skryptu. typ never mówi, że funkcja nigdy nie wraca
// (zawsze exit), więc kod po przekieruj() się nie wykona. kod 303 każe przeglądarce
// pobrać nową stronę GET-em - odświeżenie po wysłaniu formularza nie wyśle go drugi raz
function przekieruj(string $sciezka): never
{
    header('Location: ' . url($sciezka), true, 303);
    exit;
}

// wartość z formularza jako tekst; tablice i brak pola dają pusty napis.
// ktoś może wysłać pole[]=x i wtedy w $_POST jest tablica - bez is_string trim() rzuciłby TypeError
function pole(string $nazwa): string
{
    $wartosc = $_POST[$nazwa] ?? '';
    return is_string($wartosc) ? trim($wartosc) : '';
}

// --- CSRF ---

// token CSRF zapisany w sesji, jeden na całą sesję; tworzony przy pierwszym użyciu.
// random_bytes(32) daje 32 losowe bajty z bezpiecznego generatora, bin2hex robi z nich 64 znaki hex.
// obca strona może kazać przeglądarce wysłać do nas formularz, ale nie zna tego tokenu
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// ukryte pole z tokenem do wstawienia w każdy formularz POST
function csrfPole(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

// czy token z formularza zgadza się z tym w sesji. is_string - na wypadek tablicy zamiast tekstu;
// hash_equals porównuje w stałym czasie, więc po czasie odpowiedzi nie da się zgadywać tokenu znak po znaku
function csrfPoprawny(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(csrfToken(), $token);
}

// --- komunikaty po przekierowaniu ---

// komunikat zapisany w sesji przeżyje przekierowanie i pokaże się na następnej stronie (tzw. flash)
function komunikat(string $typ, string $tresc): void
{
    $_SESSION['komunikaty'][] = ['typ' => $typ, 'tresc' => $tresc];
}

// zwraca komunikaty i od razu je usuwa, żeby po odświeżeniu nie pokazały się drugi raz
function pobierzKomunikaty(): array
{
    $lista = $_SESSION['komunikaty'] ?? [];
    unset($_SESSION['komunikaty']);
    return $lista;
}

// strona błędu bez szczegółów technicznych: ustawia kod HTTP (403, 404, 500...), rysuje stronę i kończy skrypt.
// typ never - po bladStrony() nic się już nie wykona, więc można jej użyć jako "stop" w kontroli dostępu
function bladStrony(int $kod, string $tresc): never
{
    http_response_code($kod);
    $naglowekBledu = 'Błąd ' . $kod;
    // $tytul odczytuje header.php (require widzi zmienne lokalne tej funkcji)
    $tytul = $naglowekBledu;
    require __DIR__ . '/header.php';
    ?>
    <section class="bg-white border border-gray-200 rounded-3xl p-6 sm:p-8 shadow-sm max-w-md mx-auto text-center">
        <div class="w-14 h-14 rounded-2xl bg-red-50 text-mobiRed flex items-center justify-center mx-auto mb-4">
            <i aria-hidden="true" class="fa-solid fa-lock text-2xl"></i>
        </div>
        <h1 class="text-xl font-extrabold text-gray-900 mb-2"><?= e($naglowekBledu) ?></h1>
        <p class="text-sm text-mobiTextMuted mb-6"><?= e($tresc) ?></p>
        <a href="<?= e(url('index.php')) ?>" class="inline-flex items-center gap-2 bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-xl text-sm transition">
            <i aria-hidden="true" class="fa-solid fa-house"></i> Strona główna
        </a>
    </section>
    <?php
    require __DIR__ . '/footer.php';
    exit;
}

// pole formularza z etykietą i komunikatem błędu pod spodem; zwraca gotowy HTML.
// dla type="password" dokłada przycisk pokaż/ukryj i nie wypisuje wartości (hasło nie wraca w kodzie strony).
// wszystko poza $atrybuty idzie przez e(); $atrybuty to stały tekst z kodu strony (np. required), nie od użytkownika
function poleFormularza(string $nazwa, string $etykieta, string $wartosc, array $bledy, string $typ = 'text', string $atrybuty = ''): string
{
    $id = 'pole-' . $nazwa;
    $blad = $bledy[$nazwa] ?? null;
    $html = '<div><label for="' . e($id) . '" class="block text-sm font-semibold mb-2">' . e($etykieta) . '</label>';
    $html .= '<div class="relative">';
    $html .= '<input type="' . e($typ) . '" id="' . e($id) . '" name="' . e($nazwa) . '" class="pole' . ($typ === 'password' ? ' pr-12' : '') . '" ' . $atrybuty;

    if ($typ !== 'password') {
        $html .= ' value="' . e($wartosc) . '"';
    }
    // aria-invalid i aria-describedby - czytnik ekranu powie, że pole ma błąd, i przeczyta jego treść
    if ($blad !== null) {
        $html .= ' aria-invalid="true" aria-describedby="' . e($id) . '-blad"';
    }
    $html .= '>';

    if ($typ === 'password') {
        $html .= '<button type="button" data-pokaz-haslo="' . e($id) . '" aria-pressed="false" aria-label="Pokaż hasło"'
            . ' class="absolute inset-y-0 right-0 px-4 text-gray-500 hover:text-mobiRed"><i class="fa-solid fa-eye"></i></button>';
    }
    $html .= '</div>';

    if ($blad !== null) {
        $html .= '<p id="' . e($id) . '-blad" class="blad-pola">' . e($blad) . '</p>';
    }

    return $html . '</div>';
}

// --- oferta ---

// aktywne usługi z aktywnej kategorii (widok v_oferta), opcjonalnie tylko z jednej kategorii.
// liczba_inspektorow = ilu aktywnych inspektorów wykonuje usługę.
// WHERE dokładamy tylko wtedy, gdy podano kategorię; sama wartość i tak idzie jako parametr :kategoria
function aktywneUslugi(?int $kategoriaId = null): array
{
    $sql = 'SELECT * FROM v_oferta';
    $parametry = [];

    if ($kategoriaId !== null) {
        $sql .= ' WHERE category_id = :kategoria';
        $parametry['kategoria'] = $kategoriaId;
    }

    $zapytanie = db()->prepare($sql . ' ORDER BY category_name, name');
    $zapytanie->execute($parametry);
    return $zapytanie->fetchAll();
}

// czy usługę można zamówić: sama usługa i jej kategoria muszą być aktywne
// (sprawdzamy po stronie serwera, bo id usługi przychodzi z formularza i może być dowolne)
function czyAktywnaUsluga(int $id): bool
{
    $zapytanie = db()->prepare(
        'SELECT 1 FROM services s JOIN service_categories c ON c.id = s.category_id
         WHERE s.id = :id AND s.is_active = 1 AND c.is_active = 1'
    );
    $zapytanie->execute(['id' => $id]);
    return $zapytanie->fetchColumn() !== false;
}

// cena z bazy (DECIMAL przychodzi z PDO jako tekst) w polskim formacie: "150,00 zł", a 0 jako "Bezpłatna"
function cena(string $kwota): string
{
    return (float) $kwota == 0.0 ? 'Bezpłatna' : number_format((float) $kwota, 2, ',', ' ') . ' zł';
}

// --- panel administratora ---

// zakładki na górze każdej strony w admin/; pokazuje tylko te, do których użytkownik ma uprawnienie.
// to tylko wygoda - każda strona w admin/ i tak sama sprawdza uprawnienie po stronie serwera
function menuAdmina(string $aktywna): string
{
    // plik => [nazwa, ikona, wymagane uprawnienie]; zakładki bez uprawnienia nie są pokazywane
    $wszystkie = [
        'index.php' => ['Start', 'fa-gauge', null],
        'kategorie.php' => ['Kategorie', 'fa-folder-tree', 'catalog.manage'],
        'uslugi.php' => ['Usługi', 'fa-list-check', 'catalog.manage'],
        'inspektorzy.php' => ['Inspektorzy', 'fa-user-tie', 'users.manage'],
        'harmonogram.php' => ['Harmonogram', 'fa-clock', 'schedule.manage'],
        'rezerwacje.php' => ['Zamówienia', 'fa-calendar-days', 'reservation.manage_all'],
        'uzytkownicy.php' => ['Użytkownicy', 'fa-users', 'users.manage'],
        'zgloszenia.php' => ['Zgłoszenia', 'fa-file-shield', 'report.manage_all'],
        'audyt.php' => ['Log', 'fa-clock-rotate-left', 'audit.read'],
        'maile.php' => ['Maile', 'fa-envelope', 'audit.read'],
    ];
    $zakladki = [];
    // [$nazwa, $ikona, $uprawnienie] w foreach od razu rozpakowuje tablicę na trzy zmienne
    foreach ($wszystkie as $plik => [$nazwa, $ikona, $uprawnienie]) {
        if ($uprawnienie === null || maUprawnienie($uprawnienie)) {
            $zakladki[$plik] = [$nazwa, $ikona];
        }
    }

    $html = '<nav class="flex flex-wrap gap-2 mb-6" aria-label="Panel administratora">';
    foreach ($zakladki as $plik => [$nazwa, $ikona]) {
        $klasa = $plik === $aktywna
            ? 'bg-gray-900 text-white border-gray-900'
            : 'bg-white text-gray-700 border-gray-200 hover:border-gray-300';
        $html .= '<a href="' . e(url('admin/' . $plik)) . '" class="text-xs font-semibold px-4 py-2 rounded-xl border transition inline-flex items-center gap-2 ' . $klasa . '"'
            . ($plik === $aktywna ? ' aria-current="page"' : '') . '>'
            . '<i aria-hidden="true" class="fa-solid ' . e($ikona) . '"></i>' . e($nazwa) . '</a>';
    }
    return $html . '</nav>';
}

// wpis do audit_logs: kto (zalogowany użytkownik), co zrobił, na jakim obiekcie i opis.
// tabela tylko do dopisywania - triggery w bazie blokują UPDATE i DELETE, więc nawet admin
// nie zatrze śladów z poziomu aplikacji. opis przycinamy do 1000 znaków (mb_substr nie tnie polskiej litery w pół)
function zapiszAudyt(string $akcja, string $encja, int $encjaId, string $opis): void
{
    db()->prepare(
        'INSERT INTO audit_logs (actor_id, action_code, entity_type, entity_id, description)
         VALUES (:kto, :akcja, :encja, :id, :opis)'
    )->execute([
        'kto' => aktualnyUzytkownik()['id'],
        'akcja' => $akcja,
        'encja' => $encja,
        'id' => $encjaId,
        'opis' => mb_substr($opis, 0, 1000),
    ]);
}

// --- statusy rezerwacji ---

// kod statusu w bazie => nazwa do wyświetlenia
const STATUSY_REZERWACJI = [
    'pending' => 'Oczekująca',
    'confirmed' => 'Potwierdzona',
    'completed' => 'Zrealizowana',
    'cancelled' => 'Anulowana',
];

// dozwolone zmiany statusu (prosta maszyna stanów): z danego statusu można przejść tylko do wymienionych.
// zrealizowanej i anulowanej wizyty już nie zmieniamy, stąd puste listy
const PRZEJSCIA_STATUSOW = [
    'pending' => ['confirmed', 'cancelled'],
    'confirmed' => ['completed', 'cancelled'],
    'completed' => [],
    'cancelled' => [],
];

// kolorowy znaczek ze statusem do tabel; nieznany kod pokazuje się szaro, po prostu jako tekst
function znaczekStatusu(string $kod): string
{
    $kolory = [
        'pending' => 'bg-amber-50 text-amber-700',
        'confirmed' => 'bg-blue-50 text-blue-700',
        'completed' => 'bg-emerald-50 text-emerald-700',
        'cancelled' => 'bg-gray-100 text-gray-600',
    ];
    return '<span class="text-xs font-semibold px-2 py-1 rounded-lg whitespace-nowrap ' . ($kolory[$kod] ?? 'bg-gray-100') . '">'
        . e(STATUSY_REZERWACJI[$kod] ?? $kod) . '</span>';
}

// zmiana statusu z zapisem kto i dlaczego - historię dopisuje trigger w bazie (z changed_by i change_reason).
// zwraca komunikat błędu albo null, gdy się udało.
// całość w transakcji: odczyt statusu, sprawdzenie reguł i zapis są jedną operacją;
// przy każdym błędzie rollBack zwalnia blokadę i nic nie zostaje zmienione
function zmienStatusRezerwacji(int $id, string $nowy, string $powod): ?string
{
    $pdo = db();
    $pdo->beginTransaction();

    // FOR UPDATE blokuje ten wiersz do końca transakcji - druga osoba zmieniająca tę samą wizytę
    // czeka i potem widzi już nowy status, więc np. nie da się jednocześnie potwierdzić i anulować
    $zapytanie = $pdo->prepare('SELECT status_code, starts_at FROM reservations WHERE id = :id FOR UPDATE');
    $zapytanie->execute(['id' => $id]);
    $wizyta = $zapytanie->fetch();
    // fetch() zwraca false, gdy nie ma wiersza; false['status_code'] daje null, a ?? zamienia go na false
    $obecny = $wizyta['status_code'] ?? false;

    if ($obecny === false) {
        $pdo->rollBack();
        return 'Nie znaleziono rezerwacji.';
    }
    // in_array z true porównuje ściśle (===), bez luźnych konwersji typów
    if (!in_array($nowy, PRZEJSCIA_STATUSOW[$obecny] ?? [], true)) {
        $pdo->rollBack();
        return 'Nie można zmienić statusu z „' . STATUSY_REZERWACJI[$obecny] . '” na „'
            . (STATUSY_REZERWACJI[$nowy] ?? $nowy) . '”.';
    }

    // ta sama reguła dla inspektora i administratora: zrealizować można dopiero po rozpoczęciu,
    // a potwierdzić tylko przed terminem (starts_at jest w czasie polskim, tak jak time() po ustawieniu strefy)
    $rozpoczeta = strtotime($wizyta['starts_at']) <= time();
    if ($nowy === 'completed' && !$rozpoczeta) {
        $pdo->rollBack();
        return 'Wizytę można oznaczyć jako zrealizowaną dopiero po jej rozpoczęciu.';
    }
    if ($nowy === 'confirmed' && $rozpoczeta) {
        $pdo->rollBack();
        return 'Nie można potwierdzić wizyty, której termin już minął. Możesz ją anulować.';
    }

    $pdo->prepare(
        'UPDATE reservations SET status_code = :status, changed_by = :kto, change_reason = :powod WHERE id = :id'
    )->execute(['status' => $nowy, 'kto' => aktualnyUzytkownik()['id'], 'powod' => $powod, 'id' => $id]);
    $pdo->commit();

    return null;
}

// --- limity bez zapisywania IP ---

// jednodniowy skrót adresu IP do limitów (formularze bez logowania, reset hasła itp.).
// hash_hmac to skrót z tajnym kluczem: bez sekretu z config.php nie da się go odwrócić
// przez przeliczenie wszystkich ~4 mld adresów IPv4, a dopisana data sprawia, że następnego dnia
// ten sam adres ma inny skrót - nie da się śledzić jednej osoby przez wiele dni.
// zwraca 32 surowe bajty (ostatni argument true) do kolumny BINARY(32)
function kluczLimitu(): string
{
    $config = konfiguracja();
    // awaryjny sekret z danych bazy, gdyby w config.php zabrakło klucza 'sekret'
    $sekret = $config['sekret'] ?? hash('sha256', $config['password'] . $config['database']);
    return hash_hmac('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . date('Y-m-d'), $sekret, true);
}

// czy z tego adresu było już $maks akcji danego rodzaju w ostatnich $sekund sekundach.
// $sekund to liczba z kodu strony (typ int), dlatego można ją dokleić do INTERVAL
function przekroczonyLimit(string $akcja, int $maks, int $sekund): bool
{
    $zapytanie = db()->prepare(
        'SELECT COUNT(*) FROM rate_limits
         WHERE action_code = :akcja AND key_hash = :klucz AND created_at > NOW() - INTERVAL ' . $sekund . ' SECOND'
    );
    $zapytanie->execute(['akcja' => $akcja, 'klucz' => kluczLimitu()]);
    return (int) $zapytanie->fetchColumn() >= $maks;
}

// zapisuje jedno wykonanie akcji do licznika limitu
function zapiszLimit(string $akcja): void
{
    db()->prepare('INSERT INTO rate_limits (action_code, key_hash) VALUES (:akcja, :klucz)')
        ->execute(['akcja' => $akcja, 'klucz' => kluczLimitu()]);

    // co jakiś czas sprzątanie starych wpisów (także prób logowania sprzed miesiąca).
    // średnio raz na 50 zapisów (random_int), żeby nie robić DELETE przy każdym żądaniu i obejść się bez crona;
    // wpisy starsze niż dzień i tak już nic nie znaczą, bo skrót IP zmienia się codziennie
    if (random_int(1, 50) === 1) {
        db()->exec('DELETE FROM rate_limits WHERE created_at < NOW() - INTERVAL 1 DAY');
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 30 DAY');
    }
}
