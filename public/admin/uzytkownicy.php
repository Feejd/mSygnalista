<?php
require_once __DIR__ . '/../../includes/init.php';
header('Cache-Control: no-store');

wymagajUprawnienia('users.manage');

const UZYTKOWNIKOW_NA_STRONE = 20;
const NAZWY_ROL = [ROLA_OBYWATEL => 'Obywatel', ROLA_INSPEKTOR => 'Inspektor', ROLA_PRACOWNIK => 'Pracownik obsługi', ROLA_ADMIN => 'Administrator'];

// id zalogowanego admina - do sprawdzeń, czego nie wolno robić z własnym kontem
$ja = (int) aktualnyUzytkownik()['id'];

// edycja danych klienta: uzytkownicy.php?edytuj=ID (formularz nad listą).
// id przychodzi z GET (wejście z listy) albo z POST (zapis formularza)
$edytowany = null;
$daneEdycji = [];
$bledyEdycji = [];
$idEdycji = filter_var($_GET['edytuj'] ?? $_POST['edytuj'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

if ($idEdycji !== null) {
    $zapytanie = db()->prepare('SELECT id, first_name, last_name, email, phone, email_verified_at FROM users WHERE id = :id');
    $zapytanie->execute(['id' => $idEdycji]);
    $edytowany = $zapytanie->fetch() ?: null;

    if ($edytowany === null) {
        bladStrony(404, 'Nie znaleziono użytkownika.');
    }
    // swoje dane admin zmienia w profilu, jak każdy użytkownik
    if ((int) $edytowany['id'] === $ja) {
        przekieruj('konto/profil.php');
    }
    $daneEdycji = ['imie' => $edytowany['first_name'], 'nazwisko' => $edytowany['last_name'],
        'email' => $edytowany['email'], 'telefon' => $edytowany['phone']];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && pole('akcja') === 'zapisz' && $edytowany !== null) {
    if (!csrfPoprawny()) {
        bladStrony(403, 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.');
    }

    // ta sama walidacja co przy rejestracji i w profilu
    [$daneEdycji, $bledyEdycji] = walidujDaneOsobowe([
        'imie' => pole('imie'), 'nazwisko' => pole('nazwisko'), 'email' => pole('email'), 'telefon' => pole('telefon'),
    ]);
    // emailZajety z pominięciem edytowanego konta - pozostawienie tego samego adresu to nie konflikt
    if (!isset($bledyEdycji['email']) && emailZajety($daneEdycji['email'], (int) $edytowany['id'])) {
        $bledyEdycji['email'] = 'Ten adres e-mail jest już używany przez inne konto.';
    }

    if (!$bledyEdycji) {
        // klucze $daneEdycji (imie, nazwisko, email, telefon) to dokładnie nazwy parametrów zapytania.
        // zmieniony e-mail trigger w bazie normalizuje i zeruje email_verified_at - nowy adres trzeba potwierdzić
        db()->prepare('UPDATE users SET first_name = :imie, last_name = :nazwisko, email = :email, phone = :telefon WHERE id = :id')
            ->execute($daneEdycji + ['id' => $edytowany['id']]);
        zapiszAudyt('user.update', 'users', (int) $edytowany['id'],
            'Edycja danych konta: ' . $daneEdycji['imie'] . ' ' . $daneEdycji['nazwisko']
            . ($daneEdycji['email'] !== $edytowany['email'] ? ' (zmiana e-maila z ' . $edytowany['email'] . ')' : ''));
        komunikat('sukces', 'Zapisano dane konta.' . ($daneEdycji['email'] !== $edytowany['email'] ? ' Nowy adres wymaga ponownego potwierdzenia.' : ''));
        przekieruj('admin/uzytkownicy.php?szukaj=' . urlencode($daneEdycji['email']));
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfPoprawny()) {
        bladStrony(403, 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.');
    }

    $akcja = pole('akcja');
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    // powrot to sama część ?zapytanie adresu listy (filtry, strona). musi zaczynać się od ?, więc po doklejeniu
    // do admin/uzytkownicy.php nie da się z niego zrobić przekierowania na obcą stronę (open redirect)
    $powrot = is_string($_POST['powrot'] ?? null) && str_starts_with($_POST['powrot'], '?') ? $_POST['powrot'] : '';

    $zapytanie = db()->prepare('SELECT id, first_name, last_name, is_active FROM users WHERE id = :id');
    $zapytanie->execute(['id' => $id]);
    $kto = $zapytanie->fetch();

    if (!$kto) {
        bladStrony(404, 'Nie znaleziono użytkownika.');
    }

    $nazwa = $kto['first_name'] . ' ' . $kto['last_name'];

    // własnego konta nie można zablokować ani odebrać sobie admina - inaczej można zostać bez administratora.
    // sprawdzane na serwerze - to, że przy własnym koncie nie ma przycisków, niczego nie gwarantuje
    if ($id === $ja) {
        komunikat('blad', 'Nie możesz zmieniać blokady ani ról własnego konta.');
    } elseif ($akcja === 'blokada') {
        // 1 - is_active przełącza 0 i 1 w samym UPDATE. zablokowany użytkownik wypada z sesji przy następnym
        // żądaniu, bo aktualnyUzytkownik() czyta is_active z bazy za każdym razem
        db()->prepare('UPDATE users SET is_active = 1 - is_active WHERE id = :id')->execute(['id' => $id]);
        $zablokowany = (int) $kto['is_active'] === 1;
        zapiszAudyt($zablokowany ? 'user.block' : 'user.unblock', 'users', $id,
            ($zablokowany ? 'Zablokowanie konta: ' : 'Odblokowanie konta: ') . $nazwa);
        komunikat('sukces', $zablokowany
            ? 'Zablokowano konto ' . $nazwa . '. Użytkownik zostanie wylogowany przy następnym kliknięciu.'
            : 'Odblokowano konto ' . $nazwa . '.');
    } elseif ($akcja === 'rola' && in_array(pole('rola'), [ROLA_ADMIN, ROLA_PRACOWNIK], true)) {
        // nadawanie / odbieranie ról zaplecza; uprawnienia każdej roli są w tabeli role_permissions.
        // z formularza przyjmujemy tylko admin i staff (biała lista w in_array wyżej), więc nie da się tędy
        // np. zrobić kogoś inspektorem bez profilu. co rola może, wynika z role_permissions, a strony
        // sprawdzają uprawnienia, nie nazwy ról. sam formularz wymaga users.manage (wymagajUprawnienia na górze)
        $rola = pole('rola');
        $maRole = db()->prepare(
            'SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id AND r.code = :rola'
        );
        $maRole->execute(['id' => $id, 'rola' => $rola]);

        if ($maRole->fetchColumn()) {
            // DELETE z JOIN: usuwamy tylko wiersz z user_roles (alias ur), roles służy do znalezienia roli po kodzie
            db()->prepare(
                'DELETE ur FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :id AND r.code = :rola'
            )->execute(['id' => $id, 'rola' => $rola]);
            zapiszAudyt('user.role_revoke', 'users', $id, 'Odebranie roli ' . NAZWY_ROL[$rola] . ': ' . $nazwa);
            komunikat('sukces', $nazwa . ' nie ma już roli „' . NAZWY_ROL[$rola] . '”.');
        } else {
            db()->prepare('INSERT INTO user_roles (user_id, role_id) SELECT :id, id FROM roles WHERE code = :rola')
                ->execute(['id' => $id, 'rola' => $rola]);
            zapiszAudyt('user.role_grant', 'users', $id, 'Nadanie roli ' . NAZWY_ROL[$rola] . ': ' . $nazwa);
            komunikat('sukces', $nazwa . ' ma teraz rolę „' . NAZWY_ROL[$rola] . '”.');
        }
    } else {
        bladStrony(400, 'Nieznana operacja.');
    }

    przekieruj('admin/uzytkownicy.php' . $powrot);
}

$szukaj = is_string($_GET['szukaj'] ?? null) ? trim($_GET['szukaj']) : '';
$rola = is_string($_GET['rola'] ?? null) && array_key_exists($_GET['rola'], NAZWY_ROL) ? $_GET['rola'] : '';
$tylkoZablokowani = ($_GET['zablokowani'] ?? '') === '1';

$warunki = [];
$parametry = [];

// filtry jak w rezerwacjach: stałe fragmenty SQL, wartości wyłącznie jako parametry. s1, s2 i s3 to ten sam
// wzorzec trzy razy, bo nazwanego parametru nie można użyć w zapytaniu więcej niż raz
if ($szukaj !== '') {
    $wzor = '%' . addcslashes($szukaj, '%_\\') . '%';
    $warunki[] = '(CONCAT(u.first_name, \' \', u.last_name) LIKE :s1 OR u.email LIKE :s2 OR u.phone LIKE :s3)';
    $parametry += ['s1' => $wzor, 's2' => $wzor, 's3' => $wzor];
}
if ($rola !== '') {
    // EXISTS zamiast JOIN, żeby filtr po roli nie obcinał listy ról w GROUP_CONCAT do tej jednej.
    // aliasy ur2 i r2, bo ur i r są zajęte w głównym zapytaniu
    $warunki[] = 'EXISTS (SELECT 1 FROM user_roles ur2 JOIN roles r2 ON r2.id = ur2.role_id WHERE ur2.user_id = u.id AND r2.code = :rola)';
    $parametry['rola'] = $rola;
}
if ($tylkoZablokowani) {
    $warunki[] = 'u.is_active = 0';
}
$gdzie = $warunki ? 'WHERE ' . implode(' AND ', $warunki) : '';

$ile = db()->prepare("SELECT COUNT(*) FROM users u $gdzie");
$ile->execute($parametry);
$wszystkich = (int) $ile->fetchColumn();

$stron = max(1, (int) ceil($wszystkich / UZYTKOWNIKOW_NA_STRONE));
$strona = filter_var($_GET['strona'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$strona = min($strona, $stron);

// LEFT JOIN, żeby pokazać też konto bez żadnej roli. GROUP BY u.id zwija wiersze ról do jednego wiersza
// na użytkownika, a GROUP_CONCAT skleja kody ról po przecinku. pozostałe kolumny z u zależą od u.id
// (klucz główny), więc MySQL pozwala je wybrać mimo ONLY_FULL_GROUP_BY. fn_wartosc_zamowien to
// funkcja składowana - suma zamówień klienta bez anulowanych
$lista = db()->prepare(
    "SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.is_active, u.created_at,
            GROUP_CONCAT(r.code ORDER BY r.id) AS role,
            (SELECT COUNT(*) FROM reservations rz WHERE rz.client_id = u.id) AS rezerwacje,
            fn_wartosc_zamowien(u.id) AS wartosc
     FROM users u
     LEFT JOIN user_roles ur ON ur.user_id = u.id
     LEFT JOIN roles r ON r.id = ur.role_id
     $gdzie
     GROUP BY u.id
     ORDER BY u.last_name, u.first_name, u.id
     LIMIT " . UZYTKOWNIKOW_NA_STRONE . ' OFFSET ' . (($strona - 1) * UZYTKOWNIKOW_NA_STRONE)
);
$lista->execute($parametry);
$uzytkownicy = $lista->fetchAll();

// adres bieżącej strony listy z filtrami - formularze akcji odsyłają go w polu powrot
$filtry = array_filter(['szukaj' => $szukaj, 'rola' => $rola, 'zablokowani' => $tylkoZablokowani ? '1' : '']);
$zapytanieStrony = fn (int $s): string => '?' . http_build_query($filtry + ($s > 1 ? ['strona' => $s] : []));
$powrot = $zapytanieStrony($strona);

$tytul = 'Użytkownicy';
require __DIR__ . '/../../includes/header.php';
?>
<h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mb-2">Użytkownicy</h1>
<p class="text-mobiTextMuted mb-6">Konta w systemie. Zablokowany użytkownik nie może się zalogować.</p>

<?= menuAdmina('uzytkownicy.php') ?>

<?php if ($edytowany !== null): ?>
    <section class="bg-white border border-gray-200 rounded-3xl p-5 sm:p-6 shadow-sm mb-4" aria-labelledby="edycja-tytul">
        <h2 id="edycja-tytul" class="text-lg font-bold text-gray-900 mb-1">Edycja konta</h2>
        <p class="text-sm text-mobiTextMuted mb-4">
            E-mail <?= $edytowany['email_verified_at'] ? 'potwierdzony' : 'niepotwierdzony' ?>.
            <a href="<?= e(url('admin/rezerwacje.php?szukaj=' . urlencode($edytowany['email']))) ?>" class="text-mobiRed font-semibold">Zamówienia tego klienta →</a>
        </p>
        <?php if ($bledyEdycji): ?>
            <p role="alert" class="komunikat komunikat-blad mb-4">Popraw zaznaczone pola.</p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('admin/uzytkownicy.php?edytuj=' . $edytowany['id'])) ?>" class="space-y-5">
            <?= csrfPole() ?>
            <input type="hidden" name="akcja" value="zapisz">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                <?= poleFormularza('imie', 'Imię', $daneEdycji['imie'], $bledyEdycji, 'text', 'required maxlength="80"') ?>
                <?= poleFormularza('nazwisko', 'Nazwisko', $daneEdycji['nazwisko'], $bledyEdycji, 'text', 'required maxlength="100"') ?>
                <?= poleFormularza('email', 'Adres e-mail', $daneEdycji['email'], $bledyEdycji, 'email', 'required maxlength="254"') ?>
                <?= poleFormularza('telefon', 'Telefon', $daneEdycji['telefon'], $bledyEdycji, 'tel', 'required maxlength="25"') ?>
            </div>
            <div class="flex flex-wrap gap-3">
                <button type="submit" class="bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-xl transition">Zapisz</button>
                <a href="<?= e(url('admin/uzytkownicy.php')) ?>" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-semibold px-5 py-3 rounded-xl border border-gray-200">Anuluj</a>
            </div>
        </form>
    </section>
<?php endif; ?>

<form method="get" action="<?= e(url('admin/uzytkownicy.php')) ?>" class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm mb-4 flex flex-wrap gap-3 items-end" role="search">
    <div class="flex-1 min-w-[12rem]">
        <label for="szukaj" class="block text-xs font-semibold mb-1">Szukaj</label>
        <input type="search" id="szukaj" name="szukaj" value="<?= e($szukaj) ?>" maxlength="100" placeholder="Imię, nazwisko, e-mail lub telefon" class="pole">
    </div>
    <div>
        <label for="rola" class="block text-xs font-semibold mb-1">Rola</label>
        <select id="rola" name="rola" class="pole">
            <option value="">Wszystkie</option>
            <?php foreach (NAZWY_ROL as $kod => $nazwa): ?>
                <option value="<?= e($kod) ?>" <?= $rola === $kod ? 'selected' : '' ?>><?= e($nazwa) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <label class="flex items-center gap-2 text-sm py-3">
        <input type="checkbox" name="zablokowani" value="1" class="accent-mobiRed" <?= $tylkoZablokowani ? 'checked' : '' ?>>
        Tylko zablokowane
    </label>
    <button type="submit" class="bg-gray-900 hover:bg-gray-700 text-white text-sm font-semibold px-5 py-3 rounded-xl">Filtruj</button>
</form>

<section class="bg-white border border-gray-200 rounded-3xl shadow-sm overflow-hidden" aria-label="Lista użytkowników">
    <p class="px-5 pt-5 text-sm text-mobiTextMuted">Znaleziono: <strong class="text-gray-900"><?= $wszystkich ?></strong></p>
    <?php if (!$uzytkownicy): ?>
        <p class="p-5 text-sm text-mobiTextMuted">Brak użytkowników spełniających kryteria.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
        <table class="w-full text-sm mt-3">
            <thead class="bg-gray-50 text-left text-xs uppercase tracking-wider text-gray-500">
                <tr>
                    <th scope="col" class="px-5 py-3 min-w-[11rem]">Użytkownik</th>
                    <th scope="col" class="px-5 py-3 hidden md:table-cell">Role</th>
                    <th scope="col" class="px-5 py-3 hidden sm:table-cell">Zamówienia</th>
                    <th scope="col" class="px-5 py-3">Status</th>
                    <th scope="col" class="px-5 py-3 text-right">Akcje</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
            <?php foreach ($uzytkownicy as $u): ?>
                <?php
                // GROUP_CONCAT daje kody ról jako jeden tekst z przecinkami albo NULL, gdy konto nie ma ról
                $role = $u['role'] ? explode(',', $u['role']) : [];
                $nazwyRol = implode(', ', array_map(fn ($r) => NAZWY_ROL[$r] ?? $r, $role));
                $toJa = (int) $u['id'] === $ja;
                ?>
                <tr>
                    <td class="px-5 py-4">
                        <p class="font-semibold text-gray-900"><?= e($u['first_name'] . ' ' . $u['last_name']) ?><?= $toJa ? ' <span class="text-xs font-normal text-mobiTextMuted">(Ty)</span>' : '' ?></p>
                        <p class="text-xs text-mobiTextMuted break-all"><?= e($u['email']) ?> · <?= e($u['phone']) ?></p>
                        <p class="text-xs text-mobiTextMuted md:hidden"><?= e($nazwyRol) ?></p>
                    </td>
                    <td class="px-5 py-4 hidden md:table-cell text-xs"><?= e($nazwyRol) ?></td>
                    <td class="px-5 py-4 hidden sm:table-cell whitespace-nowrap"><?= (int) $u['rezerwacje'] ?><span class="block text-xs text-mobiTextMuted"><?= e(cena($u['wartosc'])) ?></span></td>
                    <td class="px-5 py-4">
                        <?php if ((int) $u['is_active'] === 1): ?>
                            <span class="text-xs font-semibold bg-emerald-50 text-emerald-700 px-2 py-1 rounded-lg">Aktywne</span>
                        <?php else: ?>
                            <span class="text-xs font-semibold bg-red-50 text-red-700 px-2 py-1 rounded-lg">Zablokowane</span>
                        <?php endif; ?>
                    </td>
                    <td class="px-5 py-4">
                        <?php if (!$toJa): ?>
                        <div class="flex flex-wrap justify-end gap-2">
                            <a href="<?= e(url('admin/uzytkownicy.php?edytuj=' . $u['id'])) ?>" class="text-xs font-semibold px-3 py-2 rounded-lg border border-gray-200 hover:border-gray-300">Edytuj</a>
                            <form method="post" action="<?= e(url('admin/uzytkownicy.php')) ?>"
                                <?= (int) $u['is_active'] === 1 ? 'data-potwierdz="Zablokować konto ' . e($u['first_name'] . ' ' . $u['last_name']) . '?"' : '' ?>>
                                <?= csrfPole() ?>
                                <input type="hidden" name="akcja" value="blokada">
                                <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                <input type="hidden" name="powrot" value="<?= e($powrot) ?>">
                                <button type="submit" class="text-xs font-semibold px-3 py-2 rounded-lg border <?= (int) $u['is_active'] === 1 ? 'border-red-200 text-red-700 hover:bg-red-50' : 'border-gray-200 hover:border-gray-300' ?>">
                                    <?= (int) $u['is_active'] === 1 ? 'Zablokuj' : 'Odblokuj' ?>
                                </button>
                            </form>
                            <?php foreach ([ROLA_PRACOWNIK => ['pracownika', 'Dostanie dostęp do oferty, grafiku i zamówień.'], ROLA_ADMIN => ['admina', 'Dostanie pełny dostęp do panelu.']] as $kodRoli => [$krotko, $opis]): ?>
                                <?php $ma = in_array($kodRoli, $role, true); ?>
                                <form method="post" action="<?= e(url('admin/uzytkownicy.php')) ?>"
                                    data-potwierdz="<?= e($ma ? 'Odebrać rolę „' . NAZWY_ROL[$kodRoli] . '”?' : 'Nadać rolę „' . NAZWY_ROL[$kodRoli] . '”? ' . $opis) ?>">
                                    <?= csrfPole() ?>
                                    <input type="hidden" name="akcja" value="rola">
                                    <input type="hidden" name="rola" value="<?= e($kodRoli) ?>">
                                    <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                    <input type="hidden" name="powrot" value="<?= e($powrot) ?>">
                                    <button type="submit" class="text-xs font-semibold px-3 py-2 rounded-lg border border-gray-200 hover:border-gray-300 whitespace-nowrap">
                                        <?= ($ma ? 'Odbierz ' : 'Nadaj ') . $krotko ?>
                                    </button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <?php if ($stron > 1): ?>
        <nav class="flex flex-wrap items-center justify-between gap-3 p-5 border-t border-gray-100 text-sm" aria-label="Strony">
            <?php if ($strona > 1): ?>
                <a href="<?= e(url('admin/uzytkownicy.php' . $zapytanieStrony($strona - 1))) ?>" class="font-semibold text-mobiRed">← Poprzednia</a>
            <?php else: ?><span></span><?php endif; ?>
            <span class="text-mobiTextMuted">Strona <?= $strona ?> z <?= $stron ?></span>
            <?php if ($strona < $stron): ?>
                <a href="<?= e(url('admin/uzytkownicy.php' . $zapytanieStrony($strona + 1))) ?>" class="font-semibold text-mobiRed">Następna →</a>
            <?php else: ?><span></span><?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
