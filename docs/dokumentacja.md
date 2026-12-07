# mSygnalista – sklep z usługami. Dokumentacja aplikacji

Wersja dokumentu: grudzień 2026

## Spis treści

1. [Wprowadzenie](#1-wprowadzenie)
2. [Wymagania i technologie](#2-wymagania-i-technologie)
3. [Architektura aplikacji](#3-architektura-aplikacji)
4. [Baza danych](#4-baza-danych)
5. [Instalacja i konfiguracja](#5-instalacja-i-konfiguracja)
6. [Instrukcja użytkownika](#6-instrukcja-użytkownika)
7. [Bezpieczeństwo](#7-bezpieczeństwo)
8. [Testy](#8-testy)
9. [Ograniczenia i możliwy rozwój](#9-ograniczenia-i-możliwy-rozwój)

---

## 1. Wprowadzenie

### Cel aplikacji

mSygnalista to sklep internetowy z usługami: klienci zamawiają płatne konsultacje z inspektorami (prawo pracy, ruch drogowy, instytucje publiczne) w wybranym terminie. Aplikacja pilnuje dostępności inspektorów, nie dopuszcza do podwójnych rezerwacji i powiadamia klienta mailem. Dodatkowo pozwala anonimowo zgłaszać nieprawidłowości i śledzić ich status po tokenie.

### Odbiorcy dokumentu

- osoby oceniające i rozwijające aplikację (rozdziały 3, 4, 5, 7),
- użytkownicy: klient, inspektor, pracownik obsługi i administrator (rozdział 6).

### Słownik

| Pojęcie | Znaczenie |
|---|---|
| Usługa | Konsultacja w ofercie, ma kategorię, cenę i czas trwania |
| Zamówienie / wizyta | Rezerwacja usługi u inspektora w konkretnym terminie (tabela `reservations`) |
| Inspektor (pracownik) | Osoba prowadząca konsultacje, ma grafik i przypisane usługi |
| Pracownik obsługi | Pracownik biura: zarządza ofertą, grafikiem i zamówieniami, bez dostępu do kont i logu |
| Administrator | Pełny dostęp do panelu zaplecza |
| Zgłoszenie | Anonimowa informacja o nieprawidłowości, dostęp po tokenie |

---

## 2. Wymagania i technologie

| Element | Wersja / opis |
|---|---|
| PHP | 8.1 lub nowszy (rozszerzenia: pdo_mysql, mbstring, fileinfo) |
| Baza danych | MySQL 8.0.16+ / 8.4 lub MariaDB 10.6+ (testowane: MySQL 8.4, MariaDB 11.4) |
| Serwer WWW | Apache lub dowolny serwer z PHP; katalog publiczny: `public/` |
| Frontend | HTML5, CSS3 (Tailwind CSS zbudowany do pliku), JavaScript bez bibliotek, Font Awesome |
| Poczta | PHPMailer 7.4 przez SMTP (np. Brevo) albo tryb pokazowy bez wysyłki |
| Narzędzia | Composer (PHPMailer, katalog `vendor/` jest w repozytorium), Node tylko do przebudowy CSS |

Aplikacja nie korzysta z frameworka – jest napisana w czystym PHP z wyraźnym podziałem na warstwy (rozdział 3).

---

## 3. Architektura aplikacji

### Warstwy

```mermaid
flowchart LR
    P[Przeglądarka] -->|żądanie HTTP| S["public/*.php<br/>(strony: obsługa żądania + widok)"]
    S --> I["includes/init.php<br/>sesja, nagłówki, błędy"]
    S --> L["includes/*.php<br/>logika: auth, rezerwacje,<br/>zgłoszenia, poczta"]
    L --> D["includes/db.php<br/>PDO, prepared statements"]
    D --> B[("MySQL<br/>tabele, widoki, funkcje,<br/>procedura, wyzwalacze")]
    L --> M[SMTP]
    S --> H["includes/header.php / footer.php<br/>wspólny układ strony"]
```

| Warstwa | Pliki | Odpowiedzialność |
|---|---|---|
| Punkt wejścia i widok | `public/*.php`, `public/konto/`, `public/inspektor/`, `public/admin/` | odczyt i walidacja danych z formularza, wywołanie logiki, wyświetlenie HTML |
| Wspólny układ | `includes/header.php`, `includes/footer.php`, `public/assets/` | nagłówek z nawigacją zależną od uprawnień, komunikaty, stopka, CSS i JS |
| Logika aplikacji | `includes/auth.php`, `includes/rezerwacje.php`, `includes/zgloszenia.php`, `includes/poczta.php`, `includes/functions.php` | logowanie i uprawnienia, liczenie wolnych terminów, zapis zamówień, tokeny, maile |
| Dostęp do danych | `includes/db.php` | jedno połączenie PDO na żądanie, strefa czasowa bazy |
| Baza | `database/database.sql` | struktura, reguły integralności, widoki, funkcje, procedura, wyzwalacze, dane testowe |
| Konfiguracja | `config/config.php` (poza repozytorium) | dane bazy, adres strony, SMTP, sekret |

### Przebieg typowego żądania (złożenie zamówienia)

1. `public/rezerwacja.php` dołącza `includes/init.php` (sesja, nagłówki bezpieczeństwa) i sprawdza uprawnienie klienta.
2. Kolejne kroki (usługa → inspektor → data → godzina → potwierdzenie) są parametrami w adresie i każdy jest walidowany na serwerze.
3. Kalendarz i lista godzin pochodzą z `wolneGodziny()` (grafik, przerwy, urlopy, święta, czas trwania usługi, zajęte terminy). Lista godzin dla innej daty jest pobierana przez AJAX (`?json=1`).
4. Po potwierdzeniu `zarezerwuj()` otwiera transakcję, blokuje wiersz inspektora, sprawdza termin jeszcze raz i zapisuje wizytę. Wyzwalacz w bazie dodatkowo blokuje zapis w zajęty termin.
5. `powiadomOZamowieniu()` wysyła mail z potwierdzeniem, a klient trafia do historii zamówień.

### Struktura katalogów

```
mSygnalista/
├── public/                  # jedyny katalog dostępny z przeglądarki
│   ├── index.php, uslugi.php, rezerwacja.php
│   ├── logowanie.php, rejestracja.php, wylogowanie.php
│   ├── zapomnialem-hasla.php, reset-hasla.php, potwierdz-email.php
│   ├── zgloszenie.php, status.php, pobierz-zalacznik.php, 404.php
│   ├── konto/               # profil i historia zamówień klienta
│   ├── inspektor/           # panel inspektora
│   ├── admin/               # panel zaplecza (wg uprawnień)
│   └── assets/              # css, js, obrazy
├── includes/                # logika i wspólny kod
├── config/                  # config.example.php (wzór), config.php (lokalny, poza Git)
├── database/database.sql    # skrypt bazy
├── storage/                 # załączniki zgłoszeń i logi (poza public/)
├── vendor/                  # PHPMailer (Composer)
├── docs/                    # dokumentacja, opis rozwiązań bazy, scenariusze testów
├── tests/                   # testy automatyczne reguły kolizji
├── tailwind/, package.json  # źródło CSS
└── deploy/                  # wersja online (Cloudflare Containers)
```

---

## 4. Baza danych

### Schemat (najważniejsze tabele)

```mermaid
erDiagram
    users ||--o{ user_roles : ma
    roles ||--o{ user_roles : nadana
    roles ||--o{ role_permissions : daje
    permissions ||--o{ role_permissions : w
    users ||--o| inspectors : "profil inspektora"
    service_categories ||--o{ services : grupuje
    inspectors ||--o{ inspector_services : prowadzi
    services ||--o{ inspector_services : prowadzona
    inspector_services ||--o{ reservations : "para inspektor-usługa"
    users ||--o{ reservations : zamawia
    reservation_statuses ||--o{ reservations : status
    reservations ||--o{ reservation_status_history : historia
    inspectors ||--o{ work_schedules : grafik
    work_schedules ||--o{ schedule_breaks : przerwy
    inspectors ||--o{ inspector_absences : nieobecności
    inspectors ||--o{ availability_overrides : dyżury
    users ||--o{ account_tokens : tokeny
    report_categories ||--o{ reports : rodzaj
    inspectors |o--o{ reports : prowadzi
    inspectors ||--o{ inspector_report_categories : dziedziny
    report_categories ||--o{ inspector_report_categories : obsługiwana
    reports ||--o{ report_attachments : załączniki
    reports ||--o{ report_status_history : historia
    users ||--o{ audit_logs : wykonał

    users {
        bigint id PK
        varchar email UK
        varchar password_hash
        bool is_active
        datetime email_verified_at
    }
    services {
        int id PK
        smallint category_id FK
        decimal price
        smallint duration_minutes
        bool is_active
    }
    reservations {
        bigint id PK
        bigint client_id FK
        bigint inspector_id FK
        int service_id FK
        datetime starts_at
        datetime ends_at
        decimal price_at_booking
        varchar status_code FK
    }
    inspector_services {
        bigint inspector_id PK
        int service_id PK
        bool is_active
    }
```

### Grupy tabel

| Grupa | Tabele |
|---|---|
| Konta i uprawnienia | `users`, `roles`, `user_roles`, `permissions`, `role_permissions`, `account_tokens`, `login_attempts` |
| Oferta | `service_categories`, `services`, `inspectors`, `inspector_services` (relacja N:M) |
| Kalendarz | `work_schedules`, `schedule_breaks`, `availability_overrides`, `inspector_absences`, `holidays` |
| Zamówienia | `reservations`, `reservation_statuses`, `reservation_status_history` |
| Zgłoszenia | `reports`, `report_categories`, `report_statuses`, `report_attachments`, `report_status_history` |
| Techniczne | `audit_logs`, `email_log`, `rate_limits` |

### Integralność danych

- klucze główne i obce we wszystkich relacjach, w tym złożony klucz `(inspector_id, service_id)` – wizyty nie da się zapisać u inspektora, który nie prowadzi danej usługi,
- `UNIQUE` na e-mailu, numerze służbowym, nazwie kategorii, nazwie usługi w kategorii i skrótach tokenów,
- ograniczenia `CHECK`: czas usługi 5–480 minut, cena ≥ 0, koniec wizyty po początku i tego samego dnia, dozwolone statusy, rodzaje nieobecności i typy plików,
- `price_at_booking` – cena zapisana w chwili zamówienia, więc zmiana cennika nie zmienia historii.

### Widoki, funkcje, procedura, wyzwalacze, transakcje

Pełny opis z miejscami użycia w kodzie jest w pliku [`docs/baza-danych-rozwiazania.txt`](baza-danych-rozwiazania.txt). Skrót:

| Obiekt | Rola |
|---|---|
| `v_oferta` | aktywna oferta z liczbą dostępnych inspektorów – strona usług |
| `v_zamowienia` | zamówienia z nazwami – historia klienta, panel admina, eksport CSV, maile |
| `v_statystyki` | liczniki i przychód na stronie startowej panelu |
| `fn_termin_zajety()` | reguła kolizji terminów używana przez wyzwalacze |
| `fn_wartosc_zamowien()` | łączna wartość zamówień klienta |
| `sp_anuluj_przeterminowane()` | anulowanie niepotwierdzonych wizyt po terminie (przycisk w panelu) |
| `trg_reservation_before_insert/update` | blokada podwójnej rezerwacji na poziomie bazy |
| `trg_*_history` | automatyczna historia statusów zamówień i zgłoszeń |
| `trg_*_no_update/no_delete` | historia i log tylko do dopisywania |
| `trg_users_before_insert/update` | e-mail małymi literami, ponowne potwierdzenie po zmianie adresu |
| `trg_report_before_insert` | automatyczny przydział nowego zgłoszenia inspektorowi z danej dziedziny |
| transakcje | zamówienie, przełożenie, zmiana statusu, rejestracja, reset hasła, zgłoszenie z plikami |

---

## 5. Instalacja i konfiguracja

### Lokalnie (MAMP / XAMPP)

1. Skopiuj projekt do katalogu serwera, np. `htdocs/mSygnalista`.
2. Utwórz pustą bazę (np. `msygnalista`) z kodowaniem `utf8mb4_unicode_ci`, wybierz ją w phpMyAdmin i zaimportuj `database/database.sql`.
3. Skopiuj `config/config.example.php` jako `config/config.php` i uzupełnij dane bazy, `sekret` (losowy ciąg) i `adres_strony` (adres katalogu `public`).
4. Otwórz `http://localhost:8888/mSygnalista/public/` (port zależy od serwera).

### Na serwerze (hosting z PHP i MySQL)

1. Załóż bazę w panelu hostingu i zaimportuj `database/database.sql` przez phpMyAdmin. Hosting musi pozwalać na tworzenie wyzwalaczy i funkcji (na MySQL z binlogiem: `log_bin_trust_function_creators`).
2. Wgraj pliki (FTP/SFTP). Katalogiem głównym domeny powinien być `public/`. Jeśli hosting na to nie pozwala, wgraj całość, a `public/` wskaż jako katalog strony w panelu.
3. Utwórz `config/config.php` na serwerze z danymi bazy, adresem strony i SMTP.
4. Upewnij się, że PHP może zapisywać do `storage/logs` i `storage/zalaczniki`.

### Wersja online (Cloudflare)

Katalog `deploy/` buduje obraz z Apache, PHP i MariaDB. `start.sh` przy starcie zakłada bazę, importuje `database.sql` i tworzy `config.php` z losowym hasłem do bazy, a Worker sprawdza kod dostępu i przekazuje ruch do kontenera. Po 30 minutach bez ruchu kontener usypia i baza wraca do danych z `database.sql`.

```bash
cd deploy && npm install && npx wrangler deploy
```

### Wysyłka maili

W `config.php` w sekcji `smtp` podaj serwer, port, login, hasło (klucz SMTP) i adres nadawcy potwierdzony u dostawcy, np. Brevo: `smtp-relay.brevo.com`, port 587, `tls`. Bez tych danych aplikacja działa w trybie pokazowym: maile zapisują się w bazie i administrator widzi je w zakładce **Maile** (z klikalnymi linkami resetu hasła i potwierdzenia).

### Testy automatyczne

```bash
php tests/kolizje_test.php
```

---

## 6. Instrukcja użytkownika

Hasło do wszystkich kont testowych: `Demo!mSygnalista2026`.

| Rola | Konto testowe | Po zalogowaniu |
|---|---|---|
| Administrator | `admin@example.test` | panel zaplecza – wszystkie zakładki |
| Pracownik obsługi | `pracownik@example.test` | panel zaplecza – oferta, harmonogram, zamówienia |
| Inspektor | `inspektor.pip@example.test` | panel inspektora |
| Klient | `klient.jan@example.test` | profil i historia zamówień |

### Klient

- **Rejestracja** – imię, nazwisko, e-mail, telefon, hasło. Na e-mail przychodzi link potwierdzający (do czasu potwierdzenia widać przypomnienie z przyciskiem „Wyślij ponownie”).
- **Nie pamiętam hasła** – link na stronie logowania; na e-mail przychodzi jednorazowy link ważny 60 minut.
- **Oferta** (`Konsultacje`) – filtr kategorii, dnia z kalendarza i „tylko dostępne”; przy każdej usłudze widać najbliższy wolny termin.
- **Zamówienie** – wybór usługi, inspektora, dnia w kalendarzu miesięcznym (liczba pod datą = wolne terminy), godziny i potwierdzenie. Bez logowania strona przekierowuje do logowania i wraca do wybranej usługi.
- **Moje wizyty** – historia zamówień z łączną wartością, przełożenie i anulowanie przyszłej wizyty.
- **Moje konto** – edycja danych, zmiana hasła (wylogowuje inne urządzenia), status potwierdzenia e-maila.
- Maile: przyjęcie zamówienia, potwierdzenie przez inspektora, anulowanie.

### Inspektor

- **Panel inspektora** – liczniki i wizyty na dziś.
- **Moje wizyty** – dzisiaj / nadchodzące / historia; szczegóły z danymi klienta; potwierdzenie, odwołanie i oznaczenie jako zrealizowana (dopiero po rozpoczęciu wizyty).
- **Zgłoszenia** – sprawy z jego dziedzin (przydzielane automatycznie przy wysłaniu zgłoszenia albo ręcznie przez administratora), zmiana statusu z informacją dla zgłaszającego.

### Pracownik obsługi

Panel zaplecza z zakładkami: Start, Kategorie, Usługi, Harmonogram, Zamówienia. Pozostałe strony panelu (użytkownicy, inspektorzy, zgłoszenia, log, maile) zwracają błąd 403 także po wpisaniu adresu ręcznie.

### Administrator

| Zakładka | Możliwości |
|---|---|
| Start | liczniki, przychód z miesiąca, wykres wizyt, wizyty na dziś, anulowanie przeterminowanych |
| Kategorie, Usługi | dodawanie, edycja, ukrywanie / wyłączanie, usuwanie (gdy nie ma zależności), cena i czas trwania |
| Inspektorzy | nadanie roli inspektora kontu, dane, aktywność, przypisanie wielu usług i dziedzin zgłoszeń |
| Harmonogram | godziny pracy, przerwy, urlopy i nieobecności inspektorów |
| Zamówienia | lista z filtrami (data, status, inspektor, klient), szczegóły, zmiana statusu, historia, eksport CSV |
| Użytkownicy | wyszukiwanie, edycja danych klienta, blokowanie kont, nadawanie ról pracownika i administratora |
| Zgłoszenia | wszystkie sprawy, zmiana przydziału inspektora |
| Log | kto i kiedy zmienił dane |
| Maile | dziennik wysłanych maili |

---

## 7. Bezpieczeństwo

| Zagrożenie | Zabezpieczenie |
|---|---|
| SQL injection | wyłącznie prepared statements PDO (bez emulacji) |
| XSS | każde wypisanie przez `e()` (`htmlspecialchars`), nagłówek CSP bez skryptów inline |
| CSRF | token w każdym formularzu zmieniającym dane |
| Hasła | `password_hash()` / `password_verify()` (bcrypt) |
| Sesja | nowy identyfikator po zalogowaniu i co 15 min, `HttpOnly`, `SameSite`, wylogowanie po 30 min bezczynności; zmiana hasła i blokada konta kończą wszystkie sesje |
| Zgadywanie haseł | 5 błędnych prób na e-mail → blokada na 15 minut |
| Reset hasła | jednorazowy token (w bazie tylko skrót SHA-256), ważny 60 min; ta sama odpowiedź, gdy konto nie istnieje; adres w linku z konfiguracji, nie z nagłówka `Host` |
| Uprawnienia | każda strona zaplecza sprawdza konkretne uprawnienie z `role_permissions` |
| Cudze dane | właściciel sprawdzany w zapytaniu – podmiana numeru w adresie daje 404 |
| Podwójna rezerwacja | transakcja z `FOR UPDATE` + wyzwalacz w bazie |
| Pliki | typ sprawdzany po zawartości, losowe nazwy poza `public/`, pobieranie tylko dla uprawnionych |
| Wyciek informacji | błędy tylko w `storage/logs/app.log`, użytkownik widzi ogólny komunikat |

---

## 8. Testy

- `tests/kolizje_test.php` – test automatyczny reguły nakładania się wizyt (przykład 10:00–11:00) i liczenia godzin pracy.
- `docs/testy.md` – scenariusze testów ręcznych dla wszystkich modułów (rejestracja, logowanie, uprawnienia, oferta, rezerwacje, panele, zgłoszenia, bezpieczeństwo, maile).
- Skrypt bazy był importowany i sprawdzany na MySQL 8.4 oraz MariaDB 11.4 (widoki, funkcje, procedura, wyzwalacz blokujący podwójną rezerwację).

---

## 9. Ograniczenia i możliwy rozwój

- Brak płatności online – zamówienie jest opłacane na miejscu (cena zapisana w zamówieniu).
- Przypomnienia mailowe dzień przed wizytą wymagałyby zadania cron na serwerze.
- Rejestracja informuje, że e-mail jest zajęty (wygoda kosztem możliwości sprawdzenia istnienia konta); przy większym ruchu warto dodać CAPTCHA.
