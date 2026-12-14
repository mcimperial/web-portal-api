<?php

namespace Modules\ClientMasterlist\App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\ClientMasterlist\App\Models\BillingRecord;
use Modules\ClientMasterlist\App\Models\Enrollee;
use Modules\ClientMasterlist\App\Models\Enrollment;
use Modules\ClientMasterlist\App\Services\Enrollments\EnrollmentAccessService;
use Modules\ClientMasterlist\App\Support\Exports\EnrolleeExportDefinition;
use Modules\ClientMasterlist\App\Support\EmployeeIdCase;
use Modules\ClientMasterlist\App\Support\FutureEndDate;
use App\Http\Traits\UppercaseInput;
use App\Models\Company;

class ExportEnrolleesController extends Controller
{
    use UppercaseInput;

    private const PAYROLL_COLUMNS = [
        'enrollment_status', 'relation', 'employee_id', 'first_name', 'last_name',
        'middle_name', 'suffix', 'birth_date', 'gender', 'marital_status',
        'email1', 'email2', 'phone1', 'phone2', 'address', 'department',
        'position', 'employment_start_date', 'employment_end_date', 'back_date',
        'notes', 'plan', 'premium', 'principal_mbl', 'principal_room_and_board',
        'dependent_mbl', 'dependent_room_and_board', 'is_renewal', 'is_company_paid',
        'coverage_start_date', 'coverage_end_date', 'certificate_number',
        'certificate_date_issued', 'status',
    ];

    private function requestValue(Request $request, string $key, $default = null)
    {
        if ($request->has($key)) {
            return $request->input($key, $default);
        }

        if ($request->query->has($key)) {
            return $request->query($key, $default);
        }

        return $default;
    }

    private function requestBoolean(Request $request, string $key, bool $default = false): bool
    {
        $value = $this->requestValue($request, $key, $default);

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    private function requestArray(Request $request, string $key, array $default = []): array
    {
        $value = $this->requestValue($request, $key, $default);

        return is_array($value) ? $value : $default;
    }

    // =========================================================================
    // MAIN EXPORT METHODS
    // =========================================================================

    public function exportEnrollees(Request $request)
    {
        $isPayroll = $request->query->has('payroll_month');
        if ($isPayroll) {
            $this->validatePayrollRequest($request);
        }

        return $this->runExport(
            $request,
            $this->requestBoolean($request, 'for_attachment'),
            false,
            $isPayroll,
        );
    }

    public function exportAndUpdateEnrollees(Request $request)
    {
        return $this->runExport($request, true, true);
    }

    private function runExport(Request $request, bool $isForAttachment, bool $updateSubmitted, bool $isPayroll = false): \Symfony\Component\HttpFoundation\Response
    {
        $filters = $this->extractFilters($request, $isPayroll);
        $withDependents = $filters['with_dependents'];
        $includeBillingColumns = $filters['include_billing_columns'];

        $enrollees = $this->buildBaseQuery($filters)->get();
        $exportContext = $this->getExportContext($filters['enrollment_id']);
        $exportType = $exportContext['export_type'];
        $compareRules = $exportContext['compare_rules'];
        $withLowercaseOutput = $exportContext['with_lowercase_output'];

        $billingContext = $includeBillingColumns
            ? $this->buildBillingContext($enrollees, $withDependents, $filters['enrollment_id'])
            : $this->emptyBillingContext();

        $columns = $this->resolveColumns($request, $exportType, $isForAttachment);
        if ($isPayroll) {
            $columns = $this->normalizeColumns($this->requestArray($request, 'columns'));
            $isRenewal = false;
        } else {
            $columns = $this->ensureCompareColumnsIncluded($columns, $compareRules);
            [$columns, $isRenewal] = $this->processColumns($columns, $enrollees, $exportType, $filters['export_enrollment_type'] ?? null);
            $columns = $this->expandUnmappedColumns($columns, $enrollees);
        }
        if ($includeBillingColumns) {
            $columns = $this->appendBillingColumns($columns, $billingContext['columns']);
        }

        // Use DEFAULT labels when use_selected_columns is checked
        $useDefaultLabels = $isPayroll || $this->requestBoolean($request, 'use_selected_columns');
        $headers = $this->generateHeaders($columns, $exportType, $useDefaultLabels, $billingContext['labels']);

        // Use DEFAULT column values when use_selected_columns is checked
        $useDefaultValues = $isPayroll || $this->requestBoolean($request, 'use_selected_columns');
        $billingEmployeeIdColumns = [];
        $rows = $this->generateRows($enrollees, $columns, $withDependents, $exportType, $useDefaultValues, $isRenewal, $compareRules, $billingContext, $billingEmployeeIdColumns);
        $rows = $this->formatRowsForOutput($rows, $columns, $exportContext['employee_id_case'], $withLowercaseOutput, $billingEmployeeIdColumns);
        $csv = $this->generateCsv($headers, $rows);

        // Only mark rows as FOR-APPROVAL when the export actually generated data rows.
        // This prevents the export from mutating enrollment_status when the attachment is empty
        // or when the scheduled filter accidentally matched records that were not exported.
        $hasExportedRows = count($rows) > 0;
        if ($updateSubmitted && $filters['enrollment_status'] === 'SUBMITTED' && $hasExportedRows) {
            $this->updateSubmittedEnrollees($enrollees);
        }

        return $this->createCsvResponse($csv, $filters['enrollment_status'], $enrollees);
    }

    // =========================================================================
    // HELPER METHODS
    // =========================================================================

    private function validatePayrollRequest(Request $request): void
    {
        $request->validate([
            'payroll_month' => ['required', 'date_format:Y-m'],
            'enrollment_id' => ['required', 'integer'],
            'columns' => ['required', 'array', 'min:1'],
            'columns.*' => ['required', 'string', 'distinct', \Illuminate\Validation\Rule::in(self::PAYROLL_COLUMNS)],
            'with_dependents' => ['sometimes', 'boolean'],
            'for_attachment' => ['prohibited'],
        ]);

        $user = $request->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasPermission('self-enrollment.enrollees.export-legacy')), 403);

