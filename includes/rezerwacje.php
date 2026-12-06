<?php
// dostępność inspektorów i zapisywanie wizyt.
// godziny liczymy w minutach od północy, np. 09:30 = 9 * 60 + 30 = 570. na liczbach całkowitych
// porównanie i dodawanie długości wizyty to zwykłe < i +, a na napisach "9:30" < "10:00" dałoby
// fałsz (porównanie znak po znaku), a na DateTime trzeba by tworzyć obiekty przy każdym kroku pętli.

// co ile minut może zaczynać się wizyta (siatka 9:00, 9:15, 9:30...)
const KROK_TERMINOW = 15;
// jak daleko w przód można rezerwować; dalej nie liczymy, bo grafiki i tak się zmieniają
const REZERWACJA_DNI_DO_PRZODU = 60;

// "09:30" -> 570. explode dzieli po dwukropku, a rzutowanie na int usuwa zero z przodu ("09" -> 9).
function naMinuty(string $godzina): int
{
    [$h, $m] = explode(':', $godzina);
    return (int) $h * 60 + (int) $m;
}

// 570 -> "09:30". intdiv to dzielenie całkowite (pełne godziny), % to reszta (minuty),
// a %02d dopisuje zero z przodu, żeby zawsze był format HH:MM.
function naGodzine(int $minuty): string
{
    return sprintf('%02d:%02d', intdiv($minuty, 60), $minuty % 60);
}

// reguła z wytycznych: przedziały kolidują, gdy nowy zaczyna się przed końcem istniejącego
// i kończy po jego początku. przykład dla istniejącej wizyty 10:00-11:00:
//   10:30-11:30 -> 10:30 < 11:00 i 11:30 > 10:00 -> kolizja (częściowe nachodzenie),
//   09:00-12:00 -> 09:00 < 11:00 i 12:00 > 10:00 -> kolizja (nowa całkiem obejmuje starą),
//   10:15-10:45 -> też kolizja (nowa w środku starej).
// sprawdzanie tylko "czy początek wpada w środek" przegapiłoby przypadek 09:00-12:00.
// styk 11:00-12:00 nie jest kolizją (11:00 < 11:00 to fałsz), bo wizyty mogą iść jedna po drugiej.
function nakladajaSie(int $poczatekA, int $koniecA, int $poczatekB, int $koniecB): bool
{
    return $poczatekA < $koniecB && $koniecA > $poczatekB;
}

// odejmuje od listy przedziałów [od, do] wszystkie przedziały z $wyciecia (przerwy, nieobecności).
// każde wycięcie przerabia całą listę: przedział, który go nie dotyka, zostaje bez zmian,
// a z nachodzącego zostaje kawałek przed wycięciem i/lub kawałek po nim.
// np. 08:00-16:00 minus 12:00-12:30 daje 08:00-12:00 i 12:30-16:00. gdy wycięcie zakrywa
// cały przedział (urlop 0-24h), oba warunki są fałszywe i przedział po prostu znika.
function odejmijPrzedzialy(array $przedzialy, array $wyciecia): array
{
    foreach ($wyciecia as [$wOd, $wDo]) {
        $wynik = [];
        foreach ($przedzialy as [$od, $do]) {
            if (!nakladajaSie($od, $do, $wOd, $wDo)) {
                $wynik[] = [$od, $do];
                continue;
            }
            // kawałek przed wycięciem
            if ($od < $wOd) {
                $wynik[] = [$od, $wOd];
            }
            // kawałek po wycięciu
            if ($do > $wDo) {
                $wynik[] = [$wDo, $do];
            }
        }
        // następne wycięcie działa już na pociętej liście
        $przedzialy = $wynik;
    }
    return $przedzialy;
}

