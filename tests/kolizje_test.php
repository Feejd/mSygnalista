<?php
// testy reguły nakładania się wizyt i odejmowania przedziałów (bez bazy danych - testowane
// funkcje liczą tylko na liczbach, więc db() nie jest wywoływane).
// uruchomienie: php tests/kolizje_test.php; kod wyjścia 0 = wszystko przeszło

require __DIR__ . '/../includes/rezerwacje.php';

$bledy = 0;

// porównuje wynik z oczekiwanym, wypisuje [OK]/[BŁĄD] i zlicza błędy w globalnym $bledy
// (global, bo funkcja nie widzi zmiennych skryptu)
function sprawdz(string $opis, bool $wynik, bool $oczekiwany): void
{
    global $bledy;
    $ok = $wynik === $oczekiwany;
    $bledy += $ok ? 0 : 1;
    echo ($ok ? '[OK]   ' : '[BŁĄD] ') . $opis . PHP_EOL;
}

// przykład z wytycznych: istniejąca wizyta 10:00-11:00. ...$istniejaca rozpakowuje parę
// [od, do] na dwa ostatnie argumenty nakladajaSie()
$istniejaca = [naMinuty('10:00'), naMinuty('11:00')];

// kolizje: zachodzenie z lewej, ten sam termin, w środku, zachodzenie z prawej, obejmowanie całej
foreach (['09:30-10:30', '10:00-11:00', '10:15-10:45', '10:30-11:30', '09:30-11:30'] as $termin) {
    [$od, $do] = explode('-', $termin);
    sprawdz("$termin koliduje z 10:00-11:00", nakladajaSie(naMinuty($od), naMinuty($do), ...$istniejaca), true);
}

// bez kolizji: dwa styki (koniec = początek) i dwa terminy całkiem obok
foreach (['09:00-10:00', '11:00-12:00', '08:00-09:00', '11:30-12:00'] as $termin) {
    [$od, $do] = explode('-', $termin);
    sprawdz("$termin NIE koliduje z 10:00-11:00", nakladajaSie(naMinuty($od), naMinuty($do), ...$istniejaca), false);
}

// godziny pracy 8-16 z przerwą 12:00-12:30 (480-960 minus 720-750)
$wynik = odejmijPrzedzialy([[naMinuty('08:00'), naMinuty('16:00')]], [[naMinuty('12:00'), naMinuty('12:30')]]);
sprawdz('przerwa dzieli dzień na 08:00-12:00 i 12:30-16:00', $wynik === [[480, 720], [750, 960]], true);

$wynik = odejmijPrzedzialy([[naMinuty('08:00'), naMinuty('16:00')]], [[0, 24 * 60]]);
sprawdz('urlop na cały dzień usuwa wszystkie godziny', $wynik === [], true);

$wynik = odejmijPrzedzialy([[naMinuty('08:00'), naMinuty('16:00')]], [[naMinuty('07:00'), naMinuty('09:00')]]);
sprawdz('nieobecność rano obcina początek do 09:00', $wynik === [[540, 960]], true);

sprawdz('naGodzine(570) = 09:30', naGodzine(570) === '09:30', true);

echo PHP_EOL . ($bledy === 0 ? 'Wszystkie testy przeszły.' : "Nieudane testy: $bledy") . PHP_EOL;
exit($bledy === 0 ? 0 : 1);
