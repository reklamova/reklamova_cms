<?php
declare(strict_types=1);
namespace Reklamova\Cms\Admin;

use PDO;
use Reklamova\Cms\Auth\Csrf;
use Reklamova\Cms\Logging\ActivityLogger;

/**
 * Wspólny ekran zdjęć z opisami: realizacje, galeria, portfolio.
 * Moduł podaje dane i zapis, rdzeń daje wygląd, przeciąganie, wgrywanie i komunikaty. Opis: docs/gallery-0.13.0.md
 */
final class PhotoGallery
{
    /** @param array<string, mixed> $options */
    public function __construct(private array $container, private PDO $pdo, private AdminView $view, private array $user, private array $options)
    {
    }

    private static function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function requested(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && is_string($_POST['gallery_action'] ?? null);
    }

    /** Obsługuje zapis (JSON) albo zwraca HTML ekranu. */
    public function handle(): ?string
    {
        if (!self::requested()) {
            return $this->html();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        try {
            if (!is_string($_POST['_csrf'] ?? null) || !Csrf::verify($_POST['_csrf'])) {
                http_response_code(419);
                $result = ['error' => 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.'];
            } else {
                $result = $this->change((string) $_POST['gallery_action']);
            }
        } catch (\InvalidArgumentException $error) {
            http_response_code(422);
            $result = ['error' => $error->getMessage()];
        } catch (\Throwable $error) {
            error_log('Galeria: ' . $error->getMessage());
            http_response_code(500);
            $result = ['error' => 'Nie udało się zapisać. Spróbuj ponownie.'];
        }
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return null;
    }

    private function change(string $action): array
    {
        $call = $this->options[$action] ?? null;
        if (!in_array($action, ['add', 'photo', 'save', 'visible', 'delete', 'order'], true) || !is_callable($call)) {
            throw new \InvalidArgumentException('Tej zmiany nie można tu zapisać.');
        }
        if ($action === 'order') {
            $ids = array_map('intval', array_filter((array) ($_POST['ids'] ?? []), 'is_scalar'));
            $known = array_map(static fn (array $item): int => (int) $item['id'], $this->items());
            $sorted = $ids;
            sort($sorted);
            sort($known);
            if ($sorted !== $known) {
                throw new \InvalidArgumentException('Lista zmieniła się w innym oknie. Odśwież stronę.');
            }
            $call($ids);
            $this->log($action, null);
            return ['message' => 'Zapisano kolejność.'];
        }
        $title = $this->text('title', 190);
        if ($action === 'add') {
            $id = (int) $call($this->upload(), $title);
            $this->log($action, $id);
            return ['message' => 'Dodano zdjęcie.', 'html' => $this->card($this->item($id))];
        }
        $id = (int) ($_POST['id'] ?? 0);
        $this->item($id);
        if ($action === 'delete') {
            $call($id);
            $this->log($action, $id);
            return ['message' => 'Usunięto.'];
        }
        match ($action) {
            'photo' => $call($id, $this->upload()),
            'save' => $call($id, ['title' => $title, 'text' => $this->text('text', 2000)]),
            'visible' => $call($id, ($_POST['visible'] ?? '') === '1'),
        };
        $this->log($action, $id);
        $item = $this->item($id);
        return ['message' => match ($action) {
            'photo' => 'Zmieniono zdjęcie.',
            'save' => 'Zapisano.',
            'visible' => !empty($item['visible']) ? 'Zapisano. Widać na stronie.' : 'Zapisano. Ukryto na stronie.',
        }, 'html' => $this->card($item)];
    }

    private function text(string $key, int $max): string
    {
        $value = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException('Tekst jest za długi. Limit to ' . $max . ' znaków.');
        }
        return $value;
    }

    private function upload(): string
    {
        $library = new MediaLibrary($this->pdo, $this->container['public_path'], $this->view, $this->activity(), MediaLibrary::limit($this->container));
        return $library->addImage($_FILES['photo'] ?? [], $this->user)['path'];
    }

    private function activity(): ActivityLogger
    {
        return new ActivityLogger($this->pdo, (string) ($this->container['root_path'] ?? 'reklamova'));
    }

    private function log(string $action, ?int $id): void
    {
        $this->activity()->log($this->user, 'gallery.' . $action, (string) ($this->options['entity'] ?? 'gallery'), $id);
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        return array_values(($this->options['items'])());
    }

    private function item(int $id): array
    {
        foreach ($this->items() as $item) {
            if ((int) $item['id'] === $id) {
                return $item;
            }
        }
        throw new \InvalidArgumentException('To zdjęcie już nie istnieje. Odśwież stronę.');
    }

    private function card(array $item): string
    {
        $title = trim((string) ($item['title'] ?? ''));
        $text = trim((string) ($item['text'] ?? ''));
        $image = (string) ($item['image'] ?? '');
        $edit = (string) ($item['edit_url'] ?? '');
        $live = (string) ($item['url'] ?? '');
        $visible = !empty($item['visible']);
        $name = self::h($title !== '' ? $title : 'Bez tytułu');
        $inner = ($image !== '' ? '<img src="' . self::h(Thumbnail::url($image)) . '" alt="" loading="lazy" decoding="async" draggable="false">' : '<i>Brak zdjęcia</i>');
        $menu = '';
        if ($live !== '' && $visible) {
            $menu .= '<a href="' . self::h($live) . '" target="_blank" rel="noopener">Zobacz na stronie</a>';
        }
        if (isset($this->options['order'])) {
            $menu .= '<button type="button" data-do="first">Przenieś na początek</button><button type="button" data-do="last">Przenieś na koniec</button>';
        }
        if (isset($this->options['delete'])) {
            $menu .= '<button type="button" class="danger" data-do="delete">Usuń</button>';
        }

        return '<li class="shot' . ($visible ? '' : ' is-hidden') . '" data-id="' . (int) $item['id'] . '" data-title="' . self::h($title) . '" data-text="' . self::h($text) . '" data-large="' . self::h(Thumbnail::url($image, 1200)) . '">'
            . '<div class="shot-photo">'
            . ($edit !== '' ? '<a class="shot-open" href="' . self::h($edit) . '" draggable="false" aria-label="Edytuj: ' . $name . '">' : '<button type="button" class="shot-open" data-do="edit" aria-label="Edytuj: ' . $name . '">')
            . $inner . ($edit !== '' ? '</a>' : '</button>')
            . '<span class="shot-off">Ukryte</span>'
            . (isset($this->options['order']) ? '<button type="button" class="shot-grip" aria-label="Zmień kolejność: ' . $name . '. Przeciągnij albo użyj strzałek." title="Przeciągnij, aby zmienić kolejność"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M7 4h.01M13 4h.01M7 10h.01M13 10h.01M7 16h.01M13 16h.01" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg></button>' : '')
            . '</div><div class="shot-text"><b' . ($title === '' ? ' class="is-empty"' : '') . '>' . $name . '</b>'
            . ($text !== '' ? '<p>' . self::h($text) . '</p>' : ($edit === '' ? '<p class="is-empty">Bez opisu</p>' : '')) . '</div>'
            . '<div class="shot-foot"><label class="switch"><input type="checkbox" role="switch" data-do="visible"' . ($visible ? ' checked' : '') . ' aria-label="Widoczne na stronie: ' . $name . '"><em>Na stronie</em></label>'
            . ($menu !== '' ? '<details class="row-menu"><summary aria-label="Więcej: ' . $name . '"><svg viewBox="0 0 20 20" width="20" height="20" aria-hidden="true"><path d="M4 10h.01M10 10h.01M16 10h.01" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg></summary><div>' . $menu . '</div></details>' : '')
            . '</div></li>';
    }

    private function html(): string
    {
        $items = $this->items();
        $add = isset($this->options['add']);
        $addUrl = (string) ($this->options['add_url'] ?? '');
        $version = rawurlencode((string) @filemtime($this->container['public_path'] . '/assets/core/gallery.js'));
        $button = $add
            ? '<label class="button shots-add">Dodaj zdjęcia<input type="file" accept="image/*" multiple data-add></label>'
            : ($addUrl !== '' ? '<a class="button" href="' . self::h($addUrl) . '">' . self::h($this->options['add_label'] ?? 'Dodaj') . '</a>' : '');
        $help = $add ? 'Kliknij zdjęcie, aby zmienić tytuł i opis. Przeciągnij je, aby zmienić kolejność.' : 'Kliknij zdjęcie, aby edytować. Przeciągnij je, aby zmienić kolejność.';
        $cards = '';
        foreach ($items as $item) {
            $cards .= $this->card($item);
        }

        return '<link rel="stylesheet" href="/assets/core/gallery.css?v=' . $version . '">'
            . '<section class="shots" data-gallery data-csrf="' . self::h(Csrf::token()) . '" data-max="' . MediaLibrary::limit($this->container) . '" data-text-label="' . self::h($this->options['text_label'] ?? 'Opis pod zdjęciem') . '"'
            . (isset($this->options['photo']) ? ' data-can-photo' : '') . (isset($this->options['delete']) ? ' data-can-delete' : '') . '>'
            . '<div class="shots-bar"><p><b data-count>' . count($items) . '</b> ' . $help . '</p>' . $button . '</div>'
            . '<div class="shots-progress" role="status" hidden><span></span><i><b></b></i></div>'
            . '<ul class="shots-problems" role="alert" hidden></ul>'
            . '<ul class="shots-grid">' . $cards . '</ul>'
            . '<div class="shots-empty"' . ($items ? ' hidden' : '') . '><b>Nie ma tu jeszcze zdjęć</b><p>' . ($add ? 'Przeciągnij je tutaj z komputera albo kliknij „Dodaj zdjęcia”.' : 'Dodaj pierwszą pozycję przyciskiem u góry.') . '</p></div>'
            . '</section><script src="/assets/core/gallery.js?v=' . $version . '" defer></script>';
    }
}
