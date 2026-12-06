// pomocnicze rzeczy w formularzach. walidacja i tak jest po stronie PHP - JS tylko ułatwia,
// a strona działa też bez niego.
// DOMContentLoaded: kod rusza dopiero, gdy cały HTML jest wczytany, więc querySelectorAll znajdzie elementy
document.addEventListener('DOMContentLoaded', function () {
    // pokaż / ukryj hasło: przycisk z data-pokaz-haslo="id_pola" przełącza type pola między
    // password i text; aria-pressed mówi czytnikom ekranu, czy hasło jest teraz widoczne
    document.querySelectorAll('[data-pokaz-haslo]').forEach(function (przycisk) {
        var pole = document.getElementById(przycisk.dataset.pokazHaslo);
        if (!pole) return;

        przycisk.addEventListener('click', function () {
            var ukryte = pole.type === 'password';
            pole.type = ukryte ? 'text' : 'password';
            przycisk.setAttribute('aria-pressed', ukryte ? 'true' : 'false');
            przycisk.querySelector('i').className = ukryte ? 'fa-solid fa-eye-slash' : 'fa-solid fa-eye';
        });
    });

    // sprawdzenie czy hasła są takie same jeszcze przed wysłaniem.
    // setCustomValidity z niepustym tekstem oznacza pole jako niepoprawne - przeglądarka sama
    // zablokuje wysłanie formularza i pokaże ten komunikat; pusty napis zdejmuje błąd.
    // nasłuchujemy na obu polach, bo ktoś może poprawić pierwsze hasło już po wpisaniu powtórzenia
    document.querySelectorAll('[data-powtorz]').forEach(function (powtorzenie) {
        var haslo = document.getElementById(powtorzenie.dataset.powtorz);
        if (!haslo) return;

        function sprawdz() {
            powtorzenie.setCustomValidity(
                powtorzenie.value !== '' && powtorzenie.value !== haslo.value ? 'Hasła nie są takie same.' : ''
            );
        }

        haslo.addEventListener('input', sprawdz);
        powtorzenie.addEventListener('input', sprawdz);
    });
});

// potwierdzenie przed usunięciem / wyłączeniem / anulowaniem (formularz z data-potwierdz="...").
// delegacja zdarzeń: jeden nasłuch na całym dokumencie łapie submit każdego formularza, bo zdarzenie
// "bąbelkuje" w górę drzewa - nie trzeba podpinać się pod każdy formularz osobno, a działa też
// dla formularzy dodanych później. preventDefault po "Anuluj" w oknie confirm wstrzymuje wysłanie
document.addEventListener('submit', function (zdarzenie) {
    var tekst = zdarzenie.target.dataset && zdarzenie.target.dataset.potwierdz;
    if (tekst && !window.confirm(tekst)) {
        zdarzenie.preventDefault();
    }
});

