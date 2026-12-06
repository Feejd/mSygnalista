<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/rezerwacje.php';

if (isset($_GET['umow'])) {
    $uslugaId = filter_var($_GET['umow'], FILTER_VALIDATE_INT);

    if ($uslugaId === false || !czyAktywnaUsluga($uslugaId)) {
        bladStrony(400, 'Nieprawidłowa usługa.');
    }

    if (!zalogowany()) {
        $_SESSION['wybrana_usluga'] = $uslugaId;
        komunikat('blad', 'Zaloguj się, aby umówić konsultację.');
        przekieruj('logowanie.php');
    }

    przekieruj('rezerwacja.php?usluga=' . $uslugaId);
}

$kategorie = db()->query(
    'SELECT id, name FROM service_categories WHERE is_active = 1 ORDER BY name'
)->fetchAll();

$wybranaKategoria = filter_var($_GET['kategoria'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$wybranaKategoria = $wybranaKategoria === false ? null : $wybranaKategoria;

// filtr dnia: tylko usługi z wolnym terminem w wybranym dniu (z kalendarza w formularzu)
$dzien = is_string($_GET['dzien'] ?? null) && poprawnaDataRezerwacji($_GET['dzien'])
    && $_GET['dzien'] >= date('Y-m-d') ? $_GET['dzien'] : '';
$tylkoDostepne = ($_GET['dostepne'] ?? '') === '1' || $dzien !== '';

$uslugi = [];
foreach (aktywneUslugi($wybranaKategoria) as $u) {
    // najbliższy wolny termin od wybranego dnia (albo od dziś); przy filtrze dnia szukamy tylko w nim
    $u['termin'] = (int) $u['liczba_inspektorow'] > 0
        ? najblizszyTermin((int) $u['id'], (int) $u['duration_minutes'], $dzien ?: date('Y-m-d'), $dzien ? 1 : DNI_SZUKANIA_TERMINU)
        : null;

    if (!$tylkoDostepne || $u['termin'] !== null) {
        $uslugi[] = $u;
    }
}
$dniTygodnia = ['', 'pon', 'wt', 'śr', 'czw', 'pt', 'sob', 'nd'];

$tytul = 'Konsultacje';
require __DIR__ . '/../includes/header.php';
?>
    <a href="<?= e(url('index.php')) ?>" class="inline-flex items-center gap-2 text-sm text-mobiRed font-semibold mb-6">
        <i aria-hidden="true" class="fa-solid fa-arrow-left"></i> Strona główna
    </a>

    <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 mb-2">Konsultacje</h1>
    <p class="text-mobiTextMuted mb-6">Sprawdź zakres i czas trwania konsultacji.</p>

    <form method="get" action="<?= e(url('uslugi.php')) ?>" class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm mb-6 flex flex-wrap gap-3 items-end" aria-label="Filtry oferty">
        <div class="flex-1 min-w-[10rem]">
            <label for="kategoria" class="block text-xs font-semibold mb-1">Kategoria</label>
            <select id="kategoria" name="kategoria" class="pole">
                <option value="">Wszystkie</option>
                <?php foreach ($kategorie as $k): ?>
                    <option value="<?= (int) $k['id'] ?>" <?= $wybranaKategoria === (int) $k['id'] ? 'selected' : '' ?>><?= e($k['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="dzien" class="block text-xs font-semibold mb-1">Wolny termin w dniu</label>
            <input type="date" id="dzien" name="dzien" value="<?= e($dzien) ?>" min="<?= e(date('Y-m-d')) ?>"
                   max="<?= e(date('Y-m-d', strtotime('+' . REZERWACJA_DNI_DO_PRZODU . ' days'))) ?>" class="pole">
        </div>
        <label class="flex items-center gap-2 text-sm py-3">
            <input type="checkbox" name="dostepne" value="1" class="accent-mobiRed" <?= $tylkoDostepne && $dzien === '' ? 'checked' : '' ?>>
            Tylko dostępne (<?= DNI_SZUKANIA_TERMINU ?> dni)
        </label>
        <button type="submit" class="bg-gray-900 hover:bg-gray-700 text-white text-sm font-semibold px-5 py-3 rounded-xl">Filtruj</button>
        <?php if ($wybranaKategoria !== null || $tylkoDostepne): ?>
            <a href="<?= e(url('uslugi.php')) ?>" class="text-sm font-semibold px-3 py-3 text-gray-600 hover:text-mobiRed">Wyczyść</a>
        <?php endif; ?>
    </form>

    <?php if (!$uslugi): ?>
        <p class="bg-white border border-gray-200 rounded-3xl p-5 text-sm text-mobiTextMuted">
            <?= $dzien !== '' ? 'W tym dniu nie ma wolnych terminów. Wybierz inny dzień.' : 'Brak konsultacji spełniających kryteria.' ?>
        </p>
    <?php endif; ?>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <?php foreach ($uslugi as $u): ?>
            <article class="bg-white border border-gray-200 rounded-3xl p-5 shadow-sm flex flex-col">
                <span class="text-xs font-semibold text-mobiRed mb-2"><?= e($u['category_name']) ?></span>
                <h3 class="text-lg font-bold text-gray-900 mb-2"><?= e($u['name']) ?></h3>
                <p class="text-sm text-mobiTextMuted mb-5"><?= e($u['description']) ?></p>
                <dl class="flex justify-between gap-4 border-t border-gray-100 pt-4 mt-auto text-sm">
                    <div>
                        <dt class="text-mobiTextMuted">Czas trwania</dt>
                        <dd class="font-semibold"><?= (int) $u['duration_minutes'] ?> minut</dd>
                    </div>
                    <div class="text-right">
                        <dt class="text-mobiTextMuted">Cena</dt>
                        <dd class="font-semibold"><?= e(cena($u['price'])) ?></dd>
                    </div>
                </dl>
                <p class="text-xs mt-4 <?= $u['termin'] ? 'text-emerald-700' : 'text-mobiTextMuted' ?>">
                    <i aria-hidden="true" class="fa-regular fa-calendar-check mr-1"></i>
                    <?php if ($u['termin']): ?>
                        Najbliższy wolny termin: <strong><?= e($dniTygodnia[(int) date('N', strtotime($u['termin']['data']))] . ' ' . date('j.m', strtotime($u['termin']['data']))) ?>, <?= e($u['termin']['godzina']) ?></strong>
                    <?php else: ?>
                        Brak wolnych terminów w najbliższych <?= DNI_SZUKANIA_TERMINU ?> dniach
                    <?php endif; ?>
                </p>
                <?php if ((int) $u['liczba_inspektorow'] > 0): ?>
                    <a href="<?= e(url('uslugi.php?umow=' . $u['id'])) ?>" aria-label="Umów wizytę: <?= e($u['name']) ?>" class="mt-5 bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-2xl transition inline-flex items-center justify-center gap-2 text-sm">
                        <i aria-hidden="true" class="fa-solid fa-calendar-plus"></i>
                        Umów wizytę
                    </a>
                <?php else: ?>
                    <p class="mt-5 text-center text-sm text-mobiTextMuted bg-gray-50 rounded-2xl px-5 py-3">Chwilowo brak dostępnych inspektorów</p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
