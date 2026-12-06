<?php
// Bezpieczne wypisanie tekstu w HTML (ochrona przed XSS).
function e(?string $tekst): string
{
    return htmlspecialchars($tekst ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Adres względem katalogu public, działa też z podkatalogów (konto/, admin/).
function url(string $sciezka = ''): string
{
    return BASE_URL . '/' . ltrim($sciezka, '/');
}

function przekieruj(string $sciezka): never
{
    header('Location: ' . url($sciezka), true, 303);
    exit;
}

// Wartość z formularza jako tekst; tablice i brak pola dają pusty napis.
function pole(string $nazwa): string
{
    $wartosc = $_POST[$nazwa] ?? '';
    return is_string($wartosc) ? trim($wartosc) : '';
}

// --- CSRF ---

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfPole(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

function csrfPoprawny(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    return is_string($token) && hash_equals(csrfToken(), $token);
}

// --- Komunikaty po przekierowaniu ---

function komunikat(string $typ, string $tresc): void
{
    $_SESSION['komunikaty'][] = ['typ' => $typ, 'tresc' => $tresc];
}

function pobierzKomunikaty(): array
{
    $lista = $_SESSION['komunikaty'] ?? [];
    unset($_SESSION['komunikaty']);
    return $lista;
}

// Strona błędu bez szczegółów technicznych.
function bladStrony(int $kod, string $tresc): never
{
    http_response_code($kod);
    $naglowekBledu = 'Błąd ' . $kod;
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

// Pole formularza z etykietą i komunikatem błędu pod spodem.
// Dla type="password" dokłada przycisk pokaż/ukryj i nie wypisuje wartości.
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

// --- Oferta ---

// Aktywne usługi z aktywnej kategorii (widok v_oferta), opcjonalnie tylko z jednej kategorii.
// liczba_inspektorow = ilu aktywnych inspektorów wykonuje usługę.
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

function czyAktywnaUsluga(int $id): bool
{
    $zapytanie = db()->prepare(
        'SELECT 1 FROM services s JOIN service_categories c ON c.id = s.category_id
         WHERE s.id = :id AND s.is_active = 1 AND c.is_active = 1'
    );
    $zapytanie->execute(['id' => $id]);
    return $zapytanie->fetchColumn() !== false;
}

function cena(string $kwota): string
{
    return (float) $kwota == 0.0 ? 'Bezpłatna' : number_format((float) $kwota, 2, ',', ' ') . ' zł';
}

// --- Panel administratora ---

// Zakładki na górze każdej strony w admin/.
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

// Wpis do audit_logs (tabela tylko do dopisywania - pilnują tego triggery).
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

// --- Statusy rezerwacji ---

const STATUSY_REZERWACJI = [
    'pending' => 'Oczekująca',
    'confirmed' => 'Potwierdzona',
    'completed' => 'Zrealizowana',
    'cancelled' => 'Anulowana',
];

// Dozwolone zmiany statusu. Zrealizowanej i anulowanej wizyty już nie zmieniamy.
const PRZEJSCIA_STATUSOW = [
    'pending' => ['confirmed', 'cancelled'],
    'confirmed' => ['completed', 'cancelled'],
    'completed' => [],
    'cancelled' => [],
];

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

// Zmiana statusu z zapisem kto i dlaczego - historię dopisuje trigger w bazie.
// Zwraca komunikat błędu albo null, gdy się udało.
function zmienStatusRezerwacji(int $id, string $nowy, string $powod): ?string
{
    $pdo = db();
    $pdo->beginTransaction();

    // FOR UPDATE - dwie osoby nie zmienią statusu tej samej wizyty jednocześnie
    $zapytanie = $pdo->prepare('SELECT status_code, starts_at FROM reservations WHERE id = :id FOR UPDATE');
    $zapytanie->execute(['id' => $id]);
    $wizyta = $zapytanie->fetch();
    $obecny = $wizyta['status_code'] ?? false;

    if ($obecny === false) {
        $pdo->rollBack();
        return 'Nie znaleziono rezerwacji.';
    }
    if (!in_array($nowy, PRZEJSCIA_STATUSOW[$obecny] ?? [], true)) {
        $pdo->rollBack();
        return 'Nie można zmienić statusu z „' . STATUSY_REZERWACJI[$obecny] . '” na „'
            . (STATUSY_REZERWACJI[$nowy] ?? $nowy) . '”.';
    }

    // ta sama reguła dla inspektora i administratora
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

// --- Limity bez zapisywania IP ---

// Jednodniowy skrót adresu IP. Bez sekretu z config.php nie da się go odwrócić
// przez sprawdzenie wszystkich adresów, a następnego dnia ten sam adres ma inny skrót.
function kluczLimitu(): string
{
    $config = konfiguracja();
    $sekret = $config['sekret'] ?? hash('sha256', $config['password'] . $config['database']);
    return hash_hmac('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . date('Y-m-d'), $sekret, true);
}

function przekroczonyLimit(string $akcja, int $maks, int $sekund): bool
{
    $zapytanie = db()->prepare(
        'SELECT COUNT(*) FROM rate_limits
         WHERE action_code = :akcja AND key_hash = :klucz AND created_at > NOW() - INTERVAL ' . $sekund . ' SECOND'
    );
    $zapytanie->execute(['akcja' => $akcja, 'klucz' => kluczLimitu()]);
    return (int) $zapytanie->fetchColumn() >= $maks;
}

function zapiszLimit(string $akcja): void
{
    db()->prepare('INSERT INTO rate_limits (action_code, key_hash) VALUES (:akcja, :klucz)')
        ->execute(['akcja' => $akcja, 'klucz' => kluczLimitu()]);

    // co jakiś czas sprzątanie starych wpisów (także prób logowania sprzed miesiąca)
    if (random_int(1, 50) === 1) {
        db()->exec('DELETE FROM rate_limits WHERE created_at < NOW() - INTERVAL 1 DAY');
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 30 DAY');
    }
}
