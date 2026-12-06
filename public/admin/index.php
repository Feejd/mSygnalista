<?php
require_once __DIR__ . '/../../includes/init.php';

// panel dla osób z dowolnym uprawnieniem zaplecza (administrator, pracownik obsługi).
// operator ... rozpakowuje tablicę uprawnień na osobne argumenty, wystarczy mieć jedno z nich
wymagajUprawnienia(...UPRAWNIENIA_PANELU);

$uzytkownik = aktualnyUzytkownik();

// przycisk "Anuluj przeterminowane" - procedura składowana w bazie.
// wymaga osobno reservation.manage_all, bo samo wejście do panelu tego nie daje
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    wymagajUprawnienia('reservation.manage_all');
    if (!csrfPoprawny()) {
        bladStrony(403, 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.');
    }
    // parametru OUT nie odbierzemy wygodnie przez PDO z MySQL, więc procedura wpisuje wynik do zmiennej
    // sesyjnej @liczba, a czytamy ją osobnym SELECT. działa, bo db() to ciągle to samo połączenie,
    // a zmienne z @ żyją w obrębie połączenia. closeCursor() zamyka wynik CALL - bez tego następne
    // zapytanie na tym połączeniu mogłoby skończyć się błędem 2014 (niezamknięty poprzedni wynik)
    $procedura = db()->prepare('CALL sp_anuluj_przeterminowane(:kto, @liczba)');
    $procedura->execute(['kto' => $uzytkownik['id']]);
    $procedura->closeCursor();
    $liczba = (int) db()->query('SELECT @liczba')->fetchColumn();

    // entity_id = 0, bo akcja dotyczy wielu wizyt naraz
    zapiszAudyt('reservation.expire', 'reservations', 0, 'Anulowano przeterminowane wizyty: ' . $liczba);
    komunikat('sukces', $liczba > 0 ? 'Anulowano przeterminowane wizyty: ' . $liczba . '.' : 'Brak przeterminowanych wizyt.');
    przekieruj('admin/index.php');
}

// liczniki z widoku v_statystyki - jeden wiersz, całe liczenie po stronie bazy
$liczby = db()->query('SELECT * FROM v_statystyki')->fetch();
$przeterminowane = (int) db()->query(
    "SELECT COUNT(*) FROM reservations WHERE status_code = 'pending' AND starts_at < NOW()"
)->fetchColumn();

// dzisiejsze wizyty z widoku v_zamowienia (nazwiska zamiast id), aliasy pod nazwy z szablonu
$dzisiejsze = db()->query(
    "SELECT id, starts_at, ends_at, status_code, usluga,
            klient_imie AS k_imie, klient_nazwisko AS k_nazwisko, inspektor_imie AS i_imie, inspektor_nazwisko AS i_nazwisko
     FROM v_zamowienia
     WHERE DATE(starts_at) = CURDATE()
     ORDER BY starts_at"
)->fetchAll();

// wykres: wizyty w ostatnich 6 miesiącach (bez anulowanych), także miesiące bez wizyt.
// GROUP BY miesiac liczy wizyty, a FETCH_KEY_PAIR robi z wyniku tablicę [2026-10 => 5, ...].
// miesięcy bez wizyt w wyniku nie ma, dlatego pętla niżej buduje wszystkie 6 i wstawia 0 tam, gdzie brak klucza
$naMiesiac = db()->query(
    "SELECT DATE_FORMAT(starts_at, '%Y-%m') AS miesiac, COUNT(*) AS liczba
     FROM reservations
     WHERE status_code <> 'cancelled'
       AND starts_at >= DATE_FORMAT(CURDATE() - INTERVAL 5 MONTH, '%Y-%m-01')
       AND starts_at < DATE_FORMAT(CURDATE() + INTERVAL 1 MONTH, '%Y-%m-01')
     GROUP BY miesiac"
)->fetchAll(PDO::FETCH_KEY_PAIR);

