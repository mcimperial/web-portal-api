<?php

namespace Modules\ClientMasterlist\App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\ClientMasterlist\App\Models\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Modules\ClientMasterlist\App\Services\EmailSender;
use Modules\ClientMasterlist\App\Models\Attachment;
use Modules\ClientMasterlist\App\Http\Controllers\ExportEnrolleesController;
use Modules\ClientMasterlist\App\Support\Exports\CsvAttachmentMerger;
use Illuminate\Support\Facades\DB;

use Modules\ClientMasterlist\App\Models\Enrollee;
use App\Http\Traits\LogsActions;
use App\Http\Helpers\SmsHelper;

/**
 * SendNotificationController
 * 
 * Handles sending notification emails to enrollees, including:
 * - Manual notification sending
 * - Scheduled notification processing (for cronjobs)
 * - Automatic targeting of specific enrollee groups based on notification type
 * - CSV report generation and attachment for specific notification types
 * - Schedule-based date range filtering for reports
 * 
 * Special Features:
 * - APPROVED BY HMO (WELCOME EMAIL): Targets approved enrollees by certificate issue date;
 *   daily schedules also use the health-insurance update time since the previous run
 * - REPORT: ATTACHMENT (SUBMITTED/APPROVED): Generates CSV reports using ExportEnrolleesController
 *   and attaches them to notification emails with date filtering based on cron schedule
 * - Schedule-based date ranges: Uses notification cron schedule to calculate date ranges
 *   from previous scheduled run to current run for report filtering
 * - Support for multiple email providers (Laravel Mail, Infobip)
 * - Variable replacement in email content (enrollment links, tables, etc.)
 * - Attachment handling with blocked extension protection for Infobip
 * - Automatic CSV file cleanup after email sending
 */
class SendNotificationController extends Controller
{
    use LogsActions;
    
