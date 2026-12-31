# Panel w CMS 0.10.0

## Zasada

Panel projektujemy dla osoby, która wchodzi pierwszy raz i chce poprawić jeden tekst. Każdy ekran ma mówić, co się na nim zmienia i gdzie to widać.

## Co się zmieniło

- Start pyta „Co chcesz zmienić?”. Wyszukiwarka przyjmuje tekst ze strony, nazwę produktu albo adres i otwiera właściwy formularz na właściwym polu.
- Menu pokazuje treści strony. Ustawienia i ekrany Reklamova są zwinięte.
- Listy: kliknięcie wiersza otwiera edycję, rzadsze działania są pod przyciskiem „…”. Klient nie widzi numerów ID.
- Edycja strony i produktu: treść po lewej, widoczność po prawej, Google i ustawienia techniczne zwinięte na dole. Nazwy pól formularzy i format zapisu są bez zmian.
- Pytania, kafelki i parametry produktu mają osobne pola zamiast wpisywania znaku `|`.
- Powtórzony tytuł nie blokuje zapisu: nowy adres dostaje numer (`-2`). Wcześniej pojawiał się błąd bazy, a wpisany tekst przepadał.

## Pliki

- `admin.css`: cały wygląd panelu. Zastępuje wcześniejsze warstwy poprawek.
- `admin.js`: menu na telefonie, listy, wyszukiwarka. Działa na zwykłych tabelach, więc ekrany modułów klientów dostają nowy wygląd bez zmian w ich kodzie.
- `editor.css`, `editor.js`: formularze treści, zdjęcia, edytor tekstu.
- `fonts/`: Onest (licencja OFL) z własnego serwera, bez Google Fonts.

## Dla modułów klienta

- Tabela w `.content` staje się listą, jeśli ostatnia kolumna ma link „Edytuj”. Pozostałe linki i formularze z jednym przyciskiem trafiają do menu „…”.
- Nagłówek powtarzający tytuł ekranu jest ukrywany, a przycisk z `.system-hero` lub `.page-editor__head` przechodzi obok tytułu.
- Pole z danymi `nazwa | wartość` dostaje osobne pola po dodaniu `data-pairs="Podpis 1|Podpis 2"`.
- Klucz `editor.search` pozwala dołączyć własne treści do wyszukiwarki: `fn(string $query, callable $add)`, gdzie `$add($edit, $title, $group, $status, $snippet)`. Bez niego wyszukiwarka zna z modułu tylko tytuły i adresy z `editor.pages`.
- Jeśli menu strony trzyma moduł (`editor.menu_paths`), przełącznik „W menu” na liście Podstrony działa dopiero z kluczem `editor.menu_toggle`: `fn(string $url, string $title, bool $visible, array $user): void`. Komunikat dla klienta zwraca się przez `InvalidArgumentException`. `editor.menu_switchable`: `fn(string $url): bool` ukrywa przełącznik tam, gdzie moduł nie może zmienić menu. Bez `menu_toggle` lista pokazuje sam tekst. Moduł, który nie używa `show_in_menu` z `cms_pages`, musi podać `menu_paths`, inaczej przełącznik nie zmieni strony.

## Aktualizacja

Brak migracji bazy. Przed wdrożeniem sprawdź na kopii ekrany modułów własnych klienta. Testy: `php tests/editor-contract.php`, `php tests/editor-access.php`, `php tests/editor-search.php`, `node --check` dla obu plików JS.
