<?php

declare(strict_types=1);

namespace Reklamova\Cms\Support;

use PDO;

final class Slug
{
    /**
     * Dwie treści mogą mieć ten sam tytuł, ale nie ten sam adres. Zajęty adres
     * dostaje kolejny numer, żeby zapis się udał i wpisany tekst nie przepadł.
     *
     * @param null|callable(string):string $path zamienia koniec adresu na wartość unikalnej kolumny
     */
    public static function free(PDO $pdo, string $table, string $slug, ?int $id = null, string $column = 'slug', ?callable $path = null): string
    {
        $statement = $pdo->prepare("SELECT id FROM {$table} WHERE {$column} = ? AND id <> ? LIMIT 1");
        $candidate = $slug;
        for ($number = 2; ; $number++) {
            $statement->execute([$path ? $path($candidate) : $candidate, (int) $id]);
            if ($statement->fetchColumn() === false) {
                return $candidate;
            }
            $candidate = $slug . '-' . $number;
        }
    }
}
