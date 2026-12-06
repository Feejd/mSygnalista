<?php
// wysyłka maili przez SMTP (PHPMailer) i dziennik w tabeli email_log.
// bez ustawień SMTP w config.php działa tryb pokazowy: mail nie wychodzi,
// a jego treść można podejrzeć w panelu administratora (Maile).
// plik nie jest w init.php - dołączają go tylko strony, które wysyłają maile

// autoloader Composera ładuje klasy PHPMailera z vendor/ dopiero wtedy, gdy są potrzebne
require_once __DIR__ . '/../vendor/autoload.php';

// alias, bo nazwa Exception kolidowałaby z wbudowaną klasą PHP
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

// pełny adres strony (z http/https i domeną) do linków w mailach. bierzemy go z konfiguracji, a nie z nagłówka Host,
// żeby nikt nie mógł podstawić własnej domeny do linku resetu hasła: Host ustawia klient, więc atakujący
// mógłby poprosić o reset cudzego konta z Host: zla-strona.pl i ofiara dostałaby link z tokenem do jego serwera.
// SERVER_NAME to tylko awaryjne wyjście, gdy brak adres_strony - wtedy zostaje ślad w logu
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

// czy w config.php jest serwer SMTP; jeśli nie, wyslijMaila() działa w trybie pokazowym
function smtpSkonfigurowane(): bool
{
    return !empty(konfiguracja()['smtp']['host']);
}

// prosty szablon: nagłówek, akapity, opcjonalny przycisk; zwraca cały dokument HTML maila.
// treść przychodzi już bez HTML - każdy akapit idzie przez e(), a nl2br dopiero potem zamienia
// \n na <br>, więc imię czy nazwa usługi z bazy nie wstrzyknie znaczników do maila.
// style są inline, bo programy pocztowe często wycinają <style> i zewnętrzne CSS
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

// wysyła mail i zapisuje wynik w dzienniku. zwraca true, gdy wysyłka się udała
// (albo w trybie pokazowym, gdy mail został zapisany), false przy błędzie SMTP.
// $html to wersja HTML, $tekst - wersja zwykłym tekstem dla programów, które HTML-a nie pokazują.
// błąd wysyłki nie przerywa strony - jest łapany, logowany i zapisywany jako 'failed'
function wyslijMaila(string $do, string $temat, string $html, string $tekst): bool
{
    // temat przycinamy do długości kolumny subject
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
    // true = PHPMailer rzuca wyjątki przy błędach, zamiast tylko zwracać false
    $poczta = new PHPMailer(true);

    try {
        $poczta->isSMTP();
        $poczta->Host = $smtp['host'];
        $poczta->Port = (int) ($smtp['port'] ?? 587);
        // logowanie do serwera SMTP tylko wtedy, gdy w konfiguracji podano użytkownika
        $poczta->SMTPAuth = ($smtp['uzytkownik'] ?? '') !== '';
        $poczta->Username = $smtp['uzytkownik'] ?? '';
        $poczta->Password = $smtp['haslo'] ?? '';

        // 'ssl' - szyfrowane od początku połączenia (zwykle port 465),
        // inaczej STARTTLS - połączenie zaczyna się jawnie i przełącza na szyfrowane (port 587)
        $szyfrowanie = $smtp['szyfrowanie'] ?? 'tls';
        if ($szyfrowanie === 'brak') {
            // tylko lokalny serwer testowy (np. Mailpit) - nigdy na produkcji, hasło i treść szłyby jawnie;
            // SMTPAutoTLS false, bo PHPMailer sam włączyłby TLS, gdy serwer go oferuje
            $poczta->SMTPSecure = '';
            $poczta->SMTPAutoTLS = false;
        } else {
            $poczta->SMTPSecure = $szyfrowanie === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        }
        $poczta->CharSet = PHPMailer::CHARSET_UTF8;
        // max 15 s czekania na serwer pocztowy, żeby strona nie wisiała w nieskończoność
        $poczta->Timeout = 15;

        $poczta->setFrom($smtp['nadawca_email'], $smtp['nadawca_nazwa'] ?? 'mSygnalista');
        $poczta->addAddress($do);
        $poczta->isHTML(true);
        $poczta->Subject = $temat;
        $poczta->Body = $html;
        $poczta->AltBody = $tekst;
        $poczta->send();

        // przy prawdziwej wysyłce treści nie przechowujemy (są w niej linki z tokenami),
        // więc wyciek tabeli email_log nie daje działających linków resetu hasła
        $dziennik->execute(['do' => $do, 'temat' => $temat, 'tresc' => null, 'status' => 'sent', 'blad' => null]);
        return true;
    } catch (PHPMailerException $ex) {
        // ErrorInfo to opis błędu od PHPMailera; do bazy najwyżej 255 znaków (rozmiar kolumny error)
        error_log('Mail do ' . $do . ' nie wyszedł: ' . $poczta->ErrorInfo);
        $dziennik->execute([
            'do' => $do, 'temat' => $temat, 'tresc' => null, 'status' => 'failed',
            'blad' => mb_substr($poczta->ErrorInfo, 0, 255),
        ]);
        return false;
    }
}

