<?php

namespace Modules\ClientMasterlist\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Enrollment extends Model
{
    use SoftDeletes;

    protected $table = 'cm_enrollment';

    protected $fillable = [
        'company_id',
        'insurance_provider_id',
        'title',
        'note',
        'with_address',
        'with_skip_hierarchy',
        'account_code',
        'plan_code',
        'export_compare_configuration',
        'premium',
        'premium_computation',
        'premium_variable',
        'with_monthly',
        'age_restriction',
        'hierarchy_options',
        'premium_restriction',
        'principal_mbl',
        'principal_room_and_board',
        'dependent_mbl',
        'dependent_room_and_board',
        'export_type',
        'with_optout',
        'with_lowercase_output',
        'employee_id_case',
        'with_awaiting_deletion_approval',
        'status',
        'deleted_by',
    ];

    protected $casts = [
        'with_lowercase_output' => 'boolean',
        'with_awaiting_deletion_approval' => 'boolean',
    ];

    /**
     * Get the insurance provider for this enrollment
     */
    public function insuranceProvider()
    {
        return $this->belongsTo(InsuranceProvider::class, 'insurance_provider_id');
    }

    public function company()
    {
        return $this->belongsTo(\App\Models\Company::class, 'company_id');
    }

    public function planCheckers()
    {
        return $this->hasMany(EnrollmentPlanChecker::class, 'enrollment_id')->orderBy('name');
    }
}
