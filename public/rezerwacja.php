<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/rezerwacje.php';
require_once __DIR__ . '/../includes/poczta.php';
// no-store: przeglądarka nie trzyma kopii strony, więc "wstecz" nie pokaże nieaktualnych wolnych godzin
header('Cache-Control: no-store');

// kolejność z wytycznych: usługa -> inspektor -> data -> godzina -> potwierdzenie.
// każdy krok to parametr w adresie (?usluga=..&inspektor=..&data=..&godzina=..), więc można
// wrócić linkiem albo odświeżyć stronę. przy każdym żądaniu wszystkie parametry są sprawdzane
// od nowa, bo adres można ręcznie zmienić - nie ufamy temu, co było wybrane wcześniej.

// niezalogowanego odsyłamy do logowania, ale zapamiętujemy w sesji wybraną usługę,
// żeby po zalogowaniu mógł wrócić do rezerwacji bez szukania jej od nowa
if (!zalogowany()) {
    $id = filter_var($_GET['usluga'] ?? null, FILTER_VALIDATE_INT);
    if ($id) {
        $_SESSION['wybrana_usluga'] = $id;
    }
    komunikat('blad', 'Zaloguj się, aby umówić konsultację.');
    przekieruj('logowanie.php');
}
// rezerwować może tylko konto obywatela (nie inspektor ani admin)
wymagajRoli(ROLA_OBYWATEL);

$klientId = (int) aktualnyUzytkownik()['id'];