        $enrollment = Enrollment::with('insuranceProvider')->findOrFail($request->input('enrollment_id'));
        abort_unless(app(EnrollmentAccessService::class)->hasAccess($user, $enrollment), 403);
        abort_unless(in_array(strtoupper(trim($enrollment->insuranceProvider?->title ?? '')), ['MAXICARE', 'PHILCARE'], true), 422, 'Payroll export is only available for Maxicare and Philcare.');
    }

    private function extractFilters(Request $request, bool $isPayroll = false): array
    {
        $withDependents = $this->requestBoolean($request, 'with_dependents', $this->requestBoolean($request, 'include_dependents'));

        if ($isPayroll) {
            return [
                'enrollment_id' => $this->requestValue($request, 'enrollment_id'),
                'enrollment_status' => 'APPROVED',
                'payroll_month' => $this->requestValue($request, 'payroll_month'),
                'with_dependents' => $withDependents,
                'include_billing_columns' => false,
            ];
        }

        $includeBillingColumns = $this->requestBoolean($request, 'include_billing_columns');

        return [
            'use_selected_columns' => $this->requestValue($request, 'use_selected_columns'),
            'enrollment_id' => $this->requestValue($request, 'enrollment_id'),
            'export_enrollment_type' => $this->requestValue($request, 'export_enrollment_type'),
            'enrollment_status' => $this->requestValue($request, 'enrollment_status'),
            'date_from' => $this->requestValue($request, 'date_from'),
            'date_to' => $this->requestValue($request, 'date_to'),
            'use_certification_date' => $this->requestValue($request, 'use_certification_date'),
            'with_dependents' => $withDependents,
            'include_billing_columns' => $includeBillingColumns,
        ];
    }

    private function resolveColumns(Request $request, string $exportType, bool $isForAttachment): array
    {
        // If use_selected_columns is checked, use the user's checked columns (with DEFAULT labels/values)
        if ($this->requestBoolean($request, 'use_selected_columns')) {
            return $this->requestArray($request, 'columns', []);
        }

        $config = $this->getConfig($exportType);

        if ($this->isCustomExportType($exportType) || $isForAttachment) {
            return $config['columns'];
        }

        return $this->requestArray($request, 'columns', []);
    }

    private function getExportContext($enrollmentId): array
    {
        if (empty($enrollmentId)) {
            return [
                'export_type' => 'DEFAULT',
                'compare_rules' => [],
                'with_lowercase_output' => false,
                'employee_id_case' => 'ORIGINAL',
            ];
        }

        $enrollment = Enrollment::find($enrollmentId);

        return [
            'export_type' => $enrollment?->export_type ? strtoupper($enrollment->export_type) : 'DEFAULT',
            'compare_rules' => $this->parseCompareConfiguration($enrollment?->export_compare_configuration),
            'with_lowercase_output' => (bool) ($enrollment?->with_lowercase_output ?? false),
            'employee_id_case' => $enrollment?->employee_id_case ?? 'ORIGINAL',
        ];
    }

    private function formatRowsForOutput(array $rows, array $columns, string $employeeIdCase, bool $lowercase, array $billingEmployeeIdColumns = []): array
    {
        $output = $lowercase ? array_map(fn($row) => $this->applyLowercaseToValue($row), $rows) : $rows;
        foreach ($columns as $index => $column) {
            foreach ($output as $rowIndex => &$row) {
                if (in_array($column, ['employee_id', 'maxicare_employee_id'], true)
                    || $column === ($billingEmployeeIdColumns[$rowIndex] ?? null)) {
                    $row[$index] = EmployeeIdCase::format($rows[$rowIndex][$index], $employeeIdCase);
                }
            }
            unset($row);
        }
        return $output;
    }

    private function applyLowercaseToValue($value)
    {
        if (is_string($value)) {
            return mb_strtolower($value, 'UTF-8');
        }

        if (is_array($value)) {
            return array_map(fn($item) => $this->applyLowercaseToValue($item), $value);
        }

        return $value;
    }

    private function isCustomExportType(string $exportType): bool
    {
        return EnrolleeExportDefinition::isCustom($exportType);
    }

    private function getConfig(string $exportType): array
    {
        return EnrolleeExportDefinition::config($exportType);
    }

    private function buildBaseQuery(array $filters = [])
    {
        $relationships = $this->buildRelationships($filters);
        $query = Enrollee::with($relationships);

        FutureEndDate::exclude($query);
        $this->applyFilters($query, $filters);

        return $query;
    }

    private function buildRelationships(array $filters): array
    {
        $relationships = ['healthInsurance', 'enrollment.insuranceProvider', 'unmappedColumnValues'];

        $selectedEnrollmentStatus = $filters['enrollment_status'] ?? null;
        $withDependents = (bool) ($filters['with_dependents'] ?? false);
        $dependentStatuses = (!$withDependents && $selectedEnrollmentStatus)
            ? [$selectedEnrollmentStatus]
            : null;

        $relationships['dependents'] = fn($query) => $this->applyDependentFilters($query, $filters, $dependentStatuses);

        return $relationships;
    }

    private function applyDependentFilters($query, array $filters, ?array $statuses = null)
    {
        if (isset($filters['payroll_month'])) {
            $this->applyPayrollEligibility($query, $filters['payroll_month']);
        }

        if ($statuses && count($statuses) > 0) {
            $query->whereIn('enrollment_status', $statuses);
        }

        $query->where('status', 'ACTIVE')
              ->with(['healthInsurance', 'attachmentForSkipHierarchy', 'attachmentForRequirement', 'requiredDocuments', 'attachments']);

        $rawUseCertificationDate = $filters['use_certification_date'] ?? null;
        $useCertificationDate = ($rawUseCertificationDate === null)
            ? true
            : filter_var($rawUseCertificationDate, FILTER_VALIDATE_BOOLEAN);

        if ($useCertificationDate && (isset($filters['date_from']) || isset($filters['date_to']))) {
            $query->whereHas('healthInsurance', function ($subQ) use ($filters) {
                $this->applyHealthInsuranceDateFilters($subQ, $filters);
            });
        }

        /* Log::info('Applied dependent filters', [
            'statuses' => $statuses,
            'will_filter_enrollment_status' => $statuses && count($statuses) > 0
        ]); */
    }

    private function applyHealthInsuranceDateFilters($query, array $filters)
    {
        if (isset($filters['date_from'])) {
            $query->where(function ($dateQ) use ($filters) {
                $dateQ->where('coverage_start_date', '<=', $filters['date_from'])
                      ->orWhereNull('coverage_start_date');
            })->where(function ($dateQ) use ($filters) {
                $dateQ->where('certificate_date_issued', '<=', $filters['date_from'])
                      ->orWhereNull('certificate_date_issued');
            });
        }

        if (isset($filters['date_to'])) {
            $query->where(function ($dateQ) use ($filters) {
                $dateQ->where('coverage_end_date', '>=', $filters['date_to'])
                      ->orWhereNull('coverage_end_date');
            });
        }
    }

    private function applyFilters($query, array $filters)
    {
        if (!empty($filters['enrollment_id'])) {
            $query->where('enrollment_id', $filters['enrollment_id']);
        }

        if (isset($filters['payroll_month'])) {
            $this->applyPayrollEligibility($query, $filters['payroll_month']);
            return;
        }

        $enrollmentStatus = $filters['enrollment_status'] ?? '';
        if ($enrollmentStatus !== 'APPROVED' && $enrollmentStatus !== 'RESIGNED') {
            $query->where('status', 'ACTIVE')->whereNull('deleted_at');
        }

        if (isset($filters['enrollment_status']) || isset($filters['export_enrollment_type'])) {
            $this->applyEnrollmentStatusFilter($query, $filters);
        }

        $this->applyDateFilters($query, $filters);
    }

    private function applyPayrollEligibility($query, string $month): void
    {
        $firstDay = $month . '-01';
        $query->where('status', 'ACTIVE')
            ->where('enrollment_status', 'APPROVED')
            ->whereHas('healthInsurance', function ($insurance) use ($firstDay) {
                $insurance->whereNotNull('certificate_number')
                    ->whereRaw("TRIM(certificate_number) <> ''")
                    ->whereNotNull('coverage_start_date')
                    ->whereDate('coverage_start_date', '<=', $firstDay)
                    ->where(function ($end) use ($firstDay) {
                        $end->whereNull('coverage_end_date')
                            ->orWhereDate('coverage_end_date', '>', $firstDay);
                    });
            });
    }

    private function applyDateFilters($query, array $filters)
    {
        // Default to true (certification date) when not specified
        $raw = $filters['use_certification_date'] ?? null;
        $useCertificationDate = ($raw === null) ? true : filter_var($raw, FILTER_VALIDATE_BOOLEAN);

        $hasDateFrom = isset($filters['date_from']) && $filters['date_from'] !== '';
        $hasDateTo   = isset($filters['date_to'])   && $filters['date_to']   !== '';

        if (!$hasDateFrom && !$hasDateTo) {
            return;
        }

        if ($useCertificationDate) {
            // Single whereHas — filter by certificate_date_issued within the given range
            $query->whereHas('healthInsurance', function ($subQ) use ($filters, $hasDateFrom, $hasDateTo) {
                if ($hasDateFrom) {
                    $subQ->where('certificate_date_issued', '>=', $filters['date_from']);
                }
                if ($hasDateTo) {
                    $subQ->where('certificate_date_issued', '<=', $filters['date_to']);
                }
            });
        } else {
            // Filter by created_at on the enrollee record itself
            // If the date string already includes a time component (from cron schedule calculation),
            // use it as-is; otherwise append start/end-of-day times.
            if ($hasDateFrom) {
                $fromVal = (strpos($filters['date_from'], ':') !== false)
                    ? $filters['date_from']
                    : $filters['date_from'] . ' 00:00:00';
                $query->where('created_at', '>=', $fromVal);
            }
            if ($hasDateTo) {
                $toVal = (strpos($filters['date_to'], ':') !== false)
                    ? $filters['date_to']
                    : $filters['date_to'] . ' 23:59:59';
                $query->where('created_at', '<=', $toVal);
            }
        }
    }

    private function applyEnrollmentStatusFilter($query, array $filters)
    {
        $enrollmentStatus = $filters['enrollment_status'] ?? null;
        $exportType = $filters['export_enrollment_type'] ?? null;

        if ($exportType === 'RENEWAL') {
            $query->whereHas('healthInsurance', fn($subQ) => $subQ->where('is_renewal', true));
        } elseif ($exportType === 'REGULAR') {
            $query->whereHas('healthInsurance', fn($subQ) => $subQ->where('is_renewal', false));
        }

        if ($enrollmentStatus) {
            $query->where('enrollment_status', $enrollmentStatus);
        }
    }

    private function processColumns(array $columns, $enrollees, string $exportType, ?string $exportEnrollmentType = null): array
    {
        $columns = $this->normalizeColumns($columns);

        // Always check for skip/overage conditions first for ALL export types
        $checks = $this->analyzeEnrollees($enrollees, $exportEnrollmentType);
        
        Log::info('Processing columns', [
            'export_type' => $exportType,
            'initial_columns' => $columns,
            'checks' => $checks
        ]);
        
        // Prepend is_newly_added column at the very front only for renewal exports
        if ($checks['isRenewal'] && !in_array('is_newly_added', $columns)) {
            array_unshift($columns, 'is_newly_added');
        }

        // Always add skip-related columns if there are any skipped/overage dependents
        // This applies to ALL export types for safety
        if ($checks['hasSkippedOrOverage']) {
            Log::info('Adding skip-related columns for safety');
            $skipColumns = ['remarks', 'reason_for_skipping', 'attachment_for_skip_hierarchy'];
            foreach ($skipColumns as $skipCol) {
                if (!in_array($skipCol, $columns)) {
                    array_unshift($columns, $skipCol);
                    Log::info('Added skip column: ' . $skipCol);
                }
            }
        }

        // Add other dynamic columns only for non-custom export types
        if (!$this->isCustomExportType($exportType)) {
            $columns = $this->addRequiredColumns($columns);
            $columns = $this->addDynamicColumns($columns, $enrollees, $checks);
        } else {
            // For custom export types, still add required document column if needed
            if ($checks['hasRequiredDocument'] && !in_array('required_document', $columns)) {
                $columns[] = 'required_document';
            }
        }

        Log::info('Final columns after processing', ['columns' => $columns]);
        return [$columns, $checks['isRenewal']];
    }

    /**
     * Replace the generic "unmapped_columns" placeholder with one dynamic
     * column per distinct column_name found in the exported principals'
     * unmapped column data (cm_principal_unmapped_columns), so each
     * unmapped field becomes its own header in the CSV, e.g. "Column A",
     * "Column B", using column_name as the header and column_value as the
     * cell value for each principal row.
     */
    private function expandUnmappedColumns(array $columns, $enrollees): array
    {
        $index = array_search('unmapped_columns', $columns, true);
        if ($index === false) {
            return $columns;
        }

        // Remove the placeholder column.
        array_splice($columns, $index, 1);

        // Collect unique column_name values across all exported principals,
        // preserving first-seen order.
        $names = [];
        foreach ($enrollees as $enrollee) {
            if (!$enrollee->relationLoaded('unmappedColumnValues')) {
                continue;
            }
            foreach ($enrollee->unmappedColumnValues as $row) {
                $name = trim((string) $row->column_name);
                if ($name !== '' && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        sort($names);

        // Re-insert the dynamic columns where the placeholder used to be.
        array_splice($columns, $index, 0, $names);

        return $columns;
    }

    /**
     * Look up the value for a dynamic unmapped column (matched by
     * column_name) for the given principal entity. Returns null if the
     * entity has no such relation/value so callers can fall back to
     * normal column resolution.
     */
    private function getUnmappedColumnValue(string $column, $entity): ?string
    {
        if (!method_exists($entity, 'unmappedColumnValues') || !$entity->relationLoaded('unmappedColumnValues')) {
            return null;
        }

        $match = $entity->unmappedColumnValues->firstWhere('column_name', $column);

        return $match ? (string) $match->column_value : null;
    }

    private function normalizeColumns($columns): array
    {
        if (is_string($columns)) {
            $columns = array_map('trim', explode(',', $columns));
        } elseif (is_array($columns)) {
            $flatColumns = [];
            array_walk_recursive($columns, function ($value) use (&$flatColumns) {
                if (is_string($value) || is_numeric($value)) {
                    $flatColumns[] = (string)$value;
                }
            });
            $columns = $flatColumns;
        } else {
            $columns = [];
        }

        return array_values(array_unique(array_filter($columns, fn($v) => is_string($v) && trim($v) !== '')));
    }

    private function normalizeCompareColumnIdentifier(string $column): string
    {
        $normalized = trim($column);
        $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $normalized) ?? $normalized;
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized) ?? $normalized;
        return strtoupper($normalized);
    }

    private function toCompareSourceColumnKey(string $column): string
    {
        $normalized = strtolower(trim($column));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $parts = array_values(array_filter(explode('_', $normalized), fn($part) => $part !== ''));

        if (empty($parts)) {
            return '';
        }

        $first = array_shift($parts);
        $rest = array_map(fn($part) => ucfirst($part), $parts);

        return $first . implode('', $rest);
    }

    private function toEntityColumnKey(string $column): string
    {
        $normalized = strtolower(trim($column));
        $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $normalized) ?? $normalized;
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized) ?? $normalized;
        return $normalized;
    }

    private function ensureCompareColumnsIncluded(array $columns, array $compareRules): array
    {
        if (empty($compareRules)) {
            return $columns;
        }

        $columns = $this->normalizeColumns($columns);

        $existing = [];
        foreach ($columns as $column) {
            $existing[$this->normalizeCompareColumnIdentifier((string) $column)] = true;
        }

        foreach ($compareRules as $rule) {
            $source = trim((string) ($rule['source'] ?? ''));
            if ($source === '') {
                continue;
            }

            $normalizedSource = $this->normalizeCompareColumnIdentifier($source);
            if (!isset($existing[$normalizedSource])) {
                $sourceColumnKey = $this->toCompareSourceColumnKey($source);
                if ($sourceColumnKey === '') {
                    continue;
                }
                $columns[] = $sourceColumnKey;
                $existing[$normalizedSource] = true;
            }
        }

        return $columns;
    }

    private function addRequiredColumns(array $columns): array
    {
        $requiredColumns = ['effective_date', 'enrollment_status', 'relation'];
        
        foreach ($requiredColumns as $required) {
            if (!in_array($required, $columns)) {
                $columns[] = $required;
            }
        }

        return $columns;
    }

    private function addDynamicColumns(array $columns, $enrollees, ?array $checks = null): array
    {
        // Use existing checks if provided, otherwise analyze enrollees
        if ($checks === null) {
            $checks = $this->analyzeEnrollees($enrollees);
        }

        if ($checks['hasPremium'] && !in_array('premium', $columns)) {
            $relationIndex = array_search('relation', $columns);
            if ($relationIndex !== false) {
                array_splice($columns, $relationIndex + 1, 0, 'premium');
            } else {
                $columns[] = 'premium';
            }
        }

        if ($checks['hasRequiredDocument'] && !in_array('required_document', $columns)) {
            $columns[] = 'required_document';
        }

        // Skip-related columns are now handled in processColumns() for all export types
        
        return $columns;
    }

    private function analyzeEnrollees($enrollees, ?string $exportEnrollmentType = null): array
    {
        $checks = [
            'hasSkippedOrOverage' => false,
            'hasRequiredDocument' => false,
            'hasPremium' => false,
            'isRenewal' => $exportEnrollmentType === 'RENEWAL',
        ];

        Log::info('Starting analyzeEnrollees', [
            'total_enrollees' => count($enrollees)
        ]);

        foreach ($enrollees as $enrollee) {
            Log::info('Processing enrollee', [
                'enrollee_id' => $enrollee->id,
                'employee_id' => $enrollee->employee_id,
                'enrollment_status' => $enrollee->enrollment_status,
                'dependents_count' => $enrollee->dependents ? count($enrollee->dependents) : 0,
                'dependents_loaded' => $enrollee->relationLoaded('dependents')
            ]);

            if ($enrollee->dependents && count($enrollee->dependents) > 0) {
                // Check for premium calculation conditions
                if (!$checks['hasPremium']) {
                    $checks['hasPremium'] = $this->shouldCalculatePremium($enrollee);
                }

                foreach ($enrollee->dependents as $dependent) {
                    // Enhanced debug logging
                    Log::info('Checking dependent details', [
                        'enrollee_id' => $enrollee->id,
                        'dependent_id' => $dependent->id,
                        'dependent_name' => $dependent->first_name . ' ' . $dependent->last_name,
                        'dependent_relation' => $dependent->relation,
                        'enrollment_status' => $dependent->enrollment_status,
                        'status' => $dependent->status,
                        'is_skipped_or_overage' => in_array($dependent->enrollment_status, ['SKIPPED', 'OVERAGE'])
                    ]);

                    if (!$checks['hasSkippedOrOverage'] && in_array($dependent->enrollment_status, ['SKIPPED', 'OVERAGE'])) {
                        $checks['hasSkippedOrOverage'] = true;
                        Log::info('FOUND SKIPPED/OVERAGE DEPENDENT - WILL ADD SKIP COLUMNS', [
                            'dependent_id' => $dependent->id,
                            'enrollment_status' => $dependent->enrollment_status
                        ]);
                    }

                    if (!$checks['hasRequiredDocument']) {
                        $checks['hasRequiredDocument'] = $this->hasRequiredDocuments($dependent);
                    }

                    // Don't break early - continue checking all dependents for debugging
                }
            }
        }

        Log::info('Final analysis results', $checks);
        return $checks;
    }

    private function shouldCalculatePremium($enrollee): bool
    {
        $hasMaxDependents = isset($enrollee->max_dependents) && $enrollee->max_dependents > 0;
        $hasPremiumRestriction = $enrollee->enrollment && !empty($enrollee->enrollment->premium_restriction);
        $hasPremiumComputation = $enrollee->enrollment && !empty($enrollee->enrollment->premium_computation);
        
        if (!($hasMaxDependents || $hasPremiumRestriction || $hasPremiumComputation)) {
            return false;
        }

        $hasPremiumFromEnrollment = $enrollee->enrollment && isset($enrollee->enrollment->premium) && $enrollee->enrollment->premium > 0;
        $hasPremiumFromInsurance = $enrollee->healthInsurance && isset($enrollee->healthInsurance->premium) && $enrollee->healthInsurance->premium > 0;
        
        return $hasPremiumFromEnrollment || $hasPremiumFromInsurance;
    }

    private function hasRequiredDocuments($dependent): bool
    {
        if ($dependent->requiredDocuments && $dependent->requiredDocuments->count() > 0) {
            return true;
        }

        return method_exists($dependent, 'attachmentForRequirement') 
               && $dependent->attachmentForRequirement 
               && $dependent->attachmentForRequirement->file_path;
    }

    private function generateHeaders(array $columns, string $exportType, bool $useDefaultLabels = false, array $billingLabels = []): array
    {
        // Use DEFAULT labels if specifically requested (when use_selected_columns is checked)
        $config = $useDefaultLabels ? EnrolleeExportDefinition::defaultConfig() : $this->getConfig($exportType);
        return array_map(function ($col) use ($config, $billingLabels) {
            if (isset($billingLabels[$col])) {
                return $billingLabels[$col];
            }
            if ($col === 'unmapped_columns') {
                return $config['labels']['unmapped_columns'] ?? 'Unmapped Columns';
            }
            return $config['labels'][$col] ?? $col;
        }, $columns);
    }

    private function generateRows($enrollees, array $columns, bool $withDependents, string $exportType, bool $useDefaultValues, bool $isRenewal, array $compareRules, array $billingContext, array &$billingEmployeeIdColumns): array
    {
        $rows = [];
        $colCount = count($columns);
        // Force use of DEFAULT values when use_selected_columns is checked
        $isCustom = $useDefaultValues ? false : $this->isCustomExportType($exportType);

        foreach ($enrollees as $enrollee) {
            // Add principal row
            $row = $this->generateEntityRow($enrollee, $columns, $withDependents, true, null, $isCustom, false);
            $row = $this->applyCompareConfigurationToRow($columns, $row, $compareRules, true, $enrollee, null);
            $row = $this->applyBillingColumnsToRow($row, $columns, $billingContext, true, (int) $enrollee->id);
            $rows[] = $this->normalizeRowLength($row, $colCount);
            $billingEmployeeIdColumns[] = $billingContext['principal_employee_id_columns'][(int) $enrollee->id] ?? null;

            // Add dependent rows if needed
            if ($withDependents) {
                // Active dependents — same behaviour as before for ALL and REGULAR
                $activeDependents = $enrollee->dependents ?? collect();
                if (count($activeDependents) > 0) {
                    foreach ($activeDependents as $dependent) {
                        $depRow = $this->generateEntityRow($dependent, $columns, $withDependents, false, $enrollee, $isCustom, false);
                        $depRow = $this->applyCompareConfigurationToRow($columns, $depRow, $compareRules, false, $dependent, $enrollee);
                        $depRow = $this->applyBillingColumnsToRow($depRow, $columns, $billingContext, false, (int) $dependent->id);
                        $rows[] = $this->normalizeRowLength($depRow, $colCount);
                        $billingEmployeeIdColumns[] = $billingContext['dependent_employee_id_columns'][(int) $dependent->id] ?? null;
                    }
                }

                // RENEWAL ONLY: append soft-deleted dependents as DELETED rows
                if ($isRenewal) {
                    $deletedDependents = \Modules\ClientMasterlist\App\Models\Dependent::onlyTrashed()
                        ->where('principal_id', $enrollee->id)
                        ->with(['healthInsurance'])
                        ->get();

                    foreach ($deletedDependents as $dependent) {
                        $depRow = $this->generateEntityRow($dependent, $columns, $withDependents, false, $enrollee, $isCustom, true);
                        $depRow = $this->applyCompareConfigurationToRow($columns, $depRow, $compareRules, false, $dependent, $enrollee);
                        $depRow = $this->applyBillingColumnsToRow($depRow, $columns, $billingContext, false, (int) $dependent->id);
                        $rows[] = $this->normalizeRowLength($depRow, $colCount);
                        $billingEmployeeIdColumns[] = $billingContext['dependent_employee_id_columns'][(int) $dependent->id] ?? null;
                    }
                }
            }
        }

        return $rows;
    }

    private function generateEntityRow($entity, array $columns, bool $withDependents, bool $isPrincipal, $principal, bool $isCustom, bool $isDeletedDependent = false): array
    {
        return array_map(function ($col) use ($entity, $withDependents, $isPrincipal, $principal, $isCustom, $isDeletedDependent) {
            return $isCustom
                ? $this->getMaxicareColumnValue($col, $entity, $isPrincipal, $principal, $isDeletedDependent)
                : $this->getColumnValue($col, $entity, $withDependents, $isPrincipal, $principal, $isDeletedDependent);
        }, $columns);
    }

    private function normalizeRowLength(array $row, int $expectedLength): array
    {
        if (count($row) < $expectedLength) {
            return array_pad($row, $expectedLength, '');
        } elseif (count($row) > $expectedLength) {
            return array_slice($row, 0, $expectedLength);
        }
        return $row;
    }

    private function parseCompareConfiguration(?string $config): array
    {
        if (!$config || trim($config) === '') {
            return [];
        }

        preg_match_all('/COL\s*=\s*([^{}]+)\{([^{}]*)\}/i', $config, $matches, PREG_SET_ORDER);
        if (!$matches) {
            return [];
        }

        $rules = [];

        foreach ($matches as $match) {
            $columnSpec = trim((string) ($match[1] ?? ''));
            $rawMappings = trim((string) ($match[2] ?? ''));

            if ($columnSpec === '' || $rawMappings === '') {
                continue;
            }

            $sourceColumn = $columnSpec;
            $targetColumn = null;

            if (str_contains($columnSpec, '-')) {
                [$sourceRaw, $targetRaw] = array_pad(explode('-', $columnSpec, 2), 2, null);
                $sourceColumn = trim((string) $sourceRaw);
                $targetColumn = trim((string) $targetRaw);
            }

            if ($sourceColumn === '') {
                continue;
            }

            $values = $this->parseCompareMappings($rawMappings);

            if (empty($values)) {
                continue;
            }

            $rules[] = [
                'source' => $this->normalizeCompareColumnIdentifier($sourceColumn),
                'target' => $targetColumn ? $this->normalizeCompareColumnIdentifier($targetColumn) : null,
                'values' => $values,
            ];
        }

        return $rules;
    }

    private function applyCompareConfigurationToRow(array $columns, array $row, array $rules, bool $isPrincipal, $entity, $principal = null): array
    {
        if (empty($rules) || empty($columns) || empty($row)) {
            return $row;
        }

        $columnIndexMap = [];
        foreach ($columns as $index => $columnName) {
            $normalized = $this->normalizeCompareColumnIdentifier((string) $columnName);
            if ($normalized !== '') {
                $columnIndexMap[$normalized] = $index;
            }
        }

        foreach ($rules as $rule) {
            $sourceColumn = $rule['source'] ?? null;
            $targetColumn = $rule['target'] ?? null;
            $values = $rule['values'] ?? [];

            if (!$sourceColumn || !isset($columnIndexMap[$sourceColumn])) {
                continue;
            }

            $sourceIndex = $columnIndexMap[$sourceColumn];
            $sourceValue = isset($row[$sourceIndex]) ? trim((string) $row[$sourceIndex]) : '';

            if ($sourceValue !== '') {
                continue;
            }

            $resolved = '';

            if ($targetColumn) {
                $targetKey = $this->toEntityColumnKey($targetColumn);
                $targetValue = '';

                if (isset($columnIndexMap[$targetColumn])) {
                    $targetIndex = $columnIndexMap[$targetColumn];
                    $targetValue = isset($row[$targetIndex]) ? strtoupper(trim((string) $row[$targetIndex])) : '';
                }

                if (!$isPrincipal && $targetKey === 'plan' && $principal) {
                    $principalPlan = strtoupper(trim($this->getDefaultColumnValue('plan', $principal)));
                    if ($principalPlan !== '') {
                        $targetValue = $principalPlan;
                    }
                }

                if ($targetValue === '' && $targetKey === 'relation') {
                    $derivedRelation = $isPrincipal
                        ? 'PRINCIPAL'
                        : strtoupper(trim((string) ($entity->relation ?? 'PRINCIPAL')));
                    $targetValue = $derivedRelation;
                }

                if ($targetValue === '') {
                    $targetValue = strtoupper(trim($this->getDefaultColumnValue($targetKey, $entity)));
                }

                if ($targetValue === '' && !$isPrincipal && $principal) {
                    $targetKey = $this->toEntityColumnKey($targetColumn);
                    $targetValue = strtoupper(trim($this->getDefaultColumnValue($targetKey, $principal)));
                }

                $resolved = $this->resolveCompareRuleValue($values, $targetValue, $isPrincipal);

                if ($resolved === '' && $targetKey === 'relation' && $targetValue !== '') {
                    $resolved = $targetValue;
                }
            }

            if ($resolved === '' && isset($values['VAL'])) {
                $resolved = (string) $values['VAL'];
            }

            if ($resolved !== '') {
                $row[$sourceIndex] = $resolved;
            }
        }

        return $row;
    }

    private function parseCompareMappings(string $rawMappings): array
    {
        $values = [];
        $tokens = preg_split('/\s*,\s*/', $rawMappings) ?: [];

        foreach ($tokens as $token) {
            $token = trim((string) $token);
            if ($token === '') {
                continue;
            }

            if (!str_contains($token, ':')) {
                continue;
            }

            [$left, $right] = array_pad(explode(':', $token, 2), 2, '');
            $left = trim((string) $left);
            $right = trim((string) $right);

            if ($left === '') {
                continue;
            }

            $normalizedKey = strtoupper(trim((string) $left));
            if ($normalizedKey === '') {
                continue;
            }

            $values[$normalizedKey] = $right;
        }

        return $values;
    }

    private function resolveCompareRuleValue(array $values, string $targetValue, bool $isPrincipal): string
    {
        $memberSuffix = $isPrincipal ? '_P' : '_D';
        $normalizedTarget = strtoupper(trim($targetValue));
        $canonicalValues = [];
        foreach ($values as $key => $value) {
            $canonicalValues[$this->canonicalCompareValueKey((string) $key)] = (string) $value;
        }

        $candidates = [];

        if ($normalizedTarget !== '') {
            $candidates[] = $normalizedTarget . $memberSuffix;
            $candidates[] = $normalizedTarget;

            if ($normalizedTarget === 'CHILD') {
                $candidates[] = 'CHILDREN' . $memberSuffix;
                $candidates[] = 'CHILDREN';
            } elseif ($normalizedTarget === 'CHILDREN') {
                $candidates[] = 'CHILD' . $memberSuffix;
                $candidates[] = 'CHILD';
            }
        }

        // Business rule: blank plan defaults to COMPETITIVE per member type
        if ($normalizedTarget === '' && $isPrincipal) {
            $candidates[] = 'COMPETITIVE_P';
        } elseif ($normalizedTarget === '' && !$isPrincipal) {
            $candidates[] = 'COMPETITIVE_D';
        }

        foreach ($candidates as $candidate) {
            $canonicalCandidate = $this->canonicalCompareValueKey($candidate);
            if (isset($canonicalValues[$canonicalCandidate])) {
                return $canonicalValues[$canonicalCandidate];
            }
        }

        return '';
    }

    private function canonicalCompareValueKey(string $key): string
    {
        $normalized = strtoupper(trim($key));
        $normalized = str_replace(['\u{00A0}', "\xC2\xA0"], ' ', $normalized);
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s*_\s*/', '_', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s*-\s*/', '-', $normalized) ?? $normalized;
        return trim($normalized);
    }

    // =========================================================================
    // COLUMN VALUE METHODS
    // =========================================================================

    private function getColumnValue(string $column, $entity, bool $withDependents, bool $isPrincipal, $principal, bool $isDeletedDependent = false): string
    {
        return match ($column) {
            'remarks' => $this->getSkipRemarks($entity, $isPrincipal, $isDeletedDependent),
            'reason_for_skipping' => $this->getReasonForSkipping($entity, $isPrincipal),
            'attachment_for_skip_hierarchy' => $this->getSkipAttachment($entity, $isPrincipal),
            'effective_date' => $this->getEffectiveDate($entity, $isPrincipal, $principal),
            'enrollment_status' => $this->getEnrollmentStatus($entity, $isPrincipal, $principal),
            'relation' => $this->getRelation($entity, $withDependents, $isPrincipal),
            'department', 'position' => $this->getFromPrincipalOrEntity($entity, $principal, $isPrincipal, $column),
            'is_renewal', 'is_company_paid' => $this->getBooleanFromHealthInsurance($entity, $principal, $isPrincipal, $column),
            'is_newly_added' => $this->getIsNewlyAdded($entity, $isPrincipal, $principal, $isDeletedDependent),
            'premium' => $this->calculatePremium($entity, $isPrincipal, $principal),
            'required_document' => $this->getRequiredDocuments($entity, $isPrincipal),
            'start_date' => $this->getStartDate($entity, $isPrincipal, $principal),
            'submission_date' => $this->getSubmissionDate($entity, $isPrincipal, $principal),
            'back_date' => $this->getBackDate($entity, $isPrincipal, $principal),
            default => $this->getDefaultColumnValue($column, $entity)
        };
    }

    private function getMaxicareColumnValue(string $column, $entity, bool $isPrincipal, $principal, bool $isDeletedDependent = false): string
    {
        // Handle common columns first (including skip-related columns)
        $commonValue = $this->getCommonColumnValue($column, $entity, $isPrincipal, $principal, $isDeletedDependent);
        if ($commonValue !== null) return $commonValue;

        $enrollment = $this->getEnrollmentReference($entity, $isPrincipal, $principal);

        return match ($column) {
            'maxicare_account_code' => $enrollment->account_code ?? '',
            'maxicare_employee_id' => $isPrincipal ? ($entity->employee_id ?? '') : ($principal->employee_id ?? ''),
            'maxicare_first_name' => $entity->first_name ?? '',
            'maxicare_last_name' => $entity->last_name ?? '',
            'maxicare_middle_name' => $entity->middle_name ?? '',
            'maxicare_extension' => $entity->suffix ?? '',
            'maxicare_member_type' => $isPrincipal ? 'P' : 'D',
            'maxicare_gender' => $entity->gender === 'MALE' ? 'M' : 'F',
            'maxicare_relation' => $this->getRelationCode($entity->relation ?? ''),
            'maxicare_address_line_1', 'maxicare_address_line_2', 'maxicare_city', 'maxicare_province', 'maxicare_postal_code', 'maxicare_street' => $this->getAddressPart($column, $entity->address ?? ''),
            'maxicare_civil_status' => $this->getCivilStatusCode($entity->marital_status ?? ''),
            'maxicare_birth_date' => $entity->birth_date ?? '',
            //'maxicare_mobile_no' => $entity->phone1 ?? '',
            //'maxicare_email' => $entity->email1 ?? '',
            'maxicare_effective_date' => $this->getEffectiveDate($entity, $isPrincipal, $principal),
            'maxicare_date_hired', 'maxicare_date_regularization' => $entity->employment_start_date ?? '',
            'maxicare_philhealth' => 'R',
            'maxicare_plan_code' => $this->getPlanCode($entity, $isPrincipal, $principal, $enrollment),
            'maxicare_plan_description' => $this->getMblDescription($entity, $isPrincipal, $principal, $enrollment),
            'maxicare_plan_type_d' => $isPrincipal ? 'Principal' : 'Dependent',
            'maxicare_card_issuance' => 'Y',
            'maxicare_is_philhealth_member' => 'YES',
            'maxicare_philhealth_conditions' => '',
            'maxicare_position' => $this->getPrincipalPosition($entity, $isPrincipal, $principal),
            'maxicare_plan_type' => $this->getPlanType($entity, $isPrincipal, $principal, $enrollment),
            'maxicare_branch_name' => $this->getBranchName($entity, $isPrincipal, $principal, $enrollment),
            'maxicare_philhealth_no' => '',
            'maxicare_senior_citizen_id_no' => '',
            'maxicare_client_remarks' => '',
            'maxicare_phic' => '',
            'premium' => $this->calculatePremium($entity, $isPrincipal, $principal),
            'required_document' => $this->getRequiredDocuments($entity, $isPrincipal),
            default => $this->getDefaultColumnValue($column, $entity)
        };
    }

    private function getCommonColumnValue(string $column, $entity, bool $isPrincipal, $principal, bool $isDeletedDependent = false): ?string
    {
        return match ($column) {
            'remarks' => $this->getSkipRemarks($entity, $isPrincipal, $isDeletedDependent),
            'reason_for_skipping' => $this->getReasonForSkipping($entity, $isPrincipal),
            'attachment_for_skip_hierarchy' => $this->getSkipAttachment($entity, $isPrincipal),
            'is_newly_added' => $this->getIsNewlyAdded($entity, $isPrincipal, $principal, $isDeletedDependent),
            default => null
        };
    }

    // =========================================================================
    // HELPER METHODS FOR COLUMN VALUES
    // =========================================================================

    private function getSkipRemarks($entity, bool $isPrincipal, bool $isDeletedDependent = false): string
    {
        // RENEWAL ONLY: deleted dependents get a special remark
        if (!$isPrincipal && $isDeletedDependent) {
            return 'DELETED - DO NOT ENROLL';
        }

        if (!$isPrincipal && $this->isSkippedOrOverage($entity)) {
            return $entity->enrollment_status === 'SKIPPED'
                ? 'DO NOT ENROLL, SKIPPED HIERARCHY'
                : 'DO NOT ENROLL, OVERAGE';
        }

        return '';
    }

    private function getReasonForSkipping($entity, bool $isPrincipal): string
    {
        return (!$isPrincipal && $this->isSkippedOrOverage($entity)) 
            ? ($entity->healthInsurance->reason_for_skipping ?? '') 
            : '';
    }

    private function getSkipAttachment($entity, bool $isPrincipal): string
    {
        return (!$isPrincipal && $this->isSkippedOrOverage($entity)) 
            ? ($entity->attachmentForSkipHierarchy->file_path ?? '') 
            : '';
    }

    private function isSkippedOrOverage($entity): bool
    {
        return in_array($entity->enrollment_status, ['SKIPPED', 'OVERAGE']);
    }

    private function getEffectiveDate($entity = null, bool $isPrincipal = true, $principal = null): string
    {
        $specialCompanyCodes = ['PEAK', 'JUSTWORKS'];

        $enrollment = $this->getEnrollmentReference($entity, $isPrincipal, $principal);

        if ($enrollment && $enrollment->company_id) {
            $company = Company::find($enrollment->company_id);
            if ($company && in_array(strtoupper($company->company_code ?? ''), $specialCompanyCodes)) {
                $principalEntity = $isPrincipal ? $entity : $principal;
                return $principalEntity->employment_start_date ?? date('Y-m-d', strtotime('first day of next month'));
            }
        }

        return date('Y-m-d', strtotime('first day of next month'));
    }

    private function getRelation($entity, bool $withDependents, bool $isPrincipal): string
    {
        return $withDependents 
            ? ($isPrincipal ? 'PRINCIPAL' : ($entity->relation ?? 'PRINCIPAL')) 
            : 'PRINCIPAL';
    }

    private function getEnrollmentStatus($entity, bool $isPrincipal, $principal): string
    {
        if (!$isPrincipal && $principal) {
            $principalStatus = $principal->enrollment_status;
            $dependentStatus = $entity->enrollment_status;
            
            // CRITICAL: Never change SKIPPED or OVERAGE statuses - they must remain as-is for safety
            if (in_array($dependentStatus, ['SKIPPED', 'OVERAGE'])) {
                return $dependentStatus;
            }
            
            $statusMap = [
                'PENDING' => ['condition' => empty($dependentStatus), 'newStatus' => 'PENDING'],
                'SUBMITTED-PERSONAL-INFORMATION' => ['condition' => empty($dependentStatus), 'newStatus' => 'SUBMITTED-PERSONAL-INFORMATION'],
                'SUBMITTED' => ['condition' => true, 'newStatus' => 'FOR-APPROVAL'],
            ];

            if (isset($statusMap[$principalStatus]) && $statusMap[$principalStatus]['condition']) {
                $newStatus = $statusMap[$principalStatus]['newStatus'];
                $entity->enrollment_status = $newStatus;
                $entity->save();
                return $newStatus;
            }
        }
        return $entity->enrollment_status ?? '';
    }

    private function getFromPrincipalOrEntity($entity, $principal, bool $isPrincipal, string $field): string
    {
        return (!$isPrincipal && $principal) ? ($principal->$field ?? '') : ($entity->$field ?? '');
    }

    private function getBooleanFromHealthInsurance($entity, $principal, bool $isPrincipal, string $field): string
    {
        $source = (!$isPrincipal && $principal) ? $principal : $entity;
        return ($source->healthInsurance->$field ?? false) ? 'YES' : 'NO';
    }

    private function getRequiredDocuments($entity, bool $isPrincipal): string
    {
        if ($isPrincipal) return '';

        if ($entity->requiredDocuments && $entity->requiredDocuments->count() > 0) {
            return implode('; ', $entity->requiredDocuments->pluck('file_path')->toArray());
        }

        if (method_exists($entity, 'attachmentForRequirement') &&
            $entity->attachmentForRequirement && 
            $entity->attachmentForRequirement->file_path
        ) {
            return $entity->attachmentForRequirement->file_path;
        }

        return '';
    }

    private function getIsNewlyAdded($entity, bool $isPrincipal, $principal = null, bool $isDeletedDependent = false): string
    {
        if ($isPrincipal) return '--';

        // Soft-deleted dependent = removed from this enrollment
        if ($isDeletedDependent) return 'DELETED';

        if (!$principal || !$principal->created_at || !$entity->created_at) return '';

        // Dependents imported together with the principal may not have the exact same timestamp.
        // A 10-minute grace window treats them as imported at the same time.
        // Any dependent created more than 10 minutes after the principal is considered newly added.
        $principalCreatedAt = \Carbon\Carbon::parse($principal->created_at);
        $dependentCreatedAt = \Carbon\Carbon::parse($entity->created_at);

        return $dependentCreatedAt->gt($principalCreatedAt->addMinutes(2)) ? 'NEWLY ADDED' : '';
    }

    private function getDefaultColumnValue(string $column, $entity): string
    {
        if (EnrolleeExportDefinition::isInsuranceField($column)) {
            return $entity->healthInsurance ? ($entity->healthInsurance->$column ?? '') : '';
        }

        // Dynamic unmapped-column (imported extra columns) resolution.
        $unmappedValue = $this->getUnmappedColumnValue($column, $entity);
        if ($unmappedValue !== null) {
            return $unmappedValue;
        }

        return $entity->$column ?? '';
    }

    private function emptyBillingContext(): array
    {
        return [
            'columns' => [],
            'labels' => [],
            'principal_rows' => [],
            'dependent_rows' => [],
            'principal_employee_id_columns' => [],
            'dependent_employee_id_columns' => [],
        ];
    }

    private function buildBillingContext($enrollees, bool $withDependents, $enrollmentId): array
    {
        $context = $this->emptyBillingContext();

        if (empty($enrollmentId) || $enrollees->isEmpty()) {
            return $context;
        }

        $principalIds = $enrollees
            ->pluck('id')
            ->filter(fn($id) => !empty($id))
            ->map(fn($id) => (int) $id)
            ->values()
            ->all();

        if (empty($principalIds)) {
            return $context;
        }

        $dependentIds = [];
        if ($withDependents) {
            foreach ($enrollees as $enrollee) {
                if (!isset($enrollee->dependents)) {
                    continue;
                }
                foreach ($enrollee->dependents as $dependent) {
                    if (!empty($dependent->id)) {
                        $dependentIds[] = (int) $dependent->id;
                    }
                }
            }
        }
        $dependentIds = array_values(array_unique($dependentIds));

        $records = BillingRecord::query()
            ->where('enrollment_id', $enrollmentId)
            ->where(function ($query) use ($principalIds, $dependentIds) {
                $query->whereIn('principal_id', $principalIds);
                if (!empty($dependentIds)) {
                    $query->orWhereIn('dependent_id', $dependentIds);
                }
            })
            ->orderByDesc('id')
            ->get();

        foreach ($records as $record) {
            $rawColumns = $this->extractBillingColumnsFromRecord($record);
            $rowValues = $this->mapBillingRowData($record->row_data ?? [], $rawColumns);

            foreach ($rawColumns as $rawColumn) {
                $normalized = $this->normalizeBillingColumnKey((string) $rawColumn);
                if (!$normalized) {
                    continue;
                }

                $columnKey = 'billing__' . $normalized;
                if (!in_array($columnKey, $context['columns'], true)) {
                    $context['columns'][] = $columnKey;
                }

                if (!isset($context['labels'][$columnKey])) {
                    $display = trim((string) $rawColumn);
                    $context['labels'][$columnKey] = $display === '' ? 'Billing Column' : 'Billing - ' . $display;
                }
            }

            if (!empty($record->dependent_id) && !isset($context['dependent_rows'][(int) $record->dependent_id])) {
                $context['dependent_rows'][(int) $record->dependent_id] = $rowValues;
                if ($record->employee_id_column_key) {
                    $context['dependent_employee_id_columns'][(int) $record->dependent_id] = 'billing__' . $this->normalizeBillingColumnKey($record->employee_id_column_key);
                }
            } elseif (!empty($record->principal_id) && !isset($context['principal_rows'][(int) $record->principal_id])) {
                $context['principal_rows'][(int) $record->principal_id] = $rowValues;
                if ($record->employee_id_column_key) {
                    $context['principal_employee_id_columns'][(int) $record->principal_id] = 'billing__' . $this->normalizeBillingColumnKey($record->employee_id_column_key);
                }
            }
        }

        return $context;
    }

    private function extractBillingColumnsFromRecord(BillingRecord $record): array
    {
        $columns = [];

        if (is_array($record->column_names)) {
            foreach ($record->column_names as $columnName) {
                $name = '';
                if (is_array($columnName)) {
                    $name = trim((string) ($columnName['label'] ?? $columnName['key'] ?? ''));
                } elseif (is_object($columnName)) {
                    $name = trim((string) ($columnName->label ?? $columnName->key ?? ''));
                } else {
                    $name = trim((string) $columnName);
                }

                if ($name !== '' && !in_array($name, $columns, true) && !$this->isExcludedBillingColumn($name)) {
                    $columns[] = $name;
                }
            }
        }

        if (empty($columns) && is_array($record->row_data)) {
            foreach (array_keys($record->row_data) as $columnName) {
                $name = trim((string) $columnName);
                if ($name !== '' && !in_array($name, $columns, true) && !$this->isExcludedBillingColumn($name)) {
                    $columns[] = $name;
                }
            }
        }

        return $columns;
    }

    private function appendBillingColumns(array $columns, array $billingColumns): array
    {
        foreach ($billingColumns as $billingColumn) {
            if (!in_array($billingColumn, $columns, true)) {
                $columns[] = $billingColumn;
            }
        }

        return $columns;
    }

    private function normalizeBillingColumnKey(string $column): string
    {
        $normalized = strtolower(trim($column));
        if ($normalized === '') {
            return '';
        }

        $normalized = preg_replace('/[^a-z0-9]+/i', '_', $normalized) ?? '';
        return trim($normalized, '_');
    }

    private function mapBillingRowData(array $rowData, array $preferredColumns = []): array
    {
        $mapped = [];

        foreach ($rowData as $columnName => $value) {
            if ($this->isExcludedBillingColumn((string) $columnName)) {
                continue;
            }

            $normalized = $this->normalizeBillingColumnKey((string) $columnName);
            if ($normalized === '') {
                continue;
            }

            $columnKey = 'billing__' . $normalized;
            if (is_array($value) || is_object($value)) {
                $mapped[$columnKey] = json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
            } else {
                $mapped[$columnKey] = $value === null ? '' : (string) $value;
            }
        }

        foreach ($preferredColumns as $columnName) {
            if ($this->isExcludedBillingColumn((string) $columnName)) {
                continue;
            }

            $normalized = $this->normalizeBillingColumnKey((string) $columnName);
            if ($normalized === '') {
                continue;
            }

            $columnKey = 'billing__' . $normalized;
            if (!array_key_exists($columnKey, $mapped)) {
                $mapped[$columnKey] = '';
            }
        }

        return $mapped;
    }

    private function isExcludedBillingColumn(string $column): bool
    {
        $excluded = [
            'full_name',
            'employee_id',
            'birthdate',
            'created',
            'enrollment_status',
            'principal_id',
            'dependent_id',
        ];

        return in_array($this->normalizeBillingColumnKey($column), $excluded, true);
    }

    private function applyBillingColumnsToRow(array $row, array $columns, array $billingContext, bool $isPrincipal, int $entityId): array
    {
        if (empty($billingContext['columns']) || $entityId <= 0) {
            return $row;
        }

        $entityRows = $isPrincipal
            ? ($billingContext['principal_rows'] ?? [])
            : ($billingContext['dependent_rows'] ?? []);
        $values = $entityRows[$entityId] ?? null;

        if (!is_array($values) || empty($values)) {
            return $row;
        }

        foreach ($billingContext['columns'] as $billingColumn) {
            $index = array_search($billingColumn, $columns, true);
            if ($index === false) {
                continue;
            }

            $row[$index] = $values[$billingColumn] ?? '';
        }

        return $row;
    }

    /**
     * "Start Date" is the record's created_at timestamp (i.e. when the principal
     * was first created in the system).
     */
    private function getStartDate($entity, bool $isPrincipal, $principal): string
    {
        $source = $isPrincipal ? $entity : $principal;
        if (!$source || !$source->created_at) return '';
        return \Carbon\Carbon::parse($source->created_at)->format('Y-m-d H:i:s');
    }

    /**
     * "Submission Date" is stamped with date & time only when the enrollee
     * submits their enrollment (enrollment_status becomes SUBMITTED).
     */
    private function getSubmissionDate($entity, bool $isPrincipal, $principal): string
    {
        $source = $isPrincipal ? $entity : $principal;
        if (!$source || !$source->submission_date) return '';
        return \Carbon\Carbon::parse($source->submission_date)->format('Y-m-d H:i:s');
    }

    /**
     * "Back Date" is stamped when an employment_end_date is
     * first added to the principal (see ImportEnrolleeController for the rules).
     */
    private function getBackDate($entity, bool $isPrincipal, $principal): string
    {
        $source = $isPrincipal ? $entity : $principal;
        if (!$source || !$source->back_date) return '';
        return \Carbon\Carbon::parse($source->back_date)->format('Y-m-d');
    }

    private function getEnrollmentReference($entity, bool $isPrincipal, $principal)
    {
        return $isPrincipal ? $entity->enrollment : ($principal->enrollment ?? null);
    }

    private function getRelationCode(string $relation): string
    {
        return EnrolleeExportDefinition::relationCode($relation);
    }

    private function getCivilStatusCode(string $maritalStatus): string
    {
        return EnrolleeExportDefinition::civilStatusCode($maritalStatus);
    }

    private function getAddressPart(string $column, string $address): string
    {
        if (empty($address)) return '';

        $addressParts = array_map('trim', explode(',', $address));
        
        $fieldMap = [
            'maxicare_address_line_1' => 0,
            'maxicare_address_line_2' => 1,
            'maxicare_street' => 0,
            'maxicare_city' => 2,
            'maxicare_province' => 3,
            'maxicare_postal_code' => 4,
        ];

        $index = $fieldMap[$column] ?? 0;
        return $addressParts[$index] ?? '';
    }

    private function getPlanCode($entity, bool $isPrincipal, $principal, $enrollment): string
    {
        if ($enrollment && !empty($enrollment->plan_code)) {
            return $this->parsePlanCode($enrollment->plan_code, $isPrincipal);
        }

        if (!empty($entity->healthInsurance->plan)) {
            return $this->parsePlanCode($entity->healthInsurance->plan, $isPrincipal);
        }

        if (!$isPrincipal && $principal && !empty($principal->healthInsurance->plan)) {
            return $this->parsePlanCode($principal->healthInsurance->plan, false);
        }

        return '';
    }

    private function parsePlanCode(string $plan, bool $isPrincipal): string
    {
        $plan = trim($plan);

        if (!str_contains($plan, ',')) {
            return $plan;
        }

        $planParts = array_map('trim', explode(',', $plan));
        $partCount = count($planParts);

        if ($partCount == 2) {
            return $isPrincipal ? $planParts[0] : $planParts[1];
        } elseif ($partCount == 3) {
            return $isPrincipal ? $planParts[1] : $planParts[2];
        }

        return $planParts[0];
    }

    // =========================================================================
    // CSV GENERATION AND RESPONSE METHODS
    // =========================================================================

    private function generateCsv(array $headers, array $rows): string
    {
        $sanitize = fn($value) => '"' . str_replace('"', '""', 
            str_replace(["\r", "\n", "\t"], ' ', 
                mb_convert_encoding($value, 'UTF-8', 'UTF-8')
            )
        ) . '"';

        $csv = "\xEF\xBB\xBF"; // UTF-8 BOM
        $csv .= implode(',', array_map($sanitize, $headers)) . "\r\n";

        foreach ($rows as $row) {
            $csv .= implode(',', array_map($sanitize, $row)) . "\r\n";
        }

        return $csv;
    }

    private function createCsvResponse(string $csv, ?string $enrollmentStatus, $enrollees = null)
    {
        $company = 'UNKNOWN';
        $provider = 'UNKNOWN';

        if ($enrollees && count($enrollees) > 0) {
            $firstEnrollee = $enrollees->first();

            if ($firstEnrollee->enrollment && $firstEnrollee->enrollment->company_id) {
                $companyRecord = Company::find($firstEnrollee->enrollment->company_id);
                if ($companyRecord && $companyRecord->company_code) {
                    $company = $companyRecord->company_code;
                }
            }

            if ($firstEnrollee->enrollment && $firstEnrollee->enrollment->insuranceProvider) {
                $provider = $firstEnrollee->enrollment->insuranceProvider->title ?? 'UNKNOWN';
            }
        }

        $filename = 'EXPORT_C-' . $company . '_P-' . $provider . '_S-' . ($enrollmentStatus ?: 'ALL') . '_DT-' . date('Ymd_His') . '.csv';

        return response($csv)
            ->header('Content-Type', 'text/csv; charset=UTF-8')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    private function updateSubmittedEnrollees($enrollees): void
    {
        foreach ($enrollees as $enrollee) {
            if ($enrollee->enrollment_status === 'SUBMITTED') {
                $enrollee->enrollment_status = 'FOR-APPROVAL';
                $enrollee->save();
            }

            $enrollee->loadMissing('dependents');

            foreach ($enrollee->dependents ?? [] as $dependent) {
                if ($dependent && $dependent->enrollment_status === 'SUBMITTED') {
                    $dependent->enrollment_status = 'FOR-APPROVAL';
                    $dependent->save();
                }
            }
        }
    }

    // =========================================================================
    // PREMIUM CALCULATION METHOD
    // =========================================================================

    private function calculatePremium($entity, bool $isPrincipal, $principal = null): string
    {
        // For principals, don't show premium
        if ($isPrincipal) return '0.00';
        if (!$principal) return '0.00';

        // Check if company paid first — always return 0.00 regardless of premium value
        if ($principal->healthInsurance && $principal->healthInsurance->is_company_paid) {
            return '0.00';
        }

        // Get base premium: principal's healthInsurance premium takes priority over enrollment premium
        $basePremium = 0;
        if ($principal->healthInsurance && !empty($principal->healthInsurance->premium)) {
            $basePremium = floatval($principal->healthInsurance->premium);
        } elseif ($principal->enrollment && !empty($principal->enrollment->premium)) {
            $basePremium = floatval($principal->enrollment->premium);
        }

        if ($basePremium == 0) return '0.00';

        $premiumComputation = $principal->enrollment->premium_computation ?? null;
        $premiumRestriction = $principal->enrollment->premium_restriction ?? null;

        // Parse premium computation
        $percentMap = $this->parsePremiumComputation($premiumComputation);

        // Calculate age
        $age = $this->calculateAge($entity->birth_date);

        // Get premium based on age restrictions
        $adjustedPremium = $this->getAgeAdjustedPremium($basePremium, $premiumRestriction, $age);

        // For age > 65, return full adjusted premium
        if ($age > 65) return (string)$adjustedPremium;

        // Calculate based on dependent position
        $dependentPosition = $this->getDependentPosition($entity, $principal);
        $percent = $this->getDependentPercentage($dependentPosition, $principal->max_dependents, $percentMap);

        return (string)($adjustedPremium * ($percent / 100));
    }

    private function parsePremiumComputation(?string $premiumComputation): array
    {
        $percentMap = [];
        if (!$premiumComputation || trim($premiumComputation) === '') {
            return $percentMap;
        }

        $parts = array_map('trim', explode(',', $premiumComputation));
        foreach ($parts as $part) {
            $split = explode(':', $part);
            if (count($split) === 2 && is_numeric($split[1])) {
                $label = trim($split[0]);
                $normalizedLabel = strtoupper($label) === 'REST' ? 'REST' : $label;
                $percentMap[$normalizedLabel] = floatval($split[1]);
            }
        }

        return $percentMap;
    }

    private function calculateAge(?string $birthDate): int
    {
        if (!$birthDate) return 0;

        $birth = new \DateTime($birthDate);
        $today = new \DateTime();
        return $today->diff($birth)->y;
    }

    private function getAgeAdjustedPremium(float $basePremium, ?string $premiumRestriction, int $age): float
    {
        if (!$premiumRestriction || $age === 0) {
            return $basePremium;
        }

        $restrictions = array_map('trim', explode(',', $premiumRestriction));
        $ageThresholds = [];
        
        foreach ($restrictions as $restriction) {
            $split = explode(':', $restriction);
            if (count($split) === 2 && is_numeric($split[0]) && is_numeric($split[1])) {
                $ageThresholds[] = [
                    'age' => intval(trim($split[0])),
                    'premium' => floatval(trim($split[1]))
                ];
            }
        }
        
        // Sort by age descending
        usort($ageThresholds, fn($a, $b) => $b['age'] - $a['age']);
        
        // Find applicable premium based on age
        foreach ($ageThresholds as $threshold) {
            if ($age >= $threshold['age']) {
                return $threshold['premium'];
            }
        }

        return $basePremium;
    }

    private function getDependentPosition($entity, $principal): int
    {
        $dependentPosition = 0;
        if (!$principal->dependents) return $dependentPosition;

        foreach ($principal->dependents as $dep) {
            if (in_array($dep->enrollment_status, ['SKIPPED', 'OVERAGE'])) {
                continue;
            }
            
            $dependentPosition++;
            
            if ($dep->id === $entity->id) {
                break;
            }
        }

        return $dependentPosition;
    }

    private function getDependentPercentage(int $dependentPosition, ?int $maxDependents, array $percentMap): float
    {
        if ($maxDependents !== null && $maxDependents > 0) {
            if ($dependentPosition <= $maxDependents) {
                return $percentMap[(string)$dependentPosition] ?? $percentMap['1'] ?? 0;
            } else {
                return $percentMap['REST'] ?? $percentMap['1'] ?? 0;
            }
        }

        return $percentMap[(string)$dependentPosition] ?? $percentMap['REST'] ?? $percentMap['1'] ?? 0;
    }

    // =========================================================================
    // SCVP SPECIFIC HELPER METHODS
    // =========================================================================

    private function getMblDescription($entity, bool $isPrincipal, $principal, $enrollment = null): string
    {
        // Always read from the principal's health insurance
        $source = $isPrincipal ? $entity : $principal;
        $mbl = $source->healthInsurance->principal_mbl ?? null;

        // Fall back to the enrollment-level default MBL if not set on the individual record
        if (empty($mbl)) {
            $mbl = $enrollment->principal_mbl ?? null;
        }

        $mblInt = intval($mbl);

        // Express as "Xk" (e.g. 300000 → "300k", 150000 → "150k")
        if ($mblInt >= 1000 && $mblInt % 1000 === 0) {
            return ($mblInt / 1000) . 'k';
        }

        // Fallback: return the raw value for non-round-thousands amounts
        return (string) $mblInt;
    }

    // =========================================================================
    // ACVP SPECIFIC HELPER METHODS
    // =========================================================================

    private function getPlanType($entity, bool $isPrincipal, $principal, $enrollment): string
    {
        // Get plan from enrollment or health insurance
        if ($enrollment && !empty($enrollment->plan_code)) {
            return $this->extractPlanType($enrollment->plan_code);
        }

        if (!empty($entity->healthInsurance->plan)) {
            return $this->extractPlanType($entity->healthInsurance->plan);
        }

        if (!$isPrincipal && $principal && !empty($principal->healthInsurance->plan)) {
            return $this->extractPlanType($principal->healthInsurance->plan);
        }

        return '';
    }

    private function extractPlanType(string $planData): string
    {
        // If plan data contains comma, extract the plan name (first part)
        if (str_contains($planData, ',')) {
            $planParts = array_map('trim', explode(',', $planData));
            return $planParts[0] ?? '';
        }
        
        return $planData;
    }

    private function getBranchName($entity, bool $isPrincipal, $principal, $enrollment): string
    {
        // Get branch name from enrollment or company
        if ($enrollment && !empty($enrollment->branch_name)) {
            return $enrollment->branch_name;
        }

        // Try to get from company if available
        if ($enrollment && $enrollment->company_id) {
            $company = Company::find($enrollment->company_id);
            return $company->company_name ?? '';
        }

        return '';
    }

    private function getPrincipalPosition($entity, bool $isPrincipal, $principal): string
    {
        // Always return the principal's position for both principal and dependents
        if ($isPrincipal) {
            return $entity->position ?? '';
        } else {
            return $principal->position ?? '';
        }
    }
}
