<?php

namespace Modules\ClientMasterlist\App\Support;

final class EmployeeIdCase
{
    public static function format(?string $value, string $case): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($case) {
            'UPPERCASE' => mb_strtoupper($value, 'UTF-8'),
            'LOWERCASE' => mb_strtolower($value, 'UTF-8'),
            'ORIGINAL' => $value,
            default => throw new \InvalidArgumentException("Invalid employee ID case: {$case}"),
        };
    }
}
