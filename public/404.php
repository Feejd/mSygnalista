<?php
// Strona dla nieistniejących adresów (ErrorDocument w konfiguracji Apache).
require_once __DIR__ . '/../includes/init.php';

bladStrony(404, 'Nie ma takiej strony. Sprawdź adres albo wróć na stronę główną.');
