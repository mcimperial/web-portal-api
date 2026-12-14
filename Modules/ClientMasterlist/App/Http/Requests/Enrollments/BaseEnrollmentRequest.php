<?php

namespace Modules\ClientMasterlist\App\Http\Requests\Enrollments;

use Illuminate\Foundation\Http\FormRequest;

abstract class BaseEnrollmentRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['plan_checkers', 'expected_plan_checkers'] as $field) {
            $names = $this->input($field);
            if (is_array($names)) {
                $this->merge([$field => array_map(
                    fn ($name) => is_string($name) ? strtoupper(trim($name)) : $name,
                    $names
                )]);
            }
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => 'nullable|integer|exists:company,id',
            'insurance_provider_id' => 'nullable|integer|exists:cm_insurance_provider,id',
            'title' => 'nullable|string',
            'note' => 'nullable|string',
            'account_code' => 'nullable|string',
            'plan_code' => 'nullable|string',
            'export_compare_configuration' => 'nullable|string',
            'premium' => 'nullable|numeric',
            'premium_computation' => 'nullable|string',
            'premium_variable' => 'nullable|string',
            'with_monthly' => 'nullable|boolean',
            'age_restriction' => 'nullable|string',
            'hierarchy_options' => 'nullable|string',
            'premium_restriction' => 'nullable|string',
            'principal_mbl' => 'nullable|numeric',
            'principal_room_and_board' => 'nullable|string',
            'dependent_mbl' => 'nullable|numeric',
            'dependent_room_and_board' => 'nullable|string',
            'with_address' => 'nullable|boolean',
            'with_skip_hierarchy' => 'nullable|boolean',
            'export_type' => 'nullable|string',
            'with_optout' => 'nullable|boolean',
            'with_lowercase_output' => 'nullable|boolean',
            'employee_id_case' => 'sometimes|required|string|in:ORIGINAL,UPPERCASE,LOWERCASE',
            'with_awaiting_deletion_approval' => 'nullable|boolean',
            'plan_checkers' => 'sometimes|array',
            'plan_checkers.*' => 'required|string|max:255|distinct|not_in:NONE,BLANK,NULL',
            'expected_plan_checkers' => 'sometimes|array',
            'expected_plan_checkers.*' => 'required|string|max:255|distinct|not_in:NONE,BLANK,NULL',
            'plan_checker_notice' => 'sometimes|array:checker_id,name,snapshot_url,initial_enabled,initial_message,third_enabled,third_message,submit_enabled,submit_message|min:1',
            'plan_checker_notice.checker_id' => 'required_with:plan_checker_notice|integer',
            'plan_checker_notice.name' => 'required_with:plan_checker_notice|string|max:255',
            'plan_checker_notice.snapshot_url' => 'nullable|string|max:2048|url|starts_with:https://',
            'plan_checker_notice.initial_enabled' => 'required_with:plan_checker_notice|boolean',
            'plan_checker_notice.initial_message' => 'nullable|string|max:4000',
            'plan_checker_notice.third_enabled' => 'required_with:plan_checker_notice|boolean',
            'plan_checker_notice.third_message' => 'nullable|string|max:4000',
            'plan_checker_notice.submit_enabled' => 'required_with:plan_checker_notice|boolean',
            'plan_checker_notice.submit_message' => 'nullable|string|max:4000',
            'expected_plan_checker_notice' => 'present_with:plan_checker_notice|nullable|array:snapshot_url,initial_enabled,initial_message,third_enabled,third_message,submit_enabled,submit_message',
            'status' => 'nullable|string',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $notice = $this->input('plan_checker_notice');
            if (!is_array($notice)) {
                return;
            }
            $enabled = false;
            foreach (['initial', 'third', 'submit'] as $stage) {
                if (filter_var($notice[$stage . '_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $enabled = true;
                    if (!is_string($notice[$stage . '_message'] ?? null) || trim($notice[$stage . '_message']) === '') {
                        $validator->errors()->add("plan_checker_notice.{$stage}_message", 'A message is required when the notice is enabled.');
                    }
                }
            }
            if ($enabled && (!is_string($notice['snapshot_url'] ?? null) || trim($notice['snapshot_url']) === '')) {
                $validator->errors()->add('plan_checker_notice.snapshot_url', 'An HTTPS Employee Snapshot URL is required when a notice is enabled.');
            }
        });
    }
}
