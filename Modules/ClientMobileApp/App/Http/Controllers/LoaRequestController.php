<?php

namespace Modules\ClientMobileApp\App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\ClientMobileApp\App\Models\MobileConfiguration;
use Modules\ClientMobileApp\App\Models\Doctor;
use Modules\ClientMobileApp\App\Models\Hospital;
use Modules\ClientMobileApp\App\Models\Masterlist;
use Modules\ClientMobileApp\App\Models\MobileComplaint;
use Modules\ClientMobileApp\App\Models\MobileLoaRequestDetail;
use Modules\ClientMobileApp\App\Models\MobileLoaRequestSubmission;
use Modules\ClientMobileApp\App\Models\MobileLoaStatusSnapshot;
use Modules\ClientMobileApp\App\Models\PortalComplaint;
use Modules\ClientMobileApp\App\Models\PortalRequest;
use Modules\ClientMobileApp\App\Services\ClientCareAuthenticationException;
use Modules\ClientMobileApp\App\Services\ClientCareLoaApiService;
use Modules\ClientMobileApp\App\Services\MemberAccess;
use Modules\ClientMobileApp\App\Services\MobileNotifier;
use RuntimeException;

/**
 * LOA / HMO requests from llibiapp_portal.app_portal_requests.
 */
class LoaRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'member_id' => ['sometimes', 'string', 'max:15'],
            'status' => ['sometimes', 'string', 'in:Approved,Denied,Pending Approval,Used,Sent'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.config('clientmobiledata.max_per_page', 100)],
        ]);

        $member = MemberAccess::resolve($request, $request->input('member_id'));

        if (! $member) {
            return response()->json(['message' => 'Link a valid member profile before viewing LOA requests.'], 404);
        }

        $familyRequesterIds = MemberAccess::familyRequesterIds($member);
        $familyClaimRequestIds = $this->familyClaimRequestIds($member, $familyRequesterIds);
        $requesterIds = array_values(array_unique([
            $member->member_id,
            ...$familyRequesterIds,
        ]));

        $portalQuery = PortalRequest::query()
            ->where(function ($query) use ($member, $familyClaimRequestIds) {
                $query->where('app_portal_requests.member_id', $member->member_id)
                    ->orWhereIn('app_portal_requests.id', $familyClaimRequestIds);
            })
            ->when(
                $request->filled('status'),
                fn ($q) => $q->where('app_portal_requests.loa_status', $request->status)
            );
        $thirdPartyQuery = MobileLoaRequestSubmission::query()
            ->where(function ($query) use ($member, $familyRequesterIds) {
                $query->where('member_id', $member->member_id);

                if ($familyRequesterIds !== []) {
                    $query->orWhere(function ($familyQuery) use ($member, $familyRequesterIds) {
                        $familyQuery->whereIn('member_id', $familyRequesterIds)
                            ->where(function ($patientQuery) use ($member) {
                                $patientQuery
                                    ->where('details->mobile_details->patient->member_id', $member->member_id)
                                    ->orWhere('details->mobile_details->patient_member_id', $member->member_id);
                            });
                    });
                }
            })
            ->whereNull('portal_request_id')
            ->where('status', 'completed')
            ->whereNotNull('details')
            ->when(
                $request->filled('status') && $request->input('status') !== 'Sent',
                fn ($query) => $query->whereRaw('1 = 0')
            );
        $perPage = $request->integer('per_page', config('clientmobiledata.per_page', 20));
        $page = LengthAwarePaginator::resolveCurrentPage();
        $candidateCount = $page * $perPage;
        $portalTotal = (clone $portalQuery)->count();
        $thirdPartyTotal = (clone $thirdPartyQuery)->count();

        $portalRequests = (clone $portalQuery)
            ->leftJoin(
                'app_portal_clients',
                'app_portal_clients.id',
                '=',
                'app_portal_requests.client_id'
            )
            ->select([
                ...array_map(
                    static fn (string $column): string => "app_portal_requests.{$column} as {$column}",
                    PortalRequest::PUBLIC_COLUMNS
                ),
                'app_portal_clients.remarks as remarks',
                'app_portal_clients.provider_remarks as provider_remarks',
            ])
            ->orderByDesc('app_portal_requests.created_at')
            ->limit($candidateCount)
            ->get();

        $details = MobileLoaRequestDetail::query()
            ->whereIn('member_id', $requesterIds)
            ->whereIn('portal_request_id', $portalRequests->pluck('id'))
            ->get()
            ->keyBy('portal_request_id');

        $portalRequests->each(function (PortalRequest $loaRequest) use ($details) {
            $loaRequest->setAttribute(
                'mobile_details',
                $details->get($loaRequest->id)?->details
            );
        });

        $thirdPartyCandidates = (clone $thirdPartyQuery)
            ->orderByDesc('created_at')
            ->limit($candidateCount)
            ->get()
            ->map(function (MobileLoaRequestSubmission $submission): array {
                $details = $submission->details;

                return [
                    'id' => 'submission-'.$submission->id,
                    'member_id' => $submission->member_id,
                    'provider_id' => $details['provider_id'] ?? null,
                    'provider' => $details['provider'] ?? null,
                    'loa_type' => $details['loa_type'] ?? null,
                    'complaint' => $details['complaint'] ?? null,
                    'loa_status' => 'Sent',
                    'mobile_details' => $details['mobile_details'] ?? null,
                    'created_at' => $submission->created_at,
                    'updated_at' => $submission->updated_at,
                ];
            });
        $thirdPartySubmissions = $thirdPartyCandidates
            ->reject(fn (array $submission) => $this->hasMirroredPortalRequest(
                $submission,
                $portalRequests,
                $member->member_id
            ))
            ->values();
        $mirroredSubmissionCount = $thirdPartyCandidates->count() - $thirdPartySubmissions->count();

        $allRequests = $portalRequests
            ->concat($thirdPartySubmissions)
            ->sortByDesc('created_at')
            ->values();

        return response()->json(new LengthAwarePaginator(
            $allRequests->forPage($page, $perPage)->values(),
            $portalTotal + $thirdPartyTotal - $mirroredSubmissionCount,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        ));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'member_id' => ['sometimes', 'string', 'max:15'],
        ]);

        $member = MemberAccess::resolve($request, $request->input('member_id'));

        if (! $member) {
            return response()->json(['message' => 'Link a valid member profile before viewing LOA requests.'], 404);
        }

        $familyRequesterIds = MemberAccess::familyRequesterIds($member);
        $familyClaimRequestIds = $this->familyClaimRequestIds($member, $familyRequesterIds);
        $requesterIds = array_values(array_unique([
            $member->member_id,
            ...$familyRequesterIds,
        ]));

        $loaRequest = PortalRequest::query()
            ->select(PortalRequest::PUBLIC_COLUMNS)
            ->where(function ($query) use ($member, $familyClaimRequestIds) {
                $query->where('member_id', $member->member_id)
                    ->orWhereIn('id', $familyClaimRequestIds);
            })
            ->find($id);

        if (! $loaRequest) {
            return response()->json(['message' => 'LOA request not found.'], 404);
        }

        $details = MobileLoaRequestDetail::query()
            ->where('portal_request_id', $loaRequest->id)
            ->whereIn('member_id', $requesterIds)
            ->first();
        $loaRequest->setAttribute('mobile_details', $details?->details);

        return response()->json(['request' => $loaRequest]);
    }

    public function store(Request $request, ClientCareLoaApiService $clientCareApi): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key');
        if (! is_string($idempotencyKey) || ! Str::isUuid($idempotencyKey)) {
            return response()->json([
                'message' => 'A valid Idempotency-Key header is required.',
            ], 422);
        }

        $validated = $request->validate([
            'member_id' => ['sometimes', 'string', 'max:15'],
            'provider_id' => ['required', 'integer'],
            'doctor_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'loa_type' => ['required', 'string', 'in:consultation,laboratory'],
            'complaint_id' => ['required_if:loa_type,consultation', 'nullable', 'integer'],
            'complaint_source' => ['sometimes', 'string', 'in:catalog,custom'],
            'mobile_details' => ['required', 'array'],
            'mobile_details.patient_member_id' => ['required', 'string', 'max:15'],
            'mobile_details.patient_details_source' => ['required', 'string', 'in:personal,insurance'],
            'mobile_details.patient_last_name' => ['required', 'string', 'max:255'],
            'mobile_details.patient_first_name' => ['required', 'string', 'max:255'],
            'mobile_details.patient_birth_date' => ['required', 'date_format:Y-m-d'],
            'mobile_details.dependent_consent' => ['sometimes', 'boolean'],
            'mobile_details.health_information_consent' => ['sometimes', 'accepted'],
            'mobile_details.contact_number' => ['sometimes', 'nullable', 'string', 'regex:/^09[0-9]{9}$/'],
            'mobile_details.alternate_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'mobile_details.notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'doctor_request' => [
                'required_if:loa_type,laboratory',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:10240',
            ],
        ]);

        $configuration = MobileConfiguration::query()
            ->where('config_key', 'loa_request_backend')
            ->first();
        $backend = $configuration?->config_value ?? 'system';
        if (! in_array($backend, ['system', 'third_party'], true)) {
            Log::error('Invalid mobile LOA backend configuration.');

            return response()->json(['message' => 'The LOA request backend is misconfigured.'], 500);
        }

        if ($backend === 'third_party' && ! $clientCareApi->isConfigured($configuration)) {
            Log::error('Third-party LOA backend is selected without API configuration.');

            return response()->json([
                'message' => 'The third-party LOA backend is not configured. Your request was not submitted; contact support.',
            ], 503);
        }

        // The member must exist in the sync masterlist before a LOA
        // request can be filed against it.
        $member = MemberAccess::resolve($request, $validated['member_id'] ?? null);

        if (! $member) {
            return response()->json([
                'message' => 'Link a valid member profile before submitting a LOA request.',
            ], 422);
        }

        $provider = Hospital::query()
            ->where('status', 1)
            ->where('accredited', 1)
            ->find($validated['provider_id']);

        if (! $provider) {
            return response()->json(['message' => 'Select a currently accredited provider.'], 422);
        }

        $doctor = null;
        if (! empty($validated['doctor_id'])) {
            $doctor = Doctor::query()
                ->where('status', 1)
                ->whereHas('clinics', fn ($query) => $query
                    ->where('hospital_id', $provider->id)
                    ->where('status', 1))
                ->find($validated['doctor_id']);

            if (! $doctor) {
                return response()->json([
                    'message' => 'Select an active doctor affiliated with the selected provider.',
                ], 422);
            }
        }

        $complaintTitle = 'Laboratory request';
        if ($validated['loa_type'] === 'consultation') {
            $complaint = ($validated['complaint_source'] ?? 'catalog') === 'custom'
                ? MobileComplaint::query()->find($validated['complaint_id'])
                : PortalComplaint::query()->where('is_status', 1)->find($validated['complaint_id']);

            if (! $complaint) {
                return response()->json(['message' => 'Select an active chief complaint.'], 422);
            }

            $complaintTitle = $complaint->title;
        }

        $mobileDetails = $validated['mobile_details'] ?? [];
        $patient = $this->resolvePatient($member, $mobileDetails['patient_member_id']);
        if (! $patient) {
            return response()->json([
                'message' => 'Select the linked member or an eligible family member as the patient.',
            ], 422);
        }

        if (
            $patient->member_id !== $member->member_id
            && ! MemberAccess::isMinorMember($patient)
            && ! ($mobileDetails['dependent_consent'] ?? false)
        ) {
            return response()->json([
                'message' => MemberAccess::isPrincipalMember($patient)
                    ? "Confirm that you have secured the adult patient's consent before submitting this request."
                    : "Confirm that you have secured the adult dependent's consent before submitting this request.",
            ], 422);
        }

        $mobileDetails['patient'] = [
            'member_id' => $patient->member_id,
            'first_name' => $mobileDetails['patient_first_name'],
            'last_name' => $mobileDetails['patient_last_name'],
            'birth_date' => $mobileDetails['patient_birth_date'],
            'relation' => $patient->relation,
            'details_source' => $mobileDetails['patient_details_source'],
        ];

        $attachmentPath = null;
        if ($request->hasFile('doctor_request')) {
            $attachmentPath = $request->file('doctor_request')->store('mobile-loa-requests', 'local');
            if ($attachmentPath === false) {
                return response()->json(['message' => 'The doctor request could not be stored.'], 500);
            }

            $mobileDetails['doctor_request_name'] =
                $request->file('doctor_request')->getClientOriginalName();
        }

        $requestHash = $this->requestHash(
            $request,
            $validated,
            $member,
            $provider,
            $doctor,
            $complaintTitle,
            $mobileDetails
        );

        try {
            $submission = MobileLoaRequestSubmission::create([
                'idempotency_key' => $idempotencyKey,
                'member_id' => $member->member_id,
                'request_hash' => $requestHash,
                'status' => 'processing',
                'details' => $backend === 'third_party' ? [
                    'loa_type' => $validated['loa_type'],
                    'provider_id' => $provider->id,
                    'provider' => $provider->name,
                    'doctor_id' => $doctor?->id,
                    'complaint' => $complaintTitle,
                    'mobile_details' => $mobileDetails,
                ] : null,
            ]);
        } catch (QueryException $exception) {
            $submission = MobileLoaRequestSubmission::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (! $submission) {
                $this->deleteAttachment($attachmentPath);
                throw $exception;
            }

            $this->deleteAttachment($attachmentPath);

            if (! hash_equals($submission->request_hash, $requestHash)) {
                return response()->json([
                    'message' => 'This Idempotency-Key was already used for a different LOA request.',
                ], 409);
            }

            return $this->existingSubmissionResponse($submission);
        }

        unset($validated['mobile_details']);
        unset($validated['doctor_request']);
        unset($validated['complaint_id']);
        unset($validated['complaint_source']);
        unset($validated['doctor_id']);

        if ($backend === 'system') {
            try {
                $loaRequest = PortalRequest::create([
                    ...$validated,
                    'member_id' => $member->member_id,
                    'provider_id' => $provider->id,
                    'provider' => $provider->name,
                    'doctor_id' => $doctor?->id,
                    'doctor_name' => $doctor
                        ? trim(implode(' ', array_filter([
                            $doctor->first,
                            $doctor->middle,
                            $doctor->last,
                        ])))
                        : null,
                    'complaint' => $complaintTitle,
                    'loa_attachment' => $attachmentPath,
                    'loa_status' => 'Pending Approval',
                ]);
            } catch (QueryException $exception) {
                $this->deleteAttachment($attachmentPath);
                $submission->delete();

                throw $exception;
            }
        } else {
            $employee = $this->resolveEmployee($member);
            if (! $employee) {
                $this->deleteAttachment($attachmentPath);
                $submission->delete();

                return response()->json([
                    'message' => 'The employee record could not be found for the ClientCare request.',
                ], 422);
            }

            try {
                $response = $this->submitThirdPartyRequest(
                    $clientCareApi,
                    $configuration,
                    $request,
                    $validated['loa_type'],
                    $patient,
                    $employee,
                    $provider,
                    $doctor,
                    $complaintTitle,
                    $attachmentPath
                );
            } catch (ClientCareAuthenticationException $exception) {
                $this->deleteAttachment($attachmentPath);
                $submission->status = 'failed';
                $submission->save();
                Log::warning('ClientCare rejected the credentials for a mobile LOA request.');

                return response()->json([
                    'message' => 'ClientCare rejected the API credentials. No LOA was submitted; contact support.',
                ], 502);
            } catch (ConnectionException|RequestException $exception) {
                $this->deleteAttachment($attachmentPath);
                $status = $exception instanceof RequestException
                    ? $exception->response->status()
                    : null;
                $submission->status = $status !== null && $status >= 400 && $status < 500
                    ? 'failed'
                    : 'unconfirmed';
                $submission->save();
                Log::warning('ClientCare LOA request could not be confirmed.', [
                    'submission_id' => $submission->id,
                    'status' => $status,
                    'clientcare_message' => $exception instanceof RequestException
                        ? $exception->response->json('message')
                        : null,
                ]);

                return $this->existingSubmissionResponse($submission);
            }

            $this->deleteAttachment($attachmentPath);
            $rejected = $response->json('success') === false
                || in_array($response->json('status'), ['error', 'failed', 'rejected'], true);
            if ($rejected) {
                $submission->status = 'failed';
                $submission->save();
                Log::warning('ClientCare rejected a mobile LOA request.', [
                    'submission_id' => $submission->id,
                ]);

                return $this->existingSubmissionResponse($submission);
            }

            $submission->status = 'completed';
            $submission->save();
            $this->notifySubmitted($request, $provider->name);

            return response()->json([
                'message' => 'LOA request submitted successfully.',
                'request' => null,
            ], 201);
        }

        $submission->portal_request_id = $loaRequest->id;
        $submission->save();

        try {
            MobileLoaRequestDetail::create([
                'portal_request_id' => $loaRequest->id,
                'member_id' => $member->member_id,
                'details' => $mobileDetails,
            ]);
        } catch (QueryException $exception) {
            report($exception);

            return response()->json([
                'message' => "LOA request {$loaRequest->id} was saved, but its mobile details could not be saved. Do not resubmit; contact support.",
            ], 503);
        }

        $submission->status = 'completed';
        $submission->save();
        rescue(fn () => MobileLoaStatusSnapshot::updateOrCreate(
            ['portal_request_id' => $loaRequest->id],
            ['member_id' => $member->member_id, 'loa_status' => $loaRequest->loa_status]
        ));
        $this->notifySubmitted($request, $provider->name);

        return response()->json([
            'message' => 'LOA request submitted successfully.',
            'request' => [
                ...$loaRequest->only(PortalRequest::PUBLIC_COLUMNS),
                'mobile_details' => $mobileDetails,
            ],
        ], 201);
    }

    private function existingSubmissionResponse(MobileLoaRequestSubmission $submission): JsonResponse
    {
        if ($submission->status === 'failed') {
            return response()->json([
                'message' => 'ClientCare rejected this LOA request. Do not resubmit; contact support.',
                'portal_request_id' => $submission->portal_request_id,
            ], 502);
        }

        if ($submission->status === 'unconfirmed') {
            return response()->json([
                'message' => 'ClientCare submission could not be confirmed. Do not resubmit; contact support.',
                'portal_request_id' => $submission->portal_request_id,
            ], 502);
        }

        if ($submission->status !== 'completed') {
            return response()->json([
                'message' => 'This LOA submission is already being processed or was saved. Do not submit it again.',
                'portal_request_id' => $submission->portal_request_id,
            ], 409);
        }

        if ($submission->portal_request_id === null) {
            return response()->json([
                'message' => 'LOA request submitted successfully.',
                'request' => null,
            ], 200);
        }

        $loaRequest = PortalRequest::query()
            ->select(PortalRequest::PUBLIC_COLUMNS)
            ->find($submission->portal_request_id);

        if (! $loaRequest) {
            return response()->json([
                'message' => 'The original LOA submission was recorded but could not be retrieved. Do not submit it again; contact support.',
            ], 503);
        }

        $details = MobileLoaRequestDetail::query()
            ->where('portal_request_id', $loaRequest->id)
            ->where('member_id', $submission->member_id)
            ->first();

        return response()->json([
            'message' => 'LOA request submitted successfully.',
            'request' => [
                ...$loaRequest->only(PortalRequest::PUBLIC_COLUMNS),
                'mobile_details' => $details?->details,
            ],
        ], 200);
    }

    private function requestHash(
        Request $request,
        array $validated,
        Masterlist $member,
        Hospital $provider,
        ?Doctor $doctor,
        string $complaintTitle,
        array $mobileDetails
    ): string {
        $data = [
            'member_id' => $member->member_id,
            'provider_id' => $provider->id,
            'doctor_id' => $doctor?->id,
            'loa_type' => $validated['loa_type'],
            'complaint_id' => $validated['complaint_id'] ?? null,
            'complaint_source' => $validated['complaint_source'] ?? null,
            'complaint_title' => $complaintTitle,
            'mobile_details' => $mobileDetails,
            'attachment_hash' => $request->hasFile('doctor_request')
                ? hash_file('sha256', $request->file('doctor_request')->getRealPath())
                : null,
        ];

        return hash('sha256', json_encode($this->sortKeysRecursively($data), JSON_THROW_ON_ERROR));
    }

    private function sortKeysRecursively(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortKeysRecursively($value);
            }
        }

        if (! array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }

    private function submitThirdPartyRequest(
        ClientCareLoaApiService $clientCareApi,
        MobileConfiguration $configuration,
        Request $request,
        string $loaType,
        Masterlist $patient,
        Masterlist $employee,
        Hospital $provider,
        ?Doctor $doctor,
        string $complaintTitle,
        ?string $attachmentPath
    ): Response {
        $doctorName = $doctor
            ? trim(implode(' ', array_filter([
                $doctor->first,
                $doctor->middle,
                $doctor->last,
            ])))
            : '--';
        $providerValue = ($provider->id ?? 0).'||'.($provider->name ?? 'N/A').'--'.($doctor?->id ?? 0).'||'.($doctorName ?? 'N/A');
        
        /* Log::info('Submitting mobile LOA request to ClientCare.', [
            'loa_type' => $loaType,
            'provider' => $providerValue,
        ]); */

        $optionalContactDetails = [];
        if ($request->filled('mobile_details.alternate_email')) {
            $optionalContactDetails['alt_email'] = $request->input('mobile_details.alternate_email');
        }
        if ($request->filled('mobile_details.contact_number')) {
            $optionalContactDetails['contact'] = $request->input('mobile_details.contact_number');
        }

        $payload = [
            'verificationDetailsType' => 'insurance',
            'erCardNumber' => $patient->member_id,
            'dob' => Carbon::parse($patient->birth_date)->toDateString(),
            'patientType' => strtoupper((string) $patient->relation) === 'EMPLOYEE'
                ? 'employee'
                : 'dependent',
            'patientFirstName' => $patient->first_name,
            'patientLastName' => $patient->last_name,
            'employeeFirstName' => $employee->first_name,
            'employeeLastName' => $employee->last_name,
            'email' => (string) $request->user()->email,
            ...$optionalContactDetails,
            'platform' => 'mobile',
            'provider' => $providerValue,
            'loaType' => $loaType,
        ];

        if ($loaType === 'consultation') {
            $payload['complaint'] = [['label' => $complaintTitle]];
            Log::info('ClientCare consultation LOA payload.', [
                'payload' => $payload,
            ]);

            return $clientCareApi->submitConsultation($configuration, $payload);
        }

        $file = $request->file('doctor_request');
        if (! $file || $attachmentPath === null) {
            throw new RuntimeException('The laboratory request attachment is unavailable.');
        }

        $payload['cceId'] = 'null';
        Log::info('ClientCare laboratory LOA payload.', [
            'payload' => $payload,
        ]);

        return $clientCareApi->submitLaboratory(
            $configuration,
            $payload,
            Storage::disk('local')->get($attachmentPath),
            $file->getClientOriginalName()
        );
    }

    private function notifySubmitted(Request $request, ?string $providerName): void
    {
        app(MobileNotifier::class)->notifyUser(
            $request->user(),
            'loa_submitted',
            'LOA request submitted',
            'Your LOA request'.($providerName ? " for {$providerName}" : '').' was submitted. We will notify you once it is reviewed.',
            ['route' => '/main/active-claims']
        );
    }

    private function resolveEmployee(Masterlist $member): ?Masterlist
    {
        if (strtoupper((string) $member->relation) === 'EMPLOYEE') {
            return $member;
        }

        if (empty($member->empcode)) {
            return null;
        }

        return Masterlist::query()
            ->select(Masterlist::PUBLIC_COLUMNS)
            ->where('company_code', $member->company_code)
            ->where('empcode', $member->empcode)
            ->where('relation', 'EMPLOYEE')
            ->first();
    }

    private function deleteAttachment(?string $attachmentPath): void
    {
        if ($attachmentPath !== null && ! Storage::disk('local')->delete($attachmentPath)) {
            report(new RuntimeException('Unable to remove an orphaned mobile LOA attachment.'));
        }
    }

    private function resolvePatient(Masterlist $member, string $patientMemberId): ?Masterlist
    {
        if ($patientMemberId === $member->member_id) {
            return $member;
        }

        return MemberAccess::resolveDependent($member, $patientMemberId);
    }

    /**
     * Find LOA requests filed by an employee or spouse for this member.
     *
     * @param  array<int, string>  $requesterIds
     * @return array<int, int>
     */
    private function familyClaimRequestIds(Masterlist $member, array $requesterIds): array
    {
        if ($requesterIds === []) {
            return [];
        }

        return MobileLoaRequestDetail::query()
            ->whereIn('member_id', $requesterIds)
            ->where(function ($query) use ($member) {
                $query->where('details->patient->member_id', $member->member_id)
                    ->orWhere('details->patient_member_id', $member->member_id);
            })
            ->pluck('portal_request_id')
            ->all();
    }

    /**
     * Avoid listing the same third-party LOA twice when ClientCare also writes
     * its portal row for the patient.
     *
     * @param  array<string, mixed>  $submission
     * @param  iterable<PortalRequest>  $portalRequests
     */
    private function hasMirroredPortalRequest(
        array $submission,
        iterable $portalRequests,
        string $memberId
    ): bool {
        $patientMemberId = data_get($submission, 'mobile_details.patient.member_id')
            ?? data_get($submission, 'mobile_details.patient_member_id');
        $submissionCreatedAt = $submission['created_at'] ?? null;

        if ($patientMemberId !== $memberId || ! $submissionCreatedAt) {
            return false;
        }

        foreach ($portalRequests as $portalRequest) {
            if (
                $portalRequest->member_id !== $memberId
                || (string) $portalRequest->provider_id !== (string) ($submission['provider_id'] ?? '')
                || $portalRequest->loa_type !== ($submission['loa_type'] ?? null)
                || $portalRequest->complaint !== ($submission['complaint'] ?? null)
                || ! $portalRequest->created_at
            ) {
                continue;
            }

            if (Carbon::parse($portalRequest->created_at)->diffInSeconds(Carbon::parse($submissionCreatedAt)) <= 300) {
                return true;
            }
        }

        return false;
    }
}
