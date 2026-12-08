<?php

namespace Modules\ClientMasterlist\App\Services\Enrollments;

use Illuminate\Validation\ValidationException;
use Modules\ClientMasterlist\App\Models\Enrollment;
use Modules\ClientMasterlist\App\Models\Notification;

class EnrollmentPlanCheckerService
{
    public function sync(Enrollment $enrollment, array $names, ?array $expectedNames = null): void
    {
        $existing = $enrollment->planCheckers()->get()->keyBy('name');
        if ($expectedNames !== null) {
            $currentNames = $existing->keys()->sort()->values()->all();
            sort($expectedNames);
            if ($currentNames !== $expectedNames) {
                throw ValidationException::withMessages([
                    'plan_checkers' => 'Plan checkers changed elsewhere. Refresh the page before trying again.',
                ]);
            }
        }
        $removed = $existing->keys()->diff($names);

        if ($removed->isNotEmpty()) {
            $used = Notification::withTrashed()
                ->where('enrollment_id', $enrollment->id)
                ->whereNotNull('plan_check')
                ->pluck('plan_check')
                ->map(fn ($name) => strtoupper(trim($name)))
                ->intersect($removed);

            if ($used->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'plan_checkers' => 'Cannot remove plan checkers used by notifications: ' . $used->unique()->implode(', ') . '.',
                ]);
            }

            $enrollment->planCheckers()->whereIn('name', $removed->all())->delete();
        }

        foreach ($names as $name) {
            if (!$existing->has($name)) {
                $enrollment->planCheckers()->create(['name' => $name]);
            }
        }
    }
}