// --- przełożenie wizyty: rezerwacja.php?przeloz=ID ---
// usługa i inspektor zostają te same, klient wybiera tylko nowy dzień i godzinę.
// FILTER_VALIDATE_INT z min_range zwraca false dla "abc", "0", "-3" itp., a ?: null zamienia
// to na null, czyli "zwykła rezerwacja"
$przekladana = null;
$przelozId = filter_var($_GET['przeloz'] ?? $_POST['przeloz'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

if ($przelozId !== null) {
    // client_id w WHERE: cudza wizyta wygląda tak samo jak nieistniejąca (ochrona przed IDOR),
    // do tego tylko aktywne i jeszcze nie rozpoczęte
    $zapytanie = db()->prepare(
        "SELECT id, service_id, inspector_id, starts_at, ends_at, comment FROM reservations
         WHERE id = :id AND client_id = :klient AND status_code IN ('pending', 'confirmed') AND starts_at > NOW()"
    );
    $zapytanie->execute(['id' => $przelozId, 'klient' => $klientId]);
    $przekladana = $zapytanie->fetch() ?: null;

    if ($przekladana === null) {
        komunikat('blad', 'Tej wizyty nie można przełożyć.');
        przekieruj('konto/rezerwacje.php');
    }
}

// parametr dokładany do każdego linku w trybie przełożenia, żeby klient nie wypadł z tego trybu
// po kliknięciu w dzień czy godzinę. $GLOBALS, bo funkcja adresKroku() niżej nie widzi zwykłych
// zmiennych skryptu (funkcja w PHP ma własny zakres zmiennych)
$GLOBALS['parametryPrzelozenia'] = $przelozId !== null ? ['przeloz' => $przelozId] : [];

// --- krok 1: usługa ---
// przy przełożeniu usługa pochodzi z bazy, a nie z adresu - klient nie podmieni jej na inną.
// najpierw GET (linki), potem POST (formularz potwierdzenia)
$uslugaId = $przekladana !== null
    ? (int) $przekladana['service_id']
    : filter_var($_GET['usluga'] ?? $_POST['usluga'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$uslugaId) {
    przekieruj('uslugi.php');
}
if (!czyAktywnaUsluga($uslugaId)) {
    komunikat('blad', 'Wybierz konsultację z oferty.');
    przekieruj('uslugi.php');
}

// ta sama zmienna najpierw trzyma zapytanie, potem wiersz usługi
$usluga = db()->prepare('SELECT id, name, duration_minutes, price FROM services WHERE id = :id');
$usluga->execute(['id' => $uslugaId]);
$usluga = $usluga->fetch();

// --- krok 2: inspektor (tylko ci, którzy wykonują tę usługę) ---
// i.user_id <> :klient - inspektor z kontem obywatela nie zobaczy na liście samego siebie
$inspektorzy = db()->prepare(
    'SELECT i.id, i.institution, i.description, u.first_name, u.last_name
     FROM inspector_services isv
     JOIN inspectors i ON i.id = isv.inspector_id AND i.is_active = 1
     JOIN users u ON u.id = i.user_id AND u.is_active = 1
     WHERE isv.service_id = :id AND isv.is_active = 1 AND i.user_id <> :klient
     ORDER BY u.last_name'
);
$inspektorzy->execute(['id' => $uslugaId, 'klient' => $klientId]);
$inspektorzy = $inspektorzy->fetchAll();

$inspektorId = $przekladana !== null
    ? (int) $przekladana['inspector_id']
    : (filter_var($_GET['inspektor'] ?? $_POST['inspektor'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null);
// inspektor z adresu jest przyjęty tylko wtedy, gdy jest na liście dozwolonych dla tej usługi;
// samo istnienie inspektora w bazie nie wystarcza
$inspektor = null;
foreach ($inspektorzy as $i) {
    if ((int) $i['id'] === $inspektorId) {
        $inspektor = $i;
    }
}
if ($inspektorId !== null && $inspektor === null) {
    komunikat('blad', $przekladana !== null
        ? 'Ten inspektor nie prowadzi już tej konsultacji - wizyty nie można przełożyć, możesz ją anulować.'
        : 'Ten inspektor nie prowadzi wybranej konsultacji.');
    przekieruj($przekladana !== null ? 'konto/rezerwacje.php' : 'rezerwacja.php?usluga=' . $uslugaId);
}

// --- krok 3 i 4: data i godzina ---
// is_string, bo ?data[]=x daje w PHP tablicę i przekazanie jej do funkcji z typem string
// skończyłoby się błędem TypeError zamiast spokojnego zignorowania parametru
$data = is_string($_GET['data'] ?? $_POST['data'] ?? null) ? ($_GET['data'] ?? $_POST['data']) : null;
$godzina = is_string($_GET['godzina'] ?? $_POST['godzina'] ?? null) ? ($_GET['godzina'] ?? $_POST['godzina']) : null;

// wolne godziny liczone na serwerze; służą do wyświetlenia przycisków i do sprawdzenia
// godziny z adresu, a JSON poniżej zwraca dokładnie tę samą listę
$wolne = [];
if ($inspektor !== null && $data !== null) {
    if (!poprawnaDataRezerwacji($data)) {
        $data = null;
    } else {
        $wolne = wolneGodziny($inspektorId, $data, (int) $usluga['duration_minutes'], $klientId, $przelozId);
    }
}

// AJAX: lista wolnych godzin dla wybranego dnia (używa jej assets/js/app.js).
// endpoint jest w tym samym pliku, więc przechodzi przez całą walidację wyżej (logowanie, usługa,
// inspektor, data) - przy złych danych zwraca po prostu pustą listę. exit, żeby nie doklejać HTML
if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['data' => $data, 'godziny' => $wolne]);
    exit;
}

// godzina musi być dokładnie jedną z wyliczonych wolnych (porównanie ścisłe); inaczej ktoś
// mógłby wpisać w adres zajętą albo spoza siatki, np. 10:07
if ($godzina !== null && !in_array($godzina, $wolne, true)) {
    komunikat('blad', 'Ten termin jest już niedostępny. Wybierz inną godzinę.');
    przekieruj('rezerwacja.php?' . http_build_query(['usluga' => $uslugaId, 'inspektor' => $inspektorId, 'data' => $data] + $GLOBALS['parametryPrzelozenia']));
}

// --- krok 5: potwierdzenie i zapis ---
// zapis tylko przez POST z tokenem CSRF - obca strona nie zarezerwuje wizyty w imieniu
// zalogowanego użytkownika, a samo wejście w link (GET) niczego nie zapisuje
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfPoprawny()) {
        bladStrony(403, 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.');
    }
    if ($inspektor === null || $data === null || $godzina === null) {
        bladStrony(400, 'Niepełne dane rezerwacji.');
    }

    // mb_substr liczy znaki, a nie bajty - zwykły substr mógłby przeciąć polską literę w połowie
    $komentarz = mb_substr(pole('komentarz'), 0, 1000);
    // ostateczne sprawdzenie terminu jest w zarezerwuj(), w transakcji z blokadą;
    // wynik [id, błąd] rozpakowujemy od razu do dwóch zmiennych
    [$noweId, $blad] = zarezerwuj($klientId, $uslugaId, $inspektorId, $data, $godzina, $komentarz, $przelozId);

    if ($blad !== null) {
        komunikat('blad', $blad);
        przekieruj('rezerwacja.php?' . http_build_query(['usluga' => $uslugaId, 'inspektor' => $inspektorId, 'data' => $data] + $GLOBALS['parametryPrzelozenia']));
    }

    // potwierdzenie zamówienia mailem (błąd wysyłki nie cofa rezerwacji - jest w dzienniku maili)
    powiadomOZamowieniu($noweId, 'nowe');

    komunikat('sukces', ($przekladana !== null ? 'Przełożono wizytę na ' : 'Zarezerwowano wizytę na ') . date('d.m.Y', strtotime($data)) . ' o ' . $godzina
        . '. Status: oczekująca na potwierdzenie inspektora.');
    // przekierowanie po POST (wzorzec Post/Redirect/Get) - odświeżenie strony nie wyśle formularza drugi raz
    przekieruj('konto/rezerwacje.php');
}

// adres kolejnego kroku. + na tablicach to suma kluczy: parametry kroku zostają, a dochodzi
// przeloz=ID, jeśli jesteśmy w trybie przełożenia. http_build_query koduje wartości do adresu
function adresKroku(array $parametry): string
{
    return url('rezerwacja.php?' . http_build_query($parametry + $GLOBALS['parametryPrzelozenia']));
}

$dniTygodnia = ['', 'pon', 'wt', 'śr', 'czw', 'pt', 'sob', 'nd'];
// numer kroku do paska postępu: im więcej parametrów przeszło walidację, tym dalej jesteśmy
$krok = $godzina !== null ? 4 : ($data !== null ? 3 : ($inspektor !== null ? 2 : 1));

$tytul = $przekladana !== null ? 'Przełożenie wizyty' : 'Rezerwacja';
require __DIR__ . '/../includes/header.php';
?>
<a href="<?= e(url($przekladana !== null ? 'konto/rezerwacje.php' : 'uslugi.php')) ?>" class="inline-flex items-center gap-2 text-sm text-mobiRed font-semibold mb-4">
    <i aria-hidden="true" class="fa-solid fa-arrow-left"></i> <?= $przekladana !== null ? 'Moje wizyty' : 'Oferta' ?>
</a>
<h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mb-1"><?= $przekladana !== null ? 'Przełożenie wizyty' : 'Rezerwacja konsultacji' ?></h1>
<p class="text-mobiTextMuted mb-6"><?= e($usluga['name']) ?> · <?= (int) $usluga['duration_minutes'] ?> min · <?= e(cena($usluga['price'])) ?></p>

<?php if ($przekladana !== null): ?>
    <p class="komunikat komunikat-sukces mb-6">
        Obecny termin: <strong><?= e(date('d.m.Y H:i', strtotime($przekladana['starts_at']))) ?>–<?= e(date('H:i', strtotime($przekladana['ends_at']))) ?></strong>.
        Wybierz nowy - stara wizyta zostanie anulowana dopiero po potwierdzeniu nowej.
    </p>
<?php endif; ?>

<ol class="flex flex-wrap gap-2 mb-6 text-xs font-semibold" aria-label="Kroki rezerwacji">
    <?php foreach (['Inspektor', 'Data', 'Godzina', 'Potwierdzenie'] as $nr => $nazwa): ?>
        <li class="px-3 py-2 rounded-xl border <?= $nr + 1 === $krok ? 'bg-gray-900 text-white border-gray-900' : ($nr + 1 < $krok ? 'bg-white text-gray-900 border-gray-300' : 'bg-white text-gray-400 border-gray-200') ?>"
            <?= $nr + 1 === $krok ? 'aria-current="step"' : '' ?>>
            <?= $nr + 1 ?>. <?= e($nazwa) ?>
        </li>
    <?php endforeach; ?>
</ol>

<?php if ($krok === 1): ?>
    <section aria-labelledby="krok-tytul">
        <h2 id="krok-tytul" class="text-lg font-bold text-gray-900 mb-3">Wybierz inspektora</h2>
        <?php if (!$inspektorzy): ?>
            <p class="bg-white border border-gray-200 rounded-3xl p-5 text-sm text-mobiTextMuted">Tę konsultację chwilowo nikt nie prowadzi.</p>
        <?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <?php foreach ($inspektorzy as $i): ?>
                <a href="<?= e(adresKroku(['usluga' => $uslugaId, 'inspektor' => $i['id']])) ?>" class="bg-white border border-gray-200 hover:border-mobiRed rounded-3xl p-5 shadow-sm transition">
                    <p class="font-bold text-gray-900"><?= e($i['first_name'] . ' ' . $i['last_name']) ?></p>
                    <p class="text-sm text-mobiTextMuted"><?= e($i['institution']) ?></p>
                    <?php if ($i['description']): ?>
                        <p class="text-xs text-mobiTextMuted mt-2"><?= e($i['description']) ?></p>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

<?php elseif ($krok === 2 || $krok === 3): ?>
    <section class="bg-white border border-gray-200 rounded-3xl p-5 sm:p-6 shadow-sm" aria-labelledby="krok-tytul">
        <p class="text-sm text-mobiTextMuted mb-1">
            Inspektor: <strong class="text-gray-900"><?= e($inspektor['first_name'] . ' ' . $inspektor['last_name']) ?></strong>
            <?php if ($przekladana === null): ?>
                · <a href="<?= e(adresKroku(['usluga' => $uslugaId])) ?>" class="text-mobiRed font-semibold">zmień</a>
            <?php endif; ?>
        </p>
        <h2 id="krok-tytul" class="text-lg font-bold text-gray-900 mb-4">Wybierz dzień i godzinę</h2>

        <?php
        // kalendarz miesięczny: miesiąc z parametru, z wybranej daty albo bieżący.
        // max/min na napisach 'Y-m' przycina miesiąc do zakresu rezerwacji (format z zerami
        // porównuje się alfabetycznie tak samo jak chronologicznie)
        $pierwszyMiesiac = date('Y-m');
        $ostatniMiesiac = date('Y-m', strtotime('+' . REZERWACJA_DNI_DO_PRZODU . ' days'));
        $miesiac = is_string($_GET['miesiac'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $_GET['miesiac']) ? $_GET['miesiac'] : substr($data ?? date('Y-m-d'), 0, 7);
        $miesiac = max($pierwszyMiesiac, min($ostatniMiesiac, $miesiac));
        $poczatekMiesiaca = $miesiac . '-01';
        $dniWMiesiacu = (int) date('t', strtotime($poczatekMiesiaca));
        // ile pustych pól przed 1. dniem: tydzień zaczyna się od poniedziałku (N = 1)
        $przesuniecie = (int) date('N', strtotime($poczatekMiesiaca)) - 1;
        $poprzedni = date('Y-m', strtotime($poczatekMiesiaca . ' -1 month'));
        $nastepny = date('Y-m', strtotime($poczatekMiesiaca . ' +1 month'));
        $nazwyMiesiecy = ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
        $parametryBazowe = ['usluga' => $uslugaId, 'inspektor' => $inspektorId] + ($data !== null ? ['data' => $data] : []);
        ?>
        <div class="kalendarz mb-5" aria-label="Kalendarz terminów">
            <div class="flex items-center justify-between mb-3">
                <?php if ($miesiac > $pierwszyMiesiac): ?>
                    <a href="<?= e(adresKroku($parametryBazowe + ['miesiac' => $poprzedni])) ?>" class="px-3 py-2 rounded-xl border border-gray-200 hover:border-gray-300" aria-label="Poprzedni miesiąc">
                        <i aria-hidden="true" class="fa-solid fa-chevron-left"></i>
                    </a>
                <?php else: ?><span class="w-10"></span><?php endif; ?>
                <h3 class="font-bold capitalize"><?= e($nazwyMiesiecy[(int) substr($miesiac, 5, 2) - 1] . ' ' . substr($miesiac, 0, 4)) ?></h3>
                <?php if ($miesiac < $ostatniMiesiac): ?>
                    <a href="<?= e(adresKroku($parametryBazowe + ['miesiac' => $nastepny])) ?>" class="px-3 py-2 rounded-xl border border-gray-200 hover:border-gray-300" aria-label="Następny miesiąc">
                        <i aria-hidden="true" class="fa-solid fa-chevron-right"></i>
                    </a>
                <?php else: ?><span class="w-10"></span><?php endif; ?>
            </div>
            <div class="grid grid-cols-7 gap-1 text-center text-xs font-semibold text-mobiTextMuted mb-1">
                <?php foreach (['pon', 'wt', 'śr', 'czw', 'pt', 'sob', 'nd'] as $d): ?><span><?= $d ?></span><?php endforeach; ?>
            </div>
            <div class="grid grid-cols-7 gap-1">
                <?php for ($i = 0; $i < $przesuniecie; $i++): ?><span></span><?php endfor; ?>
                <?php for ($nr = 1; $nr <= $dniWMiesiacu; $nr++): ?>
                    <?php
                    $dzien = sprintf('%s-%02d', $miesiac, $nr);
                    // wolneGodziny zwraca pustą listę dla przeszłości i dni poza zakresem rezerwacji,
                    // więc takie dni same wychodzą nieklikalne; liczba wolnych terminów idzie pod datę
                    $ile = count(wolneGodziny($inspektorId, $dzien, (int) $usluga['duration_minutes'], $klientId, $przelozId));
                    $aktywny = $dzien === $data;
                    ?>
                    <?php if ($ile > 0): ?>
                        <a href="<?= e(adresKroku(['usluga' => $uslugaId, 'inspektor' => $inspektorId, 'data' => $dzien, 'miesiac' => $miesiac])) ?>"
                           class="kalendarz-dzien <?= $aktywny ? 'bg-mobiRed text-white border-mobiRed' : 'bg-white border-gray-200 hover:border-mobiRed' ?>"
                           <?= $aktywny ? 'aria-current="date"' : '' ?> aria-label="<?= e($nr . ' ' . $nazwyMiesiecy[(int) substr($miesiac, 5, 2) - 1] . ', wolnych terminów: ' . $ile) ?>">
                            <span class="font-extrabold"><?= $nr ?></span>
                            <span class="text-[10px] leading-none"><?= $ile ?></span>
                        </a>
                    <?php else: ?>
                        <span class="kalendarz-dzien bg-gray-50 border-gray-100 text-gray-300"><span><?= $nr ?></span></span>
                    <?php endif; ?>
                <?php endfor; ?>
            </div>
            <p class="text-xs text-mobiTextMuted mt-2">Liczba pod datą to wolne terminy w tym dniu.</p>
        </div>

        <form method="get" action="<?= e(url('rezerwacja.php')) ?>" class="flex flex-wrap items-end gap-3 mb-5"
              data-terminy="<?= e(adresKroku(['usluga' => $uslugaId, 'inspektor' => $inspektorId, 'json' => 1])) ?>">
            <input type="hidden" name="usluga" value="<?= (int) $uslugaId ?>">
            <input type="hidden" name="inspektor" value="<?= (int) $inspektorId ?>">
            <?php if ($przelozId !== null): ?>
                <input type="hidden" name="przeloz" value="<?= (int) $przelozId ?>">
            <?php endif; ?>
            <div>
                <label for="data" class="block text-xs font-semibold mb-1">Inna data</label>
                <input type="date" id="data" name="data" value="<?= e($data ?? '') ?>" required
                       min="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d', strtotime('+' . REZERWACJA_DNI_DO_PRZODU . ' days'))) ?>" class="pole">
            </div>
            <button type="submit" class="bg-gray-900 hover:bg-gray-700 text-white text-sm font-semibold px-5 py-3 rounded-xl">Pokaż godziny</button>
        </form>

        <div id="godziny" aria-live="polite">
            <?php if ($data !== null): ?>
                <h3 class="text-sm font-semibold mb-2">Wolne godziny <?= e(date('d.m.Y', strtotime($data))) ?></h3>
                <?php if (!$wolne): ?>
                    <p class="text-sm text-mobiTextMuted">W tym dniu nie ma wolnych terminów. Wybierz inny dzień.</p>
                <?php else: ?>
                    <div class="flex flex-wrap gap-2">
                        <?php foreach ($wolne as $g): ?>
                            <a href="<?= e(adresKroku(['usluga' => $uslugaId, 'inspektor' => $inspektorId, 'data' => $data, 'godzina' => $g])) ?>"
                               class="px-4 py-2 rounded-xl border border-gray-200 hover:border-mobiRed hover:text-mobiRed font-semibold text-sm"><?= e($g) ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <p class="text-sm text-mobiTextMuted">Wybierz dzień, aby zobaczyć wolne godziny.</p>
            <?php endif; ?>
        </div>
    </section>

<?php else: ?>
    <?php $koniec = naGodzine(naMinuty($godzina) + (int) $usluga['duration_minutes']); ?>
    <section class="bg-white border border-gray-200 rounded-3xl p-5 sm:p-6 shadow-sm max-w-xl" aria-labelledby="krok-tytul">
        <h2 id="krok-tytul" class="text-lg font-bold text-gray-900 mb-4">Sprawdź i potwierdź</h2>
        <dl class="text-sm space-y-2 mb-5">
            <div class="flex justify-between gap-3"><dt class="text-mobiTextMuted">Konsultacja</dt><dd class="font-semibold text-right"><?= e($usluga['name']) ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-mobiTextMuted">Inspektor</dt><dd class="font-semibold text-right"><?= e($inspektor['first_name'] . ' ' . $inspektor['last_name']) ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-mobiTextMuted">Termin</dt><dd class="font-semibold text-right"><?= e(date('d.m.Y', strtotime($data))) ?>, <?= e($godzina) ?>–<?= e($koniec) ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-mobiTextMuted">Cena</dt><dd class="font-semibold"><?= e(cena($usluga['price'])) ?></dd></div>
        </dl>

        <form method="post" action="<?= e(url('rezerwacja.php')) ?>" class="space-y-4">
            <?= csrfPole() ?>
            <input type="hidden" name="usluga" value="<?= (int) $uslugaId ?>">
            <input type="hidden" name="inspektor" value="<?= (int) $inspektorId ?>">
            <input type="hidden" name="data" value="<?= e($data) ?>">
            <input type="hidden" name="godzina" value="<?= e($godzina) ?>">
            <?php if ($przelozId !== null): ?>
                <input type="hidden" name="przeloz" value="<?= (int) $przelozId ?>">
            <?php endif; ?>
            <div>
                <label for="komentarz" class="block text-sm font-semibold mb-2">Czego dotyczy sprawa? (opcjonalnie)</label>
                <textarea id="komentarz" name="komentarz" rows="3" maxlength="1000" class="pole"><?= e($przekladana['comment'] ?? '') ?></textarea>
            </div>
            <div class="flex flex-wrap gap-3">
                <button type="submit" class="bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-xl transition"><?= $przekladana !== null ? 'Potwierdzam nowy termin' : 'Potwierdzam rezerwację' ?></button>
                <a href="<?= e(adresKroku(['usluga' => $uslugaId, 'inspektor' => $inspektorId, 'data' => $data])) ?>" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-semibold px-5 py-3 rounded-xl border border-gray-200">Zmień godzinę</a>
            </div>
        </form>
    </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
