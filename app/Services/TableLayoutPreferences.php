<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\User;

/**
 * One admin's own layout of an admin table: which columns show, in what
 * order, and how many rows a page holds. Saved per user, so one admin's
 * layout never changes another's. Each table extends this and defines its
 * columns.
 */
abstract class TableLayoutPreferences
{
    /**
     * Every column the table can show. `sort` is what a header click sorts
     * by; null means the column can't be sorted.
     *
     * @var array<string, array{label: string, sort: string|null}>
     */
    public const COLUMNS = [];

    /** The column that links each row to its record, so it always shows. */
    public const REQUIRED_COLUMN = '';

    /**
     * @var array<int, string>
     */
    public const DEFAULT_COLUMNS = [];

    /**
     * @var array<int, int>
     */
    public const PAGE_SIZES = [20, 50, 100];

    public const DEFAULT_PAGE_SIZE = 20;

    /** The setting key prefix; the user's ID is appended. */
    protected const KEY = '';

    public function __construct(private User $user) {}

    /**
     * The visible columns, in the admin's order.
     *
     * @return array<int, string>
     */
    public function columns(): array
    {
        return $this->stored()['columns'] ?? static::DEFAULT_COLUMNS;
    }

    public function pageSize(): int
    {
        return $this->stored()['per_page'] ?? static::DEFAULT_PAGE_SIZE;
    }

    /**
     * Every column, the visible ones first in their saved order, then the
     * hidden ones — the order the Customize panel lists them in.
     *
     * @return array<int, string>
     */
    public function orderedAllColumns(): array
    {
        return array_values(array_unique([...$this->columns(), ...array_keys(static::COLUMNS)]));
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function save(array $columns, int $pageSize): void
    {
        AppSetting::set($this->key(), json_encode([
            'columns' => static::clean($columns),
            'per_page' => in_array($pageSize, static::PAGE_SIZES, true) ? $pageSize : static::DEFAULT_PAGE_SIZE,
        ]));
    }

    public function reset(): void
    {
        AppSetting::set($this->key(), null);
    }

    /**
     * Drops unknown and repeated columns and puts the required column back
     * if it was left out.
     *
     * @param  array<int, string>  $columns
     * @return array<int, string>
     */
    protected static function clean(array $columns): array
    {
        $columns = array_values(array_unique(array_filter(
            $columns,
            fn ($column) => is_string($column) && array_key_exists($column, static::COLUMNS),
        )));

        if (! in_array(static::REQUIRED_COLUMN, $columns, true)) {
            array_unshift($columns, static::REQUIRED_COLUMN);
        }

        return $columns;
    }

    /**
     * @return array{columns?: array<int, string>, per_page?: int}
     */
    private function stored(): array
    {
        $saved = AppSetting::get($this->key());
        $decoded = is_string($saved) ? json_decode($saved, true) : null;

        if (! is_array($decoded)) {
            return [];
        }

        $stored = [];

        if (is_array($decoded['columns'] ?? null)) {
            $stored['columns'] = static::clean($decoded['columns']);
        }

        if (in_array($decoded['per_page'] ?? null, static::PAGE_SIZES, true)) {
            $stored['per_page'] = $decoded['per_page'];
        }

        return $stored;
    }

    private function key(): string
    {
        return static::KEY.".{$this->user->id}";
    }
}
