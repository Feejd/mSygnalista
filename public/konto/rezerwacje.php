<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/poczta.php';
header('Cache-Control: no-store');

// lista wizyt klienta i anulowanie; strona tylko dla zalogowanego obywatela
wymagajRoli(ROLA_OBYWATEL);

$klientId = (int) aktualnyUzytkownik()['id'];

// anulowanie wizyty - POST z tokenem CSRF, żeby nie dało się tego wywołać linkiem z obcej strony
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfPoprawny()) {
        bladStrony(403, 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.');
    }

    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

    // właściciel sprawdzany w zapytaniu (client_id w WHERE) - podmiana id w formularzu na cudzą
    // wizytę daje "nie znaleziono", tak samo jak nieistniejące id. bez tego każdy mógłby anulować
    // dowolną wizytę, zgadując numery (podatność IDOR)
    $zapytanie = db()->prepare(
        "SELECT id, starts_at, status_code FROM reservations WHERE id = :id AND client_id = :klient"
    );
    $zapytanie->execute(['id' => $id, 'klient' => $klientId]);
    $wizyta = $zapytanie->fetch();

    if (!$wizyta) {
        bladStrony(404, 'Nie znaleziono rezerwacji.');
    }

    // rozpoczętej wizyty klient już nie odwoła; to, czy z obecnego statusu wolno przejść
    // na anulowaną, sprawdza zmienStatusRezerwacji() (w transakcji z FOR UPDATE)
    if (strtotime($wizyta['starts_at']) <= time()) {
        komunikat('blad', 'Można anulować tylko wizytę, która jeszcze się nie odbyła.');
    } else {
        $blad = zmienStatusRezerwacji($id, 'cancelled', 'Anulowanie przez klienta');
        // mail tylko wtedy, gdy zmiana statusu się udała
        if ($blad === null) {
            powiadomOZamowieniu($id, 'cancelled');
        }
        komunikat($blad === null ? 'sukces' : 'blad', $blad ?? 'Wizyta została anulowana.');
    }
    // Post/Redirect/Get - odświeżenie strony nie wyśle anulowania ponownie
    przekieruj('konto/rezerwacje.php');
}

// historia zamówień z widoku v_zamowienia (widok łączy wizytę z usługą i inspektorem).
// cena to price_at_booking, czyli kwota z chwili rezerwacji, a nie aktualna z cennika
$wizyty = db()->prepare(
    'SELECT id, starts_at, ends_at, status_code, price_at_booking, comment, usluga,
            inspektor_imie AS first_name, inspektor_nazwisko AS last_name, institution
     FROM v_zamowienia
     WHERE client_id = :klient
     ORDER BY starts_at'
);
$wizyty->execute(['klient' => $klientId]);

// łączna wartość zamówień liczona funkcją w bazie (bez anulowanych)
$wartosc = db()->prepare('SELECT fn_wartosc_zamowien(:klient)');
$wartosc->execute(['klient' => $klientId]);
$wartoscZamowien = (string) $wartosc->fetchColumn();

// podział na dwie listy w PHP: nadchodzące to aktywne (oczekujące/potwierdzone), które jeszcze
// się nie skończyły; reszta (minione, zrealizowane, anulowane) idzie do historii
$przyszle = [];
$zakonczone = [];
foreach ($wizyty->fetchAll() as $w) {
    $aktywna = in_array($w['status_code'], ['pending', 'confirmed'], true);
    if ($aktywna && strtotime($w['ends_at']) > time()) {
        $przyszle[] = $w;
    } else {
        $zakonczone[] = $w;
    }
}
// zapytanie sortuje rosnąco, a historię chcemy od najnowszej
$zakonczone = array_reverse($zakonczone);

