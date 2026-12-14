<?php

namespace Modules\ClientMasterlist\App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class FutureEndDate
{
    public static function exclude(EloquentBuilder|QueryBuilder $query, string $table = 'cm_principal'): void
    {
        $today = now()->toDateString();

        foreach (['employment_end_date', 'temp_end_date'] as $field) {
            $column = $table . '.' . $field;
            $query->where(function ($dates) use ($column, $today) {
                $dates->whereNull($column)->orWhereDate($column, '<=', $today);
            });
        }
    }

    public static function select(EloquentBuilder|QueryBuilder $query, string $table = 'cm_principal'): void
    {
        $today = now()->toDateString();
        $query->where(function ($dates) use ($table, $today) {
            $dates->whereDate($table . '.employment_end_date', '>', $today)
                ->orWhereDate($table . '.temp_end_date', '>', $today);
        });
    }
}
