<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait OrdersBySearchMatch
{
    // Best match first: the name starts with the text, then a word in the name does,
    // then the text is inside a word, then rows matched on another column.
    public function scopeOrderBySearchMatch(Builder $query, ?string $search, string $column = 'name'): Builder
    {
        if ($search === null || $search === '') {
            return $query;
        }

        $column = $query->getModel()->qualifyColumn($column);

        return $query->orderByRaw(
            "CASE WHEN {$column} LIKE ? THEN 0 WHEN {$column} LIKE ? THEN 1 WHEN {$column} LIKE ? THEN 2 ELSE 3 END",
            ["{$search}%", "% {$search}%", "%{$search}%"],
        );
    }
}
