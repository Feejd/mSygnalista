<?php
// zwraca tablicę z config/config.php; plik jest wczytywany tylko raz na żądanie.
// zmienna static przeżywa między wywołaniami funkcji, a ??= przypisuje wynik require
// tylko wtedy, gdy $config jest jeszcze null (przy kolejnych wywołaniach zwraca to, co ma)
function konfiguracja(): array
{
    static $config = null;
    return $config ??= require __DIR__ . '/../config/config.php';
}

// jedno połączenie PDO na całe żądanie - static trzyma obiekt, więc każde db() zwraca ten sam,
// zamiast łączyć się z MySQL od nowa przy każdym zapytaniu (to by też psuło transakcje,
// bo beginTransaction() i commit() muszą iść przez to samo połączenie)
function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $config = konfiguracja();

        // charset=utf8mb4 w DSN - pełny UTF-8 (polskie znaki, też 4-bajtowe), ustawiany już przy połączeniu
        $pdo = new PDO(
            'mysql:host=' . $config['host'] . ';port=' . $config['port']
                . ';dbname=' . $config['database'] . ';charset=utf8mb4',
            $config['username'],
            $config['password'],
            [
                // błąd SQL rzuca PDOException zamiast cicho zwracać false - nie da się go przeoczyć
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // fetch() daje tablicę asocjacyjną ['kolumna' => wartość], bez dublowania pod indeksami liczbowymi
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // prawdziwe prepared statements po stronie MySQL: zapytanie i dane idą osobno,
                // więc dane nigdy nie są doklejane do SQL (PDO nie "udaje" przygotowania sklejaniem tekstu)
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        // baza liczy NOW() i CURDATE() w tej samej strefie co PHP (z uwzględnieniem czasu letniego).
        // date('P') daje przesunięcie typu +01:00 / +02:00, więc doklejenie go do SQL jest bezpieczne
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    }

    return $pdo;
}
