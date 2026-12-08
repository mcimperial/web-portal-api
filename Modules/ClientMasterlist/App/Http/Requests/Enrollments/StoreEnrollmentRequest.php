<?php

namespace Modules\ClientMasterlist\App\Http\Requests\Enrollments;

class StoreEnrollmentRequest extends BaseEnrollmentRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'plan_checker_notice' => 'prohibited',
            'expected_plan_checker_notice' => 'prohibited',
        ]);
    }
}