// wypisuje jedną kartę wizyty - funkcja wychodzi z trybu PHP, więc HTML w środku trafia
// od razu na wyjście, a nie jest zwracany jako napis.
// przyciski Przełóż/Anuluj tylko dla nadchodzących i tylko przed rozpoczęciem; formularz
// anulowania ma data-potwierdz, więc app.js zapyta o potwierdzenie przed wysłaniem
function kartaWizyty(array $w, bool $moznaAnulowac): void
{
    ?>
    <li class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm">
        <div class="flex flex-wrap justify-between items-start gap-3">
            <div>
                <p class="font-bold text-gray-900"><?= e($w['usluga']) ?></p>
                <p class="text-sm text-mobiTextMuted"><?= e($w['first_name'] . ' ' . $w['last_name']) ?> · <?= e($w['institution']) ?></p>
            </div>
            <?= znaczekStatusu($w['status_code']) ?>
        </div>
        <dl class="flex flex-wrap gap-x-6 gap-y-1 text-sm mt-3">
            <div><dt class="sr-only">Data</dt><dd><i aria-hidden="true" class="fa-regular fa-calendar text-mobiRed mr-1"></i><?= e(date('d.m.Y', strtotime($w['starts_at']))) ?></dd></div>
            <div><dt class="sr-only">Godzina</dt><dd><i aria-hidden="true" class="fa-regular fa-clock text-mobiRed mr-1"></i><?= e(date('H:i', strtotime($w['starts_at']))) ?>–<?= e(date('H:i', strtotime($w['ends_at']))) ?></dd></div>
            <div><dt class="sr-only">Cena</dt><dd><?= e(cena($w['price_at_booking'])) ?></dd></div>
        </dl>
        <?php if ($moznaAnulowac && strtotime($w['starts_at']) > time()): ?>
            <div class="flex flex-wrap gap-2 mt-4">
            <a href="<?= e(url('rezerwacja.php?przeloz=' . $w['id'])) ?>" class="text-xs font-semibold px-3 py-2 rounded-lg border border-gray-200 hover:border-gray-300">Przełóż</a>
            <form method="post" action="<?= e(url('konto/rezerwacje.php')) ?>" data-potwierdz="Anulować wizytę <?= e(date('d.m.Y H:i', strtotime($w['starts_at']))) ?>?">
                <?= csrfPole() ?>
                <input type="hidden" name="id" value="<?= (int) $w['id'] ?>">
                <button type="submit" class="text-xs font-semibold px-3 py-2 rounded-lg border border-red-200 text-red-700 hover:bg-red-50">Anuluj wizytę</button>
            </form>
            </div>
        <?php endif; ?>
    </li>
    <?php
}

$tytul = 'Moje wizyty';
require __DIR__ . '/../../includes/header.php';
?>
<div class="flex flex-wrap justify-between items-end gap-3 mb-6">
    <div>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mb-1">Moje wizyty</h1>
        <p class="text-mobiTextMuted">Historia Twoich zamówień. Łączna wartość: <strong class="text-gray-900"><?= e(cena($wartoscZamowien)) ?></strong></p>
    </div>
    <a href="<?= e(url('uslugi.php')) ?>" class="bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-xl text-sm inline-flex items-center gap-2">
        <i aria-hidden="true" class="fa-solid fa-calendar-plus"></i> Umów wizytę
    </a>
</div>

<h2 class="text-xs font-bold uppercase tracking-wider text-gray-400 mb-3">Nadchodzące (<?= count($przyszle) ?>)</h2>
<?php if (!$przyszle): ?>
    <p class="bg-white border border-gray-200 rounded-3xl p-5 text-sm text-mobiTextMuted mb-8">Nie masz zaplanowanych wizyt.</p>
<?php else: ?>
    <ul class="space-y-3 mb-8">
        <?php foreach ($przyszle as $w) { kartaWizyty($w, true); } ?>
    </ul>
<?php endif; ?>

<h2 class="text-xs font-bold uppercase tracking-wider text-gray-400 mb-3">Zakończone i anulowane (<?= count($zakonczone) ?>)</h2>
<?php if (!$zakonczone): ?>
    <p class="bg-white border border-gray-200 rounded-3xl p-5 text-sm text-mobiTextMuted">Brak.</p>
<?php else: ?>
    <ul class="space-y-3">
        <?php foreach ($zakonczone as $w) { kartaWizyty($w, false); } ?>
    </ul>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
