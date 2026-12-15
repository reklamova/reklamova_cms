# Edycja treści w CMS 0.9.0

## Obsługa panelu

- W Podstronach znajdź adres i otwórz właściwy edytor. Wpisy z modułów prowadzą do jednego formularza. Widoczność zależy od aktywnych modułów i roli.
- Nowe strony można składać z sekcji. Podgląd nie zapisuje szkicu. Sekcja tekstowa obsługuje formatowanie, linki, listy i obrazy.
- W Bibliotece zdjęć i plików zmienisz nazwę wyświetlaną oraz opis alternatywny. Archiwizacja ukrywa plik na liście i zachowuje jego adres.
- Poprzednie wersje pozycji firmowych można otworzyć w formularzu i ponownie zapisać. Panel przechowuje dziesięć poprzednich stanów dla każdej pozycji. Usunięcie rekordu jest osobną czynnością.
- Przycisk pomocy pod menu otwiera krótką instrukcję. Po zalogowaniu na obsługiwanych stronach publicznych pojawiają się skróty do panelu.

## Rozszerzenia

Moduł może udostępnić klucz `editor` obok `nav`, `routes` i `route_permissions`. Wpisy `navigation` i `pages` muszą prowadzić do zarejestrowanych tras z uprawnieniami. Funkcja `pages($add)` wywołuje `$add($url, $title, $edit, $group, $status, $inMenu)`. Dla własnego motywu można dodać adresy `home` i `contact`, listę `unused` oraz funkcję `reserved($url)`.

Moduł rozszerzający formularze firmowe może dostarczyć `business_fields`, `business_preview`, `business_snapshot` i `business_save`. Zapis dodatkowych pól korzysta z transakcji formularza. Podgląd nie może zapisywać danych. Funkcje `lead_detail` i `media_usage` pozwalają dołączyć szczegóły zgłoszeń i informacje o wykorzystaniu pliku. Zasoby prywatne pozostają poza biblioteką publiczną.

## Aktualizacja

Wymagane są PHP 8.3 z DOM, Fileinfo i mbstring oraz istniejący schemat 0.8.0. Brak nowych migracji SQL. Przed aktualizacją sprawdź podpis, sumy plików oraz zgodność instalacji. Wykonaj kopię plików i bazy. Nie zastępuj modyfikacji innych gałęzi ani modułów i motywów klienta. Sprawdź logowanie obu ról, publiczne adresy i funkcje biznesowe na kopii. W razie błędu odtwórz poprzednie pliki.

Testy lokalne obejmują `php tests/editor-contract.php`, `node --check public/assets/core/editor.js` i sprawdzenie składni PHP. Testy integracyjne konkretnego motywu pozostają w jego repozytorium.
