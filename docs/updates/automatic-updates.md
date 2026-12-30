# Automatyczne aktualizacje

Jedno wydanie trafia na wszystkie strony samo, tak jak w WordPressie. Działa od CMS 0.10.0. Starsze instalacje trzeba raz zaktualizować przyciskiem w panelu.

## Jak wydać wersję

1. Paczka `--channel=rc` bez `--auto-update` trafia na strony testowe (licencje z kanałem `rc`).
2. Po zaliczonym teście zbuduj paczkę stable z `--auto-update` i dodaj ją przez `tools/update-package-index.php`. Od tej chwili liczy się `published_at`.
3. Strony instalują ją same, każda o innej porze w ciągu doby (`rollout_hours` we wpisie paczki, domyślnie 24).

Bez `--auto-update` nową wersję widać w panelu, ale każdą stronę trzeba kliknąć osobno. Jedną stronę wyłącza z automatu `"auto_update": false` w jej licencji.

## Co uruchamia sprawdzenie

Raz na 6 godzin zwykła wizyta na stronie, już po wysłaniu odpowiedzi gościowi (PHP-FPM lub LiteSpeed). Na innych serwerach potrzebny jest cron z `cron.php`.

## Zabezpieczenia

- Przed zmianą CMS otwiera stronę główną, logowanie i do 4 podstron. Jeśli nie może ich otworzyć, automat nie rusza strony.
- Kopia rdzenia i bazy, potem krótka przerwa techniczna (HTTP 503, wygasa po 15 minutach).
- Po zmianie CMS otwiera te same adresy. Inny kod HTTP, błąd PHP albo ucięta strona oznacza wycofanie.
- Wycofanie przywraca pliki, usuwa dodane i przywraca bazę tylko wtedy, gdy ruszyły migracje.
- Przerwany proces wycofuje najbliższa wizyta albo cron po 15 minutach.
- Nieudane wydanie nie jest ponawiane na tej stronie, a serwer zatrzymuje automat na pozostałych. Po poprawce wydaj nowy numer wersji.

Kontrola nie sprawdza wyglądu, wysyłki formularzy ani płatności. To trzeba obejrzeć na stronie testowej.

## Wdrożenie serwera

`update-server/public/index.php` musi trafić na updates.reklamova.pl przed pierwszym wydaniem z `--auto-update`.