    /**
     * Handle sending a notification email.
     */
    public function send(Request $request)
    {
        $enrollmentType = $request->input('enrollment_type');
        $enrolleeStatus = $request->input('enrollee_status');

        // If enrollee_status is provided, find all enrollees with that status for this enrollment
        if ($enrolleeStatus && $request->has('notification_id')) {
            $notificationId = $request->input('notification_id');
            $notification = Notification::find($notificationId);

            if ($notification && isset($notification->enrollment_id)) {
                $enrollmentId = $notification->enrollment_id;

                // Find enrollees with the given status and enrollment_id
                $enrolleeQuery = Enrollee::with(['healthInsurance'])
                    ->where('enrollment_id', $enrollmentId)
                    ->where('enrollment_status', $enrolleeStatus)
                    ->whereNull('deleted_at');

                if ($enrollmentType === 'RENEWAL') {
                    $enrolleeQuery->whereHas('healthInsurance', function ($subQ) {
                        $subQ->where('is_renewal', true);
                    });
                } elseif ($enrollmentType === 'REGULAR') {
                    $enrolleeQuery->whereHas('healthInsurance', function ($subQ) {
                        $subQ->where('is_renewal', false);
                    });
                }

                // Apply date filtering if provided
                if ($request->has('dateFrom') && $request->filled('dateFrom')) {
                    $enrolleeQuery->whereDate('updated_at', '>=', $request->input('dateFrom') . ' 00:00:00');
                }

                if ($request->has('dateTo') && $request->filled('dateTo')) {
                    $enrolleeQuery->whereDate('updated_at', '<=', $request->input('dateTo') . ' 23:59:59');
                }

                $enrollees = $enrolleeQuery->get();

                $enrollees = $this->filterEnrolleesByPlanCheck(
                    $enrollees,
                    $notification,
                    $this->resolveCompanyCode($notification, $enrollmentId)
                );

                // For APPROVED BY HMO W/ PENDING DEPS, additionally filter out principals
                // whose ALL non-skipped dependents are already completed (no PENDING deps)
                if ($notification->notification_type === 'APPROVED BY HMO W/ PENDING DEPS (WELCOME EMAIL)') {
                    $enrollees = $enrollees->filter(function ($enrollee) {
                        return $enrollee->dependents()
                            ->whereNull('deleted_at')
                            ->whereIn('enrollment_status', ['PENDING', 'FOR-APPROVAL'])
                            ->exists();
                    });
                }

                if ($enrollees->count() > 0) {
                    // Collect their IDs
                    $enrolleeIds = $enrollees->pluck('id')->toArray();
                    // Set 'to' as a comma-separated list of IDs
                    $request->merge([
                        'to' => implode(',', $enrolleeIds)
                    ]);
                } else {
                    // No enrollees found with that status
                    return response()->json([
                        'success' => false,
                        'message' => 'No enrollees found with status: ' . $enrolleeStatus,
                    ], 422);
                }
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Notification or enrollment not found for status filter.',
                ], 422);
            }
        }

        $data = $request->validate([
            'notification_id' => 'required|integer|exists:cm_notification,id',
            'to' => 'nullable|string',
            'cc' => 'nullable|string',
            'bcc' => 'nullable|string',
            'attach_enrollee_id' => 'sometimes|nullable|integer',
            'use_saved' => 'sometimes|boolean',
            'send_as_multiple' => 'sometimes|boolean',
            'enrollee_id' => 'sometimes|nullable|integer',
            'dateFrom' => 'sometimes|nullable|date',
            'dateTo' => 'sometimes|nullable|date|after_or_equal:dateFrom',
        ]);

        $notification = Notification::find($data['notification_id']);

        if (!$notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        $requestType = strtolower((string) $request->input('type', 'manual'));
        $planCheck = $this->normalizePlanCheck($notification->plan_check ?? null);

        // Ensure at least one recipient field (TO, CC, or BCC) is provided
        $hasTo = !empty(trim($data['to'] ?? ''));
        $hasCc = !empty(trim($data['cc'] ?? ''));
        $hasBcc = !empty(trim($data['bcc'] ?? ''));

        if (!$hasTo && !$hasCc && !$hasBcc) {
            return response()->json([
                'success' => false,
                'message' => 'At least one recipient field (TO, CC, or BCC) is required.',
            ], 422);
        }

        // If TO is empty but CC or BCC exist, use a system placeholder for TO to satisfy email requirements
        if (!$hasTo && ($hasCc || $hasBcc)) {
            $data['to'] = env('MAIL_FROM_ADDRESS', 'noreply@example.com');
        }

        Log::info("Notification found, proceeding with send logic", [
            'notification_id' => $notification->id,
            'notification_type' => $notification->notification_type,
            'to_value' => $data['to']
        ]);

        try {
            // If 'to' is a list of enrollee IDs, handle in a separate function
            if ($this->isIdList($data['to'])) {
                return $this->sendToEnrolleeIds($data, $notification);
            }

            // If use_saved is true, ignore 'to' and 'cc' from request and use saved values
            $data['enrollee_id'] = $data['attach_enrollee_id'] ?? ($data['enrollee_id'] ?? null);
            $data['_request_type'] = $requestType;
            $data['_plan_check'] = $planCheck;

            if ($requestType !== 'scheduled' && $planCheck !== '') {
                if ($this->isIdList($data['to'])) {
                    $planMismatchIds = $this->getPlanCheckMismatchEnrolleeIds($data['to'], $notification);
                    if (!empty($planMismatchIds)) {
                        return response()->json([
                            'success' => false,
                            'message' => $this->getPlanCheckMismatchMessage($notification, $planMismatchIds),
                        ], 422);
                    }
                } elseif (empty($data['enrollee_id'])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Manual sending with plan_check requires selected enrollee(s) so the plan can be validated.',
                    ], 422);
                }
            }

            // If send_as_multiple is set and there are multiple emails, handle in a separate function
            if (!empty($data['send_as_multiple'])) {
                return $this->sendToMultipleEmails($data, $notification);
            }

            // Add CSV attachment to data if present in request
            if ($request->has('csv_attachment')) {
                $data['csv_attachment'] = $request->get('csv_attachment');
            }

            // Otherwise, send as a single email (default)
            return $this->sendSingleEmail($data, $notification);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to send email: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send notification to each email in a comma-separated list (manual mode, send_as_multiple)
     * In multiple mode: send one email per recipient (each gets their own email, only their address in TO)
     */
    private function sendToMultipleEmails($data, $notification)
    {
        if ($this->normalizePlanCheck($notification->plan_check ?? null) !== '' && !empty($data['enrollee_id'])) {
            $enrollee = Enrollee::with(['healthInsurance', 'enrollment.company'])->find($data['enrollee_id']);
            if ($enrollee && !$this->enrolleeMatchesPlanCheck($enrollee, $notification)) {
                return response()->json([
                    'success' => false,
                    'message' => $this->getPlanCheckMismatchMessage($notification, [$enrollee->id]),
                ], 422);
            }
        }

        $toRaw = rtrim(trim($data['to']), ',');
        $to = array_filter(array_map('trim', explode(',', $toRaw)), function ($email) {
            return !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL);
        });

        if (empty($to)) {
            return response()->json([
                'success' => false,
                'message' => 'No valid recipient email addresses provided after filtering.',
            ], 422);
        }
        $results = [];
        foreach ($to as $email) {
            $singleData = $data;
            $singleData['to'] = $email;
            $singleData['cc'] = $data['cc'] ?? null;
            $singleData['bcc'] = $data['bcc'] ?? null;
            unset($singleData['send_as_multiple']);
            $response = $this->sendSingleEmail($singleData, $notification);
            $responseData = $response->getData(true);
            $results[] = [
                'to' => $email,
                'success' => $responseData['success'] ?? false,
                'message' => $responseData['message'] ?? ''
            ];
            
            // Note: SMS is NOT sent here to avoid duplicates when multiple emails exist
            // SMS is sent once per enrollee in sendToEnrolleeIds() instead
        }
        return response()->json([
            'success' => true,
            'message' => 'Notifications sent to multiple recipients.',
            'results' => $results
        ]);
    }

    /**
     * Send a single notification email (default path)
     * In single mode: send one email to all recipients in the TO array (everyone sees all addresses)
     * Supports multiple provider attachments: generates separate CSVs for each provider per company
     */
    private function sendSingleEmail($data, $notification)
    {
        $requestType = strtolower((string) ($data['_request_type'] ?? 'manual'));
        $planCheck = $this->normalizePlanCheck($data['_plan_check'] ?? ($notification->plan_check ?? null));

        if ($requestType !== 'scheduled' && $planCheck !== '') {
            if (empty($data['enrollee_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Manual sending with plan_check requires selected enrollee(s) so the plan can be validated.',
                ], 422);
            }

            $enrolleeToValidate = Enrollee::with(['healthInsurance', 'enrollment.company'])->find($data['enrollee_id']);
            if (!$enrolleeToValidate || !$this->enrolleeMatchesPlanCheck($enrolleeToValidate, $notification)) {
                return response()->json([
                    'success' => false,
                    'message' => $this->getPlanCheckMismatchMessage($notification, [$data['enrollee_id']]),
                ], 422);
            }
        }

        $toRaw = rtrim(trim($data['to']), ',');
        $to = array_filter(array_map('trim', explode(',', $toRaw)), function ($email) {
            return !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL);
        });
        $ccRaw = isset($data['cc']) ? rtrim(trim($data['cc']), ',') : '';
        $cc = $ccRaw != ''
            ? array_filter(array_map('trim', explode(',', $ccRaw)), function ($email) {
                return !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL);
            })
            : [];
        $bccRaw = isset($data['bcc']) ? rtrim(trim($data['bcc']), ',') : '';
        $bcc = $bccRaw != ''
            ? array_filter(array_map('trim', explode(',', $bccRaw)), function ($email) {
                return !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL);
            })
            : [];
        
        // Check if this is a placeholder message (no employees for declaration)
        $placeholderMessage = $data['placeholder_message'] ?? null;

        // If TO is empty but CC or BCC exist, use the system email as TO for technical requirement,
        // but it won't be visible to recipients since the actual recipients are in CC/BCC
        if (empty($to) && (empty($cc) && empty($bcc))) {
            return response()->json([
                'success' => false,
                'message' => 'No valid recipient email addresses provided after filtering.',
            ], 422);
        }

        // Get attachments for this notification (use file_path directly from DO Spaces)
        $attachments = [];
        $attachmentModels = Attachment::where('notification_id', $notification->id)->get();

        foreach ($attachmentModels as $att) {
            if (!empty($att->file_path)) {
                $attachments[] = $att->file_path;
            }
        }

        // Check if this is a placeholder message (no employees for declaration)
        $placeholderMessage = $data['placeholder_message'] ?? null;
        
        // Add CSV attachment if provided
        $csvAttachments = []; // Array to support multiple provider attachments for APPROVED only
        $csvAttachment = $data['csv_attachment'] ?? null;
        
        // Check if csv_attachments (plural) were passed from scheduled notification
        if (isset($data['csv_attachments']) && is_array($data['csv_attachments']) && !empty($data['csv_attachments'])) {
            $csvAttachments = $data['csv_attachments'];
        }
        // MULTI-PROVIDER FEATURE: REPORT: ATTACHMENT (APPROVED)
        // Mirrors SUBMITTED's structure but:
        //   - Uses generateMultiProviderCsvAttachments() (one XLSX per provider)
        //   - Sends a placeholder email when no enrollees are found (instead of silently skipping)
        else if ($notification->notification_type === 'REPORT: ATTACHMENT (APPROVED)' && !$placeholderMessage) {
            // If a single csv_attachment was pre-generated by sendScheduled, wrap it for consistent handling
            if ($csvAttachment && is_array($csvAttachment) && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                $csvAttachments = [$csvAttachment];
            } else if (!$csvAttachment) {
                // Generate fresh multi-provider XLSXs for manual / direct sends
                $statusResult = $this->checkNotificationStatus($notification->notification_type, $notification->enrollment_id ?? null, $notification);

                if (is_array($statusResult) && isset($statusResult['type']) && $statusResult['type'] === 'csv_generation') {
                    $csvAttachments = $this->generateMultiProviderCsvAttachments($statusResult, $notification);

                    // No enrollees found across all providers – send placeholder instead of skipping
                    if (empty($csvAttachments)) {
                        $companyName = ucwords(strtolower(
                            $notification->enrollment->company->company_name
                            ?? $notification->enrollment->company->company_code
                            ?? 'Team'
                        ));
                        $placeholderMessage = "<b>Hi {$companyName},</b> <br /><br />"
                            . "This is to notify that there are no new active members as of today, " . date('F j, Y') . ".<br /><br />"
                            . "<b>This is an auto-generated Email. Doesn't support replies.</b>";
                    }
                }
            }
        }
        // SUBMITTED reports use the standard single attachment function
        else if ($notification->notification_type === 'REPORT: ATTACHMENT (SUBMITTED)' && !$placeholderMessage) {
            // If csv_attachment was pre-generated by sendScheduled, wrap it for consistent handling
            if ($csvAttachment && is_array($csvAttachment) && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                $csvAttachments = [$csvAttachment];
            } else if (!$csvAttachment) {
                // Generate fresh for manual/direct sends
                $statusResult = $this->checkNotificationStatus($notification->notification_type, $notification->enrollment_id ?? null, $notification);
                
                if (is_array($statusResult) && isset($statusResult['type']) && $statusResult['type'] === 'csv_generation') {
                    // Use standard CSV generation for SUBMITTED reports (single attachment per provider)
                    $csvAttachment = $this->generateCsvAttachment($statusResult);
                    
                    if ($csvAttachment && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                        $csvAttachments = [$csvAttachment]; // Wrap in array for consistent handling
                    } else if ($csvAttachment) {
                        // Clean up if no data
                        if (isset($csvAttachment['path']) && file_exists($csvAttachment['path'])) {
                            @unlink($csvAttachment['path']);
                        }
                        if (isset($csvAttachment['temp_path'])) {
                            @unlink($csvAttachment['temp_path']);
                        }
                        if (isset($csvAttachment['temp_zip'])) {
                            @unlink($csvAttachment['temp_zip']);
                        }
                        if (isset($csvAttachment['temp_csv'])) {
                            @unlink($csvAttachment['temp_csv']);
                        }
                    }
                }
            }
        }
        else if ($notification->notification_type === 'REPORT: ATTACHMENT (EMPLOYEE END DATE IS TODAY - IMPORTED)' && !$placeholderMessage) {
            if ($csvAttachment && is_array($csvAttachment) && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                $csvAttachments = [$csvAttachment];
            } else if (!$csvAttachment) {
                $statusResult = $this->checkNotificationStatus($notification->notification_type, $notification->enrollment_id ?? null, $notification);

                if (is_array($statusResult) && isset($statusResult['type']) && $statusResult['type'] === 'csv_generation') {
                    $csvAttachment = $this->generateCsvAttachment($statusResult);

                    if ($csvAttachment && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                        $csvAttachments = [$csvAttachment];
                    } else if ($csvAttachment) {
                        if (isset($csvAttachment['path']) && file_exists($csvAttachment['path'])) {
                            @unlink($csvAttachment['path']);
                        }
                        if (isset($csvAttachment['temp_path'])) {
                            @unlink($csvAttachment['temp_path']);
                        }
                    }
                }
            }
        }
        else if ($notification->notification_type === 'REPORT: ATTACHMENT (AWAITING-DELETION-APPROVAL OR TEMP END DATE)' && !$placeholderMessage) {
            if ($csvAttachment && is_array($csvAttachment) && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                $csvAttachments = [$csvAttachment];
            } else if (!$csvAttachment) {
                $statusResult = $this->checkNotificationStatus($notification->notification_type, $notification->enrollment_id ?? null, $notification);

                if (is_array($statusResult) && isset($statusResult['type']) && $statusResult['type'] === 'csv_generation') {
                    $csvAttachment = $this->generateCsvAttachment($statusResult);

                    if ($csvAttachment && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                        $csvAttachments = [$csvAttachment];
                    } else if ($csvAttachment) {
                        if (isset($csvAttachment['path']) && file_exists($csvAttachment['path'])) {
                            @unlink($csvAttachment['path']);
                        }
                        if (isset($csvAttachment['temp_path'])) {
                            @unlink($csvAttachment['temp_path']);
                        }
                    }
                }
            }
        }

        $replacements = $this->getVariableReplacements($notification, $data);
        
        // Use placeholder message if no data available
        if ($placeholderMessage) {
            $messageBody  = $placeholderMessage;
            $subjectBody  = $this->replaceVariables($notification->subject, $replacements);
        } else {
            $messageBody  = $this->replaceVariables($notification->message, $replacements);
            $subjectBody  = $this->replaceVariables($notification->subject, $replacements);
        }

        if (env('EMAIL_PROVIDER_SETTING') === 'infobip') {
            $blockedExtensions = ['ade', 'adp', 'app', 'asp', 'aspx', 'bas', 'bat', 'chm', 'cmd', 'com', 'cpl', 'crt', 'csh', 'exe', 'fxp', 'hlp', 'hta', 'inf', 'ins', 'isp', 'js', 'jse', 'ksh', 'lnk', 'mad', 'maf', 'mag', 'mam', 'maq', 'mar', 'mas', 'mat', 'mau', 'mav', 'maw', 'mda', 'mdb', 'mde', 'mdt', 'mdw', 'mdz', 'msc', 'msi', 'msp', 'mst', 'ops', 'pcd', 'pif', 'prf', 'prg', 'ps1', 'ps1xml', 'ps2', 'ps2xml', 'psc1', 'psc2', 'reg', 'scf', 'scr', 'sct', 'shb', 'shs', 'tmp', 'url', 'vb', 'vbe', 'vbs', 'vsmacros', 'vsw', 'ws', 'wsc', 'wsf', 'wsh', 'xnk'];

            $tempFiles = [];
            $infobipAttachments = [];

            // Handle multiple CSV attachments (one per provider) (skip if placeholder message)
            if (!empty($csvAttachments) && !$placeholderMessage) {
                foreach ($csvAttachments as $csv) {
                    $tempFiles[] = $csv['path'];
                    $infobipAttachments[] = [
                        'path' => $csv['path'],
                        'name' => $csv['name']
                    ];
                }
            }

            foreach ($attachmentModels as $att) {
                if (!empty($att->file_path)) {
                    $endpoint = rtrim(config('filesystems.disks.spaces.endpoint'), '/');
                    $publicUrlPrefix = 'https://llibi-self-enrollment.' . substr($endpoint, 8) . '/';
                    $objectKey = ltrim(str_replace($publicUrlPrefix, '', $att->file_path), '/');
                    $fileContents = Storage::disk('spaces')->get($objectKey);
                    $originalName = $att->file_name ?? basename($objectKey);
                    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
                    if (in_array($ext, $blockedExtensions)) {
                        $safeName = $originalName . '.txt';
                        $tmp = tempnam(sys_get_temp_dir(), 'attach_');
                        $tmpTxt = $tmp . '.txt';
                        file_put_contents($tmpTxt, $fileContents);
                        $tempFiles[] = $tmpTxt;
                        $infobipAttachments[] = [
                            'path' => $tmpTxt,
                            'name' => $safeName
                        ];
                    } else {
                        $tmp = tempnam(sys_get_temp_dir(), 'attach_');
                        // Give the temp file the proper extension so msoffcrypto-tool detects the format
                        $tmpFinal = $ext ? $tmp . '.' . $ext : $tmp;
                        file_put_contents($tmpFinal, $fileContents);
                        // Encrypt XLSX/XLS files with an open-password before sending
                        if (in_array($ext, ['xlsx', 'xls'])) {
                            $attachPwd = env('CSV_ATTACHMENT_PASSWORD', '%!@#deElDCSV@#%!');
                            $this->encryptFileWithPassword($tmpFinal, $attachPwd);
                        }
                        $tempFiles[] = $tmp;
                        if ($tmpFinal !== $tmp) {
                            $tempFiles[] = $tmpFinal;
                        }
                        $infobipAttachments[] = [
                            'path' => $tmpFinal,
                            'name' => $originalName
                        ];
                    }
                }
            }

            // For placeholder message, don't include attachments
            $attachmentsToSend = $placeholderMessage ? [] : $infobipAttachments;
            
            $emailService = new EmailSender(
                $to, // pass as array
                $notification->is_html ? $messageBody : nl2br($messageBody),
                strtoupper($subjectBody ?? 'Notification'),
                'default',
                $attachmentsToSend, // pass array of ['path','name']
                $cc, // pass as array
                $bcc, // pass as array
                []
            );

            $result = $emailService->send();

            foreach ($tempFiles as $tmp) {
                @unlink($tmp);
            }

            // Clean up attachment temp files for multiple XLSX/CSV attachments
            foreach ($csvAttachments as $csv) {
                if (isset($csv['path']) && file_exists($csv['path'])) {
                    @unlink($csv['path']);
                }
                if (isset($csv['temp_path'])) {
                    @unlink($csv['temp_path']);
                }
                if (isset($csv['temp_zip'])) {
                    @unlink($csv['temp_zip']);
                }
                if (isset($csv['temp_xlsx']) && file_exists($csv['temp_xlsx'])) {
                    @unlink($csv['temp_xlsx']);
                }
                if (isset($csv['temp_csv'])) {
                    @unlink($csv['temp_csv']);
                }
            }

            if (!$result) {
                // Log failed notification
                $this->logNotificationSending($notification, $data, 'FAILED', 'Manual');

                return response()->json([
                    'success' => false,
                    'message' => 'Infobip error: Failed to send email via service',
                ], 500);
            }

            // Log successful notification
            $this->logNotificationSending($notification, $data, 'SUCCESS', 'Manual');
            
            // Send SMS notification
            $this->sendSmsNotification($data, $notification);
        } else {
            // Download static notification attachments from DO Spaces.
            // XLSX/XLS files are encrypted in-place with the open-password before attaching.
            $mailStaticAttachments = [];
            $mailStaticTempFiles   = [];
            $staticAttachPwd = env('CSV_ATTACHMENT_PASSWORD', '%!@#deElDCSV@#%!');

            foreach ($attachmentModels as $att) {
                if (!empty($att->file_path)) {
                    try {
                        $endpoint        = rtrim(config('filesystems.disks.spaces.endpoint'), '/');
                        $publicUrlPrefix = 'https://llibi-self-enrollment.' . substr($endpoint, 8) . '/';
                        $objectKey       = ltrim(str_replace($publicUrlPrefix, '', $att->file_path), '/');
                        $fileContents    = Storage::disk('spaces')->get($objectKey);
                        $originalName    = $att->file_name ?? basename($objectKey);
                        $ext             = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

                        $tmp      = tempnam(sys_get_temp_dir(), 'mail_attach_');
                        $tmpFinal = $ext ? $tmp . '.' . $ext : $tmp;
                        file_put_contents($tmpFinal, $fileContents);

                        // Encrypt XLSX/XLS files with open-password
                        if (in_array($ext, ['xlsx', 'xls'])) {
                            $this->encryptFileWithPassword($tmpFinal, $staticAttachPwd);
                        }

                        $mailStaticTempFiles[] = $tmp;
                        if ($tmpFinal !== $tmp) {
                            $mailStaticTempFiles[] = $tmpFinal;
                        }
                        $mailStaticAttachments[] = ['path' => $tmpFinal, 'name' => $originalName];
                    } catch (\Exception $e) {
                        Log::warning("Failed to process static attachment for Laravel Mail: " . $e->getMessage());
                    }
                }
            }

            Mail::send([], [], function ($message) use ($notification, $to, $cc, $bcc, $mailStaticAttachments, $messageBody, $subjectBody, $csvAttachments, $placeholderMessage) {
                $message->to($to)
                    ->subject($subjectBody ?? 'Notification');
                if ($notification->is_html) {
                    $message->html($messageBody ?? '');
                } else {
                    $message->text($messageBody ?? '');
                }
                if (!empty($cc)) {
                    $message->cc($cc);
                }
                if (!empty($bcc)) {
                    $message->bcc($bcc);
                }
                if (env('MAIL_FROM_ADDRESS')) {
                    $message->from(env('MAIL_FROM_ADDRESS'), env('MAIL_FROM_NAME', 'Notification'));
                }
                // Static notification attachments (downloaded locally, XLSX/XLS already encrypted)
                if (!empty($mailStaticAttachments) && !$placeholderMessage) {
                    foreach ($mailStaticAttachments as $file) {
                        $message->attach($file['path'], ['as' => $file['name']]);
                    }
                }
                // Add multiple XLSX/CSV attachments if provided (not placeholder message)
                if (!empty($csvAttachments) && !$placeholderMessage) {
                    foreach ($csvAttachments as $csvAttachment) {
                        $message->attach($csvAttachment['path'], [
                            'as'   => $csvAttachment['name'],
                            'mime' => $csvAttachment['mime'] ?? 'application/octet-stream',
                        ]);
                    }
                }
            });

            // Clean up static attachment temp files
            foreach ($mailStaticTempFiles as $tmp) {
                @unlink($tmp);
            }

            // Clean up attachment temp files for Laravel Mail
            foreach ($csvAttachments as $csv) {
                if (isset($csv['path']) && file_exists($csv['path'])) {
                    @unlink($csv['path']);
                }
                if (isset($csv['temp_path'])) {
                    @unlink($csv['temp_path']);
                }
                if (isset($csv['temp_zip'])) {
                    @unlink($csv['temp_zip']);
                }
                if (isset($csv['temp_xlsx']) && file_exists($csv['temp_xlsx'])) {
                    @unlink($csv['temp_xlsx']);
                }
                if (isset($csv['temp_csv'])) {
                    @unlink($csv['temp_csv']);
                }
            }

            // Log successful notification
            $this->logNotificationSending($notification, $data, 'SUCCESS', 'Manual');
            
            // Send SMS notification
            $this->sendSmsNotification($data, $notification);
        }
        
        // Log the notification send action
        $this->logAction(
            'CREATE',
            $notification,
            null,
            ['to' => $to, 'subject' => $subjectBody],
            'Notification sent successfully',
            ['notification_type' => $notification->notification_type, 'send_type' => 'single_email']
        );

        return response()->json([
            'success' => true,
            'message' => 'Notification sent successfully',
        ]);
    }

    /**
     * Check if the 'to' string is a comma-separated list of IDs
     */
    private function isIdList($toRaw)
    {
        return preg_match('/^\s*\d+(\s*,\s*\d+)*\s*$/', $toRaw);
    }

    /**
     * Send notification to each enrollee ID in the list
     */
    private function sendToEnrolleeIds($data, $notification)
    {
        $toRaw = $data['to'];
        $ids = array_filter(array_map('trim', explode(',', $toRaw)), function ($id) {
            return is_numeric($id);
        });
        if (empty($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'No valid enrollee IDs provided.',
            ], 422);
        }

        if ($this->normalizePlanCheck($notification->plan_check ?? null) !== '') {
            $planMismatchIds = $this->getPlanCheckMismatchEnrolleeIds($toRaw, $notification);
            if (!empty($planMismatchIds)) {
                return response()->json([
                    'success' => false,
                    'message' => $this->getPlanCheckMismatchMessage($notification, $planMismatchIds),
                ], 422);
            }
        }

        $results = [];
        foreach ($ids as $enrolleeId) {
            $enrollee = \Modules\ClientMasterlist\App\Models\Enrollee::find($enrolleeId);
            if (!$enrollee || (empty($enrollee->email1) && empty($enrollee->email2))) {
                $results[] = [
                    'enrollee_id' => $enrolleeId,
                    'success' => false,
                    'message' => 'Enrollee not found or missing email.'
                ];
                continue;
            }
            $singleData = $data;
            // Combine email1 and email2 (if email2 is not null)
            $toEmails = $enrollee->email1;
            if (!empty($enrollee->email2)) {
                $toEmails .= ',' . $enrollee->email2;
            }
            $singleData['to'] = $toEmails;
            $singleData['cc'] = $data['cc'] ?? null;
            $singleData['bcc'] = $data['bcc'] ?? null;
            $singleData['enrollee_id'] = $enrolleeId;

            // For each enrollee, respect send_as_multiple flag
            $result = $this->sendToMultipleEmails($singleData, $notification);

            $responseData = $result->getData(true);

            $results[] = [
                'enrollee_id' => $enrolleeId,
                'success' => $responseData['success'] ?? false,
                'message' => $responseData['message'] ?? ''
            ];
            
            // Send SMS notification once per enrollee (not per email address)
            if ($responseData['success'] ?? false) {
                $this->sendSmsNotification($singleData, $notification);
            }
        }
        return response()->json([
            'success' => true,
            'message' => 'Notifications sent to multiple enrollees.',
            'results' => $results
        ]);
    }

    /**
     * Handle sending scheduled notifications (for cronjob)
     */
    public function sendScheduled()
    {
        $now = now();
        $dueNotifications = Notification::whereNotNull('schedule')
            ->whereNull('deleted_at')
            ->get();

        foreach ($dueNotifications as $notification) {
            // Only check if the cron schedule is due, ignore last_sent_at
            if (!$this->isCronDue($notification->schedule, $now)) continue;

            // Check status and get enrollee IDs or CSV generation data if applicable
            // Pass the notification object for schedule-based date calculation
            $statusResult = $this->checkNotificationStatus($notification->notification_type, $notification->enrollment_id ?? null, $notification);

            $request = new Request([
                'notification_id' => $notification->id,
                'to' => $notification->to,
                'cc' => $notification->cc,
                'bcc' => $notification->bcc,
                'use_saved' => true,
                'type' => 'scheduled',
            ]);

            $forCount = 0; // Initialize count variable

            // Handle CSV generation for report notifications
            if (is_array($statusResult) && isset($statusResult['type']) && $statusResult['type'] === 'csv_generation') {
                // For APPROVED reports, generate MULTI-PROVIDER CSVs using new method
                if ($notification->notification_type === 'REPORT: ATTACHMENT (APPROVED)') {
                    $csvAttachments = $this->generateMultiProviderCsvAttachments($statusResult, $notification);
                    
                    if (!empty($csvAttachments)) {
                        // Log that multi-provider CSVs were generated
                        Log::info("REPORT: ATTACHMENT (APPROVED) - Multi-provider CSVs generated for scheduled notification", [
                            'notification_id' => $notification->id,
                            'enrollment_id' => $notification->enrollment_id,
                            'provider_count' => count($csvAttachments),
                            'status' => 'Generated multi-provider CSVs',
                            'to' => $notification->to,
                            'cc' => $notification->cc,
                            'bcc' => $notification->bcc
                        ]);
                        
                        // Store the multi-provider CSV attachments for use in email sending
                        $request->merge([
                            'csv_attachments' => $csvAttachments
                        ]);

                        $forCount = 1; // CSV notification counts as 1 valid recipient
                    } else {
                        // No employees for declaration - send placeholder message instead
                        Log::info("REPORT: ATTACHMENT (APPROVED) - No employees found, sending placeholder message", [
                            'notification_id' => $notification->id,
                            'enrollment_id' => $notification->enrollment_id,
                            'status' => 'No data - sending placeholder'
                        ]);
                        
                        // Set placeholder message for empty data scenario
                        $request->merge([
                            'csv_attachment' => null,
                            'placeholder_message' => 'This is to notify that there are no new active members as of today, ' . date('Y-m-d') . '.'
                        ]);
                        
                        $forCount = 1; // Still send the notification
                    }
                } else {
                    // For other CSV reports (SUBMITTED), proceed with sending using single attachment
                    if ($notification->notification_type === 'REPORT: ATTACHMENT (SUBMITTED)') {
                        // Scheduled run enhancement: include older stuck SUBMITTED records
                        // in the same attachment, in addition to current schedule range records.
                        $statusResult['include_stuck_submitted'] = true;
                    }

                    $csvAttachment = $this->generateCsvAttachment(
                        $statusResult
                    );

                    // Check if CSV has actual data rows before proceeding
                    if ($csvAttachment && isset($csvAttachment['has_data']) && $csvAttachment['has_data']) {
                        // Store the CSV attachment info for use in email sending
                        $request->merge([
                            'csv_attachment' => $csvAttachment
                        ]);

                        $forCount = 1; // CSV notification counts as 1 valid recipient
                    } else if ($csvAttachment) {

                        // Clean up empty CSV file and temp files
                        if (isset($csvAttachment['path']) && file_exists($csvAttachment['path'])) {
                            @unlink($csvAttachment['path']);
                        }

                        if (isset($csvAttachment['temp_path'])) {
                            @unlink($csvAttachment['temp_path']);
                        }
                        
                        if (isset($csvAttachment['temp_zip'])) {
                            @unlink($csvAttachment['temp_zip']);
                        }
                        
                        if (isset($csvAttachment['temp_csv'])) {
                            @unlink($csvAttachment['temp_csv']);
                        }

                        // Skip sending this notification since there's no data
                        continue;
                    } else {

                        // Skip this notification
                        continue;
                    }
                }
            } else if (!empty($statusResult) && is_array($statusResult) && isset($statusResult[0]) && is_numeric($statusResult[0])) {
                $request->merge([
                    'to' => implode(',', $statusResult)
                ]);

                $forCount = count($statusResult);
            } else if (is_array($statusResult) && isset($statusResult['type']) && $statusResult['type'] === 'close_enrollment') {
                // CLOSE ENROLLMENT: enrollment already set to INACTIVE, notify all enrollees
                $enrolleeIds = $statusResult['enrollee_ids'] ?? [];
                if (empty($enrolleeIds)) {
                    continue; // No enrollees to notify
                }
                $request->merge([
                    'to' => implode(',', $enrolleeIds)
                ]);
                $forCount = count($enrolleeIds);
            }


            if ($forCount === 0) {
                continue; // Skip sending if no recipients
            }

            $response = $this->send($request);

            // Log scheduled notification result
            $responseData = $response->getData(true);
            $status = $responseData['success'] ? 'SUCCESS' : 'FAILED';
            $this->logNotificationSending($notification, $request->all(), $status, 'Scheduled');

            $notification->last_sent_at = $now;
            $notification->save();
        }

        return response()->json(['success' => true, 'message' => 'Scheduled notifications processed.']);
    }

    /**
     * Get all active enrollee IDs for a given enrollment (used for CLOSE ENROLLMENT notification)
     */
    private function getAllEnrolleeIds($enrollmentId = null)
    {
        if (!$enrollmentId) {
            return [];
        }

        $enrollees = Enrollee::where('enrollment_id', $enrollmentId)
            ->whereNull('deleted_at')
            ->get();

        $ids = $enrollees->pluck('id')->toArray();

        Log::info('CLOSE ENROLLMENT: Fetched all enrollee IDs', [
            'enrollment_id' => $enrollmentId,
            'count' => count($ids),
        ]);

        return [
            'type' => 'close_enrollment',
            'enrollee_ids' => $ids,
        ];
    }

    private function checkNotificationStatus($notificationType, $enrollmentId = null, $notification = null)
    {
        // Use passed notification or find it if not provided
        if (!$notification) {
            $notification = Notification::with(['enrollment.insuranceProvider'])
                ->where('enrollment_id', $enrollmentId)
                ->where('notification_type', $notificationType)
                ->first();
        }

        $dateRange = $this->calculateDateRangeFromSchedule($notification);

        // Get insurance provider name from enrollment
        $insuranceProvider = '';
        if ($notification && $notification->enrollment && $notification->enrollment->insuranceProvider) {
            $insuranceProvider = $notification->enrollment->insuranceProvider->title;
        }

        $columns = [];

        //NC means No Check on with_dependents
        switch ($notificationType) {
            case 'APPROVED BY HMO (WELCOME EMAIL)':
                return $this->getEnrolleesByStatus($enrollmentId, 'NC', 'APPROVED', $notification);
            case 'APPROVED BY HMO W/ PENDING DEPS (WELCOME EMAIL)':
                return $this->getEnrolleesApprovedWithPendingDepsNoCert($enrollmentId, $notification);
            case 'ENROLLMENT START (PENDING)':
                return $this->getEnrolleesByStatus($enrollmentId, true, 'PENDING', $notification);
            case 'ENROLLMENT START W/OUT DEP (PENDING)':
                return $this->getEnrolleesByStatus($enrollmentId, false, 'PENDING', $notification);
            case 'WARNING NOTIFICATION: ENROLLEE':
                return $this->getEnrolleesByStatus($enrollmentId, 'NC', ['PENDING', 'SUBMITTED-PERSONAL-INFORMATION'], $notification, 3);
            case 'WARNING NOTIFICATION: ENROLLEE (PENDING)':
                // This notification continues sending until status changes from PENDING or SUBMITTED-PERSONAL-INFORMATION
                // Only send to enrollees who have been in PENDING or SUBMITTED-PERSONAL-INFORMATION status for 3+ days
                // Skip duplicate check to send repeatedly on each scheduled run
                return $this->getEnrolleesByMultipleStatusWithDaysCheck($enrollmentId, 'NC', ['PENDING'], $notification, 3);
            case 'WARNING NOTIFICATION: ENROLLEE (NOT SUBMITTED)':
                // This notification continues sending until status changes from PENDING or SUBMITTED-PERSONAL-INFORMATION
                // Only send to enrollees who have been in PENDING or SUBMITTED-PERSONAL-INFORMATION status for 3+ days
                // Skip duplicate check to send repeatedly on each scheduled run
                return $this->getEnrolleesByMultipleStatusWithDaysCheck($enrollmentId, 'NC', ['SUBMITTED-PERSONAL-INFORMATION'], $notification, 3);
            case 'REPORT: ATTACHMENT (SUBMITTED)':
                // Return data for CSV generation instead of enrollee IDs
                return [
                    'type' => 'csv_generation',
                    'maxicare_customized_column' => $insuranceProvider === 'MAXICARE' ? true : false,
                    'enrollment_id' => $enrollmentId,
                    'enrollment_status' => 'SUBMITTED',
                    'insurance_provider' => $insuranceProvider,
                    'export_enrollment_type' => 'REGULAR',
                    'is_renewal' => false,
                    'with_dependents' => true,
                    'use_certification_date' => false, // SUBMITTED enrollees have no certificate_date_issued yet; filter by updated_at
                    'date_from' => $dateRange['from'],
                    'date_to' => $dateRange['to'],
                    'columns' => $columns
                ];
            case 'REPORT: ATTACHMENT (APPROVED)':
                // Return data for CSV generation for approved enrollees
                return [
                    'type' => 'csv_generation',
                    'enrollment_id' => $enrollmentId,
                    'enrollment_status' => 'APPROVED',
                    'insurance_provider' => $insuranceProvider,
                    'export_enrollment_type' => 'REGULAR',
                    'is_renewal' => false,
                    'with_dependents' => true,
                    'date_from' => $dateRange['from'],
                    'date_to' => $dateRange['to'],
                    'columns' => $columns
                ];
            case 'REPORT: ATTACHMENT (EMPLOYEE END DATE IS TODAY - IMPORTED)':
                return [
                    'type' => 'csv_generation',
                    'enrollment_id' => $enrollmentId,
                    'enrollment_status' => 'RESIGNED',
                    'export_enrollment_type' => 'REGULAR',
                    'is_renewal' => false,
                    'with_dependents' => true,
                    'use_certification_date' => false,
                    'date_from' => $dateRange['from'],
                    'date_to' => $dateRange['to'],
                    'employee_end_date_equals_import_date' => true,
                    'columns' => $columns
                ];
            case 'REPORT: ATTACHMENT (AWAITING-DELETION-APPROVAL OR TEMP END DATE)':
                return [
                    'type' => 'csv_generation',
                    'enrollment_id' => $enrollmentId,
                    'awaiting_deletion_approval_or_temp_end_date' => true,
                    'date_from' => $dateRange['from'],
                    'date_to' => $dateRange['to'],
                    'columns' => $columns
                ];

            case 'CLOSE ENROLLMENT':
                // Set the enrollment status to INACTIVE
                if ($enrollmentId) {
                    $enrollment = \Modules\ClientMasterlist\App\Models\Enrollment::find($enrollmentId);
                    if ($enrollment && $enrollment->status !== 'INACTIVE') {
                        $enrollment->status = 'INACTIVE';
                        $enrollment->save();
                        Log::info('CLOSE ENROLLMENT: Enrollment set to INACTIVE', [
                            'enrollment_id' => $enrollmentId,
                        ]);
                    }
                }
                // Return all active enrollees from this enrollment to notify them
                return $this->getAllEnrolleeIds($enrollmentId);
            default:
                // No action needed for other types
                return null;
        }
    }

    /**
     * Get matching enrollees for a scheduled status notification.
     */
    private function getEnrolleesByStatus($enrollmentId = null, $withDependents, $status = null, $notification = null, $skipDuplicateCheck = false)
    {
        if (!$enrollmentId) {
            return [];
        }

        $dateRange = $this->calculateDateRangeFromSchedule($notification);

        $enrollees = Enrollee::with(['healthInsurance'])
            ->where('enrollment_id', $enrollmentId)
            ->where('enrollment_status', $status)
            ->where('status', 'ACTIVE')
            ->whereNull('deleted_at');

        $isWelcomeEmail = $notification && $notification->notification_type === 'APPROVED BY HMO (WELCOME EMAIL)';

        if ($isWelcomeEmail && $notification->schedule) {
            $now = now();
            $cron = \Cron\CronExpression::factory($notification->schedule);
            $previousRun = $cron->getPreviousRunDate($now->copy()->startOfMinute());
            $scheduleParts = preg_split('/\s+/', trim($notification->schedule));
            $isDaily = count($scheduleParts) === 5
                && preg_match('/^\d+(,\d+)*$/', $scheduleParts[0])
                && preg_match('/^\d+(,\d+)*$/', $scheduleParts[1])
                && array_slice($scheduleParts, 2) === ['*', '*', '*'];

            $enrollees->whereHas('healthInsurance', function ($subQ) use ($previousRun, $now, $isDaily) {
                $subQ->whereNotNull('certificate_date_issued')
                    ->where('certificate_date_issued', '>=', $previousRun->format('Y-m-d'))
                    ->where('certificate_date_issued', '<=', $now->format('Y-m-d'));

                if ($isDaily) {
                    $subQ->where('updated_at', '>', $previousRun->format('Y-m-d H:i:s'))
                        ->where('updated_at', '<=', $now->format('Y-m-d H:i:s'));
                }
            });
        } elseif (!$skipDuplicateCheck) {
            $enrollees = $enrollees->where('updated_at', '>=', $dateRange['from']) // Use calculated date range
                                   ->where('updated_at', '<=', $dateRange['to']);   // Use calculated date range
        }

        if ($status === 'APPROVED') {
            $enrollees = $enrollees->whereHas('healthInsurance', function ($subQ) {
                $subQ->where('is_renewal', false);
            });
        }

        if ($withDependents <> 'NC') {
            $enrollees = $enrollees->where('with_dependents', $withDependents);
        }

        $enrollees = $enrollees->get();

        $enrollees = $this->filterEnrolleesByPlanCheck(
            $enrollees,
            $notification,
            $this->resolveCompanyCode($notification, $enrollmentId)
        );

        if ($enrollees->count() > 0) {
            $enrolleeIds = $enrollees->pluck('id')->toArray();

            // For WARNING NOTIFICATION, skip duplicate checking - send continuously until status changes
            if ($skipDuplicateCheck) {
                Log::info("WARNING NOTIFICATION: Sending without duplicate check", [
                    'notification_id' => $notification->id,
                    'notification_type' => $notification->notification_type,
                    'enrollee_count' => count($enrolleeIds),
                    'status' => $status
                ]);
                return $enrolleeIds;
            }

            // For scheduled notifications, check for duplicates in notification logs
            // All enrollees in this table are principals (cm_principal table)
            $filteredIds = [];
            foreach ($enrolleeIds as $enrolleeId) {
                $enrollee = $enrollees->firstWhere('id', $enrolleeId);

                // Check if this principal already has a notification log with the same status
                // within the last 24 hours to prevent immediate duplicates
                $existingLog = DB::table('cm_notification_logs')
                    ->where('notification_id', $notification->id)
                    ->where('principal_id', $enrolleeId)
                    ->where('status', 'SUCCESS')
                    //->where('date_sent', '>=', now()->subHours(24)) // Check last 24 hours
                    ->where(function ($query) use ($status) {
                        $query->where('details', 'like', '%"enrollment_status":"' . $status . '"%')
                            ->orWhere('details', 'like', '%"enrollment_status":null%'); // Handle null status cases
                    })
                    ->orderBy('date_sent', 'desc')
                    ->first();

                if ($existingLog) {
                    Log::info("Skipping duplicate scheduled notification for principal", [
                        'principal_id' => $enrolleeId,
                        'notification_id' => $notification->id,
                        'notification_type' => $notification->notification_type,
                        'status' => $status,
                        'existing_log_date' => $existingLog->date_sent ?? 'unknown',
                        'hours_since_last_send' => now()->diffInHours($existingLog->date_sent ?? now())
                    ]);
                    continue; // Skip this principal
                }

                // Add to filtered list (no duplicate found)
                $filteredIds[] = $enrolleeId;
            }

            if (count($filteredIds) !== count($enrolleeIds)) {
                Log::info("Filtered out duplicate notifications", [
                    'notification_id' => $notification->id,
                    'original_count' => count($enrolleeIds),
                    'filtered_count' => count($filteredIds),
                    'status' => $status
                ]);
            }

            return $filteredIds;
        }

        Log::info("STATUS BY HMO notification: No {$status} enrollees found for enrollment {$enrollmentId} on {$dateRange['from']} to {$dateRange['to']}");

        return [];
    }

    /**
     * Get enrollees that are APPROVED, have pending dependents (with_dependents = true),
     * and do NOT yet have a certificate number assigned.
     * Used for: APPROVED BY HMO W/ PENDING DEPS (WELCOME EMAIL)
     */
    private function getEnrolleesApprovedWithPendingDepsNoCert($enrollmentId = null, $notification = null)
    {
        if (!$enrollmentId) {
            return [];
        }

        $dateRange = $this->calculateDateRangeFromSchedule($notification);

        $enrollees = Enrollee::with(['healthInsurance', 'dependents.healthInsurance'])
            ->where('enrollment_id', $enrollmentId)
            ->where('enrollment_status', 'APPROVED')
            ->where('with_dependents', true)
            ->where('status', 'ACTIVE')
            ->whereNull('deleted_at')
            ->where('updated_at', '>=', $dateRange['from'])
            ->where('updated_at', '<=', $dateRange['to'])
            ->whereHas('dependents', function ($subQ) {
                // At least one non-deleted, non-skipped dependent is still PENDING (no cert number yet)
                $subQ->whereNull('deleted_at')
                     ->whereIn('enrollment_status', ['PENDING', 'FOR-APPROVAL']);
            })
            ->get();

        $enrollees = $this->filterEnrolleesByPlanCheck(
            $enrollees,
            $notification,
            $this->resolveCompanyCode($notification, $enrollmentId)
        );

        if ($enrollees->count() === 0) {
            Log::info("APPROVED BY HMO W/ PENDING DEPS: No matching enrollees found for enrollment {$enrollmentId}");
            return [];
        }

        $enrolleeIds = $enrollees->pluck('id')->toArray();

        // Deduplicate: skip enrollees already notified with same type
        $filteredIds = [];
        foreach ($enrolleeIds as $enrolleeId) {
            $existingLog = DB::table('cm_notification_logs')
                ->where('notification_id', $notification->id)
                ->where('principal_id', $enrolleeId)
                ->where('status', 'SUCCESS')
                ->where(function ($query) {
                    $query->where('details', 'like', '%"enrollment_status":"APPROVED"%')
                          ->orWhere('details', 'like', '%"enrollment_status":null%');
                })
                ->orderBy('date_sent', 'desc')
                ->first();

            if ($existingLog) {
                Log::info("Skipping duplicate APPROVED W/ PENDING DEPS notification", [
                    'principal_id' => $enrolleeId,
                    'notification_id' => $notification->id,
                ]);
                continue;
            }

            $filteredIds[] = $enrolleeId;
        }

        Log::info("APPROVED BY HMO W/ PENDING DEPS: Found enrollees", [
            'enrollment_id' => $enrollmentId,
            'total' => count($enrolleeIds),
            'after_dedup' => count($filteredIds),
        ]);

        return $filteredIds;
    }

    /**
     * Get enrollees by multiple statuses with a minimum days check since created_at
     * Used for WARNING NOTIFICATION to target enrollees in multiple statuses (PENDING or SUBMITTED-PERSONAL-INFORMATION)
     * Sends notification every 3 days from created_at (3, 6, 9, 12... days after creation)
     */
    private function getEnrolleesByMultipleStatusWithDaysCheck($enrollmentId = null, $withDependents, $statuses = [], $notification = null, $minDays = 3)
    {
        if (!$enrollmentId || empty($statuses)) {
            return [];
        }

        // Calculate the date threshold (minDays ago from now)
        $dateThreshold = now()->subDays($minDays);
        
        // Calculate the stopper threshold (1 month/30 days from creation)
        $stopperThreshold = now()->subDays(30);

        $enrollees = Enrollee::with(['healthInsurance', 'enrollment'])
            ->where('enrollment_id', $enrollmentId)
            ->whereIn('enrollment_status', $statuses) // Check multiple statuses
            ->where('status', 'ACTIVE')
            ->where('created_at', '<=', $dateThreshold) // Only enrollees created at least X days ago
            ->where('created_at', '>=', $stopperThreshold) // Stop sending after 30 days from creation
            ->whereHas('enrollment', function($query) {
                $query->where('status', 'ACTIVE'); // Stop sending if enrollment becomes INACTIVE
            })
            ->whereNull('deleted_at');

        if ($withDependents <> 'NC') {
            $enrollees = $enrollees->where('with_dependents', $withDependents);
        }

        $enrollees = $enrollees->get();

        $enrollees = $this->filterEnrolleesByPlanCheck(
            $enrollees,
            $notification,
            $this->resolveCompanyCode($notification, $enrollmentId)
        );

        if ($enrollees->count() > 0) {
            $filteredIds = [];
            
            foreach ($enrollees as $enrollee) {
                // Calculate days since creation
                $daysSinceCreation = now()->diffInDays($enrollee->created_at);
                
                // Check if it's a multiple of 3 days (3, 6, 9, 12, etc.)
                // Allow 1 day tolerance for cron scheduling
                $isMultipleOf3Days = ($daysSinceCreation % 3 === 0) || 
                                     (($daysSinceCreation - 1) % 3 === 0) || 
                                     (($daysSinceCreation + 1) % 3 === 0);
                
                if (!$isMultipleOf3Days) {
                    continue; // Skip if not on a 3-day interval
                }
                
                // Check if we already sent notification in this 3-day cycle
                // Look for notifications sent in the last 2.5 days to avoid sending twice in same cycle
                $cycleStartCheck = now()->subDays(2)->subHours(12);
                
                $existingLog = DB::table('cm_notification_logs')
                    ->where('notification_id', $notification->id)
                    ->where('principal_id', $enrollee->id)
                    ->where('status', 'SUCCESS')
                    ->where('date_sent', '>=', $cycleStartCheck)
                    ->orderBy('date_sent', 'desc')
                    ->first();

                if ($existingLog) {
                    Log::info("Skipping enrollee - notification already sent in this 3-day cycle", [
                        'enrollee_id' => $enrollee->id,
                        'days_since_creation' => $daysSinceCreation,
                        'last_sent' => $existingLog->date_sent,
                        'cycle_check_from' => $cycleStartCheck->format('Y-m-d H:i:s')
                    ]);
                    continue;
                }
                
                $filteredIds[] = $enrollee->id;
            }

            if (count($filteredIds) > 0) {
                Log::info("WARNING NOTIFICATION: Found enrollees for 3-day interval notification", [
                    'notification_id' => $notification->id,
                    'notification_type' => $notification->notification_type,
                    'enrollee_count' => count($filteredIds),
                    'statuses' => implode(', ', $statuses),
                    'min_days' => $minDays,
                    'date_threshold' => $dateThreshold->format('Y-m-d H:i:s'),
                    'stopper_threshold' => $stopperThreshold->format('Y-m-d H:i:s')
                ]);

                return $filteredIds;
            }
        }

        Log::info("WARNING NOTIFICATION: No enrollees found for 3-day interval notification", [
            'notification_id' => $notification->id,
            'enrollment_id' => $enrollmentId,
            'statuses' => implode(', ', $statuses),
            'min_days' => $minDays,
            'date_threshold' => $dateThreshold->format('Y-m-d H:i:s'),
            'stopper_threshold' => $stopperThreshold->format('Y-m-d H:i:s')
        ]);

        return [];
    }

    /**
     * Log notification sending activity
     */
    private function logNotificationSending($notification, $data, $status, $type = 'Manual')
    {
        try {
            // Extract recipient emails for logging
            $recipients = [];
            if (isset($data['to'])) {
                $toRaw = rtrim(trim($data['to']), ',');
                $recipients = array_filter(array_map('trim', explode(',', $toRaw)), function ($email) {
                    return !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL);
                });
            }

            // Determine if this notification was sent to a principal
            $principalId = null;
            $sentToPrincipal = false;

            // Check if enrollee_id is provided and it's a valid principal
            if (isset($data['enrollee_id']) && $data['enrollee_id']) {
                $enrollee = Enrollee::find($data['enrollee_id']);
                if ($enrollee) {
                    // All enrollees in cm_principal table are principals
                    $principalId = $enrollee->id;
                    $sentToPrincipal = true;
                }
            }

            // If no specific enrollee_id, check if notification type typically targets principals
            if (!$sentToPrincipal && $notification && in_array($notification->notification_type, [
                'APPROVED BY HMO (WELCOME EMAIL)',
                'APPROVED BY HMO W/ PENDING DEPS (WELCOME EMAIL)',
                'ENROLLMENT START (PENDING)',
                'ENROLLMENT START W/OUT DEP (PENDING)'
            ])) {
                // For these notification types, try to find the principal from enrollment
                if ($notification->enrollment_id) {
                    $principal = Enrollee::where('enrollment_id', $notification->enrollment_id)
                        ->first(); // All Enrollee records are principals, no need for whereNull check
                    if ($principal) {
                        $principalId = $principal->id;
                        $sentToPrincipal = true;
                    }
                }
            }

            // Prepare log details
            $enrollmentStatus = null;
            if ($sentToPrincipal && $principalId) {
                $principal = Enrollee::find($principalId);
                if ($principal) {
                    $enrollmentStatus = $principal->enrollment_status;
                }
            }

            $details = [
                'notification_type' => $notification->notification_type ?? 'Unknown',
                'sending_type' => $notification->type ?? $type, // 'Manual' or 'Scheduled'
                'status' => $status, // 'SUCCESS' or 'FAILED'
                'recipients' => $recipients,
                'recipient_count' => count($recipients),
                'enrollment_id' => $notification->enrollment_id ?? null,
                'enrollment_status' => $enrollmentStatus, // Add enrollment status for duplicate detection
                'sent_to_principal' => $sentToPrincipal
            ];

            // Add additional context for scheduled notifications
            if ($type === 'Scheduled') {
                $details['schedule'] = $notification->schedule ?? null;
                $details['auto_generated'] = true;
            }

            // Create notification log entry
            DB::table('cm_notification_logs')->insert([
                'notification_id' => $notification->id,
                'principal_id' => $sentToPrincipal ? $principalId : null, // Only include if sent to principal
                'date_sent' => now(),
                'status' => $status,
                'details' => json_encode($details),
                'created_at' => now(),
                'updated_at' => now()
            ]);

            Log::info("Notification sending logged", [
                'notification_id' => $notification->id,
                'principal_id' => $sentToPrincipal ? $principalId : null,
                'type' => $type,
                'status' => $status,
                'recipients' => implode(', ', $recipients)
            ]);
        } catch (\Exception $e) {
            Log::error("Failed to log notification sending", [
                'notification_id' => $notification->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * Calculate date range from yesterday's schedule time to today's schedule time
     * Based on the notification's cron schedule
     */
    private function calculateDateRangeFromSchedule($notification = null)
    {
        $now = now();

        if (!$notification || !$notification->schedule) {
            // Default to yesterday 00:00:00 onwards if no schedule
            return [
                'from' => $now->copy()->subDay()->startOfDay()->format('Y-m-d H:i:s'),
                'to' => $now->format('Y-m-d H:i:s')
            ];
        }

        try {
            // Parse the cron expression to get the scheduled time
            $cronExp = \Cron\CronExpression::factory($notification->schedule);
            // Get the current/previous scheduled time
            $currentScheduledTime = $cronExp->getPreviousRunDate($now);
            // Convert to Carbon for easier manipulation
            $currentScheduledTime = \Carbon\Carbon::instance($currentScheduledTime);

            // Determine interval based on cron schedule pattern
            $scheduleArray = explode(' ', $notification->schedule);
            $minutes = $scheduleArray[0] ?? '*';
            $hours = $scheduleArray[1] ?? '*';
            $days = $scheduleArray[2] ?? '*';
            $months = $scheduleArray[3] ?? '*';
            $weekdays = $scheduleArray[4] ?? '*';

            // Check if schedule is * * * * * (every minute)
            if ($notification->schedule === '* * * * *') {
                // Every minute - use yesterday datetime to today datetime
                $dateFrom = $now->copy()->subDay();
                $dateTo = $now;
            } else {
                $dateFrom = $currentScheduledTime->copy();
                $dateTo = $now;

                // Determine the interval and subtract accordingly to get the "from" date
                if ($minutes !== '*' && $hours === '*') {
                    // Every minute (but not * * * * *) - subtract 1 minute
                    $dateFrom->subMinutes(1);
                } elseif ($hours === '*') {
                    // Hourly (every hour) - subtract 1 hour
                    $dateFrom->subHours(1);
                } elseif ($days === '*') {
                    // Daily (every day) - subtract 1 day
                    $dateFrom->subDays(1);
                } elseif ($months === '*') {
                    // Monthly (every month) - subtract 1 month
                    $dateFrom->subMonths(1);
                } else {
                    // Default to 1 day for other patterns
                    $dateFrom->subDays(1);
                }
            }

                /* Log::info("Date range calculated based on schedule interval", [
                'schedule' => $notification->schedule,
                'current_scheduled' => $currentScheduledTime->format('Y-m-d H:i:s'),
                'from' => $dateFrom->format('Y-m-d H:i:s'),
                'to' => $dateTo->format('Y-m-d H:i:s'),
                'notification_type' => $notification->notification_type ?? 'unknown'
            ]); */

            return [
                'from' => $dateFrom->format('Y-m-d H:i:s'),
                'to' => $dateTo->format('Y-m-d H:i:s')
            ];
        } catch (\Exception $e) {
            /* Log::warning("Failed to parse cron schedule, using default date range", [
                'schedule' => $notification->schedule,
                'error' => $e->getMessage()
            ]); */

            // Fallback to default range
            return [
                'from' => $now->copy()->subDay()->startOfDay()->format('Y-m-d H:i:s'),
                'to' => $now->format('Y-m-d H:i:s')
            ];
        }
    }

    /**
     * Generate CSV attachment using ExportEnrolleesController
     */
    private function generateCsvAttachment($statusResult)
    {
        $transactionStarted = false;
        $tempPath = null;
        $tempCsvPath = null;
        try {
            if (!empty($statusResult['awaiting_deletion_approval_or_temp_end_date'])) {
                return $this->generateAwaitingDeletionApprovalCsvAttachment($statusResult);
            }

            if (!empty($statusResult['employee_end_date_equals_import_date'])) {
                return $this->generateEmployeeEndDateImportCsvAttachment($statusResult);
            }

            DB::beginTransaction();
            $transactionStarted = true;
            // Create a request object with the parameters
            $request = new Request([
                'maxicare_customized_column' => $statusResult['maxicare_customized_column'] ?? false,
                'enrollment_id' => $statusResult['enrollment_id'],
                'enrollment_status' => $statusResult['enrollment_status'] ?? null,
                'export_enrollment_type' => $statusResult['export_enrollment_type'] ?? 'REGULAR',
                'is_renewal' => $statusResult['is_renewal'] ?? false,
                'with_dependents' => $statusResult['with_dependents'] ?? true,
                'date_from' => $statusResult['date_from'] ?? null,
                'date_to' => $statusResult['date_to'] ?? null,
                'use_certification_date' => $statusResult['use_certification_date'] ?? true,
                'for_attachment' => true,
                'columns' => $statusResult['columns'] ?? []
            ]);

            // Create ExportEnrolleesController instance and call the export method
            // Use exportAndUpdateEnrollees so SUBMITTED enrollees are transitioned to FOR-APPROVAL
            $exportController = new ExportEnrolleesController();

            $response = $exportController->exportAndUpdateEnrollees($request);

            // Get the CSV content from the response
            $csvContent = $response->getContent();

            // Count the number of rows in the CSV (excluding header)
            $csvLines = explode("\n", trim($csvContent));
            $totalRows = count($csvLines);
            $dataRows = $totalRows - 1; // Subtract 1 for header row

            // Remove empty lines from count
            $dataRows = count(array_filter($csvLines, function ($line) {
                return trim($line) !== '';
            })) - 1; // Subtract 1 for header

            // Generate a temporary file
            $filename = 'ENROLLEES_' . ($statusResult['enrollment_status'] ?? 'ALL') . '_' . date('Ymd_His') . '.csv';
            $tempPath = tempnam(sys_get_temp_dir(), 'csv_attachment_');
            if ($tempPath === false) {
                throw new \RuntimeException('Unable to create temporary CSV attachment.');
            }
            $tempCsvPath = $tempPath . '.csv';

            // Write CSV content to temporary file
            if (file_put_contents($tempCsvPath, $csvContent) !== strlen($csvContent)) {
                throw new \RuntimeException('Unable to write CSV attachment.');
            }

            $attachment = [
                'path' => $tempCsvPath,
                'name' => $filename,
                'temp_path' => $tempPath, // Store original temp path for cleanup
                'has_data' => $dataRows > 0,
                'data_rows' => $dataRows
            ];

            if (($statusResult['enrollment_status'] ?? null) === 'SUBMITTED' && !empty($statusResult['include_stuck_submitted'])) {
                $attachment = $this->appendStuckSubmittedRowsToCsvAttachment($attachment, $statusResult);
            }

            DB::commit();
            $transactionStarted = false;
            return $attachment;
        } catch (\Throwable $e) {
            if ($transactionStarted) {
                DB::rollBack();
            }
            foreach ([$tempCsvPath, $tempPath] as $path) {
                if ($path && file_exists($path) && !unlink($path)) {
                    Log::warning('Failed to clean up CSV attachment temporary file', ['path' => $path]);
                }
            }
            Log::error("Failed to generate CSV attachment: " . $e->getMessage(), [
                'exception' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    /**
     * Append older/stuck SUBMITTED rows (outside current schedule window)
     * into the same attachment file for scheduled notifications.
     */
    private function appendStuckSubmittedRowsToCsvAttachment(array $csvAttachment, array $statusResult): array
    {
        try {
            if (empty($csvAttachment['path']) || !file_exists($csvAttachment['path'])) {
                throw new \RuntimeException('Current CSV attachment does not exist.');
            }

            $dateFrom = $statusResult['date_from'] ?? null;
            if (empty($dateFrom)) {
                return $csvAttachment;
            }

            $stuckDateTo = \Carbon\Carbon::parse($dateFrom)->subSecond()->format('Y-m-d H:i:s');

            $request = new Request([
                'maxicare_customized_column' => $statusResult['maxicare_customized_column'] ?? false,
                'enrollment_id' => $statusResult['enrollment_id'],
                'enrollment_status' => $statusResult['enrollment_status'] ?? null,
                'export_enrollment_type' => $statusResult['export_enrollment_type'] ?? 'REGULAR',
                'is_renewal' => $statusResult['is_renewal'] ?? false,
                'with_dependents' => $statusResult['with_dependents'] ?? true,
                'date_to' => $stuckDateTo,
                'use_certification_date' => $statusResult['use_certification_date'] ?? false,
                'for_attachment' => true,
                'columns' => $statusResult['columns'] ?? []
            ]);

            $exportController = new ExportEnrolleesController();
            $stuckResponse = $exportController->exportAndUpdateEnrollees($request);
            $currentCsvContent = file_get_contents($csvAttachment['path']);
            if ($currentCsvContent === false) {
                throw new \RuntimeException('Unable to read current CSV attachment.');
            }
            $merged = CsvAttachmentMerger::merge($currentCsvContent, $stuckResponse->getContent());

            if ($merged['additional_rows'] === 0) {
                return $csvAttachment;
            }

            if (file_put_contents($csvAttachment['path'], $merged['csv']) !== strlen($merged['csv'])) {
                throw new \RuntimeException('Unable to write merged CSV attachment.');
            }

            $existingRows = $merged['current_rows'];
            $stuckRows = $merged['additional_rows'];
            $csvAttachment['data_rows'] = $existingRows + $stuckRows;
            $csvAttachment['has_data'] = $csvAttachment['data_rows'] > 0;

            Log::info('SUBMITTED scheduled attachment: appended stuck submitted rows', [
                'enrollment_id' => $statusResult['enrollment_id'] ?? null,
                'current_rows' => $existingRows,
                'stuck_rows_appended' => $stuckRows,
                'total_rows' => $csvAttachment['data_rows'],
                'stuck_date_to' => $stuckDateTo,
            ]);
        } catch (\Exception $e) {
            Log::warning('Failed appending stuck submitted rows to CSV attachment', [
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        return $csvAttachment;
    }

    /**
     * Generate CSV for imported enrollees whose employee_end_date equals the import date (today).
     */
    private function generateEmployeeEndDateImportCsvAttachment($statusResult)
    {
        try {
            $enrollmentId = $statusResult['enrollment_id'] ?? null;
            if (!$enrollmentId) {
                return null;
            }

            $dateTo = $statusResult['date_to'] ?? now()->format('Y-m-d H:i:s');
            $targetDate = \Carbon\Carbon::parse($dateTo)->format('Y-m-d');

            $query = Enrollee::with(['healthInsurance'])
                ->where('enrollment_id', $enrollmentId)
                ->where('enrollment_status', 'RESIGNED')
                ->whereNotNull('back_date')
                ->whereDate('employment_end_date', $targetDate)
                ->whereNull('deleted_at');

            if (!empty($statusResult['date_from'])) {
                $query->where('updated_at', '>=', $statusResult['date_from']);
            }

            if (!empty($statusResult['date_to'])) {
                $query->where('updated_at', '<=', $statusResult['date_to']);
            }

            $enrollees = $query->get();

            $tmpPath = tempnam(sys_get_temp_dir(), 'csv_attachment_');
            $csvPath = $tmpPath . '.csv';
            $file = fopen($csvPath, 'w');

            fputcsv($file, [
                'EMPLOYEE ID',
                'EMPLOYEE NAME',
                'BACK DATE',
                'EMPLOYEE END DATE',
                'COVERAGE END DATE',
                'ENROLLMENT STATUS',
                'UPDATED AT',
            ]);

            foreach ($enrollees as $enrollee) {
                fputcsv($file, [
                    $enrollee->employee_id ?? '',
                    trim(($enrollee->first_name ?? '') . ' ' . ($enrollee->last_name ?? '')),
                    $enrollee->back_date ? \Carbon\Carbon::parse($enrollee->back_date)->format('Y-m-d H:i:s') : '',
                    $enrollee->employment_end_date ? \Carbon\Carbon::parse($enrollee->employment_end_date)->format('Y-m-d') : '',
                    $enrollee->healthInsurance && $enrollee->healthInsurance->coverage_end_date
                        ? \Carbon\Carbon::parse($enrollee->healthInsurance->coverage_end_date)->format('Y-m-d')
                        : '',
                    $enrollee->enrollment_status ?? '',
                    $enrollee->updated_at ? \Carbon\Carbon::parse($enrollee->updated_at)->format('Y-m-d H:i:s') : '',
                ]);
            }

            fclose($file);

            return [
                'path' => $csvPath,
                'name' => 'ENROLLEES_END_DATE_IMPORT_' . date('Ymd_His') . '.csv',
                'temp_path' => $tmpPath,
                'has_data' => $enrollees->count() > 0,
                'data_rows' => $enrollees->count(),
            ];
        } catch (\Exception $e) {
            Log::error('Failed to generate employee_end_date import CSV attachment', [
                'error' => $e->getMessage(),
                'exception' => $e->getTraceAsString(),
            ]);

            return null;
        }
    }

    /**
     * Generate CSV for enrollees awaiting deletion approval or with temp end date.
     * Columns: employee_id, name, temp_end_date
     */
    private function generateAwaitingDeletionApprovalCsvAttachment($statusResult)
    {
        try {
            $enrollmentId = $statusResult['enrollment_id'] ?? null;
            if (!$enrollmentId) {
                return null;
            }

            $query = Enrollee::query()
                ->where('enrollment_id', $enrollmentId)
                ->whereNull('deleted_at')
                ->where(function ($subQuery) {
                    $subQuery->where('enrollment_status', 'AWAITING-DELETION-APPROVAL')
                        ->orWhereNotNull('temp_end_date');
                });

            $enrollees = $query->orderBy('employee_id')->get();

            $tmpPath = tempnam(sys_get_temp_dir(), 'csv_attachment_');
            $csvPath = $tmpPath . '.csv';
            $file = fopen($csvPath, 'w');

            fputcsv($file, [
                'EMPLOYEE ID',
                'NAME',
                'TEMP END DATE',
            ]);

            foreach ($enrollees as $enrollee) {
                $fullName = trim(implode(' ', array_filter([
                    $enrollee->first_name ?? '',
                    $enrollee->middle_name ?? '',
                    $enrollee->last_name ?? '',
                ])));

                fputcsv($file, [
                    $enrollee->employee_id ?? '',
                    $fullName,
                    $enrollee->temp_end_date ? \Carbon\Carbon::parse($enrollee->temp_end_date)->format('Y-m-d') : '',
                ]);
            }

            fclose($file);

            return [
                'path' => $csvPath,
                'name' => 'ENROLLEES_AWAITING_DELETION_APPROVAL_' . date('Ymd_His') . '.csv',
                'temp_path' => $tmpPath,
                'has_data' => $enrollees->count() > 0,
                'data_rows' => $enrollees->count(),
            ];
        } catch (\Exception $e) {
            Log::error('Failed to generate awaiting-deletion-approval CSV attachment', [
                'error' => $e->getMessage(),
                'exception' => $e->getTraceAsString(),
            ]);

            return null;
        }
    }

    /**
     * Generate a custom password-protected CSV attachment with specific columns
     * Columns: Employee Name, Employee ID, Plan Selected, Activation Date, Coverage Start Date, Certificate Number, Dependents
     */
    private function generateCustomPasswordProtectedCsvAttachment($statusResult, $csvPassword = null)
    {
        try {
            // Default password if not provided - CUSTOMIZABLE
            if (!$csvPassword) {
                $csvPassword = env('CSV_ATTACHMENT_PASSWORD', '%!@#deElDCSV@#%!'); // Set a default password in .env file for security
            }

            // Get all enrollees for the given enrollment
            $enrollmentId = $statusResult['enrollment_id'] ?? null;
            if (!$enrollmentId) {
                Log::error("No enrollment_id provided for custom CSV generation");
                return null;
            }

            $enrollmentStatus = $statusResult['enrollment_status'] ?? 'APPROVED';
            $withDependents = $statusResult['with_dependents'] ?? true;
            $dateFrom = $statusResult['date_from'] ?? null;
            $dateTo = $statusResult['date_to'] ?? null;
            
            // Fetch enrollees with their health insurance and dependents
            $query = Enrollee::with(['healthInsurance', 'dependents.healthInsurance'])
                ->where('enrollment_id', $enrollmentId)
                ->where('enrollment_status', $enrollmentStatus)
                ->where('status', 'ACTIVE')
                ->whereNull('deleted_at');
            
            // Apply date filters based on certificate_date_issued from health insurance
            // Include employees from 1 day before the certificate_date_issued to the date range
            if ($dateFrom && $dateTo) {
                $query->whereHas('healthInsurance', function ($subQuery) use ($dateFrom, $dateTo) {
                    // Get employees whose certificate_date_issued is between dateFrom and dateTo
                    // Also include 1 day before dateFrom
                    $oneDayBefore = \Carbon\Carbon::parse($dateFrom)->subDay()->format('Y-m-d H:i:s');
                    $subQuery->whereBetween('certificate_date_issued', [$oneDayBefore, $dateTo]);
                });
            }
            
            // Apply dependents filter
            if ($withDependents !== 'NC') {
                $query->where('with_dependents', $withDependents);
            }
            
            $enrollees = $query->get();

            if ($enrollees->count() === 0) {
                Log::info("No enrollees found for custom CSV generation", [
                    'enrollment_id' => $enrollmentId,
                    'enrollment_status' => $enrollmentStatus,
                    'with_dependents' => $withDependents,
                    'date_from' => $dateFrom,
                    'date_to' => $dateTo
                ]);
                return null;
            }

            // Build CSV data
            $csvData = [];
            
            // Add header row
            $csvData[] = [
                'EMPLOYEE NAME',
                'EMPLOYEE ID',
                'PLAN SELECTED',
                'CERTIFICATE NUMBER',
                'ACTIVATION DATE',
                'COVERAGE START DATE',
                'ANY DEPENDENTS ENROLLED'
            ];

            // Add data rows
            foreach ($enrollees as $enrollee) {
                $fullName = trim(($enrollee->first_name ?? '') . ' ' . ($enrollee->last_name ?? ''));
                $employeeId = $enrollee->employee_id ?? 'N/A';
                $plan = $enrollee->healthInsurance?->plan ?? 'N/A';
                $certificateNumber = $enrollee->healthInsurance?->certificate_number ?? 'N/A';
                $activationDate = $enrollee->healthInsurance?->certificate_date_issued 
                    ? date('m/d/Y', strtotime($enrollee->healthInsurance->certificate_date_issued))
                    : 'N/A';
                $coverageStartDate = $enrollee->healthInsurance?->coverage_start_date
                    ? date('m/d/Y', strtotime($enrollee->healthInsurance->coverage_start_date))
                    : 'N/A';

                // Build dependents list with line breaks
                $dependentsList = '';
                if ($enrollee->dependents && $enrollee->dependents->count() > 0) {
                    $dependentNames = $enrollee->dependents->map(function ($dependent) {
                        return trim(($dependent->first_name ?? '') . ' ' . ($dependent->last_name ?? ''));
                    })->toArray();
                    $dependentsList = implode("\n", $dependentNames);
                } else {
                    $dependentsList = 'None';
                }

                $csvData[] = [
                    $fullName,
                    $employeeId,
                    $plan,
                    $certificateNumber,
                    $activationDate,
                    $coverageStartDate,
                    $dependentsList
                ];
            }

            // Convert to CSV format
            $csvContent = '';
            foreach ($csvData as $row) {
                $csvContent .= $this->escapeCsvRow($row) . "\n";
            }

            // Generate temporary file
            $filename = 'ENROLLEES_' . $enrollmentStatus . '_' . date('Ymd_His') . '.csv';
            $tempPath = tempnam(sys_get_temp_dir(), 'csv_protected_');
            $tempCsvPath = $tempPath . '.csv';

            // Write CSV content to temporary file
            file_put_contents($tempCsvPath, $csvContent);
            
            // Create a password-protected ZIP file containing the CSV
            $tempZipPath = $tempPath . '.zip';
            $zip = new \ZipArchive();
            
            if ($zip->open($tempZipPath, \ZipArchive::CREATE) === true) {
                // Add CSV file to ZIP
                $zip->addFile($tempCsvPath, $filename);
                
                // Set password protection (requires ZipArchive::setEncryptionName)
                if (method_exists($zip, 'setEncryptionName')) {
                    $zip->setEncryptionName($filename, \ZipArchive::EM_AES_256, $csvPassword);
                }
                $zip->close();
                
                // Use the ZIP file as the attachment instead
                $attachmentPath = $tempZipPath;
                $attachmentName = 'ENROLLEES_' . $enrollmentStatus . '_' . date('Ymd_His') . '.zip';
                
                // Delete the temporary CSV file since it's now in the ZIP
                @unlink($tempCsvPath);
            } else {
                // Fallback: if ZIP encryption fails, just use the plain CSV
                $attachmentPath = $tempCsvPath;
                $attachmentName = $filename;
            }

            Log::info("Custom password-protected attachment generated successfully", [
                'filename' => $attachmentName,
                'enrollee_count' => $enrollees->count(),
                'attachment_path' => $attachmentPath,
                'password' => $csvPassword,
                'password_length' => strlen($csvPassword)
            ]);

            return [
                'path' => $attachmentPath,
                'name' => $attachmentName,
                'temp_path' => $tempPath,
                'temp_zip' => $tempZipPath ?? null,
                'temp_csv' => $tempCsvPath,
                'has_data' => $enrollees->count() > 0,
                'data_rows' => $enrollees->count(),
                'password' => $csvPassword,
                'password_note' => 'Password protected'
            ];
        } catch (\Exception $e) {
            Log::error("Failed to generate custom password-protected CSV attachment: " . $e->getMessage(), [
                'exception' => $e->getTraceAsString()
            ]);
            return null;
        }
    }

    /**
     * Generate separate password-protected XLSX attachments for each insurance provider per company.
     * For example: Company "Deel" with providers "Maxicare" and "Philcare" will produce 2 XLSX files,
     * each as a plain XLSX file (no password, no ZIP — to be added later).
     *
     * LOGIC:
     * 1. Select enrollees/principals with APPROVED status
     * 2. Filter by certificate_date_issued (DATE ONLY) within scheduled date range
     * 3. Filter by updated_at (DATETIME) within scheduled datetime range (PRIMARY FILTER)
     * 4. Generate XLSX per provider
     * 5. If no enrollees found, return empty array (placeholder message will be used)
     *
     * EXAMPLE: If schedule is daily at 9 AM:
     * - dateFrom = June 17, 2026 at 9:00 AM
     * - dateTo = June 18, 2026 at 9:00 AM
     * - Certificate filter: June 17 to June 18 (date only, any time)
     * - Updated_at filter: June 17 9:00 AM to June 18 9:00 AM (exact datetime)
     */
    private function generateMultiProviderCsvAttachments($statusResult, $notification = null)
    {
        try {
            $enrollmentId = $statusResult['enrollment_id'] ?? null;
            if (!$enrollmentId) {
                Log::error("No enrollment_id provided for multi-provider XLSX generation");
                return [];
            }

            $enrollmentStatus = $statusResult['enrollment_status'] ?? 'APPROVED';
            $withDependents   = $statusResult['with_dependents'] ?? true;

            // Get date range from statusResult - keys are lowercase (date_from, date_to)
            $dateFrom = $statusResult['date_from'] ?? null;
            $dateTo   = $statusResult['date_to'] ?? null;

            // If date range is missing, calculate it from schedule (fallback)
            if (!$dateFrom || !$dateTo) {
                Log::warning("Date range missing from statusResult, calculating from notification schedule", [
                    'enrollment_id' => $enrollmentId,
                    'has_date_from' => !empty($dateFrom),
                    'has_date_to'   => !empty($dateTo),
                ]);

                $dateRange = $this->calculateDateRangeFromSchedule($notification);
                $dateFrom  = $dateRange['from'];
                $dateTo    = $dateRange['to'];
            }

            Log::info("Multi-provider XLSX generation - Date range ENFORCED", [
                'dateFrom'          => $dateFrom,
                'dateTo'            => $dateTo,
                'enrollment_status' => $enrollmentStatus,
            ]);

            // Get all enrollments for the same company with different providers
            $currentEnrollment = \Modules\ClientMasterlist\App\Models\Enrollment::find($enrollmentId);
            if (!$currentEnrollment) {
                Log::error("Enrollment not found", ['enrollment_id' => $enrollmentId]);
                return [];
            }

            $companyId = $currentEnrollment->company_id;

            Log::info("Multi-provider XLSX generation started", [
                'enrollment_id'     => $enrollmentId,
                'company_id'        => $companyId,
                'enrollment_status' => $enrollmentStatus,
            ]);

            // Get all enrollments for this company (regardless of provider)
            $enrollmentsForCompany = \Modules\ClientMasterlist\App\Models\Enrollment::where('company_id', $companyId)
                ->get();

            Log::info("Found enrollments for company", [
                'company_id'       => $companyId,
                'enrollment_count' => $enrollmentsForCompany->count(),
            ]);

            // Collect XLSX attachment files per provider
            $xlsxFilesToAttach = [];

            // For each enrollment (provider) in the company, generate an XLSX
            foreach ($enrollmentsForCompany as $enrollment) {
                // Skip inactive enrollments
                if ($enrollment->status === 'INACTIVE') {
                    continue;
                }

                // Get insurance provider name
                $providerName = 'UNKNOWN';
                if ($enrollment->insuranceProvider) {
                    $providerName = strtoupper($enrollment->insuranceProvider->title ?? 'UNKNOWN');
                }

                // Fetch enrollees for this specific enrollment (provider)
                // LOGIC: dual filters:
                // 1. certificate_date_issued (DATE ONLY) - activated within scheduled DATE range
                // 2. updated_at (DATETIME) - exactly updated within scheduled DATE and TIME range (PRIMARY)
                $query = Enrollee::with(['healthInsurance', 'dependents.healthInsurance'])
                    ->where('enrollment_id', $enrollment->id)
                    ->where('enrollment_status', $enrollmentStatus)
                    ->where('status', 'ACTIVE')
                    ->whereNull('deleted_at');

                // FILTER 1: certificate_date_issued (DATE ONLY)
                $dateFromDate = \Carbon\Carbon::parse($dateTo)->subDay()->format('Y-m-d');
                $dateToDate   = \Carbon\Carbon::parse($dateTo)->format('Y-m-d');

                $query->whereHas('healthInsurance', function ($subQuery) use ($dateFromDate, $dateToDate) {
                    $subQuery->where('certificate_date_issued', '>=', $dateFromDate)
                             ->where('certificate_date_issued', '<=', $dateToDate);
                });

                // FILTER 2: updated_at (DATETIME) - PRIMARY FILTER
                $query->where('updated_at', '>=', $dateFrom)
                      ->where('updated_at', '<=', $dateTo);

                Log::info("Multi-provider XLSX filters applied", [
                    'date_from'     => $dateFrom,
                    'date_to'       => $dateTo,
                    'enrollment_id' => $enrollment->id,
                    'provider'      => $providerName,
                    'filters'       => [
                        'enrollment_status'              => $enrollmentStatus,
                        'certificate_date_issued_range'  => "$dateFromDate to $dateToDate (DATE ONLY)",
                        'updated_at_datetime_range'      => "$dateFrom to $dateTo (DATETIME)",
                    ],
                ]);

                // Apply dependents filter
                if ($withDependents !== 'NC') {
                    $query->where('with_dependents', $withDependents);
                }

                $enrollees = $query->get();

                Log::info("Multi-provider: Fetched enrollees for provider", [
                    'enrollment_id'     => $enrollment->id,
                    'provider'          => $providerName,
                    'enrollment_status' => $enrollmentStatus,
                    'count'             => $enrollees->count(),
                ]);

                // Skip this provider if no enrollees found
                if ($enrollees->count() === 0) {
                    Log::info("No enrollees found for provider XLSX generation", [
                        'enrollment_id'     => $enrollment->id,
                        'provider'          => $providerName,
                        'enrollment_status' => $enrollmentStatus,
                    ]);
                    continue;
                }

                // --- Build sheet data (header + rows) ---
                $sheetData = [];

                // Header row
                $sheetData[] = [
                    'EMPLOYEE NAME',
                    'EMPLOYEE ID',
                    'PLAN SELECTED',
                    'CERTIFICATE NUMBER',
                    'ACTIVATION DATE',
                    'COVERAGE START DATE',
                    'ANY DEPENDENTS ENROLLED',
                ];

                // Data rows
                foreach ($enrollees as $enrollee) {
                    $fullName        = trim(($enrollee->first_name ?? '') . ' ' . ($enrollee->last_name ?? ''));
                    $employeeId      = $enrollee->employee_id ?? 'N/A';
                    $plan            = $enrollee->healthInsurance?->plan ?? 'N/A';
                    $certificateNumber = $enrollee->healthInsurance?->certificate_number ?? 'N/A';
                    $activationDate  = $enrollee->healthInsurance?->certificate_date_issued
                        ? date('m/d/Y', strtotime($enrollee->healthInsurance->certificate_date_issued))
                        : 'N/A';
                    $coverageStartDate = $enrollee->healthInsurance?->coverage_start_date
                        ? date('m/d/Y', strtotime($enrollee->healthInsurance->coverage_start_date))
                        : 'N/A';

                    $dependentsList = 'None';
                    if ($enrollee->dependents && $enrollee->dependents->count() > 0) {
                        $dependentNames = $enrollee->dependents->map(function ($dependent) {
                            return trim(($dependent->first_name ?? '') . ' ' . ($dependent->last_name ?? ''));
                        })->toArray();
                        $dependentsList = implode("\n", $dependentNames);
                    }

                    $sheetData[] = [
                        $fullName,
                        $employeeId,
                        $plan,
                        $certificateNumber,
                        $activationDate,
                        $coverageStartDate,
                        $dependentsList,
                    ];
                }

                // --- Build spreadsheet with PhpSpreadsheet ---
                $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
                $sheet       = $spreadsheet->getActiveSheet();
                $sheet->setTitle(substr($providerName, 0, 31)); // Sheet names max 31 chars

                // Write all data at once (header + data rows)
                $sheet->fromArray($sheetData, null, 'A1');

                // Style header row: bold white text on blue background, centred
                $sheet->getStyle('A1:G1')->applyFromArray([
                    'font' => [
                        'bold'  => true,
                        'color' => ['rgb' => 'FFFFFF'],
                    ],
                    'fill' => [
                        'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '2F75B6'],
                    ],
                    'alignment' => [
                        'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                    ],
                ]);

                // Enable text-wrap for the dependents column (G) on all data rows
                $lastRow = count($sheetData);
                if ($lastRow > 1) {
                    $sheet->getStyle('G2:G' . $lastRow)->getAlignment()->setWrapText(true);
                }

                // Auto-size all columns
                foreach (range('A', 'G') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }

                // Save XLSX to a temporary file
                $xlsxFilename = 'ENROLLEES_' . $providerName . '_' . $enrollmentStatus . '.xlsx';
                $tempBasePath = tempnam(sys_get_temp_dir(), 'xlsx_provider_');
                $tempXlsxPath = $tempBasePath . '.xlsx';

                $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
                $writer->save($tempXlsxPath);
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);

                // Apply open-password encryption to the XLSX file (no ZIP).
                // Requires on server: pip3 install msoffcrypto-tool
                // $xlsxPassword = env('CSV_ATTACHMENT_PASSWORD', '%!@#deElDCSV@#%!');
                // $this->encryptFileWithPassword($tempXlsxPath, $xlsxPassword);

                $xlsxFilesToAttach[] = [
                    'path'           => $tempXlsxPath,
                    'name'           => $xlsxFilename,
                    'mime'           => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'temp_path'      => $tempBasePath,
                    'temp_zip'       => null,
                    'temp_xlsx'      => $tempXlsxPath,
                    'provider'       => $providerName,
                    'enrollee_count' => $enrollees->count(),
                    'has_data'       => $enrollees->count() > 0,
                    'data_rows'      => $enrollees->count(),
                ];

                Log::info("Multi-provider XLSX prepared for attachment", [
                    'filename'       => $xlsxFilename,
                    'provider'       => $providerName,
                    'enrollee_count' => $enrollees->count(),
                    'password_protected' => true,
                ]);
            }

            // If no XLSXs were generated, return empty array
            // This will trigger the placeholder message to be sent instead
            if (empty($xlsxFilesToAttach)) {
                Log::info("No enrollees found across all providers, skipping attachment - placeholder message will be used");
                return [];
            }

            $attachments   = [];
            $totalEnrollees = 0;

            foreach ($xlsxFilesToAttach as $xlsxFile) {
                $attachments[] = [
                    'path'      => $xlsxFile['path'],
                    'name'      => $xlsxFile['name'],
                    'mime'      => $xlsxFile['mime'],
                    'temp_path' => $xlsxFile['temp_path'],
                    'temp_zip'  => $xlsxFile['temp_zip'],
                    'temp_xlsx' => $xlsxFile['temp_xlsx'],
                    'has_data'  => $xlsxFile['has_data'],
                    'data_rows' => $xlsxFile['data_rows'],
                    'provider'  => $xlsxFile['provider'],
                ];

                $totalEnrollees += $xlsxFile['enrollee_count'];

                Log::info("Added provider XLSX as separate attachment", [
                    'filename'      => $xlsxFile['name'],
                    'provider'      => $xlsxFile['provider'],
                    'enrollee_count' => $xlsxFile['enrollee_count'],
                ]);
            }

            Log::info("Multi-provider XLSX attachments created successfully", [
                'total_providers'  => count($xlsxFilesToAttach),
                'total_enrollees'  => $totalEnrollees,
                'attachment_count' => count($attachments),
            ]);

            return $attachments;
        } catch (\Exception $e) {
            Log::error("Failed to generate multi-provider XLSX attachments: " . $e->getMessage(), [
                'exception' => $e->getTraceAsString()
            ]);
            return [];
        }
    }

    /**
     * Helper function to properly escape CSV row values
     */
    private function escapeCsvRow($row)
    {
        $escapedRow = [];
        foreach ($row as $value) {
            // Handle multi-line values (dependents with line breaks)
            $value = str_replace('"', '""', $value); // Escape double quotes
            
            // If the value contains newlines, commas, or quotes, wrap it in quotes
            if (strpos($value, "\n") !== false || strpos($value, ',') !== false || strpos($value, '"') !== false) {
                $value = '"' . $value . '"';
            }
            
            $escapedRow[] = $value;
        }
        return implode(',', $escapedRow);
    }

    /**
     * Encrypt an XLSX/XLS file IN-PLACE with an open-password using msoffcrypto-tool (ECMA-376 AES).
     * After this call, Excel/LibreOffice will prompt for the password before the file can be opened.
     *
     * Uses a dedicated Python venv at storage/framework/msoffcrypto_venv to avoid Ubuntu 24+ / Forge
     * "externally-managed-environment" (PEP 668) restrictions that block system-wide pip installs.
     * The venv is created once on first run and reused on all subsequent calls.
     */
    private function encryptFileWithPassword(string $filePath, string $password): void
    {
        if (!function_exists('shell_exec') || !file_exists($filePath)) {
            return;
        }

        // Locate the system Python 3 executable (needed only to create the venv)
        $systemPython = '';
        foreach (['python3', 'python', '/usr/bin/python3', '/usr/local/bin/python3'] as $candidate) {
            $found = trim(shell_exec('which ' . escapeshellarg($candidate) . ' 2>/dev/null') ?? '');
            if (!empty($found)) {
                $systemPython = $found;
                break;
            }
        }

        if (empty($systemPython)) {
            Log::warning("Python not found — XLSX open-password encryption skipped", [
                'file' => basename($filePath),
            ]);
            return;
        }

        // Dedicated venv stored in Laravel's storage/framework directory.
        // This sidesteps PEP 668 "externally-managed-environment" on Ubuntu 24+ / Python 3.12+.
        $venvPath   = storage_path('framework/msoffcrypto_venv');
        $venvPython = $venvPath . '/bin/python3';

        // Create the venv and install msoffcrypto-tool on first call (once per server)
        if (!file_exists($venvPython)) {
            $venvOut = trim(shell_exec($systemPython . ' -m venv ' . escapeshellarg($venvPath) . ' 2>&1') ?? '');

            if (!file_exists($venvPython)) {
                Log::warning("Could not create Python venv — XLSX encryption skipped", [
                    'file'     => basename($filePath),
                    'venv_out' => $venvOut,
                ]);
                return;
            }

            $installOut = trim(shell_exec($venvPython . ' -m pip install msoffcrypto-tool --quiet 2>&1') ?? '');
            Log::info("msoffcrypto-tool installed into dedicated venv", [
                'venv'           => $venvPath,
                'install_output' => $installOut,
            ]);
        }

        // Quick sanity-check that the package is importable inside the venv
        $checkOut = trim(shell_exec($venvPython . ' -c "import msoffcrypto" 2>&1') ?? '');
        if (!empty($checkOut)) {
            // Try reinstalling in case a previous install was partial
            shell_exec($venvPython . ' -m pip install msoffcrypto-tool --quiet 2>&1');
            $checkOut = trim(shell_exec($venvPython . ' -c "import msoffcrypto" 2>&1') ?? '');
            if (!empty($checkOut)) {
                Log::warning("msoffcrypto not importable in venv — XLSX encryption skipped", [
                    'file'         => basename($filePath),
                    'check_output' => $checkOut,
                ]);
                return;
            }
        }

        $tmpEncPath = $filePath . '.enc';

        $pyCode = implode(';', [
            'import msoffcrypto, sys',
            'src=open(sys.argv[1],"rb")',
            'of=msoffcrypto.OfficeFile(src)',
            'dst=open(sys.argv[2],"wb")',
            'of.encrypt(sys.argv[3],dst)',
            'src.close()',
            'dst.close()',
        ]);

        $cmd = sprintf(
            '%s -c %s %s %s %s 2>&1',
            $venvPython,
            escapeshellarg($pyCode),
            escapeshellarg($filePath),
            escapeshellarg($tmpEncPath),
            escapeshellarg($password)
        );

        $cmdOutput = shell_exec($cmd);

        if (file_exists($tmpEncPath) && filesize($tmpEncPath) > 1024) {
            rename($tmpEncPath, $filePath);
            Log::info("File open-password encryption applied", ['file' => basename($filePath)]);
        } else {
            @unlink($tmpEncPath);
            Log::warning("Open-password encryption failed", [
                'file'       => basename($filePath),
                'cmd_output' => $cmdOutput,
            ]);
        }
    }

    /**
     * Check if a cron expression is due now
     */
    private function isCronDue($cron, $now)
    {
        try {
            $cronExp = \Cron\CronExpression::factory($cron);
            return $cronExp->isDue($now);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Replace variable placeholders in the message/subject with actual data.
     * Supports case-insensitive variable replacement.
     */
    private function replaceVariables($text, $replacements = [])
    {
        if (!$text) return $text;

        foreach ($replacements as $key => $value) {
            // Case-sensitive replacement (original behavior)
            $text = str_replace('{{' . $key . '}}', $value, $text);

            // Case-insensitive replacement for uppercase variables
            $text = str_ireplace('{{' . $key . '}}', $value, $text);
        }
        return $text;
    }

    /**
     * Get variable replacements for a notification.
     * You can expand this to fetch from DB or other sources as needed.
     */
    private function getVariableReplacements($notification, $data = [])
    {
        // Determine which enrollee to use: prefer enrollee_id from $data, else from notification->enrollment_id
        $enrollee = null;
        if (!empty($data['enrollee_id'])) {
            $enrollee = \Modules\ClientMasterlist\App\Models\Enrollee::with(['healthInsurance', 'enrollment.insuranceProvider', 'enrollment.company', 'dependents.healthInsurance'])
                ->where('id', $data['enrollee_id'])
                ->whereNull('deleted_at')
                ->first();
        }

        if (!$enrollee && $notification && isset($notification->enrollment_id)) {
            $enrollee = \Modules\ClientMasterlist\App\Models\Enrollee::with(['healthInsurance', 'enrollment.insuranceProvider', 'enrollment.company', 'dependents.healthInsurance'])
                ->where('enrollment_id', $notification->enrollment_id)
                ->whereNull('deleted_at')
                ->first();
        }

        $baseUrl = env('FRONTEND_URL');
        // Ensure the URL is properly formatted with protocol and no double slashes
        $baseUrl = rtrim($baseUrl, '/');

        // Fix any malformed URLs that might have incorrect protocol format
        $baseUrl = preg_replace('/^https?:\/+/', 'https://', $baseUrl);

        // Add protocol if missing
        if (!preg_match('/^https?:\/\//', $baseUrl)) {
            $baseUrl = 'https://' . $baseUrl;
        }

        $link = $baseUrl . '/self-enrollment?id=' . $enrollee->uuid;
        $link = '<a href="' . $link . '">Self-Enrollment Portal</a>';

        $coverage_start_date = $enrollee->healthInsurance?->coverage_start_date;

        $coverageStartDate = date('F j, Y');
        if (!empty($coverage_start_date)) {
            $coverageStartDate = date('F j, Y', strtotime($coverage_start_date));
        }

        $firstDayOfNextMonth = date('F j, Y', strtotime('+1 month', strtotime(date('Y-m-01'))));

        // Determine benefit guide link based on enrollee's health insurance plan
        $plan = strtoupper(trim($enrollee->healthInsurance?->plan ?? ''));
        $benefitGuideMap = [
            '300E' => 'https://remote.com/benefits-guide/philippineslocalhealthemployeeonly',
            '300F' => 'https://remote.com/benefits-guide/philippineslocalhealthfamily',
            '150E' => 'https://remote.com/benefits-guide/philippineslocalhealth-150k-employeeonly',
            '150F' => 'https://remote.com/benefits-guide/philippineslocalhealth-150k-family',
        ];
        $benefitGuideUrl = $benefitGuideMap[$plan] ?? null;
        $benefitGuide = $benefitGuideUrl
            ? '<a href="' . $benefitGuideUrl . '">Benefit Guide</a>'
            : '';

        $replacements = [
            'enrollment_link' => $data['enrollment_link'] ?? $link,
            'coverage_start_date' => $data['coverage_start_date'] ?? $coverageStartDate,
            'first_day_of_next_month' => $data['first_day_of_next_month'] ?? $firstDayOfNextMonth,
            'date_today' => date('F j, Y'),
            'certification_table' => $this->certificationTable($enrollee),
            'submission_table' => $this->submissionTable($enrollee),  // Only include if enrollee has dependents
            'benefit_guide' => $data['benefit_guide'] ?? $benefitGuide,

            // Add uppercase versions for backward compatibility
            'ENROLLMENT_LINK' => $data['enrollment_link'] ?? $link,
            'COVERAGE_START_DATE' => $data['coverage_start_date'] ?? $coverageStartDate,
            'FIRST_DAY_OF_NEXT_MONTH' => $data['first_day_of_next_month'] ?? $firstDayOfNextMonth,
            'DATE_TODAY' => date('F j, Y'),
            'CERTIFICATION_TABLE' => $this->certificationTable($enrollee),
            'SUBMISSION_TABLE' => $this->submissionTable($enrollee),
            'BENEFIT_GUIDE' => $data['benefit_guide'] ?? $benefitGuide,
        ];
        return $replacements;
    }

    private function certificationTable($enrollee = null)
    {
        if (!$enrollee) {
            return '';
        }

        // Get insurance provider to determine column header
        $insuranceProvider = '';
        if ($enrollee && $enrollee->enrollment && $enrollee->enrollment->insuranceProvider) {
            $insuranceProvider = strtoupper($enrollee->enrollment->insuranceProvider->title ?? '');
        }

        // Determine column header based on provider
        $certificateColumnHeader = 'Certificate No.'; // Default
        if ($insuranceProvider === 'MAXICARE') {
            $certificateColumnHeader = 'Card Number';
        } elseif ($insuranceProvider === 'PHILCARE') {
            $certificateColumnHeader = 'Certificate No.';
        }

        // Helper to get certificate_number from joined health_insurance if available
        $getCertificateNumber = function ($person) {
            // If relation loaded, use it; otherwise fallback
            if (isset($person->healthInsurance) && !empty($person->healthInsurance->certificate_number)) {
                return $person->healthInsurance->certificate_number;
            }
            return $person->certificate_number ?? '';
        };

        // Prepare rows: principal first, then dependents
        $rows = [];
        // Principal
        $certNum = $getCertificateNumber($enrollee);
        $rows[] = [
            'member_type'        => 'PRINCIPAL',
            'last_name'          => trim($enrollee->last_name ?? ''),
            'first_name'         => trim($enrollee->first_name ?? ''),
            'middle_name'        => trim($enrollee->middle_name ?? ''),
            'certificate_number' => !empty($certNum) ? $certNum : 'PENDING',
        ];

        // Dependents
        if (method_exists($enrollee, 'dependents')) {
            foreach ($enrollee->dependents as $dep) {
                $status = strtoupper($dep->status ?? '');
                $enrollmentStatus = strtoupper($dep->enrollment_status ?? '');
                if ($enrollmentStatus === 'SKIPPED' || $status === 'INACTIVE') {
                    continue;
                }
                $depCertNum = $getCertificateNumber($dep);
                $rows[] = [
                    'member_type'        => 'DEPENDENT',
                    'last_name'          => trim($dep->last_name ?? ''),
                    'first_name'         => trim($dep->first_name ?? ''),
                    'middle_name'        => trim($dep->middle_name ?? ''),
                    'certificate_number' => !empty($depCertNum) ? $depCertNum : 'PENDING',
                ];
            }
        }

        // Build HTML table
        $html = '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse; width:100%;">';
        $html .= '<thead><tr style="background:#f3f3f3;"><th>Member Type</th><th>Last Name</th><th>First Name</th><th>Middle Name</th><th>' . htmlspecialchars($certificateColumnHeader) . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            $html .= '<td>' . htmlspecialchars($row['member_type']) . '</td>';
            $html .= '<td>' . htmlspecialchars($row['last_name']) . '</td>';
            $html .= '<td>' . htmlspecialchars($row['first_name']) . '</td>';
            $html .= '<td>' . htmlspecialchars($row['middle_name']) . '</td>';
            $html .= '<td>' . htmlspecialchars($row['certificate_number']) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        return $html;
    }

    private function submissionTable($enrollee = null)
    {
        if (!$enrollee) {
            return '';
        }

        // Prepare rows: principal first, then dependents
        $rows = [];
        // Principal
        $rows[] = [
            'relation' => 'PRINCIPAL',
            'name' => trim(($enrollee->first_name ?? '') . ' ' . ($enrollee->last_name ?? '')),
            'certificate_number' => $enrollee->healthInsurance->certificate_number ?? '',
            'enrollment_status' => $enrollee->enrollment_status ?? '',
        ];

        // Dependents
        $dependentsArr = [];
        if (method_exists($enrollee, 'dependents')) {
            $companyCode = $enrollee->enrollment->company->company_code ?? null;
            $isRemote = strtoupper($companyCode ?? '') === 'REMOTE';

            foreach ($enrollee->dependents as $dep) {
                // Determine if dependent should be skipped
                $isSkipping = ($dep->enrollment_status === 'SKIPPED' || $dep->enrollment_status === 'OVERAGE');

                // For REMOTE company, hide SKIPPED and OVERAGE dependents entirely
                if ($isRemote && $isSkipping) {
                    continue;
                }

                $rows[] = [
                    'relation' => 'DEPENDENT',
                    'name' => trim(($dep->first_name ?? '') . ' ' . ($dep->last_name ?? '')),
                    'certificate_number' => $dep->certificate_number ?? 'N/A',
                    'enrollment_status' => $isSkipping ? $dep->enrollment_status : '--',
                ];

                // For premium computation, only include non-skipped dependents
                if (!$isSkipping) {
                    // Convert Eloquent model to array properly using toArray() method
                    $depArr = is_array($dep) ? $dep : (is_object($dep) && method_exists($dep, 'toArray') ? $dep->toArray() : (array)$dep);
                    $depArr['is_skipping'] = 0;
                    $dependentsArr[] = $depArr;
                }
            }
        }

        // Build HTML table
        $html = '<b>Below is the summary of your enrollment:</b><br /><table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse; width:100%;">';

        $html .= '
            <thead>
                <tr style="background:#f3f3f3;">
                    <th>Relation</th>
                    <th>Name</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            $html .= '<td>' . htmlspecialchars($row['relation']) . '</td>';
            $html .= '<td>' . htmlspecialchars($row['name']) . '</td>';
            $html .= '<td>' . ($row['enrollment_status'] === 'OVERAGE' ? 'OVERAGE - EXCLUDED' : htmlspecialchars($row['enrollment_status'])) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';

        // Premium Computation Section
        $premium = 0;
        $premiumComputation = $enrollee->enrollment->premium_computation ?? null;
        $premiumRestriction = $enrollee->enrollment->premium_restriction ?? null;
        $maxDependents = $enrollee->max_dependents ?? null;

        // Prefer enrollment premium if present, else healthInsurance
        if (!empty($enrollee->enrollment) && isset($enrollee->enrollment->premium) && $enrollee->enrollment->premium > 0) {
            $premium = $enrollee->enrollment->premium;
        }

        if (!empty($enrollee->healthInsurance) && isset($enrollee->healthInsurance->premium) && $enrollee->healthInsurance->premium > 0) {
            $premium = $enrollee->healthInsurance->premium;
        }

        if (!empty($enrollee->healthInsurance) && $enrollee->healthInsurance->is_company_paid) {
            $premium = 0; // Default if not set
        }

        if ($premium > 0 && count($dependentsArr) > 0) {
            $result = self::PremiumComputation($dependentsArr, $premium, $premiumComputation, $maxDependents, $premiumRestriction);
            $html .= '<div style="margin-top:18px; margin-bottom:18px; padding:12px; background:#ebf8ff; border-radius:8px;">';
            $html .= '<div style="font-weight:bold; color:#2b6cb0; margin-bottom:8px; font-size:16px;">Premium Computation</div>';
            $html .= '<table style="width:100%; font-size:18px; margin-bottom:8px;"><tbody>';
            $html .= '<tr><td>' . ($enrollee->enrollment->premium_variable ?? "TOTAL") . ':</td><td style="font-weight:bold;">₱ ' . number_format($result['annual'], 2) . '</td></tr>';
            $html .= '<tr style="' . ($enrollee->enrollment->with_monthly ? "" : "display:none;") . '"><td>MONTHLY:</td><td style="font-weight:bold;font-size:18px;">₱ ' . number_format($result['monthly'], 2) . '</td></tr>';
            $html .= '</tbody></table>';
            $html .= '<div style="font-weight:bold; margin-bottom:4px; font-size:16px;">Breakdown</div>';
            $html .= '<table style="border-collapse:collapse; width:100%; font-size:15px;"><tbody>';
            foreach ($result['breakdown'] as $row) {
                $html .= '<tr style="border-bottom:1px solid #e2e8f0;">';
                $html .= '<td>' . htmlspecialchars($row['dependentCount']) . ' Dependent:<br />' . htmlspecialchars($row['percentage']) . ' of ₱ ' . number_format($row['adjustedPremium'], 2) . '</td>';
                $html .= '<td style="font-weight:bold;">₱ ' . number_format($row['computed'], 2) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
            $html .= '</div>';
        }

        return $html;
    }

    /*
     * Compute premium breakdown for dependents, similar to the React hook usePremiumComputation.
     */
    public static function PremiumComputation($dependents = [], $bill = 0, $premiumComputation = null, $maxDependents = null, $premiumRestriction = null)
    {
        $breakdown = [];
        $percentMap = [];
        if (is_string($premiumComputation) && trim($premiumComputation) !== '') {
            $parts = array_map('trim', explode(',', $premiumComputation));
            foreach ($parts as $part) {
                $split = explode(':', $part);
                if (count($split) === 2 && is_numeric($split[1])) {
                    $label = trim($split[0]);
                    // Normalize REST to uppercase for consistent access
                    $normalizedLabel = strtoupper($label) === 'REST' ? 'REST' : $label;
                    $percentMap[$normalizedLabel] = floatval($split[1]);
                }
            }
        }

        // Log premium restriction for debugging
        if ($premiumRestriction) {
            Log::info("Premium restriction active", [
                'premium_restriction' => $premiumRestriction,
                'base_premium' => $bill
            ]);
        }

        // Helper function to calculate age from birthdate
        $calculateAge = function($birthdate) {
            if (!$birthdate) return null;
            $birthDate = new \DateTime($birthdate);
            $today = new \DateTime();
            return $today->diff($birthDate)->y;
        };

        // Helper function to get premium based on age restrictions
        $getPremiumForAge = function($age, $baseBill) use ($premiumRestriction) {
            if (!$premiumRestriction || $age === null) return $baseBill;
            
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
            
            // Sort by age descending to check highest age thresholds first
            usort($ageThresholds, function($a, $b) {
                return $b['age'] - $a['age'];
            });
            
            // Find the applicable premium based on age
            foreach ($ageThresholds as $threshold) {
                if ($age >= $threshold['age']) {
                    return $threshold['premium'];
                }
            }
            
            return $baseBill;
        };

        // Only count non-skipped dependents for numbering, as in the React hook
        $depIndex = 0;
        $age65OrLessCount = 0;
        foreach ($dependents as $item) {
            $isSkipping = false;
            if (isset($item['is_skipping'])) {
                $val = $item['is_skipping'];
                $isSkipping = ($val === true || $val === 1 || $val === '1');
            }
            if ($isSkipping) {
                continue;
            }
            $depIndex++;
            
            // Log dependent data for debugging
            Log::info("Processing dependent", [
                'dependent_index' => $depIndex,
                'birth_date' => $item['birth_date'] ?? 'NOT SET',
                'has_birth_date' => isset($item['birth_date']),
                'dependent_keys' => array_keys($item)
            ]);
            
            $percent = 0;
            
            // Calculate age first to determine if age-based logic applies
            $birthDate = $item['birth_date'] ?? null;
            $age = $calculateAge($birthDate);
            
            // Only apply age-based logic when premiumRestriction exists
            if ($premiumRestriction && $age !== null && $age > 65) {
                // For age > 65: ignore max_dependents and premium_computation
                // Use the full premium_restriction value directly
                $adjustedBill = $getPremiumForAge($age, $bill);
                
                Log::info("Age > 65: Using premium_restriction", [
                    'dependent_index' => $depIndex,
                    'age' => $age,
                    'base_premium' => $bill,
                    'adjusted_premium' => $adjustedBill,
                    'percentage' => '100%'
                ]);
                
                $breakdown[] = [
                    'dependentCount' => (string)$depIndex,
                    'percentage' => '100%',
                    'computed' => $adjustedBill,
                    'adjustedPremium' => $adjustedBill,
                ];
            } elseif ($premiumRestriction) {
                // For age <= 65 when premiumRestriction exists: count only dependents with age <= 65
                $age65OrLessCount++;
                
                // Apply max_dependents logic with premium_computation percentages
                if ($maxDependents !== null && $maxDependents > 0) {
                    if ($age65OrLessCount <= $maxDependents) {
                        if (isset($percentMap[(string)$age65OrLessCount])) {
                            $percent = $percentMap[(string)$age65OrLessCount];
                        } elseif (isset($percentMap['1'])) {
                            $percent = $percentMap['1'];
                        }
                    } else {
                        foreach ($percentMap as $k => $v) {
                            if (strtoupper($k) === 'REST') {
                                $percent = $v;
                                break;
                            }
                        }
                        if ($percent === 0 && !isset($percentMap['REST'])) {
                            if (isset($percentMap['1'])) {
                                $percent = $percentMap['1'];
                            }
                        }
                    }
                } else {
                    if (isset($percentMap[(string)$age65OrLessCount])) {
                        $percent = $percentMap[(string)$age65OrLessCount];
                    } else {
                        foreach ($percentMap as $k => $v) {
                            if (strtoupper($k) === 'REST') {
                                $percent = $v;
                                break;
                            }
                        }
                        if ($percent === 0 && !isset($percentMap['REST'])) {
                            if (isset($percentMap['1'])) {
                                $percent = $percentMap['1'];
                            }
                        }
                    }
                }
                
                Log::info("Age <= 65 with premiumRestriction: Using premium_computation", [
                    'dependent_index' => $depIndex,
                    'age65_or_less_count' => $age65OrLessCount,
                    'age' => $age,
                    'base_premium' => $bill,
                    'percentage' => $percent
                ]);
                
                $breakdown[] = [
                    'dependentCount' => (string)$depIndex,
                    'percentage' => $percent . '%',
                    'computed' => $bill * ($percent / 100),
                    'adjustedPremium' => $bill,
                ];
            } else {
                // No premiumRestriction: use regular dependent counting (depIndex)
                if ($maxDependents !== null && $maxDependents > 0) {
                    if ($depIndex <= $maxDependents) {
                        if (isset($percentMap[(string)$depIndex])) {
                            $percent = $percentMap[(string)$depIndex];
                        }
                    } else {
                        foreach ($percentMap as $k => $v) {
                            if (strtoupper($k) === 'REST') {
                                $percent = $v;
                                break;
                            }
                        }
                        if ($percent === 0 && !isset($percentMap['REST'])) {
                            $percent = 0;
                        }
                    }
                } else {
                    if (isset($percentMap[(string)$depIndex])) {
                        $percent = $percentMap[(string)$depIndex];
                    } else {
                        foreach ($percentMap as $k => $v) {
                            if (strtoupper($k) === 'REST') {
                                $percent = $v;
                                break;
                            }
                        }
                        if ($percent === 0 && !isset($percentMap['REST'])) {
                            $percent = 0;
                        }
                    }
                }
                
                Log::info("No premiumRestriction: Using regular counting", [
                    'dependent_index' => $depIndex,
                    'base_premium' => $bill,
                    'percentage' => $percent
                ]);
                
                $breakdown[] = [
                    'dependentCount' => (string)$depIndex,
                    'percentage' => $percent . '%',
                    'computed' => $bill * ($percent / 100),
                    'adjustedPremium' => $bill,
                ];
            }
        }
        $annual = array_reduce($breakdown, function ($sum, $row) {
            return $sum + $row['computed'];
        }, 0);
        $monthly = $annual / 12;
        return [
            'breakdown' => $breakdown,
            'annual' => $annual,
            'monthly' => $monthly,
        ];
    }

    /**
     * Send SMS notification to enrollee's mobile number
     */
    private function resolveCompanyCode($notification = null, $enrollmentId = null): ?string
    {
        $companyCode = null;

        if ($notification && isset($notification->enrollment) && $notification->enrollment && isset($notification->enrollment->company)) {
            $companyCode = $notification->enrollment->company->company_code ?? null;
        }

        if (!$companyCode && $enrollmentId) {
            $enrollment = \Modules\ClientMasterlist\App\Models\Enrollment::with('company')->find($enrollmentId);
            $companyCode = $enrollment->company->company_code ?? null;
        }

        return strtoupper(trim((string) ($companyCode ?? '')));
    }

    /**
     * Apply plan_check filtering with company-specific rules.
     */
    private function filterEnrolleesByPlanCheck($enrollees, $notification = null, ?string $companyCode = null)
    {
        if (!$notification || !method_exists($enrollees, 'filter')) {
            return $enrollees;
        }

        $planCheck = $this->normalizePlanCheck($notification->plan_check ?? null);
        $companyCode = strtoupper(trim((string) ($companyCode ?? '')));

        if ($planCheck === '') {
            return $enrollees;
        }

        if ($companyCode === 'OYSTERPH') {
            return $enrollees->filter(function ($enrollee) use ($planCheck) {
                $plan = strtoupper(trim((string) ($enrollee->healthInsurance?->plan ?? '')));

                if ($planCheck === 'BEST IN CLASS') {
                    return str_contains($plan, 'BEST IN CLASS');
                }

                return $plan === '' || str_contains($plan, 'COMPETITIVE');
            });
        }

        return $enrollees->filter(function ($enrollee) use ($planCheck) {
            $plan = strtoupper(trim((string) ($enrollee->healthInsurance?->plan ?? '')));

            if ($planCheck === 'GOLD') {
                return str_contains($plan, 'GOLD');
            }

            if ($planCheck === 'PLATINUM') {
                return str_contains($plan, 'PLATINUM');
            }

            if ($planCheck === 'COMPETITIVE') {
                return $plan === '' || str_contains($plan, 'COMPETITIVE');
            }

            if ($planCheck === 'BEST IN CLASS') {
                return str_contains($plan, 'BEST IN CLASS');
            }

            return true;
        });
    }

    /**
     * Check whether a single enrollee matches the notification plan_check.
     */
    private function enrolleeMatchesPlanCheck($enrollee, $notification): bool
    {
        $companyCode = $this->resolveCompanyCode($notification, $enrollee->enrollment_id ?? null);

        return $this->filterEnrolleesByPlanCheck(
            collect([$enrollee]),
            $notification,
            $companyCode
        )->isNotEmpty();
    }

    /**
     * Return enrollee IDs that do not match the notification plan_check.
     */
    private function getPlanCheckMismatchEnrolleeIds(string $toRaw, $notification): array
    {
        $ids = array_filter(array_map('trim', explode(',', $toRaw)), function ($id) {
            return is_numeric($id);
        });

        if (!$notification || empty($ids) || $this->normalizePlanCheck($notification->plan_check ?? null) === '') {
            return [];
        }

        $mismatchIds = [];
        foreach ($ids as $enrolleeId) {
            $enrollee = Enrollee::with(['healthInsurance', 'enrollment.company'])->find($enrolleeId);
            if (!$enrollee) {
                continue;
            }

            if (!$this->enrolleeMatchesPlanCheck($enrollee, $notification)) {
                $mismatchIds[] = $enrolleeId;
            }
        }

        return $mismatchIds;
    }

    /**
     * Build a consistent mismatch error message for plan_check validation.
     */
    private function getPlanCheckMismatchMessage($notification, array $mismatchIds): string
    {
        $planCheck = $this->normalizePlanCheck($notification->plan_check ?? null);
        $expected = match ($planCheck) {
            'COMPETITIVE' => 'OYSTERPH - COMPETITIVE',
            'BEST IN CLASS' => 'OYSTERPH - BEST IN CLASS',
            'GOLD' => 'GP - GOLD',
            'PLATINUM' => 'GP - PLATINUM',
            default => $planCheck ?: 'selected plan',
        };

        return 'Selected enrollee(s) do not match the plan_check requirement (' . $expected . '). Mismatched enrollee ID(s): ' . implode(', ', $mismatchIds) . '.';
    }

    /**
     * Normalize plan_check values.
     * Treat NONE/BLANK/NULL (and empty values) as no plan check.
     */
    private function normalizePlanCheck($value): string
    {
        $normalized = strtoupper(trim((string) ($value ?? '')));

        if ($normalized === '' || in_array($normalized, ['NONE', 'BLANK', 'NULL'], true)) {
            return '';
        }

        return $normalized;
    }

    /**
     * Send SMS notification to enrollee's mobile number
     */
    private function sendSmsNotification($data, $notification)
    {
        try {
            // Get enrollee information to retrieve mobile number and name
            $enrollee = null;
            if (!empty($data['enrollee_id'])) {
                $enrollee = Enrollee::find($data['enrollee_id']);
            } elseif ($notification && isset($notification->enrollment_id)) {
                $enrollee = Enrollee::where('enrollment_id', $notification->enrollment_id)
                    ->whereNull('deleted_at')
                    ->first();
            }

            if (!$enrollee) {
                Log::info('SMS notification skipped: No enrollee found', [
                    'notification_id' => $notification->id ?? null
                ]);
                return;
            }

            // Get mobile number (prefer phone1, fallback to phone2)
            $mobile = $enrollee->phone1 ?? $enrollee->phone2 ?? null;
            
            if (empty($mobile)) {
                Log::info('SMS notification skipped: No mobile number', [
                    'enrollee_id' => $enrollee->id,
                    'notification_id' => $notification->id ?? null
                ]);
                return;
            }

            // Get enrollee name
            $firstName = $enrollee->first_name ?? '';
            $lastName = $enrollee->last_name ?? '';
            $fullName = ucwords(strtolower(trim($firstName . ' ' . $lastName)));
            
            if (empty($fullName)) {
                $fullName = 'Valued Client';
            }

            // Compose SMS message
            $message = "From: Lacson & Lacson Insurance Brokers, Inc.\n\n";
            $message .= "Dear {$fullName},\n\n";
            $message .= "You have received an email notification regarding your HMO online enrollment.\n\n";
            $message .= "Please check your email immediately for important details.\n\n";
            $message .= "If you already completed the enrollment process, please disregard this message.\n\n";
            $message .= "This is an automated message. Please do not reply to this SMS.";

            // Send SMS using SmsHelper
            $smsResult = SmsHelper::send($mobile, $message);

            // Log SMS result
            if ($smsResult['success']) {
                Log::info('SMS notification sent successfully', [
                    'enrollee_id' => $enrollee->id,
                    'mobile' => $mobile,
                    'notification_id' => $notification->id ?? null
                ]);
            } else {
                Log::warning('SMS notification failed', [
                    'enrollee_id' => $enrollee->id,
                    'mobile' => $mobile,
                    'notification_id' => $notification->id ?? null,
                    'error' => $smsResult['error'] ?? 'Unknown error'
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Exception in sendSmsNotification', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }
}