$nazwyMiesiecy = ['sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
$wykres = [];
for ($i = 5; $i >= 0; $i--) {
    // first day of - bez tego 31 maja minus miesiąc dałoby 1 maja (31 kwietnia nie istnieje), a nie kwiecień
    $data = new DateTimeImmutable('first day of -' . $i . ' month');
    $wykres[] = [
        'nazwa' => $nazwyMiesiecy[(int) $data->format('n') - 1],
        'liczba' => (int) ($naMiesiac[$data->format('Y-m')] ?? 0),
    ];
}
// max(1, ...) - przy samych zerach nie dzielimy przez zero, licząc wysokość słupków
$najwiecej = max(1, ...array_column($wykres, 'liczba'));

$tytul = 'Panel administratora';
require __DIR__ . '/../../includes/header.php';
?>
<h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mb-2">Panel administratora</h1>
<p class="text-mobiTextMuted mb-6">Zalogowano jako <?= e($uzytkownik['first_name'] . ' ' . $uzytkownik['last_name']) ?>.</p>

<?= menuAdmina('index.php') ?>

<div class="grid grid-cols-2 sm:grid-cols-3 gap-4 mb-6">
    <?php foreach ([
        ['Klienci', $liczby['klienci'], 'fa-users'],
        ['Inspektorzy', $liczby['inspektorzy'], 'fa-user-tie'],
        ['Usługi', $liczby['uslugi'], 'fa-list-check'],
        ['Zamówienia', $liczby['zamowienia'], 'fa-calendar-days'],
        ['Wizyty dzisiaj', $liczby['dzisiaj'], 'fa-calendar-day'],
        ['Do potwierdzenia', $liczby['do_potwierdzenia'], 'fa-hourglass-half'],
    ] as [$nazwa, $liczba, $ikona]): ?>
        <div class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm">
            <i aria-hidden="true" class="fa-solid <?= e($ikona) ?> text-mobiRed mb-3"></i>
            <p class="text-2xl font-extrabold"><?= (int) $liczba ?></p>
            <p class="text-xs text-mobiTextMuted"><?= e($nazwa) ?></p>
        </div>
    <?php endforeach; ?>
</div>

<div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-6">
    <div class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm">
        <p class="text-xs text-mobiTextMuted">Przychód w tym miesiącu (zrealizowane)</p>
        <p class="text-2xl font-extrabold"><?= e(number_format((float) $liczby['przychod_miesiac'], 2, ',', ' ')) ?> zł</p>
    </div>
    <?php if (maUprawnienie('reservation.manage_all')): ?>
    <form method="post" action="<?= e(url('admin/index.php')) ?>" class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm flex flex-wrap items-center justify-between gap-3"
          data-potwierdz="Anulować wszystkie niepotwierdzone wizyty, których termin minął?">
        <?= csrfPole() ?>
        <div>
            <p class="text-xs text-mobiTextMuted">Niepotwierdzone wizyty po terminie</p>
            <p class="text-2xl font-extrabold"><?= $przeterminowane ?></p>
        </div>
        <button type="submit" <?= $przeterminowane === 0 ? 'disabled' : '' ?>
            class="text-sm font-semibold px-4 py-2 rounded-xl border border-gray-200 hover:border-gray-300 disabled:opacity-40">Anuluj przeterminowane</button>
    </form>
    <?php endif; ?>
</div>

<section class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm mb-6" aria-labelledby="wykres-tytul">
    <h2 id="wykres-tytul" class="text-lg font-bold text-gray-900">Wizyty w ostatnich 6 miesiącach</h2>
    <p class="text-xs text-mobiTextMuted mb-4">Liczba wizyt według miesiąca, bez anulowanych.</p>

    <div class="wykres" aria-hidden="true">
        <?php foreach ($wykres as $m): ?>
            <div class="wykres-kolumna">
                <span class="wykres-dymek"><?= e($m['nazwa']) ?>: <?= $m['liczba'] ?></span>
                <div class="wykres-pole">
                    <?php if ($m['liczba'] > 0): ?>
                        <div class="wykres-slupek" style="height: <?= round($m['liczba'] / $najwiecej * 100, 1) ?>%"></div>
                    <?php endif; ?>
                </div>
                <span class="wykres-opis"><?= e($m['nazwa']) ?></span>
            </div>
        <?php endforeach; ?>
    </div>

    <details class="mt-3 text-sm">
        <summary class="cursor-pointer text-mobiTextMuted text-xs font-semibold">Pokaż jako tabelę</summary>
        <table class="mt-2 w-full max-w-xs">
            <thead><tr class="text-left text-xs text-gray-500"><th scope="col" class="py-1">Miesiąc</th><th scope="col" class="py-1 text-right">Wizyty</th></tr></thead>
            <tbody>
                <?php foreach ($wykres as $m): ?>
                    <tr class="border-t border-gray-100"><td class="py-1"><?= e($m['nazwa']) ?></td><td class="py-1 text-right"><?= $m['liczba'] ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </details>
</section>

<section class="bg-white border border-gray-200 rounded-3xl shadow-sm overflow-hidden" aria-labelledby="dzis-tytul">
    <div class="flex flex-wrap justify-between items-center gap-2 p-5 pb-0">
        <h2 id="dzis-tytul" class="text-lg font-bold text-gray-900">Wizyty na dziś, <?= e(date('d.m.Y')) ?></h2>
        <a href="<?= e(url('admin/rezerwacje.php?status=pending')) ?>" class="text-sm font-semibold text-mobiRed">Oczekujące na potwierdzenie →</a>
    </div>
    <?php if (!$dzisiejsze): ?>
        <p class="p-5 text-sm text-mobiTextMuted">Na dziś nie ma zaplanowanych wizyt.</p>
    <?php else: ?>
        <ul class="divide-y divide-gray-100 mt-3">
            <?php foreach ($dzisiejsze as $r): ?>
                <li>
                    <a href="<?= e(url('admin/rezerwacje.php?id=' . $r['id'])) ?>" class="flex flex-wrap items-center gap-3 px-5 py-3 hover:bg-gray-50">
                        <span class="font-semibold w-24"><?= e(date('H:i', strtotime($r['starts_at']))) ?>–<?= e(date('H:i', strtotime($r['ends_at']))) ?></span>
                        <span class="flex-1 min-w-[10rem]">
                            <?= e($r['usluga']) ?>
                            <span class="block text-xs text-mobiTextMuted"><?= e($r['k_imie'] . ' ' . $r['k_nazwisko']) ?> · <?= e($r['i_imie'] . ' ' . $r['i_nazwisko']) ?></span>
                        </span>
                        <?= znaczekStatusu($r['status_code']) ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