// czy napis to prawdziwa data RRRR-MM-DD. createFromFormat przyjąłby np. 2025-02-31 i przestawił
// na 3 marca, dlatego porównujemy z powrotem z wejściem - nieistniejąca data się nie zgodzi.
// "!" zeruje godzinę, żeby nie brała się z bieżącego czasu.
function poprawnaDataRezerwacji(string $data): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $data);
    return $d !== false && $d->format('Y-m-d') === $data;
}

// godziny pracy inspektora w danym dniu jako lista przedziałów w minutach, już bez przerw
// i nieobecności, posortowana od rana. kolejność źródeł: wyjątek na ten dzień zastępuje wszystko,
// bez wyjątku święto oznacza dzień wolny, a w zwykły dzień bierzemy grafik tygodniowy minus przerwy.
// na końcu z każdego wariantu wycinamy urlopy/zwolnienia.
function godzinyPracy(int $inspektorId, string $data): array
{
    // wyjątkowy grafik na konkretny dzień zastępuje zwykły (np. dyżur w sobotę albo w święto)
    $wyjatki = db()->prepare(
        'SELECT TIME_FORMAT(start_time, \'%H:%i\') AS od, TIME_FORMAT(end_time, \'%H:%i\') AS do_
         FROM availability_overrides WHERE inspector_id = :id AND work_date = :data'
    );
    $wyjatki->execute(['id' => $inspektorId, 'data' => $data]);
    // array_map z funkcją strzałkową fn zamienia każdy wiersz z bazy na parę [od, do] w minutach
    $przedzialy = array_map(fn ($w) => [naMinuty($w['od']), naMinuty($w['do_'])], $wyjatki->fetchAll());

    // pusta tablica jest fałszywa, więc to znaczy "nie ma wyjątku na ten dzień"
    if (!$przedzialy) {
        // święto sprawdzamy dopiero tutaj, żeby wyjątek (dyżur) mógł je nadpisać
        $swieto = db()->prepare('SELECT 1 FROM holidays WHERE holiday_date = :data');
        $swieto->execute(['data' => $data]);
        if ($swieto->fetchColumn()) {
            return [];
        }

        // grafik na dzień tygodnia, ważny w tej dacie; date('N') daje 1 = poniedziałek ... 7 = niedziela.
        // data1 i data2 to ta sama wartość - PDO nie pozwala użyć jednego nazwanego parametru dwa razy
        $grafik = db()->prepare(
            'SELECT id, TIME_FORMAT(start_time, \'%H:%i\') AS od, TIME_FORMAT(end_time, \'%H:%i\') AS do_
             FROM work_schedules
             WHERE inspector_id = :id AND weekday = :dzien AND valid_from <= :data1 AND valid_until >= :data2'
        );
        $grafik->execute(['id' => $inspektorId, 'dzien' => (int) date('N', strtotime($data)), 'data1' => $data, 'data2' => $data]);

        // wierszy grafiku może być kilka (np. rano i po południu), każdy ma swoje przerwy
        foreach ($grafik->fetchAll() as $g) {
            $przerwy = db()->prepare(
                'SELECT TIME_FORMAT(start_time, \'%H:%i\') AS od, TIME_FORMAT(end_time, \'%H:%i\') AS do_
                 FROM schedule_breaks WHERE schedule_id = :id'
            );
            $przerwy->execute(['id' => $g['id']]);
            $wyciecia = array_map(fn ($p) => [naMinuty($p['od']), naMinuty($p['do_'])], $przerwy->fetchAll());

            // ... rozpakowuje zwróconą tablicę, żeby dopisać każdy kawałek jako osobny element
            array_push($przedzialy, ...odejmijPrzedzialy([[naMinuty($g['od']), naMinuty($g['do_'])]], $wyciecia));
        }
    }

    // urlopy, zwolnienia, szkolenia - mogą trwać kilka dni. do bazy idzie ten sam warunek
    // nakładania się co w nakladajaSie(), tylko na datach: nieobecność zaczyna się przed końcem dnia
    // i kończy po jego początku.
    $nieobecnosci = db()->prepare(
        'SELECT starts_at, ends_at FROM inspector_absences
         WHERE inspector_id = :id AND starts_at < :koniec AND ends_at > :poczatek'
    );
    $nieobecnosci->execute(['id' => $inspektorId, 'poczatek' => $data . ' 00:00:00', 'koniec' => $data . ' 23:59:59']);

    // przycinanie do tego dnia: zaczęła się wcześniej -> od północy (0), kończy się później -> do 24:00 (1440).
    // porównanie napisów 'Y-m-d' działa, bo w tym formacie kolejność alfabetyczna = chronologiczna
    $wyciecia = [];
    foreach ($nieobecnosci->fetchAll() as $n) {
        $od = substr($n['starts_at'], 0, 10) < $data ? 0 : naMinuty(substr($n['starts_at'], 11, 5));
        $do = substr($n['ends_at'], 0, 10) > $data ? 24 * 60 : naMinuty(substr($n['ends_at'], 11, 5));
        $wyciecia[] = [$od, $do];
    }

    $przedzialy = odejmijPrzedzialy($przedzialy, $wyciecia);
    // <=> (spaceship) zwraca -1/0/1, czyli to, czego usort oczekuje; sortujemy po początku przedziału
    usort($przedzialy, fn ($a, $b) => $a[0] <=> $b[0]);
    return $przedzialy;
}

