# ![Logo](https://zapodaj.net/images/01b22954bf7b0.png)

**mSygnalista – sklep z usługami.** Klienci zamawiają konsultacje z inspektorami (prawo pracy, ruch drogowy, instytucje publiczne) w wolnym terminie z kalendarza. Sklep powstał z rozbudowy wcześniejszej wersji aplikacji (rezerwacje wizyt i anonimowe zgłoszenia).

**Autor:** Dominik Pieńkowski

| | |
|---|---|
| Sklep | https://msygnalista.alwaysdata.net |
| phpMyAdmin | https://phpmyadmin.alwaysdata.com/ (baza `msygnalista_sklep`, użytkownik `msygnalista`) |
| Wersja zapasowa | https://msygnalista.feejd.space (kod dostępu: `msyg-0f844c7e`) |
| Dokumentacja | [`docs/dokumentacja.md`](docs/dokumentacja.md) |
| Widoki, wyzwalacze, funkcje | [`docs/baza-danych-rozwiazania.txt`](docs/baza-danych-rozwiazania.txt) |
| Scenariusze testów | [`docs/testy.md`](docs/testy.md) |

## Wersja online

Główna wersja sklepu jest na hostingu alwaysdata: **https://msygnalista.alwaysdata.net**. Baza działa na stałe (MariaDB 11.8), a podgląd tabel, widoków, funkcji i wyzwalaczy jest w phpMyAdmin: https://phpmyadmin.alwaysdata.com/ (serwer `mysql-msygnalista.alwaysdata.net`, baza `msygnalista_sklep`). Hasło do bazy nie jest w repozytorium – podaję je osobno. Maile działają w trybie pokazowym (zakładka **Maile** u administratora).

### Wersja zapasowa (Cloudflare)

**Link:** https://msygnalista.feejd.space

**Kod dostępu:** `msyg-0f844c7e`

Po wpisaniu kodu otwiera się normalna aplikacja; logowanie kontami z sekcji [Konta testowe](#konta-testowe). Zapasowy adres (gdyby sieć blokowała domenę): https://msygnalista.rat-api.workers.dev

Wersja online działa w Cloudflare Containers. Po 30 minutach bez ruchu kontener usypia, a baza wraca do danych z `database.sql` – konta założone w międzyczasie znikają. Pierwsze wejście po uśpieniu może trwać kilkanaście sekund. Maile działają tam w trybie pokazowym (zakładka **Maile** u administratora).

## Funkcje

**Klient**
- rejestracja z potwierdzeniem adresu e-mail, logowanie, reset zapomnianego hasła mailem,
- oferta z filtrami: kategoria, wolny termin w wybranym dniu, tylko dostępne; najbliższy wolny termin przy każdej usłudze,
- zamówienie bez rejestracji niemożliwe; wybór usługi → inspektora → dnia w kalendarzu miesięcznym → godziny,
- mail z potwierdzeniem zamówienia i zmian jego statusu,
- profil z edycją danych i zmianą hasła, historia zamówień z łączną wartością, przełożenie i anulowanie wizyty.

**Zaplecze (zależne od uprawnień)**
- **administrator** – klienci, kategorie, usługi, inspektorzy (pracownicy), kalendarz pracy, zamówienia, zgłoszenia, log operacji, dziennik maili, role pracowników,
- **pracownik obsługi** – tylko oferta, kalendarz i zamówienia,
- **inspektor** – własne wizyty (potwierdzanie, odwoływanie, realizacja) i zgłoszenia ze swoich dziedzin (przydzielane automatycznie).

**Baza danych:** widoki (`v_oferta`, `v_zamowienia`, `v_statystyki`), funkcje (`fn_termin_zajety`, `fn_wartosc_zamowien`), procedura (`sp_anuluj_przeterminowane`), wyzwalacze (blokada podwójnej rezerwacji, historia statusów, log tylko do dopisywania, normalizacja e-maila, automatyczny przydział zgłoszeń) i transakcje. Szczegóły z miejscami użycia: [`docs/baza-danych-rozwiazania.txt`](docs/baza-danych-rozwiazania.txt).

**Dodatkowo:** anonimowe zgłoszenia nieprawidłowości z załącznikami i sprawdzanie ich statusu po tokenie.

## Technologie

PHP 8.1+ (bez frameworka, PDO), MySQL 8 / MariaDB, HTML5, CSS3 (Tailwind CSS zbudowany do pliku), JavaScript (AJAX przy wyborze terminu), PHPMailer (Composer), Git i GitHub.

## Konta testowe

Hasło do wszystkich kont: `Demo!mSygnalista2026`

| Rola | E-mail |
|---|---|
| Administrator | `admin@example.test` |
| Pracownik obsługi | `pracownik@example.test` |
| Inspektor (pracownik) | `inspektor.pip@example.test`, `inspektor.drogi@example.test`, `inspektor.instytucje@example.test` |
| Klient | `klient.jan@example.test`, `klient.maria@example.test`, `klient.adam@example.test` |
| Klient zablokowany | `klient.nieaktywny@example.test` |

## Uruchomienie lokalne

1. Skopiuj projekt do katalogu serwera (np. `MAMP/htdocs/mSygnalista`).
2. Utwórz pustą bazę z kodowaniem `utf8mb4_unicode_ci`, wybierz ją w phpMyAdmin i zaimportuj `database/database.sql`.
3. Skopiuj `config/config.example.php` jako `config/config.php` i uzupełnij dane bazy, `sekret` i `adres_strony`.
4. Otwórz `http://localhost:8888/mSygnalista/public/`.

Bez ustawień SMTP maile nie wychodzą – aplikacja zapisuje je w bazie, a administrator widzi je w zakładce **Maile** (z klikalnymi linkami). Instrukcja publikacji na serwerze i konfiguracji SMTP: [dokumentacja, rozdział 5](docs/dokumentacja.md#5-instalacja-i-konfiguracja).

```bash
php tests/kolizje_test.php   # test reguły kolizji terminów
npm install && npm run css   # tylko po zmianie klas CSS w szablonach
```

### Wdrożenie na Cloudflare

Pliki w `deploy/`: `Dockerfile` (Apache, PHP, MariaDB), `start.sh` (zakłada bazę, importuje `database.sql`, tworzy `config.php` z losowym hasłem) i Worker `src/index.ts`, który sprawdza kod dostępu. Wymaga planu Workers Paid i Dockera.

```bash
cd deploy
npm install
npx wrangler deploy
```

## Struktura

```
public/       strony aplikacji (jedyny katalog dostępny z przeglądarki)
  konto/      panel klienta      inspektor/  panel inspektora      admin/  zaplecze
includes/     logika: logowanie i uprawnienia, rezerwacje, zgłoszenia, poczta
config/       config.example.php (wzór); config.php z hasłami nie trafia do repozytorium
database/     database.sql - tabele, widoki, funkcje, procedura, wyzwalacze, dane testowe
docs/         dokumentacja, opis rozwiązań bazy, scenariusze testów
storage/      załączniki i logi (poza public/)
vendor/       PHPMailer
tests/        testy automatyczne
deploy/       wersja online (Cloudflare Containers)
```
