<?php
// Wysyłka maili przez SMTP (PHPMailer) i dziennik w tabeli email_log.
// Bez ustawień SMTP w config.php działa tryb pokazowy: mail nie wychodzi,
// a jego treść można podejrzeć w panelu administratora (Maile).

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

// Pełny adres strony do linków w mailach. Bierzemy go z konfiguracji, a nie z nagłówka Host,
// żeby nikt nie mógł podstawić własnej domeny do linku resetu hasła.
function adresStrony(string $sciezka = ''): string
{
    $baza = rtrim((string) (konfiguracja()['adres_strony'] ?? ''), '/');

    if ($baza === '') {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $baza = ($https ? 'https' : 'http') . '://' . ($_SERVER['SERVER_NAME'] ?? 'localhost') . BASE_URL;
        error_log('Brak adres_strony w config.php - linki w mailach z SERVER_NAME');
    }
    return $baza . '/' . ltrim($sciezka, '/');
}

function smtpSkonfigurowane(): bool
{
    return !empty(konfiguracja()['smtp']['host']);
}

// Prosty szablon: nagłówek, akapity, opcjonalny przycisk. Treść przychodzi już bez HTML.
function szablonMaila(string $tytul, array $akapity, ?string $przyciskAdres = null, string $przyciskTekst = ''): string
{
    $tresc = '';
    foreach ($akapity as $a) {
        $tresc .= '<p style="margin:0 0 14px;line-height:1.5">' . nl2br(e($a)) . '</p>';
    }
    if ($przyciskAdres !== null) {
        $tresc .= '<p style="margin:22px 0"><a href="' . e($przyciskAdres) . '" style="background:#D32F2F;color:#ffffff;'
            . 'text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:bold;display:inline-block">'
            . e($przyciskTekst) . '</a></p>'
            . '<p style="margin:0 0 14px;font-size:12px;color:#6B7280">Jeśli przycisk nie działa, skopiuj adres: '
            . e($przyciskAdres) . '</p>';
    }

    return '<!DOCTYPE html><html lang="pl"><body style="margin:0;background:#F3F4F6;font-family:Arial,sans-serif;color:#1F2937">'
        . '<div style="max-width:560px;margin:0 auto;padding:24px">'
        . '<div style="background:#D32F2F;color:#ffffff;padding:16px 20px;border-radius:14px 14px 0 0;font-weight:bold">mSygnalista</div>'
        . '<div style="background:#ffffff;padding:24px 20px;border-radius:0 0 14px 14px">'
        . '<h1 style="font-size:20px;margin:0 0 16px">' . e($tytul) . '</h1>' . $tresc . '</div>'
        . '<p style="font-size:12px;color:#6B7280;text-align:center;margin-top:16px">Wiadomość wysłana automatycznie, nie odpowiadaj na nią.</p>'
        . '</div></body></html>';
}

// Wysyła mail i zapisuje wynik w dzienniku. Zwraca true, gdy wysyłka się udała
// (albo w trybie pokazowym, gdy mail został zapisany).
function wyslijMaila(string $do, string $temat, string $html, string $tekst): bool
{
    $temat = mb_substr($temat, 0, 200);
    $dziennik = db()->prepare(
        'INSERT INTO email_log (recipient, subject, body, status, error) VALUES (:do, :temat, :tresc, :status, :blad)'
    );

    if (!smtpSkonfigurowane()) {
        // tryb pokazowy - zapisujemy wersję tekstową, żeby admin mógł kliknąć link z maila
        $dziennik->execute(['do' => $do, 'temat' => $temat, 'tresc' => $tekst, 'status' => 'logged', 'blad' => null]);
        return true;
    }

    $smtp = konfiguracja()['smtp'];
    $poczta = new PHPMailer(true);

    try {
        $poczta->isSMTP();
        $poczta->Host = $smtp['host'];
        $poczta->Port = (int) ($smtp['port'] ?? 587);
        $poczta->SMTPAuth = ($smtp['uzytkownik'] ?? '') !== '';
        $poczta->Username = $smtp['uzytkownik'] ?? '';
        $poczta->Password = $smtp['haslo'] ?? '';

        $szyfrowanie = $smtp['szyfrowanie'] ?? 'tls';
        if ($szyfrowanie === 'brak') {
            // tylko lokalny serwer testowy (np. Mailpit) - nigdy na produkcji
            $poczta->SMTPSecure = '';
            $poczta->SMTPAutoTLS = false;
        } else {
            $poczta->SMTPSecure = $szyfrowanie === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        }
        $poczta->CharSet = PHPMailer::CHARSET_UTF8;
        $poczta->Timeout = 15;

        $poczta->setFrom($smtp['nadawca_email'], $smtp['nadawca_nazwa'] ?? 'mSygnalista');
        $poczta->addAddress($do);
        $poczta->isHTML(true);
        $poczta->Subject = $temat;
        $poczta->Body = $html;
        $poczta->AltBody = $tekst;
        $poczta->send();

        // przy prawdziwej wysyłce treści nie przechowujemy (są w niej linki z tokenami)
        $dziennik->execute(['do' => $do, 'temat' => $temat, 'tresc' => null, 'status' => 'sent', 'blad' => null]);
        return true;
    } catch (PHPMailerException $ex) {
        error_log('Mail do ' . $do . ' nie wyszedł: ' . $poczta->ErrorInfo);
        $dziennik->execute([
            'do' => $do, 'temat' => $temat, 'tresc' => null, 'status' => 'failed',
            'blad' => mb_substr($poczta->ErrorInfo, 0, 255),
        ]);
        return false;
    }
}

