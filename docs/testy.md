# Scenariusze testowe

Hasło do kont testowych: `Demo!mSygnalista2026` (szczegóły w README).

## Etap 2 – użytkownicy i logowanie

### Rejestracja

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| R1 | Wyślij pusty formularz | Komunikat przy każdym polu, nic nie zapisuje się w bazie |
| R2 | E-mail `zly@`, telefon `12ab` | „Adres e-mail ma nieprawidłowy format”, błąd telefonu |
| R3 | Różne hasła w polach hasło / powtórz | „Hasła nie są takie same” |
| R4 | Hasło `abcdefgh` (bez cyfry) | Błąd o literze i cyfrze |
| R5 | E-mail `Klient.Jan@example.test` (istniejący, inna wielkość liter) | „Konto z tym adresem e-mail już istnieje” |
| R6 | Imię `<script>alert(1)</script>` | Błąd walidacji, w polu widać tekst, skrypt się nie wykonuje |
| R7 | Poprawne dane | Konto utworzone, automatyczne zalogowanie, przejście do profilu, w bazie hash `$2y$...` i rola `citizen` |

### Logowanie i sesja

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| L1 | Zalogowanie jako `admin@example.test` | Przejście do `admin/index.php` |
| L2 | Zalogowanie jako `inspektor.pip@example.test` | Przejście do `inspektor/index.php` |
| L3 | Zalogowanie jako `klient.jan@example.test` | Przejście do `konto/profil.php` |
| L4 | Złe hasło / nieistniejący e-mail | Ten sam komunikat „Nieprawidłowy e-mail lub hasło” |
| L5 | `klient.nieaktywny@example.test` z poprawnym hasłem | Logowanie odrzucone |
| L6 | 5 razy złe hasło dla jednego e-maila, potem poprawne | „Zbyt wiele nieudanych prób…”, odblokowanie po 15 min |
| L7 | Kliknięcie „Wyloguj” | Powrót na stronę główną, `konto/profil.php` przekierowuje do logowania |
| L8 | Wejście na `wylogowanie.php` z paska adresu (GET) | Brak wylogowania – wymagany POST z tokenem |
| L9 | Dezaktywacja konta w bazie w trakcie sesji | Przy następnym kliknięciu użytkownik jest wylogowany |

### Uprawnienia (ręczne wpisanie adresu)

| # | Zalogowany jako | Adres | Oczekiwany wynik |
|---|---|---|---|
| U1 | niezalogowany | `admin/index.php`, `inspektor/index.php`, `konto/profil.php` | Przekierowanie do logowania |
| U2 | obywatel | `admin/index.php` | 403 „Nie masz uprawnień” |
| U3 | obywatel | `inspektor/index.php` | 403 |
| U4 | inspektor | `admin/index.php` | 403 |
| U5 | administrator | `inspektor/index.php` | Dostęp |

### Profil

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| P1 | Zmiana telefonu na `+48 500 600 700` | Zapisane jako `+48500600700` |
| P2 | Zmiana e-maila bez podania hasła | Błąd „podaj poprawne obecne hasło” |
| P3 | Zmiana e-maila na `admin@example.test` | „Ten adres e-mail jest już używany” |
| P4 | Zmiana hasła ze złym obecnym hasłem | Błąd, hasło bez zmian |
| P5 | Nowe hasło takie samo jak stare | Błąd |
| P6 | Poprawna zmiana hasła, wylogowanie, logowanie nowym | Działa |
| P7 | Formularz wysłany bez `csrf_token` (np. z innej strony) | 403 |

## Etap 3 – panel administratora

Logowanie jako `admin@example.test`.

### Dostęp

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| A1 | Obywatel lub inspektor wpisuje adres dowolnej strony z `admin/` | 403 |
| A2 | Eksport CSV (`rezerwacje.php?eksport=csv`) jako obywatel | 403 |
| A3 | Formularz wysłany bez `csrf_token` | 403 |

