-- mSygnalista - sklep z usługami | skrypt bazy danych
-- tworzy tabele, widoki, funkcje, procedurę i wyzwalacze oraz wstawia dane testowe.
-- wymagania: MySQL >= 8.0.16 lub MariaDB >= 10.6, InnoDB, UTF-8.
--
-- import: utwórz pustą bazę (lokalnie albo w panelu hostingu), wybierz ją w phpMyAdmin
-- i zaimportuj ten plik. Lokalnie można też: mysql -u root -p NAZWA_BAZY < database.sql
-- skrypt nie zawiera CREATE DATABASE, bo na hostingu bazę zakłada się w panelu.

-- połączenie w utf8mb4, żeby polskie znaki z danych testowych trafiły do bazy bez zniekształceń.
-- obecny sql_mode zapamiętujemy w zmiennej sesji i przywracamy na końcu skryptu. STRICT_TRANS_TABLES
-- sprawia, że za długi tekst albo zła wartość to błąd, a nie ciche obcięcie, a NO_ZERO_DATE
-- i NO_ZERO_IN_DATE nie wpuszczają dat typu 0000-00-00.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @previous_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

-- ================================================================
-- TABELE
-- ================================================================

-- uprawnienia oparte na rolach: użytkownik ma role, rola ma uprawnienia.
-- PHP sprawdza konkretne uprawnienie (np. users.manage), a nie nazwę roli, więc nową rolę
-- można złożyć z istniejących uprawnień samymi wpisami w role_permissions, bez zmian w kodzie.
CREATE TABLE roles (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE permissions (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(80) NOT NULL UNIQUE,
    description VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

-- tabela łącząca wiele-do-wielu. klucz główny z dwóch kolumn nie pozwala przypisać tego samego
-- uprawnienia do roli dwa razy i jednocześnie jest indeksem do wyszukiwania uprawnień roli.
CREATE TABLE role_permissions (
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_id SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    FOREIGN KEY (role_id) REFERENCES roles(id),
    FOREIGN KEY (permission_id) REFERENCES permissions(id)
) ENGINE=InnoDB;

-- konta wszystkich osób: klientów, inspektorów, pracowników obsługi i administratorów.
-- email ma UNIQUE, czyli jedno konto na adres. hasło jest tylko jako hash z password_hash().
CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(80) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    phone VARCHAR(25) NOT NULL,
    -- ascii_bin: hash składa się wyłącznie ze znaków ASCII, a wielkość liter ma w nim znaczenie.
    -- porównanie binarne odróżnia a od A, w przeciwieństwie do domyślnego porównania _ci
    password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    -- NULL = adres niepotwierdzony, data pojawia się po kliknięciu linku z maila
    email_verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- CHECK jest egzekwowany od MySQL 8.0.16 (starsze wersje tylko go parsowały). TRIM odrzuca imię
    -- złożone z samych spacji, LIKE wymusza choćby szkielet adresu x@y.z, a bcrypt daje 60 znaków,
    -- więc zwykłe hasło wpisane ręcznie do password_hash nie przejdzie. BOOLEAN to w MySQL TINYINT(1),
    -- dlatego bez ck_user_active dałoby się zapisać np. is_active = 5
    CONSTRAINT ck_user_names CHECK (CHAR_LENGTH(TRIM(first_name)) > 0 AND CHAR_LENGTH(TRIM(last_name)) > 0),
    CONSTRAINT ck_user_contact CHECK (CHAR_LENGTH(TRIM(phone)) >= 7 AND email LIKE '%_@_%._%'),
    CONSTRAINT ck_user_hash CHECK (CHAR_LENGTH(password_hash) >= 60),
    CONSTRAINT ck_user_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB;

-- role użytkowników - jedna osoba może mieć kilka ról naraz (np. inspektor i pracownik obsługi).
-- klucze obce bez ON DELETE działają jak RESTRICT: roli nie usuniemy, dopóki ktoś ją ma.
CREATE TABLE user_roles (
    user_id BIGINT UNSIGNED NOT NULL,
    role_id SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB;

-- każda próba logowania, udana i nieudana. na tej podstawie PHP blokuje logowanie na 15 minut
-- po 5 złych hasłach dla jednego e-maila albo 20 z jednego IP. IP jako VARBINARY(16), bo inet_pton()
-- daje 4 bajty dla IPv4 i 16 dla IPv6. indeksy (email, attempted_at) i (ip_address, attempted_at)
-- pasują do zapytania liczącego próby z ostatnich minut, więc baza nie przegląda całej tabeli.
CREATE TABLE login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) NOT NULL,
    ip_address VARBINARY(16) NOT NULL,
    was_successful BOOLEAN NOT NULL DEFAULT FALSE,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_email (email, attempted_at),
    KEY idx_login_ip (ip_address, attempted_at),
    CHECK (was_successful IN (0,1))
) ENGINE=InnoDB;

-- jednorazowe linki z maili: reset hasła i potwierdzenie adresu e-mail.
-- w bazie jest tylko skrót tokenu (SHA-256, surowe 32 bajty w BINARY(32)), sam token trafia wyłącznie
-- do maila, więc ktoś z wglądem w bazę nie złoży z niej działającego linku. used_at = token zużyty.
-- ON DELETE CASCADE: usunięcie konta kasuje też jego tokeny. to jedyny kaskadowy klucz obcy w bazie,
-- reszta jest domyślnie RESTRICT, żeby przy usuwaniu nie zniknęły po cichu zamówienia czy historia.
CREATE TABLE account_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    token_hash BINARY(32) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    KEY idx_token_user (user_id, purpose, created_at),
    -- CHECK z listą dozwolonych wartości działa jak prosty typ wyliczeniowy
    CONSTRAINT ck_token_purpose CHECK (purpose IN ('reset_password','verify_email')),
    CONSTRAINT ck_token_expiry CHECK (expires_at > created_at)
) ENGINE=InnoDB;

-- dziennik wysłanych maili (bez treści, chyba że wysyłka jest wyłączona - tryb pokazowy).
CREATE TABLE email_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    recipient VARCHAR(254) NOT NULL,
    subject VARCHAR(200) NOT NULL,
    body TEXT NULL,
    status VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    error VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_email_log_date (created_at),
    CONSTRAINT ck_email_status CHECK (status IN ('sent','failed','logged'))
) ENGINE=InnoDB;