// --- Gotowe wiadomości ---

function mailResetHasla(string $do, string $imie, string $token): bool
{
    $link = adresStrony('reset-hasla.php?token=' . urlencode($token));
    $akapity = [
        'Cześć ' . $imie . ',',
        'ktoś (miejmy nadzieję, że Ty) poprosił o zmianę hasła do konta w mSygnalista. Link działa przez 60 minut i można go użyć tylko raz.',
        'Jeśli to nie Ty, zignoruj tę wiadomość - hasło się nie zmieni.',
    ];
    return wyslijMaila($do, 'Reset hasła - mSygnalista',
        szablonMaila('Ustaw nowe hasło', $akapity, $link, 'Ustaw nowe hasło'),
        implode("\n\n", $akapity) . "\n\nNowe hasło ustawisz tutaj:\n" . $link);
}

function mailPotwierdzenieEmaila(string $do, string $imie, string $token): bool
{
    $link = adresStrony('potwierdz-email.php?token=' . urlencode($token));
    $akapity = [
        'Cześć ' . $imie . ',',
        'dziękujemy za założenie konta w mSygnalista. Potwierdź, że ten adres e-mail należy do Ciebie - link jest ważny przez 3 dni.',
    ];
    return wyslijMaila($do, 'Potwierdź adres e-mail - mSygnalista',
        szablonMaila('Potwierdź adres e-mail', $akapity, $link, 'Potwierdzam adres'),
        implode("\n\n", $akapity) . "\n\nPotwierdzenie:\n" . $link);
}

// Potwierdzenie zamówienia albo zmiany jego statusu. $wizyta - wiersz z widoku v_zamowienia.
function mailZamowienie(array $wizyta, string $rodzaj): bool
{
    $termin = date('d.m.Y', strtotime($wizyta['starts_at'])) . ', ' . date('H:i', strtotime($wizyta['starts_at']))
        . '–' . date('H:i', strtotime($wizyta['ends_at']));
    $naglowki = [
        'nowe' => ['Przyjęliśmy Twoje zamówienie #' . $wizyta['id'], 'Dziękujemy! Wizyta czeka na potwierdzenie przez inspektora - dostaniesz wtedy kolejną wiadomość.'],
        'confirmed' => ['Wizyta #' . $wizyta['id'] . ' potwierdzona', 'Inspektor potwierdził Twoją wizytę. Do zobaczenia!'],
        'cancelled' => ['Wizyta #' . $wizyta['id'] . ' została anulowana', 'Wizyta została anulowana. Jeśli to pomyłka, umów nowy termin na stronie.'],
    ];
    [$tytul, $opis] = $naglowki[$rodzaj];

    $akapity = [
        'Cześć ' . $wizyta['klient_imie'] . ',',
        $opis,
        'Usługa: ' . $wizyta['usluga'] . "\nInspektor: " . $wizyta['inspektor_imie'] . ' ' . $wizyta['inspektor_nazwisko']
            . "\nTermin: " . $termin . "\nCena: " . cena($wizyta['price_at_booking']),
    ];
    $link = adresStrony('konto/rezerwacje.php');

    return wyslijMaila($wizyta['klient_email'], $tytul . ' - mSygnalista',
        szablonMaila($tytul, $akapity, $link, 'Moje wizyty'),
        implode("\n\n", $akapity) . "\n\nTwoje wizyty: " . $link);
}

// Pobiera zamówienie z widoku i wysyła maila - używane po zapisie i zmianie statusu.
function powiadomOZamowieniu(int $id, string $rodzaj): void
{
    $zapytanie = db()->prepare('SELECT * FROM v_zamowienia WHERE id = :id');
    $zapytanie->execute(['id' => $id]);
    $wizyta = $zapytanie->fetch();

    if ($wizyta) {
        mailZamowienie($wizyta, $rodzaj);
    }
}