### Kategorie i usługi

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| K1 | Dodanie kategorii o istniejącej nazwie | „Kategoria o tej nazwie już istnieje” |
| K2 | Usunięcie kategorii z usługami | Odmowa, kategorię można ukryć |
| K3 | Ukrycie kategorii | Jej usługi znikają z oferty `uslugi.php` |
| S1 | Usługa z ceną `79,99` i czasem 45 min | W bazie `79.99` i `45` |
| S2 | Czas 7 minut, cena ujemna, nieistniejąca kategoria | Komunikat przy każdym polu |
| S3 | Usunięcie usługi z rezerwacjami | Odmowa, usługę można wyłączyć |
| S4 | Wyłączenie usługi | Znika z oferty, `uslugi.php?umow=ID` daje 400 |

### Inspektorzy i harmonogram

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| I1 | Nowy inspektor z e-mailem bez konta | Błąd „Nie ma konta z takim adresem” |
| I2 | Nowy inspektor z zajętym numerem służbowym | „Ten numer służbowy jest już zajęty” |
| I3 | Nowy inspektor z kontem obywatela | Konto dostaje rolę inspektora i po zalogowaniu trafia do panelu inspektora |
| I4 | Odznaczenie usługi z rezerwacjami | Przypisanie ma `is_active = 0`, rezerwacje zostają |
| I5 | Dezaktywacja jedynego inspektora usługi | Oferta pokazuje „brak dostępnych inspektorów” |
| H1 | Godziny nachodzące na istniejące tego samego dnia | Odmowa |
| H2 | Przerwa poza godzinami pracy lub nachodząca na inną | Odmowa |
| H3 | Podmiana `id` na grafik innego inspektora | Nic się nie zmienia |
| H4 | Urlop w czasie aktywnej rezerwacji | Zapis i ostrzeżenie z liczbą rezerwacji |

### Rezerwacje i log

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| Z1 | Filtry daty, statusu, inspektora i klienta | Lista i licznik się zgadzają, filtry zostają przy zmianie strony |
| Z2 | Błędna data lub status w adresie | Filtr jest ignorowany, brak błędu |
| Z3 | Oczekująca → potwierdzona → zrealizowana | Działa, każda zmiana jest w historii |
| Z4 | Zrealizowana → anulowana (ręcznie w żądaniu) | Odmowa |
| Z5 | Eksport CSV z filtrem statusu | Plik ma tylko przefiltrowane wiersze, Excel pokazuje polskie znaki |
| Z6 | Usługa o nazwie zaczynającej się od `=` | W CSV komórka ma `'` na początku |
| L1 | Dowolna operacja admina | Nowy wpis w `audyt.php` |

### Użytkownicy

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| UZ1 | Zablokowanie zalogowanego obywatela | Przy następnym kliknięciu jest wylogowany i nie może się zalogować |
| UZ2 | Próba zablokowania własnego konta (podmiana `id`) | „Nie możesz zmieniać blokady ani ról własnego konta” |
| UZ3 | Nadanie roli administratora | Po zalogowaniu użytkownik trafia do panelu admina |
| UZ4 | Wyszukiwanie po fragmencie nazwiska, filtr roli i „tylko zablokowane” | Licznik i lista się zgadzają |

## Etap 4 – rezerwacje