-- limity anonimowych akcji (zgłoszenia, sprawdzanie statusu, prośby o reset hasła). zamiast IP
-- trzymamy jednodniowy skrót HMAC(IP + data), a wpisy starsze niż doba są kasowane.
-- indeks (action_code, key_hash, created_at) obsługuje liczenie wpisów z ostatnich N sekund,
-- a idx_rate_limit_age przyspiesza sprzątanie starych wierszy po created_at.
CREATE TABLE rate_limits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    action_code VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    key_hash BINARY(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rate_limit (action_code, key_hash, created_at),
    KEY idx_rate_limit_age (created_at)
) ENGINE=InnoDB;

-- profil inspektora dołączony do konta, relacja 1:1 (user_id ma UNIQUE).
-- is_active pozwala wyłączyć inspektora bez usuwania, bo do jego wizyt prowadzą klucze obce.
CREATE TABLE inspectors (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL UNIQUE,
    employee_number VARCHAR(30) NOT NULL UNIQUE,
    institution VARCHAR(150) NOT NULL,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT ck_inspector_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB;

-- słowniki kategorii: osobno dla usług w sklepie i dla anonimowych zgłoszeń.
-- CHECK bez nazwy dostaje nazwę wygenerowaną przez MySQL, działa tak samo jak nazwany.
CREATE TABLE service_categories (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    CHECK (is_active IN (0,1)),
    CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB;

CREATE TABLE report_categories (
    id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL UNIQUE,
    description TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    CHECK (is_active IN (0,1)),
    CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB;

-- usługi w ofercie. UNIQUE (category_id, name) - ta sama nazwa może się powtórzyć tylko w innej kategorii.
-- cena jako DECIMAL(10,2), a nie FLOAT, żeby kwoty były dokładne, bez błędów zaokrągleń.
-- wycofaną usługę oznaczamy is_active = 0 zamiast ją usuwać, bo stare zamówienia nadal na nią wskazują.
CREATE TABLE services (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id SMALLINT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    description TEXT NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL,
    price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE (category_id, name),
    FOREIGN KEY (category_id) REFERENCES service_categories(id),
    CONSTRAINT ck_service_duration CHECK (duration_minutes BETWEEN 5 AND 480),
    CONSTRAINT ck_service_price CHECK (price >= 0),
    CONSTRAINT ck_service_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB;

-- które usługi prowadzi który inspektor (wiele-do-wielu). para (inspector_id, service_id)
-- jest kluczem głównym i właśnie na nią wskazuje złożony klucz obcy z tabeli reservations.
CREATE TABLE inspector_services (
    inspector_id BIGINT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    PRIMARY KEY (inspector_id, service_id),
    FOREIGN KEY (inspector_id) REFERENCES inspectors(id),
    FOREIGN KEY (service_id) REFERENCES services(id),
    CHECK (is_active IN (0,1))
) ENGINE=InnoDB;

-- grafik tygodniowy: dzień tygodnia 1-7 (poniedziałek-niedziela) i godziny pracy, ważny od valid_from do valid_until.
-- CHECK pilnuje pojedynczego wiersza (początek przed końcem, poprawny dzień), ale nakładania się
-- dwóch wierszy nie sprawdzi, bo nie widzi innych wierszy - to robi panel admina przed INSERT.
CREATE TABLE work_schedules (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inspector_id BIGINT UNSIGNED NOT NULL,
    weekday TINYINT UNSIGNED NOT NULL,
    valid_from DATE NOT NULL,
    valid_until DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    UNIQUE (inspector_id, weekday, valid_from, start_time),
    FOREIGN KEY (inspector_id) REFERENCES inspectors(id),
    CONSTRAINT ck_schedule_weekday CHECK (weekday BETWEEN 1 AND 7),
    CONSTRAINT ck_schedule_dates CHECK (valid_until >= valid_from),
    CONSTRAINT ck_schedule_times CHECK (start_time >= '00:00:00' AND start_time < end_time AND end_time <= '23:59:59')
) ENGINE=InnoDB;

-- przerwy w ramach konkretnego wiersza grafiku. klucz obcy jest bez CASCADE, więc panel przed
-- usunięciem grafiku najpierw kasuje jego przerwy, inaczej DELETE zostałby odrzucony.
CREATE TABLE schedule_breaks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    schedule_id BIGINT UNSIGNED NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    UNIQUE (schedule_id, start_time),
    FOREIGN KEY (schedule_id) REFERENCES work_schedules(id),
    CHECK (start_time >= '00:00:00' AND start_time < end_time AND end_time <= '23:59:59')
) ENGINE=InnoDB;

-- wyjątkowy grafik na konkretną datę (np. dyżur w sobotę). jeśli na dany dzień jest taki wpis,
-- zastępuje on zwykły grafik tygodniowy i ma pierwszeństwo przed świętem.
CREATE TABLE availability_overrides (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inspector_id BIGINT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    reason VARCHAR(255) NOT NULL,
    UNIQUE (inspector_id, work_date, start_time),
    FOREIGN KEY (inspector_id) REFERENCES inspectors(id),
    CHECK (start_time >= '00:00:00' AND start_time < end_time AND end_time <= '23:59:59')
) ENGINE=InnoDB;

-- urlopy, zwolnienia i szkolenia - wycinane z godzin pracy. created_by zapisuje, kto wpisał nieobecność.
-- indeks (inspector_id, starts_at, ends_at) pod pytanie, czy inspektor jest nieobecny w danym czasie.
CREATE TABLE inspector_absences (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    inspector_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    absence_type VARCHAR(20) NOT NULL,
    note VARCHAR(255),
    created_by BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (inspector_id) REFERENCES inspectors(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    KEY idx_absence_window (inspector_id, starts_at, ends_at),
    CHECK (ends_at > starts_at),
    CHECK (absence_type IN ('vacation','sick_leave','training','other'))
) ENGINE=InnoDB;

-- święta - bez wyjątkowego dyżuru w te dni nie ma wolnych terminów. data jest kluczem głównym.
CREATE TABLE holidays (
    holiday_date DATE PRIMARY KEY,
    name VARCHAR(150) NOT NULL
) ENGINE=InnoDB;

-- słowniki statusów. krótki kod tekstowy jest kluczem głównym, więc w reservations od razu widać
-- np. pending albo cancelled zamiast liczby. ascii_bin: kody mają tylko łacińskie litery, zajmują
-- 1 bajt na znak (utf8mb4 liczy do 4, więc indeks byłby większy), a porównanie binarne jest szybkie
-- i odróżnia wielkość liter. kolumny wskazujące na kod muszą mieć ten sam zestaw znaków
-- i porównanie, inaczej MySQL nie utworzy klucza obcego - dlatego wszędzie jest ascii_bin.
CREATE TABLE reservation_statuses (
    code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    CHECK (code IN ('pending','confirmed','completed','cancelled'))
) ENGINE=InnoDB;

CREATE TABLE report_statuses (
    code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    CHECK (code IN ('new','in_review','resolved','rejected'))
) ENGINE=InnoDB;

-- zamówienia (wizyty). price_at_booking zapamiętuje cenę z chwili zamówienia, więc późniejsza zmiana
-- cennika nie zmienia starych zamówień. changed_by i change_reason opisują ostatnią zmianę,
-- a triggery przepisują je do reservation_status_history.
CREATE TABLE reservations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id BIGINT UNSIGNED NOT NULL,
    inspector_id BIGINT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    price_at_booking DECIMAL(10,2) NOT NULL,
    status_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
    comment VARCHAR(1000),
    changed_by BIGINT UNSIGNED NOT NULL,
    change_reason VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (client_id) REFERENCES users(id),
    -- złożony klucz obcy: para inspektor + usługa musi istnieć w inspector_services. dwa osobne klucze
    -- (do inspectors i do services) przepuściłyby wizytę u inspektora, który tej usługi nie prowadzi
    FOREIGN KEY (inspector_id, service_id) REFERENCES inspector_services(inspector_id, service_id),
    FOREIGN KEY (status_code) REFERENCES reservation_statuses(code),
    FOREIGN KEY (changed_by) REFERENCES users(id),
    -- indeksy pod typowe zapytania: kalendarz inspektora (wolne terminy i kolizje), historia zamówień
    -- klienta oraz wyszukiwanie po statusie i dacie (np. oczekujące wizyty z minionym terminem)
    KEY idx_reservation_calendar (inspector_id, starts_at, ends_at),
    KEY idx_reservation_client (client_id, starts_at),
    KEY idx_reservation_status_date (status_code, starts_at),
    -- wizyta kończy się po początku i tego samego dnia. nakładania się wizyt nie da się zapisać w CHECK,
    -- bo nie może on zawierać podzapytań ani funkcji składowanych - tym zajmuje się trigger
    CONSTRAINT ck_reservation_period CHECK (ends_at > starts_at AND DATE(starts_at) = DATE(ends_at)),
    CONSTRAINT ck_reservation_price CHECK (price_at_booking >= 0),
    CONSTRAINT ck_reservation_reason CHECK (CHAR_LENGTH(TRIM(change_reason)) > 0)
) ENGINE=InnoDB;

-- anonimowe zgłoszenia. nie ma tu żadnej kolumny z danymi zgłaszającego ani jego IP - dostęp do sprawy
-- daje tylko token, a w bazie leży jego skrót SHA-256 (token_hash, UNIQUE daje też indeks do wyszukiwania).
-- changed_by może być NULL, bo przy przyjęciu zgłoszenia nikt nie jest zalogowany, a domyślny
-- change_reason trafia przez trigger do pierwszego wpisu historii. idx_report_queue pasuje do listy
-- spraw inspektora (przydział, status, data).
CREATE TABLE reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id SMALLINT UNSIGNED NOT NULL,
    assigned_inspector_id BIGINT UNSIGNED NULL,
    token_hash BINARY(32) NOT NULL UNIQUE,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    incident_at DATETIME NULL,
    incident_location VARCHAR(255) NULL,
    status_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'new',
    public_message VARCHAR(1000) NULL,
    changed_by BIGINT UNSIGNED NULL,
    change_reason VARCHAR(255) NOT NULL DEFAULT 'Przyjęcie anonimowego zgłoszenia',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (category_id) REFERENCES report_categories(id),
    FOREIGN KEY (assigned_inspector_id) REFERENCES inspectors(id),
    FOREIGN KEY (status_code) REFERENCES report_statuses(code),
    FOREIGN KEY (changed_by) REFERENCES users(id),
    KEY idx_report_queue (assigned_inspector_id, status_code, created_at),
    KEY idx_report_status_date (status_code, created_at),
    CHECK (CHAR_LENGTH(TRIM(title)) > 0 AND CHAR_LENGTH(TRIM(description)) >= 20),
    CHECK (CHAR_LENGTH(TRIM(change_reason)) > 0)
) ENGINE=InnoDB;

-- dziedziny zgłoszeń, którymi zajmuje się inspektor (relacja N:M inspektor - kategoria zgłoszenia).
-- na tej podstawie wyzwalacz trg_report_before_insert od razu przydziela nowe zgłoszenie.
-- ON DELETE CASCADE przy kategorii: usunięcie kategorii zabiera jej przypisania, nic więcej od nich nie zależy
CREATE TABLE inspector_report_categories (
    inspector_id BIGINT UNSIGNED NOT NULL,
    category_id SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (inspector_id, category_id),
    KEY idx_irc_category (category_id),
    FOREIGN KEY (inspector_id) REFERENCES inspectors(id),
    FOREIGN KEY (category_id) REFERENCES report_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- załączniki do zgłoszeń. plik leży na dysku poza katalogiem public pod losową nazwą (storage_key),
-- oryginalna nazwa jest tylko tutaj. sha256 to skrót zawartości z chwili przyjęcia pliku.
-- CHECK na mime_type powtarza białą listę z PHP, a limit 20 MB jest luźniejszy niż 10 MB w aplikacji.
CREATE TABLE report_attachments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(80) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    sha256 BINARY(32) NOT NULL,
    scan_status VARCHAR(20) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (report_id) REFERENCES reports(id),
    CHECK (size_bytes BETWEEN 1 AND 20971520),
    CHECK (mime_type IN ('application/pdf','image/jpeg','image/png','video/mp4')),
    CHECK (scan_status IN ('pending','clean','blocked'))
) ENGINE=InnoDB;

-- historia statusów wizyt. wiersze dopisują wyłącznie triggery po INSERT i UPDATE na reservations,
-- a triggery na samej historii blokują jej edycję i usuwanie. old_status_code = NULL oznacza pierwszy
-- wpis (utworzenie wizyty), CHECK nie pozwala zapisać zmiany na ten sam status. indeks
-- (reservation_id, changed_at, id) pasuje do wyświetlania historii posortowanej po czasie.
CREATE TABLE reservation_status_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reservation_id BIGINT UNSIGNED NOT NULL,
    old_status_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    new_status_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    changed_by BIGINT UNSIGNED NULL,
    reason VARCHAR(255) NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (reservation_id) REFERENCES reservations(id),
    FOREIGN KEY (old_status_code) REFERENCES reservation_statuses(code),
    FOREIGN KEY (new_status_code) REFERENCES reservation_statuses(code),
    FOREIGN KEY (changed_by) REFERENCES users(id),
    KEY idx_reservation_history (reservation_id, changed_at, id),
    CHECK (old_status_code IS NULL OR old_status_code <> new_status_code)
) ENGINE=InnoDB;

-- to samo dla zgłoszeń. zgłaszający widzi z tej tabeli tylko statusy i daty (public/status.php).
CREATE TABLE report_status_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    report_id BIGINT UNSIGNED NOT NULL,
    old_status_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    new_status_code VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    changed_by BIGINT UNSIGNED NULL,
    reason VARCHAR(255) NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (report_id) REFERENCES reports(id),
    FOREIGN KEY (old_status_code) REFERENCES report_statuses(code),
    FOREIGN KEY (new_status_code) REFERENCES report_statuses(code),
    FOREIGN KEY (changed_by) REFERENCES users(id),
    KEY idx_report_history (report_id, changed_at, id),
    CHECK (old_status_code IS NULL OR old_status_code <> new_status_code)
) ENGINE=InnoDB;

