# Ekran zdjęć i miniatury (CMS 0.13.0)

Realizacje, galeria i portfolio mają jeden wspólny ekran: siatka miniatur, edycja po kliknięciu, przełącznik „Na stronie”, przeciąganie kolejności i wgrywanie wielu zdjęć. Moduł podaje tylko dane i zapis.

```php
$html = (new PhotoGallery($container, $pdo, $view, $user, [
    'entity' => 'sunpoc.realization',            // nazwa w dzienniku zmian
    'items' => fn (): array => [...],             // wymagane, w kolejności na stronie
    'visible' => fn (int $id, bool $visible) => ...,
    'order' => fn (array $ids) => ...,            // wszystkie numery w nowej kolejności
    'delete' => fn (int $id) => ...,
    'add' => fn (string $path, string $title): int => ..., // zwraca numer nowej pozycji
    'photo' => fn (int $id, string $path) => ...,
    'save' => fn (int $id, array $data) => ...,   // title, text
]))->handle();
if ($html !== null) { $view->render('Realizacje', $html, $user); }
```

- Pozycja: `id`, `title`, `text`, `image`, `visible`, opcjonalnie `url` (adres na stronie) i `edit_url` (własny formularz zamiast okna).
- Adres ekranu musi przyjmować GET i POST. `handle()` samo sprawdza CSRF i odpowiada w JSON; wtedy zwraca `null`.
- Bez `add` można podać `add_url` i `add_label` (przycisk prowadzi do formularza).
- Brak klucza `order`, `delete` lub `photo` ukrywa daną możliwość. `visible` jest wymagane.
- Błąd dla klienta: `InvalidArgumentException` z polskim tekstem.
- Wgrane zdjęcie trafia też do biblioteki. Przeglądarka zmniejsza je do 2400 px przed wysłaniem.

## Miniatury

`Thumbnail::url($path)` daje adres małej wersji (480 px, drugi parametr 1200) zdjęcia z `/uploads` lub `/assets`. Plik powstaje przy pierwszym wyświetleniu w `app/storage/thumbs` i można go zawsze usunąć. Gdy serwer nie umie zmniejszyć zdjęcia, pokazuje się oryginał. Miniatur używają też listy, biblioteka i okno wyboru zdjęcia.