// rezerwacja: wolne godziny dla wybranej daty pobierane bez przeładowania (AJAX).
// bez JS (albo w starej przeglądarce bez fetch) formularz działa normalnie przez GET,
// a serwer i tak sprawdza termin przed zapisem, więc JS niczego nie musi pilnować.
document.addEventListener('DOMContentLoaded', function () {
    var formularz = document.querySelector('form[data-terminy]');
    var pojemnik = document.getElementById('godziny');
    if (!formularz || !pojemnik || !window.fetch) return;

    var poleDaty = formularz.querySelector('input[name="data"]');

    // pobiera z serwera listę godzin dla dnia i buduje z niej linki do kroku "godzina".
    // adres endpointu jest w data-terminy (wygenerowany w PHP razem z usługą, inspektorem i json=1)
    function zaladuj(data) {
        var adres = new URL(formularz.dataset.terminy, window.location.href);
        adres.searchParams.set('data', data);
        // innerHTML tylko dla stałego tekstu wpisanego w kod; danych z serwera tak nie wstawiamy
        pojemnik.innerHTML = '<p class="text-sm text-mobiTextMuted">Sprawdzam wolne terminy…</p>';
        // same-origin wysyła ciasteczko sesji, bo endpoint wymaga zalogowania.
        // fetch nie rzuca błędu przy 403/500, dlatego odp.ok sprawdzamy ręcznie i rzucamy sami

        fetch(adres, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (odp) {
                if (!odp.ok) throw new Error('HTTP ' + odp.status);
                return odp.json();
            })
            .then(function (wynik) {
                // linki do godzin to ten sam adres bez json=1, czyli zwykła strona kroku 4
                var link = new URL(adres);
                link.searchParams.delete('json');
                // elementy tworzone przez createElement i textContent: tekst nigdy nie jest
                // interpretowany jako HTML, więc nawet dziwna odpowiedź nie wstrzyknie skryptu (XSS).
                // replaceChildren czyści pojemnik (napis "Sprawdzam...") i wstawia nagłówek.
                // data "2025-03-07" -> split/reverse/join -> "07.03.2025"

                var naglowek = document.createElement('h3');
                naglowek.className = 'text-sm font-semibold mb-2';
                naglowek.textContent = 'Wolne godziny ' + data.split('-').reverse().join('.');
                pojemnik.replaceChildren(naglowek);

                if (!wynik.godziny.length) {
                    var brak = document.createElement('p');
                    brak.className = 'text-sm text-mobiTextMuted';
                    brak.textContent = 'W tym dniu nie ma wolnych terminów. Wybierz inny dzień.';
                    pojemnik.appendChild(brak);
                    return;
                }

                var lista = document.createElement('div');
                lista.className = 'flex flex-wrap gap-2';
                wynik.godziny.forEach(function (godzina) {
                    link.searchParams.set('godzina', godzina);
                    var a = document.createElement('a');
                    a.href = link.toString();
                    a.textContent = godzina;
                    a.className = 'px-4 py-2 rounded-xl border border-gray-200 hover:border-mobiRed hover:text-mobiRed font-semibold text-sm';
                    lista.appendChild(a);
                });
                pojemnik.appendChild(lista);

                // adres w pasku też się zmienia, żeby odświeżenie strony pokazało ten sam dzień.
                // replaceState podmienia bieżący wpis historii bez przeładowania i bez dodawania nowego,
                // więc "wstecz" nie musi przeklikiwać każdego sprawdzanego dnia
                var adresStrony = new URL(window.location.href);
                adresStrony.searchParams.set('data', data);
                adresStrony.searchParams.delete('godzina');
                history.replaceState(null, '', adresStrony);
            })
            // gdy AJAX się nie uda (brak sieci, błąd serwera, zły JSON), wysyłamy formularz zwykłą
            // drogą i serwer wyrenderuje całą stronę. formularz.submit() nie wywołuje zdarzenia
            // submit, więc nie wpadamy z powrotem w nasłuch poniżej i nie ma pętli
            .catch(function () {
                formularz.submit();
            });
    }

    // z wybraną datą przejmujemy wysłanie formularza; bez daty zostaje normalne zachowanie
    // (przeglądarka sama pokaże, że pole required jest puste)
    formularz.addEventListener('submit', function (zdarzenie) {
        if (poleDaty.value) {
            zdarzenie.preventDefault();
            zaladuj(poleDaty.value);
        }
    });
    // godziny ładują się od razu po wybraniu daty, bez klikania "Pokaż godziny"
    poleDaty.addEventListener('change', function () {
        if (poleDaty.value) zaladuj(poleDaty.value);
    });
});

// kopiowanie tokenu zgłoszenia do schowka (znowu delegacja na dokumencie).
// closest szuka przycisku w górę od klikniętego elementu, bo kliknięcie mogło trafić w ikonę w środku.
// navigator.clipboard jest dostępny tylko przez HTTPS albo na localhost, stąd sprawdzenie.
// po skopiowaniu przycisk na 2 s pokazuje "Skopiowano", a potem wraca stary HTML z ikoną
document.addEventListener('click', function (zdarzenie) {
    var przycisk = zdarzenie.target.closest('[data-kopiuj]');
    if (!przycisk) return;

    var tekst = document.getElementById(przycisk.dataset.kopiuj).textContent.trim();
    if (!navigator.clipboard) return;

    navigator.clipboard.writeText(tekst).then(function () {
        var stary = przycisk.innerHTML;
        przycisk.textContent = 'Skopiowano';
        setTimeout(function () { przycisk.innerHTML = stary; }, 2000);
    });
});