-- log działań w panelu: kto, co i na jakim obiekcie. entity_type + entity_id to luźne wskazanie bez klucza
-- obcego, bo dotyczy różnych tabel (przy akcjach zbiorczych, np. eksporcie CSV, entity_id = 0).
-- tabela tylko do dopisywania - pilnują tego triggery niżej.
CREATE TABLE audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NOT NULL,
    action_code VARCHAR(80) NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    description VARCHAR(1000) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actor_id) REFERENCES users(id),
    KEY idx_audit_actor_date (actor_id, created_at),
    KEY idx_audit_entity (entity_type, entity_id, created_at)
) ENGINE=InnoDB;

-- ================================================================
-- FUNKCJE, PROCEDURA I WYZWALACZE
-- ================================================================

-- DELIMITER to polecenie klienta (mysql, phpMyAdmin), serwer go w ogóle nie dostaje. ciało funkcji,
-- procedury i triggera zawiera średniki, więc gdyby średnik nadal kończył instrukcję, klient wysłałby
-- CREATE FUNCTION ucięte w środku BEGIN ... END. dlatego do końca sekcji instrukcję kończą dwa znaki
-- dolara, a na dole sekcji wracamy do średnika.
DELIMITER $$

-- czy inspektor ma już aktywną (oczekującą lub potwierdzoną) wizytę nachodzącą na podany przedział?
-- przedziały kolidują, gdy nowy zaczyna się przed końcem istniejącego i kończy po jego początku
-- (wizyta 10:00-11:00 nie koliduje z 9:00-10:00 ani z 11:00-12:00, bo porównania są ostre).
-- p_pomin to id wizyty, której nie liczymy - przy zmianie terminu wizyta nie koliduje sama ze sobą.
-- READS SQL DATA: funkcja tylko czyta dane. przy włączonym binlogu MySQL wymaga takiej deklaracji
-- (albo DETERMINISTIC / NO SQL), inaczej odrzuci CREATE FUNCTION. EXISTS kończy na pierwszym trafieniu.
-- używana w wyzwalaczach trg_reservation_before_insert i trg_reservation_before_update.
CREATE FUNCTION fn_termin_zajety(p_inspektor BIGINT UNSIGNED, p_od DATETIME, p_do DATETIME, p_pomin BIGINT UNSIGNED)
RETURNS BOOLEAN
READS SQL DATA
BEGIN
    RETURN EXISTS (
        SELECT 1 FROM reservations
        WHERE inspector_id = p_inspektor
          AND status_code IN ('pending', 'confirmed')
          AND starts_at < p_do AND ends_at > p_od
          AND (p_pomin IS NULL OR id <> p_pomin)
    );