// --- gotowe wiadomości ---

// mail z linkiem do ustawienia nowego hasła; $token to surowy token z utworzToken() (w bazie jest tylko jego skrót).
// urlencode na wszelki wypadek, choć token w base64url i tak ma tylko bezpieczne znaki
function mailResetHasla(string $do, string $imie, string $token): bool
{
    $link = adresStrony('reset-hasla.php?token=' . urlencode($token));
    $akapity = [
        'Cześć ' . $imie . ',',
        'ktoś (miejmy nadzieję, że Ty) poprosił o zmianę hasła do konta w mSygnalista. Link działa przez 60 minut i można go użyć tylko raz.',
        'Jeśli to nie Ty, zignoruj tę wiadomość - hasło się nie zmieni.',
    ];
    // wersja tekstowa to te same akapity połączone pustą linią plus goły link
    return wyslijMaila($do, 'Reset hasła - mSygnalista',
        szablonMaila('Ustaw nowe hasło', $akapity, $link, 'Ustaw nowe hasło'),
        implode("\n\n", $akapity) . "\n\nNowe hasło ustawisz tutaj:\n" . $link);
}

// mail z linkiem potwierdzającym adres e-mail (token ważny 3 dni, cel 'verify_email')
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

// potwierdzenie zamówienia albo zmiany jego statusu. $wizyta - wiersz z widoku v_zamowienia.
// $rodzaj: 'nowe', 'confirmed' albo 'cancelled' - wybiera tytuł i opis z tablicy $naglowki
function mailZamowienie(array $wizyta, string $rodzaj): bool
{
    // np. "12.03.2026, 10:00–11:00" - data i godziny z DATETIME z bazy
    $termin = date('d.m.Y', strtotime($wizyta['starts_at'])) . ', ' . date('H:i', strtotime($wizyta['starts_at']))
        . '–' . date('H:i', strtotime($wizyta['ends_at']));
    $naglowki = [
        'nowe' => ['Przyjęliśmy Twoje zamówienie #' . $wizyta['id'], 'Dziękujemy! Wizyta czeka na potwierdzenie przez inspektora - dostaniesz wtedy kolejną wiadomość.'],
        'confirmed' => ['Wizyta #' . $wizyta['id'] . ' potwierdzona', 'Inspektor potwierdził Twoją wizytę. Do zobaczenia!'],
        'cancelled' => ['Wizyta #' . $wizyta['id'] . ' została anulowana', 'Wizyta została anulowana. Jeśli to pomyłka, umów nowy termin na stronie.'],
    ];
    // rozpakowanie dwuelementowej tablicy na dwie zmienne
    [$tytul, $opis] = $naglowki[$rodzaj];

    // cena z price_at_booking, czyli zapamiętana w chwili zamówienia - późniejsza zmiana cennika jej nie zmienia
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

// pobiera zamówienie z widoku i wysyła maila - używane po zapisie i zmianie statusu.
// woła się ją po zatwierdzeniu zmiany, a wynik wysyłki jest pomijany - nieudany mail
// zostaje tylko w dzienniku i nie cofa zamówienia
function powiadomOZamowieniu(int $id, string $rodzaj): void
{
    $zapytanie = db()->prepare('SELECT * FROM v_zamowienia WHERE id = :id');
    $zapytanie->execute(['id' => $id]);
    $wizyta = $zapytanie->fetch();

    if ($wizyta) {
        mailZamowienie($wizyta, $rodzaj);
    }
}
