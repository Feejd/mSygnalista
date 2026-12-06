<?php
require_once __DIR__ . '/../includes/init.php';
header('Cache-Control: no-store');
// token jest w adresie - przeglądarka nie może go przekazać dalej w nagłówku Referer.
// no-referrer nadpisuje same-origin z init.php, więc adres z tokenem nie wychodzi z tej strony nigdzie
header('Referrer-Policy: no-referrer');

// token przychodzi w GET z linku w mailu, a przy wysyłce formularza w ukrytym polu POST.
// is_string odrzuca tablice (token[]=...), które inaczej wywołałyby błąd typu.
// sprawdzToken tylko czyta - zły albo wygasły link od razu odsyła do prośby o nowy
$token = is_string($_GET['token'] ?? $_POST['token'] ?? null) ? ($_GET['token'] ?? $_POST['token']) : '';
$userId = sprawdzToken($token, 'reset_password');

if ($userId === null) {
    komunikat('blad', 'Link do zmiany hasła jest nieprawidłowy albo wygasł. Poproś o nowy.');
    przekieruj('zapomnialem-hasla.php');
}

$bledy = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfPoprawny()) {
        bladStrony(403, 'Sesja formularza wygasła. Otwórz link z maila jeszcze raz.');
    }

    $haslo = is_string($_POST['haslo'] ?? null) ? $_POST['haslo'] : '';
    $haslo2 = is_string($_POST['haslo2'] ?? null) ? $_POST['haslo2'] : '';
    $bledy = walidujHaslo($haslo, $haslo2);

    if (!$bledy) {
        $pdo = db();
        $pdo->beginTransaction();

        // token zużywany w tej samej transakcji co zmiana hasła - drugie kliknięcie nic nie zrobi.
        // zuzyjToken to UPDATE z warunkiem used_at IS NULL, więc z dwóch równoległych żądań tylko jedno
        // zmieni wiersz (rowCount = 1). gdyby zapis hasła się nie udał, rollBack przywróci też token
        if (!zuzyjToken($token, 'reset_password')) {
            $pdo->rollBack();
            komunikat('blad', 'Ten link został już użyty. Poproś o nowy.');
            przekieruj('zapomnialem-hasla.php');
        }
        // PASSWORD_DEFAULT to obecnie bcrypt z losową solą zapisaną w samym hashu
        $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')
            ->execute(['hash' => password_hash($haslo, PASSWORD_DEFAULT), 'id' => $userId]);
        $pdo->commit();

        // nowe hasło unieważnia wszystkie istniejące sesje (odcisk hasła w aktualnyUzytkownik) -
        // sesja trzyma HMAC starego hasha, który po zmianie przestaje pasować
        komunikat('sukces', 'Hasło zostało zmienione. Zaloguj się nowym hasłem.');
        przekieruj('logowanie.php');
    }
}

$tytul = 'Nowe hasło';
require __DIR__ . '/../includes/header.php';
?>
<div class="w-full max-w-md mx-auto py-4">
    <section class="bg-white border border-gray-200 rounded-3xl p-6 sm:p-8 shadow-sm" aria-labelledby="tytul">
        <h1 id="tytul" class="text-2xl font-extrabold text-gray-900 mb-2">Ustaw nowe hasło</h1>
        <p class="text-sm text-mobiTextMuted mb-6">Co najmniej <?= HASLO_MIN ?> znaków, w tym litera i cyfra.</p>

        <form method="post" action="<?= e(url('reset-hasla.php')) ?>" class="space-y-5">
            <?= csrfPole() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <?= poleFormularza('haslo', 'Nowe hasło', '', $bledy, 'password', 'required minlength="' . HASLO_MIN . '" maxlength="' . HASLO_MAX . '" autocomplete="new-password"') ?>
            <?= poleFormularza('haslo2', 'Powtórz hasło', '', $bledy, 'password', 'required maxlength="' . HASLO_MAX . '" autocomplete="new-password" data-powtorz="pole-haslo"') ?>
            <button type="submit" class="w-full bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-xl transition">Zapisz nowe hasło</button>
        </form>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