END$$

-- łączna wartość zamówień klienta (bez anulowanych) - historia zamówień i lista klientów.
-- SUM z zera wierszy zwraca NULL, więc COALESCE zamienia to na 0 dla klienta bez zamówień.
CREATE FUNCTION fn_wartosc_zamowien(p_klient BIGINT UNSIGNED)
RETURNS DECIMAL(10,2)
READS SQL DATA
BEGIN
    RETURN (
        SELECT COALESCE(SUM(price_at_booking), 0) FROM reservations
        WHERE client_id = p_klient AND status_code <> 'cancelled'
    );
END$$

-- anuluje oczekujące wizyty, których termin już minął (nikt ich nie potwierdził), i zwraca ich liczbę.
-- IN p_kto to osoba uruchamiająca (trafia do changed_by, a dalej do historii), OUT p_liczba to wynik
-- oddawany wywołującemu przez zmienną. ROW_COUNT() zaraz po UPDATE daje liczbę faktycznie zmienionych
-- wierszy. MODIFIES SQL DATA deklaruje, że procedura zmienia dane. każda zmiana statusu przechodzi
-- przez trigger AFTER UPDATE, więc trafia do historii jak zwykła zmiana z panelu.
-- wywoływana z panelu administratora (przycisk na stronie startowej).
CREATE PROCEDURE sp_anuluj_przeterminowane(IN p_kto BIGINT UNSIGNED, OUT p_liczba INT)
MODIFIES SQL DATA
BEGIN
    UPDATE reservations
    SET status_code = 'cancelled', changed_by = p_kto,
        change_reason = 'Automatyczne anulowanie - wizyta niepotwierdzona przed terminem'
    WHERE status_code = 'pending' AND starts_at < NOW();
    SET p_liczba = ROW_COUNT();
END$$

-- ostatnia linia obrony przed podwójną rezerwacją: nawet zapis z pominięciem aplikacji
-- (np. ręczny INSERT w phpMyAdmin) nie wstawi wizyty w zajęty termin.
-- BEFORE, bo sprawdzamy, zanim wiersz trafi do tabeli, a NEW to wstawiany wiersz. trigger może czytać
-- własną tabelę (zabronione jest tylko jej modyfikowanie), a nowej wizyty jeszcze w niej nie ma,
-- więc p_pomin = NULL. SIGNAL SQLSTATE 45000 to błąd zdefiniowany przez nas - przerywa całą instrukcję,
-- a PHP dostaje PDOException. jednoczesne kliknięcia rozstrzyga dodatkowo blokada FOR UPDATE w PHP.
CREATE TRIGGER trg_reservation_before_insert
    BEFORE INSERT ON reservations FOR EACH ROW