// zajęte przedziały w danym dniu (oczekujące i potwierdzone wizyty; anulowane i zrealizowane nie blokują).
// $klientId - dokłada też wizyty klienta u innych inspektorów.
// $pominId - wizyta przekładana przez klienta nie blokuje sama siebie (inaczej przesunięcie
// o kwadrans byłoby niemożliwe, bo nowy termin nachodziłby na stary).
function zajeteTerminy(int $inspektorId, string $data, ?int $klientId = null, ?int $pominId = null): array
{
    // nawias po "AND (" jest ważny: AND wiąże mocniej niż OR, więc bez nawiasu "OR client_id = ..."
    // złapałby wizyty klienta z każdego dnia i o każdym statusie
    $sql = "SELECT TIME_FORMAT(starts_at, '%H:%i') AS od, TIME_FORMAT(ends_at, '%H:%i') AS do_
            FROM reservations
            WHERE status_code IN ('pending', 'confirmed') AND DATE(starts_at) = :data AND (inspector_id = :inspektor";
    $parametry = ['data' => $data, 'inspektor' => $inspektorId];

    // klient też nie może mieć dwóch wizyt naraz, nawet u różnych inspektorów. wyzwalacz w bazie
    // pilnuje tylko inspektora, więc ta reguła jest sprawdzana wyłącznie tutaj, w PHP
    if ($klientId !== null) {
        $sql .= ' OR client_id = :klient';
        $parametry['klient'] = $klientId;
    }

    $sql .= ')';
    if ($pominId !== null) {
        $sql .= ' AND id <> :pomin';
        $parametry['pomin'] = $pominId;
    }

    // SQL jest sklejany tylko ze stałych kawałków, wartości idą jako parametry - bez SQL injection
    $zapytanie = db()->prepare($sql);
    $zapytanie->execute($parametry);
    return array_map(fn ($z) => [naMinuty($z['od']), naMinuty($z['do_'])], $zapytanie->fetchAll());
}

// lista godzin rozpoczęcia ("09:00", "09:15", ...), w których wizyta o danej długości się zmieści.
// dla każdego przedziału pracy idziemy co 15 minut, dopóki cała wizyta mieści się przed końcem
// przedziału, i odrzucamy starty kolidujące z zajętymi terminami. ta sama funkcja służy do
// wyświetlania listy i do sprawdzenia przy zapisie, więc obie strony liczą identycznie.
function wolneGodziny(int $inspektorId, string $data, int $czasTrwania, ?int $klientId = null, ?int $pominId = null): array
{
    $dzisiaj = date('Y-m-d');
    $ostatniDzien = date('Y-m-d', strtotime('+' . REZERWACJA_DNI_DO_PRZODU . ' days'));

    // zła data, przeszłość albo za daleko -> brak terminów (napisy Y-m-d porównują się jak daty)
    if (!poprawnaDataRezerwacji($data) || $data < $dzisiaj || $data > $ostatniDzien) {
        return [];
    }

    // dzisiaj tylko godziny, które jeszcze nie minęły; +1, żeby o 10:00 nie pokazać już 10:00
    $najwczesniej = $data === $dzisiaj ? naMinuty(date('H:i')) + 1 : 0;
    $zajete = zajeteTerminy($inspektorId, $data, $klientId, $pominId);
    $wolne = [];

    foreach (godzinyPracy($inspektorId, $data) as [$od, $do]) {
        // pierwszy termin równo w siatce co 15 min: ceil zaokrągla w górę, np. teraz 10:07 (608 z +1)
        // -> ceil(608 / 15) = 41 -> 41 * 15 = 615 = 10:15. tak samo praca od 8:10 zaczyna się od 8:15.
        // w górę, a nie w dół, bo w dół wyszedłby termin już miniony albo przed początkiem pracy.
        $start = (int) (ceil(max($od, $najwczesniej) / KROK_TERMINOW) * KROK_TERMINOW);

        // warunek pętli pilnuje, żeby koniec wizyty nie wyszedł poza koniec przedziału pracy
        // (np. przed przerwą); równość jest dozwolona - wizyta może kończyć się dokładnie o 16:00
        for ($t = $start; $t + $czasTrwania <= $do; $t += KROK_TERMINOW) {
            $kolizja = false;
            foreach ($zajete as [$zOd, $zDo]) {
                if (nakladajaSie($t, $t + $czasTrwania, $zOd, $zDo)) {
                    $kolizja = true;
                    break;
                }
            }
            if (!$kolizja) {
                $wolne[] = naGodzine($t);
            }
        }
    }

    return $wolne;
}

// aktywna usługa + aktywny inspektor, który ją wykonuje. null, gdy para jest niedostępna.
// warunki is_active są w JOIN-ach, więc wystarczy, że jedno ogniwo (kategoria, przypisanie,
// inspektor, jego konto) jest wyłączone, i zapytanie nic nie zwróci.
function uslugaUInspektora(int $uslugaId, int $inspektorId): ?array
{
    $zapytanie = db()->prepare(
        'SELECT s.id, s.name, s.duration_minutes, s.price, u.first_name, u.last_name, i.institution, i.user_id
         FROM services s
         JOIN service_categories c ON c.id = s.category_id AND c.is_active = 1
         JOIN inspector_services isv ON isv.service_id = s.id AND isv.is_active = 1
         JOIN inspectors i ON i.id = isv.inspector_id AND i.is_active = 1
         JOIN users u ON u.id = i.user_id AND u.is_active = 1
         WHERE s.id = :usluga AND i.id = :inspektor AND s.is_active = 1'
    );
    $zapytanie->execute(['usluga' => $uslugaId, 'inspektor' => $inspektorId]);
    // fetch() zwraca false przy braku wiersza, ?: zamienia to na null zgodnie z typem ?array
    return $zapytanie->fetch() ?: null;
}

// zapis wizyty. wszystko jest sprawdzane jeszcze raz po stronie serwera, bo dane z formularza
// mogły zostać zmienione, a od wyświetlenia listy ktoś inny mógł zająć termin.
// zwraca [id, null] albo [null, komunikat] - wywołujący rozpakowuje to przez [$id, $blad] = ...
// $przekladanaId - przełożenie: stara wizyta jest anulowana, a nowa wstawiona w tej samej transakcji,
// więc albo udają się obie operacje, albo żadna (klient nie zostanie bez wizyty).
function zarezerwuj(int $klientId, int $uslugaId, int $inspektorId, string $data, string $godzina, string $komentarz, ?int $przekladanaId = null): array
{
    $pdo = db();
    $pdo->beginTransaction();

    try {
        // FOR UPDATE blokuje wiersz inspektora do końca transakcji (commit/rollback). wolnego terminu
        // nie ma jeszcze w tabeli, więc nie ma czego zablokować w reservations - wiersz inspektora
        // służy jako "zamek" na jego kalendarz. gdy dwie osoby klikną ten sam termin naraz, druga
        // czeka na tym SELECT, aż pierwsza skończy, a potem jej sprawdzenie w wolneGodziny() widzi
        // już zapisaną wizytę (zwykły odczyt robi się dopiero po zdobyciu blokady) i dostaje komunikat.
        $pdo->prepare('SELECT id FROM inspectors WHERE id = :id FOR UPDATE')->execute(['id' => $inspektorId]);
        // to samo dla klienta: dwie karty przeglądarki rezerwujące naraz u różnych inspektorów
        // nie przejdą obie przez sprawdzenie kolizji klienta
        $pdo->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE')->execute(['id' => $klientId]);

        $usluga = uslugaUInspektora($uslugaId, $inspektorId);
        // inspektor ma też konto użytkownika - nie może zarezerwować wizyty u siebie
        if ($usluga !== null && (int) $usluga['user_id'] === $klientId) {
            $pdo->rollBack();
            return [null, 'Nie możesz umówić wizyty u samego siebie.'];
        }
        if ($usluga === null) {
            $pdo->rollBack();
            return [null, 'Ta usługa nie jest już dostępna u wybranego inspektora.'];
        }

        if ($przekladanaId !== null) {
            // client_id w WHERE: nie da się przełożyć cudzej wizyty podmieniając id w adresie (IDOR).
            // inspektor i usługa muszą się zgadzać, bo przełożenie zmienia tylko dzień i godzinę.
            // FOR UPDATE, żeby w międzyczasie nikt (np. inspektor) nie zmienił jej statusu.
            $stara = $pdo->prepare(
                "SELECT id FROM reservations
                 WHERE id = :id AND client_id = :klient AND inspector_id = :inspektor AND service_id = :usluga
                   AND status_code IN ('pending', 'confirmed') AND starts_at > NOW()
                 FOR UPDATE"
            );
            $stara->execute(['id' => $przekladanaId, 'klient' => $klientId, 'inspektor' => $inspektorId, 'usluga' => $uslugaId]);
            if (!$stara->fetchColumn()) {
                $pdo->rollBack();
                return [null, 'Tej wizyty nie można już przełożyć.'];
            }
        }

        // ponowne sprawdzenie terminu już pod blokadą; in_array z true porównuje ściśle (typ i wartość),
        // więc przejdzie tylko godzina dokładnie z listy, np. "10:15", a nie "10:07" spoza siatki
        if (!in_array($godzina, wolneGodziny($inspektorId, $data, (int) $usluga['duration_minutes'], $klientId, $przekladanaId), true)) {
            $pdo->rollBack();
            return [null, 'Wybrany termin jest już zajęty albo niedostępny. Wybierz inną godzinę.'];
        }

        // koniec liczony z długości usługi w bazie, a nie z formularza
        $poczatek = $data . ' ' . $godzina . ':00';
        $koniec = $data . ' ' . naGodzine(naMinuty($godzina) + (int) $usluga['duration_minutes']) . ':00';

        if ($przekladanaId !== null) {
            // najpierw anulowanie starej wizyty, bo wyzwalacz trg_reservation_before_insert nie wpuściłby
            // nowej nachodzącej na nią (np. przesunięcie 10:00-11:00 na 10:15-11:15). wszystko w tej samej
            // transakcji - jeśli INSERT się nie uda, rollBack przywraca starą wizytę jako aktywną.
            // changed_by i change_reason trafiają do historii statusów przez wyzwalacz po UPDATE
            $pdo->prepare(
                "UPDATE reservations SET status_code = 'cancelled', changed_by = :kto, change_reason = :powod WHERE id = :id"
            )->execute([
                'kto' => $klientId,
                'powod' => 'Przełożona przez klienta na ' . date('d.m.Y', strtotime($data)) . ' ' . $godzina,
                'id' => $przekladanaId,
            ]);
        }

        // price_at_booking to kopia ceny z chwili rezerwacji: późniejsza zmiana cennika nie może
        // zmienić kwoty w już złożonym zamówieniu ani w historii/sumie zamówień klienta
        $pdo->prepare(
            'INSERT INTO reservations (client_id, inspector_id, service_id, starts_at, ends_at, price_at_booking,
                                       comment, changed_by, change_reason)
             VALUES (:klient, :inspektor, :usluga, :poczatek, :koniec, :cena, :komentarz, :kto, :powod)'
        )->execute([
            'klient' => $klientId,
            'inspektor' => $inspektorId,
            'usluga' => $uslugaId,
            'poczatek' => $poczatek,
            'koniec' => $koniec,
            'cena' => $usluga['price'],
            // pusty komentarz zapisujemy jako NULL, a nie pusty napis
            'komentarz' => $komentarz !== '' ? $komentarz : null,
            'kto' => $klientId,
            'powod' => 'Rezerwacja klienta',
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();

        return [$id, null];
    } catch (Throwable $ex) {
        // każdy błąd w środku cofa całą transakcję, żeby nie zostało np. anulowanie bez nowej wizyty
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // 45000 = SIGNAL z wyzwalacza trg_reservation_before_insert (termin inspektora zajęty).
        // to druga linia obrony, gdyby coś ominęło sprawdzenie w PHP; errorInfo[0] to kod SQLSTATE.
        // inne błędy rzucamy dalej, bo to awaria, a nie zajęty termin
        if ($ex instanceof PDOException && ($ex->errorInfo[0] ?? '') === '45000') {
            return [null, 'Wybrany termin jest już zajęty. Wybierz inną godzinę.'];
        }
        throw $ex;
    }
}

// --- panel inspektora ---

// profil inspektora dla zalogowanego konta albo null (np. admin bez profilu).
function profilInspektora(int $userId): ?array
{
    $zapytanie = db()->prepare(
        'SELECT id, institution, description, is_active FROM inspectors WHERE user_id = :id'
    );
    $zapytanie->execute(['id' => $userId]);
    return $zapytanie->fetch() ?: null;
}

// wizyty jednego inspektora: 'dzis', 'przyszle' (od jutra) albo 'historia' (minione i anulowane).
// match wybiera gotowy kawałek SQL ze stałych napisów - wartość $widok nigdy nie trafia do zapytania,
// więc wklejenie $warunek przez interpolację jest bezpieczne. match porównuje ściśle (===),
// a default łapie 'historia' i każdą inną wartość.
function wizytyInspektora(int $inspektorId, string $widok, int $limit = 100, int $offset = 0): array
{
    $warunek = match ($widok) {
        'dzis' => 'DATE(r.starts_at) = CURDATE()',
        'przyszle' => "r.starts_at >= CURDATE() + INTERVAL 1 DAY AND r.status_code IN ('pending', 'confirmed')",
        default => "(r.starts_at < CURDATE() OR r.status_code IN ('completed', 'cancelled'))",
    };
    // historia od najnowszych, pozostałe widoki chronologicznie
    $kolejnosc = $widok === 'historia' ? 'r.starts_at DESC' : 'r.starts_at';

    // LIMIT i OFFSET doklejone po rzutowaniu na int, więc nie da się tam przemycić tekstu
    $zapytanie = db()->prepare(
        "SELECT r.id, r.starts_at, r.ends_at, r.status_code, r.comment, s.name AS usluga,
                k.first_name AS k_imie, k.last_name AS k_nazwisko, k.phone AS k_telefon
         FROM reservations r
         JOIN services s ON s.id = r.service_id
         JOIN users k ON k.id = r.client_id
         WHERE r.inspector_id = :inspektor AND $warunek
         ORDER BY $kolejnosc
         LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset
    );
    $zapytanie->execute(['inspektor' => $inspektorId]);
    return $zapytanie->fetchAll();
}

// statusy, które da się teraz ustawić: najpierw dozwolone przejścia z PRZEJSCIA_STATUSOW,
// potem filtr czasowy (zrealizowana dopiero po rozpoczęciu, potwierdzenie tylko przed terminem).
// tak samo sprawdza zmienStatusRezerwacji() - tu jest to tylko do pokazania właściwych przycisków.
function dozwoloneStatusy(array $wizyta): array
{
    $mozliwe = PRZEJSCIA_STATUSOW[$wizyta['status_code']] ?? [];
    $rozpoczeta = strtotime($wizyta['starts_at']) <= time();

    // array_filter zostawia elementy, dla których funkcja zwróci true; fn widzi $rozpoczeta
    // z zewnątrz bez "use". array_filter zachowuje stare klucze (np. [1 => 'cancelled']),
    // więc array_values numeruje je od nowa od zera
    return array_values(array_filter($mozliwe, fn ($s) => match ($s) {
        'completed' => $rozpoczeta,
        'confirmed' => !$rozpoczeta,
        default => true,
    }));
}

// --- dostępność w ofercie (filtry na stronie usług) ---

// ile dni do przodu szukamy najbliższego terminu, żeby strona usług nie liczyła za długo
const DNI_SZUKANIA_TERMINU = 14;

// id aktywnych inspektorów wykonujących usługę. FETCH_COLUMN daje płaską listę wartości
// pierwszej kolumny, a intval zamienia napisy z PDO na liczby (wolneGodziny wymaga int).
function inspektorzyUslugi(int $uslugaId): array
{
    $zapytanie = db()->prepare(
        'SELECT i.id FROM inspector_services isv
         JOIN inspectors i ON i.id = isv.inspector_id AND i.is_active = 1
         JOIN users u ON u.id = i.user_id AND u.is_active = 1
         WHERE isv.service_id = :id AND isv.is_active = 1'
    );
    $zapytanie->execute(['id' => $uslugaId]);
    return array_map('intval', $zapytanie->fetchAll(PDO::FETCH_COLUMN));
}

// najbliższy wolny termin usługi u dowolnego inspektora, szukany od $odDnia przez $dni dni.
// zwraca ['data' => 'Y-m-d', 'godzina' => 'H:i'] albo null.
// dzień po dniu sprawdzamy wszystkich inspektorów i bierzemy najwcześniejszą godzinę;
// pierwszy dzień, w którym ktokolwiek ma wolne, kończy szukanie.
function najblizszyTermin(int $uslugaId, int $czasTrwania, string $odDnia, int $dni = DNI_SZUKANIA_TERMINU): ?array
{
    $inspektorzy = inspektorzyUslugi($uslugaId);
    if (!$inspektorzy) {
        return null;
    }

    for ($d = 0; $d < $dni; $d++) {
        $dzien = date('Y-m-d', strtotime($odDnia . " +$d days"));
        $najwczesniej = null;

        foreach ($inspektorzy as $inspektorId) {
            // lista z wolneGodziny jest posortowana, więc [0] to najwcześniejsza godzina inspektora;
            // napisy "HH:MM" z zerem z przodu można porównywać zwykłym <
            $wolne = wolneGodziny($inspektorId, $dzien, $czasTrwania);
            if ($wolne && ($najwczesniej === null || $wolne[0] < $najwczesniej)) {
                $najwczesniej = $wolne[0];
            }
        }
        if ($najwczesniej !== null) {
            return ['data' => $dzien, 'godzina' => $najwczesniej];
        }
    }
    return null;
}