Grafik z danych testowych: inspektorzy pracują pon–pt 8:00–16:00 z przerwą 12:00–12:30.

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| R1 | Niezalogowany klika „Umów wizytę” | Logowanie, potem powrót do rezerwacji tej usługi |
| R2 | Usługa „Podstawy prawa pracy” | Do wyboru tylko inspektorzy, którzy ją prowadzą |
| R3 | Podmiana `inspektor=` na kogoś, kto nie prowadzi usługi | Komunikat i powrót do wyboru inspektora |
| R4 | Niedziela, 11.11 (święto), dzień w przeszłości, data za 3 miesiące | Brak wolnych godzin |
| R5 | Usługa 60 min w poniedziałek | Ostatni termin przed przerwą 11:00, po przerwie od 12:30, ostatni 15:00 |
| R6 | Klient A rezerwuje 10:00–11:00, klient B sprawdza usługę 30 min | B widzi 09:30 i 11:00, nie widzi 09:45–10:45 |
| R7 | B wysyła ręcznie `godzina=10:30` | „Ten termin jest już niedostępny” |
| R8 | Godzina spoza siatki (np. 09:07) | Odrzucona |
| R9 | Dwie osoby wysyłają ten sam termin w tej samej chwili | Zapisuje się dokładnie jedna rezerwacja |
| R10 | Klient A szuka terminu u innego inspektora w czasie swojej wizyty | Te godziny są niedostępne |
| R11 | Urlop inspektora 12:30–14:00 | Brak terminów w tym czasie |
| K1 | Klient anuluje swoją przyszłą wizytę | Status „Anulowana”, termin znowu wolny |
| K2 | Klient podmienia `id` na cudzą wizytę | 404 |
| K3 | Klient anuluje wizytę z przeszłości | Odmowa |
| K4 | Klient przekłada wizytę 10:00–10:30 na 10:15 tego samego dnia | Nowa wizyta 10:15, stara anulowana z adnotacją „Przełożona przez klienta…” |
| K5 | Przełożenie na godzinę zajętą przez kogoś innego | „Ten termin jest już niedostępny” |
| K6 | Ponowne przełożenie już anulowanej starej wizyty albo `przeloz=` cudzej wizyty | „Tej wizyty nie można przełożyć” |
| K7 | `rezerwacja.php?przeloz=ID&usluga=2&inspektor=3` | Usługa i inspektor zostają z przekładanej wizyty |
| P1 | Inspektor otwiera wizytę innego inspektora | 404 |
| P2 | Inspektor oznacza przyszłą wizytę jako zrealizowaną | Odmowa |
| P3 | Inspektor potwierdza wizytę z notatką | Notatka w historii statusów |
| P4 | Obywatel wpisuje adres `inspektor/rezerwacje.php` | 403 |

## Anonimowe zgłoszenia

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| Z1 | Zgłoszenie bez kategorii, z tytułem „abc”, krótkim opisem i datą z przyszłości | Komunikat przy każdym polu |
| Z2 | Plik `.jpg`, który w środku jest skryptem PHP | „niedozwolony typ” |
| Z3 | Plik większy niż 10 MB albo 4 pliki | Odmowa z komunikatem |
| Z4 | Poprawne zgłoszenie z PDF i PNG | Token na ekranie, po odświeżeniu strony token już się nie pokazuje |
| Z5 | Czwarte zgłoszenie w ciągu godziny z tej samej sieci (także po usunięciu ciasteczek) | „Z tej sieci wysłano już kilka zgłoszeń” (429) |
| Z6 | Status po tokenie (także małymi literami, ze spacjami) | Status „Nowe” i przebieg sprawy |
| Z7 | Status dla `demo-msygnalista-03` | „Rozpatrzone” i informacja od inspektora |
| Z8 | 21 błędnych tokenów pod rząd z jednej sieci | „Zbyt wiele prób” (429) |

### Obsługa zgłoszeń

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| ZO1 | Inspektor otwiera sprawę nieprzydzieloną albo przydzieloną komuś innemu | 404 |
| ZO2 | Inspektor pobiera załącznik sprawy, której nie prowadzi | 404 |
| ZO3 | Obywatel lub niezalogowany otwiera `pobierz-zalacznik.php?id=…` | 403 / logowanie |
| ZO4 | Admin przydziela sprawę inspektorowi | Sprawa pojawia się na liście inspektora, wpis `report.assign` w logu |
| ZO5 | Inspektor pobiera załącznik przydzielonej sprawy | Plik identyczny z wysłanym, `Content-Disposition: attachment` |
| ZO6 | Zamknięcie sprawy bez informacji dla zgłaszającego | Prośba o wpisanie informacji |
| ZO7 | Zmiana „W trakcie analizy” → „Nowe” | Odmowa |
| ZO8 | Anonimowe zgłoszenie „Wykroczenie drogowe” | Sprawa od razu na liście `inspektor.drogi@example.test` (wyzwalacz `trg_report_before_insert`) |
| ZO9 | Admin odznacza inspektorowi wszystkie dziedziny, potem nowe zgłoszenie z tej dziedziny | Sprawa bez przydziału, widoczna w filtrze „bez przydziału” u admina |
| ZO8 | Zgłaszający sprawdza status po tokenie | Widzi nowy status i informację, nie widzi notatki wewnętrznej |

