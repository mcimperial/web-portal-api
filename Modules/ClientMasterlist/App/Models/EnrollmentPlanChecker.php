<?php

namespace Modules\ClientMasterlist\App\Models;

use Illuminate\Database\Eloquent\Model;

class EnrollmentPlanChecker extends Model
{
    protected $table = 'cm_enrollment_plan_checkers';

    protected $fillable = ['name', 'dependent_notice'];

    protected $casts = ['dependent_notice' => 'array'];
}
