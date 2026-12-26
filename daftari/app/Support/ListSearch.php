<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Server-side text search for list pages. Every whitespace-separated word
 * of the term must match at least one of the given columns (or related
 * columns), so a pasted full name/description and a few words typed in any
 * order both work; LIKE wildcards in the term are escaped so "50%" or
 * "a_b" are searched literally.
 */
class ListSearch
{
    /**
     * @param  Builder  $query
     * @param  array<int, string>  $columns  columns on the model's own table
     * @param  array<string, array<int, string>>  $relations  relation => columns
     */
    public static function apply($query, ?string $term, array $columns, array $relations = [])
    {
        $term = trim(preg_replace('/\s+/u', ' ', (string) $term));

        if ($term === '') {
            return $query;
        }

        foreach (explode(' ', $term) as $word) {
            $like = self::likePattern($word);

            $query->where(function ($q) use ($like, $columns, $relations) {
                foreach ($columns as $column) {
                    self::orLike($q, $column, $like);
                }
                foreach ($relations as $relation => $relationColumns) {
                    $q->orWhereHas($relation, function ($rq) use ($like, $relationColumns) {
                        $rq->where(function ($inner) use ($like, $relationColumns) {
                            foreach ($relationColumns as $column) {
                                self::orLike($inner, $column, $like);
                            }
                        });
                    });
                }
            });
        }

        return $query;
    }

    /** %word% with LIKE wildcards escaped using "!" (portable: MySQL and SQLite). */
    public static function likePattern(string $word): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';
    }

    /** OR <column> LIKE <pattern> ESCAPE '!' on any Eloquent/query builder. */
    public static function orLike($builder, string $column, string $pattern): void
    {
        $base = method_exists($builder, 'getQuery') ? $builder->getQuery() : $builder;
        $builder->orWhereRaw($base->getGrammar()->wrap($column)." like ? escape '!'", [$pattern]);
    }
}