## Bezpieczeństwo

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| B1 | Zalogowanie na dwóch przeglądarkach, zmiana hasła w jednej | Druga przy kolejnym kliknięciu trafia na logowanie |
| B2 | Nagłówki odpowiedzi (`curl -I`) | `Content-Security-Policy`, `X-Frame-Options`, `Permissions-Policy`, `Server: Apache` bez wersji |
| B3 | Konsola przeglądarki na stronach z wykresem i rezerwacją | Brak błędów CSP |
| B4 | Wysłanie zgłoszenia na serwerze z Dockera | W logu Apache brak wpisu `zgloszenie.php` i brak IP zgłaszającego |
| B5 | Formularz zgłoszenia wysłany po wygaśnięciu sesji | Komunikat, a wpisany tytuł i opis zostają w formularzu |
| B6 | Pole pliku o nazwie `zalaczniki[0][]` | Zgłoszenie przyjęte bez błędu 500, plik pominięty |
| B7 | Admin oznacza przyszłą wizytę jako zrealizowaną albo potwierdza miniętą | Odmowa z komunikatem |
| B8 | Nieistniejący adres, np. `/abc.php` | Strona 404 w wyglądzie aplikacji |

## Sklep – nowe funkcje

Konta testowe i hasło w README. Bez SMTP maile są w panelu admina → **Maile**.

### Konto i maile

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| S1 | Rejestracja nowego konta | Mail „Potwierdź adres e-mail”, w nagłówku przypomnienie o potwierdzeniu |
| S2 | Kliknięcie linku potwierdzającego | „Adres e-mail został potwierdzony”, drugi klik – „nieprawidłowy albo wygasł” |
| S3 | „Nie pamiętasz hasła?” dla istniejącego i nieistniejącego e-maila | Ten sam komunikat; mail z linkiem tylko dla istniejącego |
| S4 | Ustawienie nowego hasła z linku | Logowanie nowym hasłem działa, link drugi raz nie działa, inne sesje są wylogowane |
| S5 | Zmiana e-maila w profilu | Mail z potwierdzeniem na nowy adres, status „niepotwierdzony” |
| S6 | Złożenie zamówienia, potwierdzenie przez inspektora, anulowanie | Trzy maile: przyjęcie, potwierdzenie, anulowanie |

### Oferta i kalendarz

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| S7 | Filtr dnia na niedzielę lub święto | „W tym dniu nie ma wolnych terminów” |
| S8 | Filtr kategorii + „tylko dostępne” | Tylko usługi z tej kategorii z wolnym terminem |
| S9 | Kalendarz przy rezerwacji, przełączanie miesięcy | Dni z terminami klikalne z liczbą wolnych godzin, weekendy i święta wyszarzone, nie da się przejść poza zakres rezerwacji |

### Uprawnienia zaplecza

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| S10 | Pracownik obsługi otwiera panel | Zakładki: Start, Kategorie, Usługi, Harmonogram, Zamówienia |
| S11 | Pracownik obsługi wpisuje `admin/uzytkownicy.php`, `admin/audyt.php`, `admin/maile.php` | 403 |
| S12 | Admin nadaje klientowi rolę pracownika | Klient widzi link „Administracja” i zakładki pracownika |
| S13 | Admin edytuje dane klienta (zajęty e-mail, potem poprawny) | Błąd przy zajętym, zapis i wpis w logu przy poprawnym |

### Baza danych

| # | Kroki | Oczekiwany wynik |
|---|---|---|
| S14 | W phpMyAdmin ręczny `INSERT` wizyty nachodzącej na istniejącą | Błąd `Termin jest juz zajety` (wyzwalacz) |
| S15 | `SELECT * FROM v_statystyki;` i `SELECT fn_wartosc_zamowien(5);` | Liczniki i suma zamówień klienta |
| S16 | Przycisk „Anuluj przeterminowane” w panelu | Procedura anuluje niepotwierdzone wizyty po terminie, wpis w historii |
| S17 | `UPDATE reservation_status_history ...` albo `DELETE FROM audit_logs ...` | Błąd – historia tylko do dopisywania |