BEGIN
    IF NEW.status_code IN ('pending', 'confirmed')
       AND fn_termin_zajety(NEW.inspector_id, NEW.starts_at, NEW.ends_at, NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Termin jest juz zajety';
    END IF;
END$$

-- zmiana terminu, inspektora albo przywrócenie anulowanej wizyty też nie może wejść w zajęty termin.
-- OLD to wiersz przed zmianą, NEW po zmianie. sprawdzamy tylko, gdy zmienia się coś, co wpływa na kolizję,
-- więc zwykłe potwierdzenie czy anulowanie nie odpala zapytania. OLD.id idzie jako p_pomin, bo stara
-- wersja tej wizyty nadal jest w tabeli i zawsze kolidowałaby sama ze sobą.
CREATE TRIGGER trg_reservation_before_update
    BEFORE UPDATE ON reservations FOR EACH ROW
BEGIN
    IF NEW.status_code IN ('pending', 'confirmed')
       AND (NEW.starts_at <> OLD.starts_at OR NEW.ends_at <> OLD.ends_at OR NEW.inspector_id <> OLD.inspector_id
            OR OLD.status_code NOT IN ('pending', 'confirmed'))
       AND fn_termin_zajety(NEW.inspector_id, NEW.starts_at, NEW.ends_at, OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Termin jest juz zajety';
    END IF;
END$$

-- e-mail zawsze małymi literami i bez spacji na brzegach. BEFORE INSERT może zmienić NEW przed zapisem,
-- więc w bazie jest jedna postać adresu niezależnie od tego, jak ktoś go wpisał (także przy imporcie
-- danych z pominięciem formularza), a UNIQUE i logowanie porównują zawsze to samo.
CREATE TRIGGER trg_users_before_insert
    BEFORE INSERT ON users FOR EACH ROW
BEGIN
    SET NEW.email = LOWER(TRIM(NEW.email));
END$$

-- to samo przy edycji, a do tego zmiana adresu zeruje email_verified_at. NEW.email porównujemy
-- z OLD.email już po normalizacji, więc zmiana samej wielkości liter nie kasuje potwierdzenia.
CREATE TRIGGER trg_users_before_update
    BEFORE UPDATE ON users FOR EACH ROW
BEGIN
    SET NEW.email = LOWER(TRIM(NEW.email));
    -- nowy adres trzeba potwierdzić od nowa
    IF NEW.email <> OLD.email THEN
        SET NEW.email_verified_at = NULL;
    END IF;
END$$

-- historię statusów zapisuje baza, a nie PHP - żadna ścieżka w aplikacji jej nie pominie.
-- AFTER INSERT, bo dopiero po zapisie NEW.id ma wartość z AUTO_INCREMENT (w BEFORE byłoby 0),
-- a wpis powstaje tylko wtedy, gdy wiersz naprawdę się zapisał. trigger pisze do innej tabeli,
-- więc nie ma problemu z modyfikowaniem tabeli, na której działa.
CREATE TRIGGER trg_reservation_insert_history
    AFTER INSERT ON reservations FOR EACH ROW
BEGIN
    INSERT INTO reservation_status_history
    (reservation_id, old_status_code, new_status_code, changed_by, reason)
    VALUES (NEW.id, NULL, NEW.status_code, NEW.changed_by, NEW.change_reason);
END$$

-- wpis tylko przy zmianie statusu (OLD.status_code różny od NEW.status_code), sama zmiana komentarza
-- nie tworzy wiersza historii. trigger działa w tej samej transakcji co UPDATE, więc wycofanie zmiany
-- wycofuje też wpis w historii.
CREATE TRIGGER trg_reservation_update_history
    AFTER UPDATE ON reservations FOR EACH ROW
BEGIN
    IF OLD.status_code <> NEW.status_code THEN
        INSERT INTO reservation_status_history
        (reservation_id, old_status_code, new_status_code, changed_by, reason)
        VALUES (NEW.id, OLD.status_code, NEW.status_code, NEW.changed_by, NEW.change_reason);
    END IF;
END$$

-- automatyczny przydział nowego zgłoszenia: spośród aktywnych inspektorów z tą dziedziną
-- (inspector_report_categories) wybieramy tego, który ma najmniej otwartych spraw (new, in_review),
-- przy remisie tego o niższym id. BEFORE INSERT, bo wartość NEW.assigned_inspector_id można zmienić
-- tylko przed zapisem wiersza. czytanie tabeli reports w jej własnym wyzwalaczu jest dozwolone
-- (zabronione byłoby jej modyfikowanie). gdy nikt nie ma tej dziedziny, podzapytanie zwraca NULL
-- i zgłoszenie czeka na ręczny przydział przez administratora.
CREATE TRIGGER trg_report_before_insert
    BEFORE INSERT ON reports FOR EACH ROW
BEGIN
    IF NEW.assigned_inspector_id IS NULL THEN
        SET NEW.assigned_inspector_id = (
            SELECT i.id
            FROM inspectors i
            JOIN inspector_report_categories irc ON irc.inspector_id = i.id AND irc.category_id = NEW.category_id
            JOIN users u ON u.id = i.user_id AND u.is_active = 1
            WHERE i.is_active = 1
            ORDER BY (SELECT COUNT(*) FROM reports r
                      WHERE r.assigned_inspector_id = i.id AND r.status_code IN ('new', 'in_review')),
                     i.id
            LIMIT 1
        );
    END IF;
END$$

-- analogicznie dla zgłoszeń: pierwszy wpis z domyślnym powodem przyjęcia i changed_by = NULL,
-- bo zgłaszający jest anonimowy.
CREATE TRIGGER trg_report_insert_history
    AFTER INSERT ON reports FOR EACH ROW
BEGIN
    INSERT INTO report_status_history
    (report_id, old_status_code, new_status_code, changed_by, reason)
    VALUES (NEW.id, NULL, NEW.status_code, NEW.changed_by, NEW.change_reason);
END$$

-- kolejne zmiany statusu zgłoszenia (inspektor albo administrator).
CREATE TRIGGER trg_report_update_history
    AFTER UPDATE ON reports FOR EACH ROW
BEGIN
    IF OLD.status_code <> NEW.status_code THEN
        INSERT INTO report_status_history
        (report_id, old_status_code, new_status_code, changed_by, reason)
        VALUES (NEW.id, OLD.status_code, NEW.status_code, NEW.changed_by, NEW.change_reason);
    END IF;
END$$

-- historia i log audytu są tylko do dopisywania. BEFORE UPDATE i BEFORE DELETE z samym SIGNAL
-- odrzucają każdą próbę edycji albo usunięcia wiersza, także z phpMyAdmin, więc nie da się
-- po cichu zatrzeć śladów. przed TRUNCATE i DROP TABLE triggery nie chronią (TRUNCATE nie
-- odpala triggerów DELETE) - to już kwestia uprawnień konta w bazie.
CREATE TRIGGER trg_reservation_status_history_no_update
    BEFORE UPDATE ON reservation_status_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historia i audyt sa tylko do dopisywania';
END$$

CREATE TRIGGER trg_reservation_status_history_no_delete
    BEFORE DELETE ON reservation_status_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historia i audyt sa tylko do dopisywania';
END$$

CREATE TRIGGER trg_report_status_history_no_update
    BEFORE UPDATE ON report_status_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historia i audyt sa tylko do dopisywania';
END$$

CREATE TRIGGER trg_report_status_history_no_delete
    BEFORE DELETE ON report_status_history FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historia i audyt sa tylko do dopisywania';
END$$

CREATE TRIGGER trg_audit_logs_no_update
    BEFORE UPDATE ON audit_logs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historia i audyt sa tylko do dopisywania';
END$$

CREATE TRIGGER trg_audit_logs_no_delete
    BEFORE DELETE ON audit_logs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historia i audyt sa tylko do dopisywania';
END$$

DELIMITER ;

-- ================================================================
-- WIDOKI
-- ================================================================

-- oferta widoczna dla klientów: aktywne usługi z aktywnych kategorii
-- i liczba aktywnych inspektorów, którzy je prowadzą (0 = chwilowo niedostępna).
-- LEFT JOIN, żeby usługa bez inspektora nie znikała z wyniku. warunki is_active są w ON, a nie w WHERE -
-- w WHERE odrzuciłyby wiersze z NULL i LEFT JOIN działałby jak zwykły JOIN. COUNT(i.id) liczy tylko
-- niepuste wartości, więc brak inspektora daje 0 (COUNT(*) dałby 1). GROUP BY zwija wiersze
-- do jednego na usługę i wymienia wszystkie kolumny spoza COUNT, więc działa też w MariaDB.
CREATE VIEW v_oferta AS
SELECT s.id, s.name, s.description, s.duration_minutes, s.price,
       c.id AS category_id, c.name AS category_name,
       COUNT(i.id) AS liczba_inspektorow
FROM services s
JOIN service_categories c ON c.id = s.category_id AND c.is_active = 1
LEFT JOIN inspector_services isv ON isv.service_id = s.id AND isv.is_active = 1
LEFT JOIN inspectors i ON i.id = isv.inspector_id AND i.is_active = 1
WHERE s.is_active = 1
GROUP BY s.id, s.name, s.description, s.duration_minutes, s.price, c.id, c.name;

-- zamówienia (wizyty) z nazwami zamiast identyfikatorów - listy w panelach klienta,
-- inspektora i administratora oraz eksport CSV.
-- zwykłe JOIN-y wystarczą, bo każda kolumna łącząca jest NOT NULL i chroniona kluczem obcym (inspektor
-- i usługa przez inspector_services), więc żadna wizyta nie wypadnie. users występuje dwa razy pod różnymi aliasami: k to klient, iu to konto inspektora.
CREATE VIEW v_zamowienia AS
SELECT r.id, r.starts_at, r.ends_at, r.status_code, rs.name AS status_name,
       r.price_at_booking, r.comment, r.created_at,
       r.client_id, k.first_name AS klient_imie, k.last_name AS klient_nazwisko,
       k.email AS klient_email, k.phone AS klient_telefon,
       r.inspector_id, iu.first_name AS inspektor_imie, iu.last_name AS inspektor_nazwisko, i.institution,
       r.service_id, s.name AS usluga, s.duration_minutes
FROM reservations r
JOIN reservation_statuses rs ON rs.code = r.status_code
JOIN users k ON k.id = r.client_id
JOIN inspectors i ON i.id = r.inspector_id
JOIN users iu ON iu.id = i.user_id
JOIN services s ON s.id = r.service_id;

-- liczniki na stronę startową panelu administratora (jeden wiersz).
-- każda kolumna to osobne podzapytanie skalarne, dlatego główny SELECT nie ma FROM. COALESCE, bo SUM
-- bez wierszy daje NULL. DATE_FORMAT z CURDATE() i dniem 01 to pierwszy dzień bieżącego miesiąca,
-- a klienci to konta z rolą citizen.
CREATE VIEW v_statystyki AS
SELECT
    (SELECT COUNT(*) FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles ro ON ro.id = ur.role_id
      WHERE ro.code = 'citizen') AS klienci,
    (SELECT COUNT(*) FROM inspectors WHERE is_active = 1) AS inspektorzy,
    (SELECT COUNT(*) FROM services WHERE is_active = 1) AS uslugi,
    (SELECT COUNT(*) FROM reservations) AS zamowienia,
    (SELECT COUNT(*) FROM reservations WHERE DATE(starts_at) = CURDATE() AND status_code <> 'cancelled') AS dzisiaj,
    (SELECT COUNT(*) FROM reservations WHERE status_code = 'pending' AND starts_at >= NOW()) AS do_potwierdzenia,
    (SELECT COALESCE(SUM(price_at_booking), 0) FROM reservations
      WHERE status_code = 'completed' AND starts_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS przychod_miesiac;

-- ================================================================
-- DANE TESTOWE
-- ================================================================

-- dane testowe w jednej transakcji: wchodzą wszystkie albo żadne (błąd przerywa import przed COMMIT,
-- a niezatwierdzone zmiany są wycofywane). tabele tworzymy wcześniej, poza transakcją, bo CREATE TABLE
-- i tak wykonuje w MySQL niejawny COMMIT. kolejność INSERT-ów wynika z kluczy obcych - wiersz może
-- wskazywać tylko na coś, co już jest w bazie (np. statusy wstawiamy przed wizytami).
START TRANSACTION;

INSERT INTO roles (id,code,name) VALUES
    (1,'citizen','Obywatel'),(2,'inspector','Inspektor'),(3,'admin','Administrator'),(4,'staff','Pracownik obsługi');
INSERT INTO permissions (id,code,description) VALUES
    (1,'reservation.create','Rezerwowanie konsultacji dla siebie'),
    (2,'reservation.read_own','Odczyt własnych rezerwacji'),
    (3,'reservation.cancel_own','Anulowanie własnych przyszłych rezerwacji'),
    (4,'reservation.manage_assigned','Obsługa wizyt przypisanych do inspektora'),
    (5,'report.manage_assigned','Obsługa przypisanych zgłoszeń'),
    (6,'catalog.manage','Zarządzanie kategoriami i usługami'),
    (7,'users.manage','Zarządzanie użytkownikami i rolami'),
    (8,'schedule.manage','Zarządzanie dostępnością i urlopami'),
    (9,'reservation.manage_all','Zarządzanie wszystkimi rezerwacjami'),
    (10,'report.manage_all','Zarządzanie i przydzielanie zgłoszeń'),
    (11,'audit.read','Odczyt audytu');
INSERT INTO role_permissions VALUES (1,1),(1,2),(1,3),(2,4),(2,5);
-- administrator dostaje wszystkie uprawnienia jednym INSERT ... SELECT
INSERT INTO role_permissions SELECT 3,id FROM permissions;
-- pracownik obsługi: oferta, grafik i wszystkie zamówienia, bez kont użytkowników, zgłoszeń i logu
INSERT INTO role_permissions VALUES (4,6),(4,8),(4,9);
-- wszystkie konta testowe mają ten sam hash bcrypt (koszt 10), hasło jest w README.
-- konto 8 jest zablokowane (is_active = 0), żeby dało się sprawdzić odmowę logowania.
INSERT INTO users (id,first_name,last_name,email,phone,password_hash,is_active) VALUES

    (1,'Alicja','Administratorska','admin@example.test','+48000000001','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (2,'Anna','Inspektorska','inspektor.pip@example.test','+48000000002','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (3,'Piotr','Drogowy','inspektor.drogi@example.test','+48000000003','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (4,'Ewa','Kontrolna','inspektor.instytucje@example.test','+48000000004','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (5,'Jan','Testowy','klient.jan@example.test','+48000000005','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (6,'Maria','Przykładowa','klient.maria@example.test','+48000000006','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (7,'Adam','Demonstracyjny','klient.adam@example.test','+48000000007','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1),
    (8,'Ola','Nieaktywna','klient.nieaktywny@example.test','+48000000008','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',0),
    (9,'Paweł','Obsługowy','pracownik@example.test','+48000000009','$2y$10$U.vI48CxvqTFjsEny.GCTOUqIPkGk5dx0Dtz0XaB0D/wGm6CC2HTO',1);

UPDATE users SET email_verified_at = created_at WHERE id BETWEEN 1 AND 9;

INSERT INTO user_roles VALUES (1,3),(2,2),(3,2),(4,2),(5,1),(6,1),(7,1),(8,1),(9,4);
INSERT INTO inspectors (id,user_id,employee_number,institution,description) VALUES
    (1,2,'DEMO-PIP-001','Jednostka demonstracyjna PIP','Prawo pracy i bezpieczeństwo zatrudnienia.'),
    (2,3,'DEMO-DR-002','Jednostka demonstracyjna ruchu drogowego','Zgłoszenia drogowe.'),
    (3,4,'DEMO-IN-003','Jednostka demonstracyjna kontroli','Nieprawidłowości instytucjonalne.');
INSERT INTO service_categories (id,name,description) VALUES
    (1,'Prawo pracy','Konsultacje pracownicze'),(2,'Ruch drogowy','Konsultacje drogowe'),
    (3,'Instytucje publiczne','Konsultacje dotyczące instytucji');
INSERT INTO report_categories (id,name,description) VALUES
    (1,'Naruszenie praw pracowniczych','Wynagrodzenie, czas pracy, BHP'),
    (2,'Wykroczenie drogowe','Niebezpieczne zachowania drogowe'),
    (3,'Nieprawidłowości instytucjonalne','Nieprawidłowości w działaniu instytucji');
-- każdy inspektor demonstracyjny obsługuje zgłoszenia ze swojej dziedziny
INSERT INTO inspector_report_categories (inspector_id, category_id) VALUES (1,1),(2,2),(3,3);
INSERT INTO services (id,category_id,name,description,duration_minutes,price,is_active) VALUES
    (1,1,'Podstawy prawa pracy','Omówienie praw i obowiązków pracownika.',30,80.00,1),
    (2,1,'Konsultacja BHP','Omówienie zagrożeń w miejscu pracy.',60,150.00,1),
    (3,2,'Zgłoszenie drogowe - konsultacja','Pomoc w opisaniu zdarzenia.',30,60.00,1),
    (4,3,'Procedura zgłoszenia','Omówienie trybu rozpatrywania sprawy.',45,90.00,1),
    (5,1,'Dokumenty pracownicze','Omówienie dokumentów zatrudnienia.',45,120.00,1),
    (6,3,'Konsultacja archiwalna','Przykład wycofanej usługi.',30,70.00,0);
INSERT INTO inspector_services VALUES
    (1,1,1),(1,2,1),(1,5,1),(2,3,1),(3,1,1),(3,4,1),(3,6,0);

INSERT INTO work_schedules (inspector_id,weekday,valid_from,valid_until,start_time,end_time) VALUES
    (1,1,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (1,2,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (1,3,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (1,4,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (1,5,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (2,1,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (2,2,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (2,3,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (2,4,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (2,5,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (3,1,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (3,2,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (3,3,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (3,4,'2026-01-01','2027-12-31','08:00:00','16:00:00'),
    (3,5,'2026-01-01','2027-12-31','08:00:00','16:00:00');

INSERT INTO schedule_breaks (schedule_id,start_time,end_time)
    SELECT id,'12:00:00','12:30:00' FROM work_schedules;
INSERT INTO availability_overrides (inspector_id,work_date,start_time,end_time,reason) VALUES
    (1,'2026-10-02','10:00','12:00','Szkolenie rano - skrócony dyżur'),
    (1,'2026-10-02','13:00','15:00','Druga część dyżuru po przerwie'),
    (2,'2026-10-03','09:00','12:00','Dodatkowy dyżur w sobotę');
INSERT INTO inspector_absences (inspector_id,starts_at,ends_at,absence_type,note,created_by) VALUES
    (1,'2026-10-05 00:00','2026-10-10 00:00','vacation','Urlop demonstracyjny',1),
    (2,'2026-10-01 08:00','2026-10-01 10:00','training','Szkolenie',1),
    (3,'2026-10-06 00:00','2026-10-07 00:00','other','Dzień wolny',1);
INSERT INTO holidays VALUES ('2026-11-11','Święto Niepodległości'),
    ('2026-12-24','Wigilia'),('2026-12-25','Boże Narodzenie'),('2026-12-26','Drugi dzień Bożego Narodzenia');
INSERT INTO reservation_statuses VALUES ('pending','Oczekująca'),('confirmed','Potwierdzona'),
    ('completed','Zrealizowana'),('cancelled','Anulowana');
INSERT INTO report_statuses VALUES ('new','Nowe'),('in_review','W trakcie analizy'),
    ('resolved','Rozpatrzone'),('rejected','Odrzucone');
-- wizyty przechodzą przez triggery: kolizja jest sprawdzana, a historia statusów buduje się sama.
-- wizyta 3 zaczyna się o 11:00, dokładnie gdy kończy się wizyta 2, i trigger jej nie blokuje.
-- kolejne UPDATE-y (np. wizyta 6: potwierdzona, potem zrealizowana) dają kilka wpisów historii.
INSERT INTO reservations (id,client_id,inspector_id,service_id,starts_at,ends_at,price_at_booking,changed_by,change_reason) VALUES
    (1,5,1,1,'2026-09-21 09:00','2026-09-21 09:30',80.00,5,'Rezerwacja klienta'),
    (2,6,1,2,'2026-09-21 10:00','2026-09-21 11:00',150.00,6,'Rezerwacja klienta'),
    (3,7,1,1,'2026-09-21 11:00','2026-09-21 11:30',80.00,7,'Wizyta dokładnie po poprzedniej'),
    (4,5,2,3,'2026-09-22 09:00','2026-09-22 09:30',60.00,5,'Rezerwacja klienta'),
    (5,6,3,4,'2026-09-22 10:00','2026-09-22 10:45',90.00,6,'Rezerwacja klienta'),
    (6,7,3,1,'2026-09-18 09:00','2026-09-18 09:30',80.00,7,'Import wizyty historycznej'),
    (7,5,1,5,'2026-10-02 10:00','2026-10-02 10:45',120.00,5,'Termin z grafiku wyjątkowego'),
    (8,6,2,3,'2026-10-03 09:00','2026-10-03 09:30',60.00,6,'Dodatkowy dyżur sobotni');
UPDATE reservations SET status_code='confirmed',changed_by=2,change_reason='Potwierdzenie inspektora' WHERE id IN (1,2,7);
UPDATE reservations SET status_code='confirmed',changed_by=4,change_reason='Potwierdzenie wizyty historycznej' WHERE id=6;
UPDATE reservations SET status_code='completed',changed_by=4,change_reason='Konsultacja została zakończona' WHERE id=6;
UPDATE reservations SET status_code='cancelled',changed_by=5,change_reason='Klient zrezygnował' WHERE id=4;
-- tokeny demonstracyjne: UNHEX(SHA2(token, 256)) daje te same 32 bajty co hash(sha256, token, true) w PHP.
INSERT INTO reports (id,category_id,token_hash,title,description,incident_at,incident_location) VALUES
    (1,1,UNHEX(SHA2('demo-msygnalista-01',256)),'Przykład: zaległe wynagrodzenie','Fikcyjny opis niewypłaconego wynagrodzenia do testów systemu.','2026-09-10 10:00','Miejscowość demonstracyjna'),
    (2,2,UNHEX(SHA2('demo-msygnalista-02',256)),'Przykład: niebezpieczny manewr','Fikcyjny opis niebezpiecznego zdarzenia drogowego do testów.','2026-09-12 15:00','Ulica Testowa'),
    (3,3,UNHEX(SHA2('demo-msygnalista-03',256)),'Przykład: procedura urzędowa','Fikcyjny opis problemu z procedurą w instytucji publicznej.',NULL,NULL),
    (4,1,UNHEX(SHA2('demo-msygnalista-04',256)),'Przykład: niewłaściwa kategoria','Fikcyjna sprawa pozostająca poza zakresem działania jednostki.',NULL,NULL);
UPDATE reports SET assigned_inspector_id=1,status_code='in_review',changed_by=2,change_reason='Rozpoczęcie analizy',public_message='Sprawa jest analizowana.' WHERE id=1;
UPDATE reports SET assigned_inspector_id=3,status_code='in_review',changed_by=4,change_reason='Przyjęcie do analizy' WHERE id=3;
UPDATE reports SET status_code='resolved',changed_by=4,change_reason='Zakończenie analizy',public_message='Rozpatrywanie sprawy zakończono.' WHERE id=3;
UPDATE reports SET assigned_inspector_id=1,status_code='rejected',changed_by=2,change_reason='Poza właściwością jednostki',public_message='Sprawa poza zakresem obsługi tej jednostki.' WHERE id=4;
INSERT INTO report_attachments (report_id,storage_key,original_name,mime_type,size_bytes,sha256) VALUES
    (1,'demo/evidence-01.pdf','dokument-demo.pdf','application/pdf',688,UNHEX('f4584b760516c7b89a36e653635fab38f5c66306d681bedebbbc754a44f11fc8')),
    (2,'demo/evidence-02.jpg','zdjecie-demo.jpg','image/jpeg',6838,UNHEX('665949af738de44763d209a3573e8ef27b0744b3d67ed17a65814d8eeaa9c1be'));
INSERT INTO audit_logs (actor_id,action_code,entity_type,entity_id,description) VALUES
    (1,'inspector.create','inspectors',1,'Utworzenie profilu inspektora demonstracyjnego'),
    (1,'absence.create','inspector_absences',1,'Dodanie urlopu inspektora'),
    (1,'schedule.override','availability_overrides',1,'Dodanie wyjątkowego dyżuru'),
    (2,'report.status_change','reports',1,'Zmiana statusu sprawy na in_review'),
    (4,'reservation.status_change','reservations',6,'Zakończenie konsultacji');
COMMIT;

-- przywrócenie sql_mode sprzed importu
SET SESSION sql_mode = @previous_sql_mode;
