<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/poczta.php';
header('Cache-Control: no-store');

if (zalogowany()) {
    przekieruj(panelUzytkownika());
}

// limit 5 próśb na godzinę z jednej sieci - żeby nie dało się zasypać czyjejś skrzynki mailami
const RESETOW_NA_GODZINE = 5;

$email = '';
$blad = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = mb_strtolower(pole('email'));

    if (!csrfPoprawny()) {
        $blad = 'Sesja formularza wygasła. Odśwież stronę i spróbuj ponownie.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        $blad = 'Podaj poprawny adres e-mail.';
    } elseif (przekroczonyLimit('reset_hasla', RESETOW_NA_GODZINE, 3600)) {
        http_response_code(429);
        $blad = 'Zbyt wiele próśb o reset. Spróbuj ponownie za godzinę.';
    } else {
        zapiszLimit('reset_hasla');

        // tylko aktywne konta - zablokowany użytkownik nie odzyska dostępu przez reset hasła
        $zapytanie = db()->prepare('SELECT id, first_name FROM users WHERE email = :email AND is_active = 1');
        $zapytanie->execute(['email' => $email]);
        $uzytkownik = $zapytanie->fetch();

        // utworzToken unieważnia poprzednie linki resetu tego konta, działa tylko najnowszy
        if ($uzytkownik) {
            mailResetHasla($email, $uzytkownik['first_name'], utworzToken((int) $uzytkownik['id'], 'reset_password'));
        }

        // ten sam komunikat niezależnie od tego, czy konto istnieje - formularz nie może służyć
        // do sprawdzania, czy dany adres ma u nas konto (enumeracja kont)
        komunikat('sukces', 'Jeśli konto z tym adresem istnieje, wysłaliśmy na nie link do ustawienia nowego hasła. Sprawdź też folder spam.');
        przekieruj('logowanie.php');
    }
}

$tytul = 'Nie pamiętam hasła';
require __DIR__ . '/../includes/header.php';
?>
<div class="w-full max-w-md mx-auto py-4">
    <a href="<?= e(url('logowanie.php')) ?>" class="inline-flex items-center gap-2 text-sm text-mobiRed font-semibold mb-6">
        <i aria-hidden="true" class="fa-solid fa-arrow-left"></i> Logowanie
    </a>
    <section class="bg-white border border-gray-200 rounded-3xl p-6 sm:p-8 shadow-sm" aria-labelledby="tytul">
        <h1 id="tytul" class="text-2xl font-extrabold text-gray-900 mb-2">Nie pamiętasz hasła?</h1>
        <p class="text-sm text-mobiTextMuted mb-6">Podaj adres e-mail konta. Wyślemy link, który pozwoli ustawić nowe hasło.</p>

        <?php if ($blad !== ''): ?>
            <p role="alert" class="komunikat komunikat-blad mb-5"><?= e($blad) ?></p>
        <?php endif; ?>

        <form method="post" action="<?= e(url('zapomnialem-hasla.php')) ?>" class="space-y-5">
            <?= csrfPole() ?>
            <?= poleFormularza('email', 'Adres e-mail', $email, [], 'email', 'required maxlength="254" autocomplete="email"') ?>
            <button type="submit" class="w-full bg-mobiRed hover:bg-mobiRedDark text-white font-semibold px-5 py-3 rounded-xl transition">Wyślij link</button>
        </form>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
