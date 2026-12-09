<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\ClientMobileApp\App\Models\MobileUser;
use Modules\ClientMobileApp\App\Models\Masterlist;
use Tests\TestCase;

class MobileComplaintTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['mysql', 'mysql_masterlist', 'mysql_sync'] as $connection) {
            config(["database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ]]);
            DB::purge($connection);
        }

        $migration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_11_22_000008_create_mobile_complaints_table.php');
        $migration->up();
        Schema::connection('mysql_masterlist')->create('app_portal_complaints', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->boolean('is_status');
        });
        DB::connection('mysql_masterlist')->table('app_portal_complaints')->insert([
            'id' => 1,
            'title' => 'Headache',
            'is_status' => 1,
        ]);
    }

    public function test_new_complaints_are_shared_and_duplicates_use_existing_entries(): void
    {
        $this->postJson('/api/v1/mobile/complaints/custom', ['title' => 'Eye strain'])
            ->assertUnauthorized();

        $this->actingAs($this->mobileUser('first@example.test'), 'mobile');
        $created = $this->postJson('/api/v1/mobile/complaints/custom', ['title' => '  Eye strain  '])
            ->assertCreated()
            ->assertJsonPath('complaint.title', 'Eye strain')
            ->assertJsonPath('complaint.source', 'custom');
        $id = $created->json('complaint.id');

        $this->postJson('/api/v1/mobile/complaints/custom', ['title' => 'eye STRAIN'])
            ->assertOk()
            ->assertJsonPath('complaint.id', $id);
        $this->postJson('/api/v1/mobile/complaints/custom', ['title' => 'HEADACHE'])
            ->assertOk()
            ->assertJsonPath('complaint.source', 'catalog')
            ->assertJsonPath('complaint.id', 1);
        $this->postJson('/api/v1/mobile/complaints/custom', ['title' => '   '])
            ->assertUnprocessable();
        $this->assertSame(1, DB::connection('mysql')->table('mobile_complaints')->count());
        $this->assertSame(1, DB::connection('mysql_masterlist')->table('app_portal_complaints')->count());

        $this->actingAs($this->mobileUser('second@example.test'), 'mobile');
        $this->getJson('/api/v1/mobile/complaints/custom?search=strain')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.source', 'custom');
    }

    public function test_only_allowed_company_members_can_activate_or_link_an_account(): void
    {
        $this->createLoaTables();
        $payload = [
            'member_id' => 'MEM001',
            'birth_date' => '1990-01-01',
        ];

        $this->postJson('/api/v1/mobile/activate', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('member_id')
            ->assertJsonPath(
                'errors.member_id.0',
                'Only employees and dependents from LLIBI, ADMUM can activate an account at this time.'
            );

        $user = $this->mobileUser('member@example.test');
        $this->actingAs($user, 'mobile')
            ->postJson('/api/v1/mobile/member/link', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Member ID and date of birth do not match a masterlist record.');
        $this->assertNull($user->member_id);

        DB::connection('mysql_sync')->table('masterlist')
            ->where('member_id', 'MEM001')
            ->update(['company_code' => 'llibi']);

        $this->postJson('/api/v1/mobile/activate', $payload)
            ->assertOk()
            ->assertJsonPath('member.company_code', 'llibi');

        DB::connection('mysql_sync')->table('masterlist')
            ->where('member_id', 'MEM001')
            ->update(['company_code' => 'ADMUM']);

        $this->postJson('/api/v1/mobile/activate', $payload)
            ->assertOk()
            ->assertJsonPath('member.company_code', 'ADMUM');
    }

    public function test_custom_and_catalog_complaints_are_resolved_by_source_for_loa_submission(): void
    {
        $this->createLoaTables();
        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile');
        $this->postJson('/api/v1/mobile/complaints/custom', ['title' => 'Eye strain'])
            ->assertCreated()
            ->assertJsonPath('complaint.id', 1);

        $this->fakeClientCareLoaApi();
        $this->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload(['complaint_source' => 'custom']))
            ->assertCreated()
            ->assertJsonPath('request', null);
        Http::assertSent(fn (ClientRequest $request) => $request->data()['complaint'] === [['label' => 'Eye strain']]);

        $this->withHeader('Idempotency-Key', '687de31f-e52b-4dd1-8c43-ebcb80d3e259')
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertCreated()
            ->assertJsonPath('request', null);
        $this->withHeader('Idempotency-Key', '401df042-b7fb-4155-93f6-ddb88df3794a')
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload([
                'complaint_id' => 999,
                'complaint_source' => 'custom',
            ]))->assertUnprocessable();
        $this->assertSame(2, DB::connection('mysql_masterlist')->table('app_portal_requests')->count());
        $this->assertSame(
            ['Eye strain', 'Headache'],
            DB::connection('mysql_masterlist')->table('app_portal_requests')->orderBy('id')->pluck('complaint')->all()
        );
    }

    public function test_health_information_consent_is_validated_and_saved_with_loa_details(): void
    {
        $this->createLoaTables();
        DB::connection('mysql')->table('mobile_configuration')->update(['config_value' => 'system']);
        $payload = $this->loaPayload();
        $payload['mobile_details']['health_information_consent'] = false;
        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile')
            ->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mobile_details.health_information_consent');

        $payload['mobile_details']['health_information_consent'] = true;
        $response = $this->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertCreated()
            ->assertJsonPath('request.mobile_details.health_information_consent', true);
        $details = DB::connection('mysql')->table('mobile_loa_request_details')
            ->where('portal_request_id', $response->json('request.id'))
            ->value('details');
        $this->assertTrue(json_decode($details, true, flags: JSON_THROW_ON_ERROR)['health_information_consent']);
    }

    public function test_replayed_consultation_and_laboratory_submissions_create_one_portal_row_each(): void
    {
        $this->createLoaTables();
        Storage::fake('local');
        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile');
        $this->fakeClientCareLoaApi();

        $this->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertUnprocessable();

        $consultationKey = '53c98094-0f65-45f2-8082-ef21c2b85408';
        $this->withHeader('Idempotency-Key', $consultationKey)
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertCreated()
            ->assertJsonPath('request', null);
        $this->withHeader('Idempotency-Key', $consultationKey)
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertOk()
            ->assertJsonPath('request', null);
        $changedConsultation = $this->loaPayload();
        $changedConsultation['mobile_details']['notes'] = 'Different request';
        $this->withHeader('Idempotency-Key', $consultationKey)
            ->postJson('/api/v1/mobile/loa/requests', $changedConsultation)
            ->assertConflict();

        $laboratoryKey = '687de31f-e52b-4dd1-8c43-ebcb80d3e259';
        $laboratoryPayload = $this->loaPayload(['loa_type' => 'laboratory']);
        unset($laboratoryPayload['complaint_id']);
        $laboratoryPayload['doctor_request'] = UploadedFile::fake()->createWithContent(
            'doctor-request.pdf',
            'test laboratory request'
        );
        $this->withHeader('Idempotency-Key', $laboratoryKey)
            ->post('/api/v1/mobile/loa/requests', $laboratoryPayload)
            ->assertCreated()
            ->assertJsonPath('request', null);

        $laboratoryPayload['doctor_request'] = UploadedFile::fake()->createWithContent(
            'doctor-request.pdf',
            'test laboratory request'
        );
        $this->withHeader('Idempotency-Key', $laboratoryKey)
            ->post('/api/v1/mobile/loa/requests', $laboratoryPayload)
            ->assertOk()
            ->assertJsonPath('request', null);

        $this->assertSame(2, DB::connection('mysql_masterlist')->table('app_portal_requests')->count());
        $this->assertSame(0, DB::connection('mysql')->table('mobile_loa_request_details')->count());
        $this->assertSame(2, DB::connection('mysql')->table('mobile_loa_request_submissions')->count());
        $storedDetails = json_decode(
            DB::connection('mysql')->table('mobile_loa_request_submissions')
                ->where('idempotency_key', $laboratoryKey)->value('details'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $this->assertSame('MEM001', $storedDetails['mobile_details']['patient_member_id']);
        $this->assertSame('doctor-request.pdf', $storedDetails['mobile_details']['doctor_request_name']);
        $this->assertSame('laboratory', $storedDetails['loa_type']);
        $this->assertCount(0, Storage::disk('local')->allFiles('mobile-loa-requests'));
        Http::assertSentCount(2);
    }

    public function test_failed_clientcare_submission_is_not_resent_on_replay(): void
    {
        $this->createLoaTables();
        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile');
        Http::fake(['https://clientcare.example.test/*' => Http::response([], 500)]);

        $key = '53c98094-0f65-45f2-8082-ef21c2b85408';
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertStatus(502);
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertStatus(502)
            ->assertJsonPath(
                'message',
                'ClientCare submission could not be confirmed. Do not resubmit; contact support.'
            );

        Http::assertSentCount(1);
        $this->assertSame(0, DB::connection('mysql_masterlist')->table('app_portal_requests')->count());
        $this->assertSame(
            'unconfirmed',
            DB::connection('mysql')->table('mobile_loa_request_submissions')
                ->where('idempotency_key', $key)->value('status')
        );
    }

    public function test_rejected_clientcare_submission_is_not_resent_on_replay(): void
    {
        $this->createLoaTables();
        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile');
        Http::fake(['https://clientcare.example.test/*' => Http::response([
            'message' => 'Invalid request',
        ], 422)]);

        $key = '53c98094-0f65-45f2-8082-ef21c2b85408';
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertStatus(502)
            ->assertJsonPath(
                'message',
                'ClientCare rejected this LOA request. Do not resubmit; contact support.'
            );
        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertStatus(502);

        Http::assertSentCount(1);
        $this->assertSame(
            'failed',
            DB::connection('mysql')->table('mobile_loa_request_submissions')
                ->where('idempotency_key', $key)->value('status')
        );
    }

    public function test_system_submission_still_creates_a_portal_request_and_linked_details(): void
    {
        $this->createLoaTables();
        DB::connection('mysql')->table('mobile_configuration')->update(['config_value' => 'system']);
        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile');
        Http::fake();

        $this->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $this->loaPayload())
            ->assertCreated()
            ->assertJsonPath('request.complaint', 'Headache');

        $this->assertSame(1, DB::connection('mysql_masterlist')->table('app_portal_requests')->count());
        $this->assertSame(1, DB::connection('mysql')->table('mobile_loa_request_details')->count());
        Http::assertNothingSent();
    }

    public function test_employees_and_spouses_can_access_family_dependents_but_other_adults_cannot(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('SPOUSE01', 'SPOUSE', '1988-01-01');
        $this->addMasterlistMember('ADULT01', 'CHILD', '1995-01-01');
        $this->addMasterlistMember('MINOR01', 'CHILD', '2015-01-01');

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile')
            ->getJson('/api/v1/mobile/member/dependents')
            ->assertOk()
            ->assertJsonCount(3, 'dependents');

        $this->actingAs($this->mobileUser('spouse@example.test', 'SPOUSE01'), 'mobile')
            ->getJson('/api/v1/mobile/member/dependents')
            ->assertOk()
            ->assertJsonCount(3, 'dependents')
            ->assertJsonFragment(['member_id' => 'MEM001', 'relation' => 'EMPLOYEE']);

        $this->actingAs($this->mobileUser('adult@example.test', 'ADULT01'), 'mobile')
            ->getJson('/api/v1/mobile/member/dependents')
            ->assertOk()
            ->assertJsonCount(0, 'dependents');
    }

    public function test_minor_members_are_denied_access_to_protected_mobile_routes(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('MINOR01', 'CHILD', '2015-01-01');
        $this->actingAs($this->mobileUser('minor@example.test', 'MINOR01'), 'mobile');

        $this->getJson('/api/v1/mobile/member/profile')
            ->assertForbidden()
            ->assertJsonPath('message', 'Members under 18 cannot use the mobile app.');
    }

    public function test_adult_dependent_loa_requires_consent_but_minor_dependent_does_not(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('ADULT01', 'CHILD', '1995-01-01');
        $this->addMasterlistMember('MINOR01', 'CHILD', '2015-01-01');
        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile');
        $this->fakeClientCareLoaApi();

        $adultPayload = $this->loaPayload();
        $adultPayload['mobile_details'] = [
            'patient_member_id' => 'ADULT01',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Dependent',
            'patient_first_name' => 'Adult',
            'patient_birth_date' => '1995-01-01',
        ];

        $this->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $adultPayload)
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                "Confirm that you have secured the adult dependent's consent before submitting this request."
            );

        $adultPayload['mobile_details']['dependent_consent'] = false;
        $this->withHeader('Idempotency-Key', '687de31f-e52b-4dd1-8c43-ebcb80d3e259')
            ->postJson('/api/v1/mobile/loa/requests', $adultPayload)
            ->assertUnprocessable();

        $minorPayload = $this->loaPayload();
        $minorPayload['mobile_details'] = [
            'patient_member_id' => 'MINOR01',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Dependent',
            'patient_first_name' => 'Minor',
            'patient_birth_date' => '2015-01-01',
        ];

        $this->withHeader('Idempotency-Key', '401df042-b7fb-4155-93f6-ddb88df3794a')
            ->postJson('/api/v1/mobile/loa/requests', $minorPayload)
            ->assertCreated()
            ->assertJsonPath('request', null);

        $adultPayload['mobile_details']['dependent_consent'] = true;
        $this->withHeader('Idempotency-Key', 'aef8db20-205f-4f82-a59b-5546ba43c681')
            ->postJson('/api/v1/mobile/loa/requests', $adultPayload)
            ->assertCreated()
            ->assertJsonPath('request', null);

        $this->assertSame(2, DB::connection('mysql_masterlist')->table('app_portal_requests')->count());
        $this->assertTrue(
            json_decode(
                DB::connection('mysql')->table('mobile_loa_request_submissions')
                    ->where('idempotency_key', 'aef8db20-205f-4f82-a59b-5546ba43c681')
                    ->value('details'),
                true,
                flags: JSON_THROW_ON_ERROR
            )['mobile_details']['dependent_consent']
        );
        Http::assertSentCount(2);

        $this->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.loa_status', 'Sent');
        $this->getJson('/api/v1/mobile/loa/requests?status=Sent')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->mobileUser('adult@example.test', 'ADULT01'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.member_id', 'ADULT01');
    }

    public function test_dependent_sees_principal_third_party_request_without_a_portal_mirror(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('ADULT01', 'CHILD', '1995-01-01');
        Http::fake(['https://clientcare.example.test/*' => Http::response(['message' => 'Request accepted'], 200)]);

        $payload = $this->loaPayload();
        $payload['mobile_details'] = [
            'patient_member_id' => 'ADULT01',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Dependent',
            'patient_first_name' => 'Adult',
            'patient_birth_date' => '1995-01-01',
            'dependent_consent' => true,
        ];

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile')
            ->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertCreated();

        $this->actingAs($this->mobileUser('adult@example.test', 'ADULT01'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.member_id', 'MEM001')
            ->assertJsonPath('data.0.loa_status', 'Sent')
            ->assertJsonPath('data.0.mobile_details.patient_member_id', 'ADULT01');
    }

    public function test_loa_history_includes_client_and_provider_remarks(): void
    {
        $this->createLoaTables();
        DB::connection('mysql_masterlist')->table('app_portal_clients')->insert([
            'id' => 'CLIENT-1',
            'remarks' => 'Please provide additional information.',
            'provider_remarks' => 'The service is not covered.',
        ]);
        DB::connection('mysql_masterlist')->table('app_portal_requests')->insert([
            'client_id' => 'CLIENT-1',
            'member_id' => 'MEM001',
            'provider_id' => 1,
            'provider' => 'Test Hospital',
            'loa_type' => 'consultation',
            'complaint' => 'Headache',
            'loa_status' => 'Denied',
        ]);

        $this->actingAs($this->mobileUser('member@example.test', 'MEM001'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonPath('data.0.remarks', 'Please provide additional information.')
            ->assertJsonPath('data.0.provider_remarks', 'The service is not covered.');
    }

    public function test_spouse_can_request_for_principal_with_consent_and_history_is_patient_scoped(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('SPOUSE01', 'SPOUSE', '1988-01-01');
        $this->addMasterlistMember('CHILD01', 'CHILD', '1995-01-01');
        $this->addMasterlistMember('OTHER01', 'EMPLOYEE', '1990-01-01');
        DB::connection('mysql_sync')->table('masterlist')
            ->where('member_id', 'OTHER01')->update(['company_code' => 'OTHER']);
        DB::connection('mysql')->table('mobile_configuration')->update(['config_value' => 'system']);

        $payload = $this->loaPayload(['member_id' => 'SPOUSE01']);
        $payload['mobile_details'] = [
            'patient_member_id' => 'MEM001',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Patient',
            'patient_first_name' => 'Test',
            'patient_birth_date' => '1990-01-01',
        ];
        $this->actingAs($this->mobileUser('spouse@example.test', 'SPOUSE01'), 'mobile');
        $this->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', "Confirm that you have secured the adult patient's consent before submitting this request.");

        $payload['mobile_details']['dependent_consent'] = true;
        $forPrincipal = $this->withHeader('Idempotency-Key', '687de31f-e52b-4dd1-8c43-ebcb80d3e259')
            ->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertCreated()
            ->assertJsonPath('request.member_id', 'SPOUSE01');
        $principalRequestId = $forPrincipal->json('request.id');

        $payload['mobile_details']['patient_member_id'] = 'SPOUSE01';
        $privateRequest = $this->withHeader('Idempotency-Key', '401df042-b7fb-4155-93f6-ddb88df3794a')
            ->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertCreated()
            ->json('request.id');
        $this->getJson('/api/v1/mobile/loa/requests')->assertOk()->assertJsonCount(2, 'data');

        $payload['mobile_details']['patient_member_id'] = 'OTHER01';
        $this->withHeader('Idempotency-Key', 'aef8db20-205f-4f82-a59b-5546ba43c681')
            ->postJson('/api/v1/mobile/loa/requests', $payload)
            ->assertUnprocessable();

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile');
        $this->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $principalRequestId)
            ->assertJsonPath('data.0.mobile_details.patient.member_id', 'MEM001');
        $this->getJson('/api/v1/mobile/loa/requests/'.$principalRequestId)
            ->assertOk()->assertJsonPath('request.mobile_details.patient.member_id', 'MEM001');
        $this->getJson('/api/v1/mobile/loa/requests/'.$privateRequest)->assertNotFound();

        $employeePayload = $this->loaPayload();
        $employeePayload['mobile_details']['patient_member_id'] = 'SPOUSE01';
        $employeePayload['mobile_details']['dependent_consent'] = true;
        $forSpouse = $this->withHeader('Idempotency-Key', 'ed023a4d-f3e0-4b55-9ac0-7f0542592e91')
            ->postJson('/api/v1/mobile/loa/requests', $employeePayload)
            ->assertCreated()->json('request.id');

        $this->actingAs($this->mobileUser('spouse@example.test', 'SPOUSE01'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonFragment(['id' => $forSpouse, 'member_id' => 'MEM001']);
        $this->getJson('/api/v1/mobile/loa/requests/'.$forSpouse)
            ->assertOk()->assertJsonPath('request.mobile_details.patient.member_id', 'SPOUSE01');

        $this->actingAs($this->mobileUser('child@example.test', 'CHILD01'), 'mobile');
        $this->getJson('/api/v1/mobile/loa/requests/'.$principalRequestId)->assertNotFound();
        $payload['member_id'] = 'CHILD01';
        $payload['mobile_details']['patient_member_id'] = 'MEM001';
        $this->withHeader('Idempotency-Key', '6da074ac-9cf9-42e5-b1cb-c783e75be8d0')
            ->postJson('/api/v1/mobile/loa/requests', $payload)->assertUnprocessable();
    }

    public function test_principal_sees_spouse_third_party_request_for_principal_only(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('SPOUSE01', 'SPOUSE', '1988-01-01');
        Http::fake(['https://clientcare.example.test/*' => Http::response(['message' => 'Request accepted'], 200)]);

        $payload = $this->loaPayload(['member_id' => 'SPOUSE01']);
        $payload['mobile_details']['patient_member_id'] = 'MEM001';
        $payload['mobile_details']['dependent_consent'] = true;
        $this->actingAs($this->mobileUser('spouse@example.test', 'SPOUSE01'), 'mobile')
            ->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $payload)->assertCreated();
        Http::assertSent(fn (ClientRequest $request) => $request->data()['erCardNumber'] === 'MEM001'
            && $request->data()['patientType'] === 'employee');

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.member_id', 'SPOUSE01')
            ->assertJsonPath('data.0.mobile_details.patient.member_id', 'MEM001');
    }

    public function test_principal_does_not_see_duplicate_spouse_submission_with_portal_mirror(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('SPOUSE01', 'SPOUSE', '1988-01-01');
        $this->fakeClientCareLoaApi();

        $payload = $this->loaPayload(['member_id' => 'SPOUSE01']);
        $payload['mobile_details']['dependent_consent'] = true;
        $this->actingAs($this->mobileUser('spouse@example.test', 'SPOUSE01'), 'mobile')
            ->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $payload)->assertCreated();
        $this->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('total', 1);
    }

    public function test_employee_loa_history_includes_requests_filed_for_dependents(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('ADULT01', 'CHILD', '1995-01-01');
        $this->addMasterlistMember('SIBLING01', 'CHILD', '1997-01-01');
        DB::connection('mysql')->table('mobile_configuration')->update(['config_value' => 'system']);

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile');
        $dependentPayload = $this->loaPayload();
        $dependentPayload['mobile_details'] = [
            'patient_member_id' => 'ADULT01',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Dependent',
            'patient_first_name' => 'Adult',
            'patient_birth_date' => '1995-01-01',
            'dependent_consent' => true,
        ];

        $createdRequest = $this->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $dependentPayload)
            ->assertCreated()
            ->assertJsonPath('request.member_id', 'MEM001');

        $siblingPayload = $this->loaPayload();
        $siblingPayload['mobile_details'] = [
            'patient_member_id' => 'SIBLING01',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Dependent',
            'patient_first_name' => 'Sibling',
            'patient_birth_date' => '1997-01-01',
            'dependent_consent' => true,
        ];
        $this->withHeader('Idempotency-Key', '687de31f-e52b-4dd1-8c43-ebcb80d3e259')
            ->postJson('/api/v1/mobile/loa/requests', $siblingPayload)
            ->assertCreated();

        $storedDetails = json_decode(
            DB::connection('mysql')->table('mobile_loa_request_details')
                ->where('portal_request_id', $createdRequest->json('request.id'))
                ->value('details'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        unset($storedDetails['patient']);
        DB::connection('mysql')->table('mobile_loa_request_details')
            ->where('portal_request_id', $createdRequest->json('request.id'))
            ->update(['details' => json_encode($storedDetails, JSON_THROW_ON_ERROR)]);

        $this->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.member_id', 'MEM001')
            ->assertJsonFragment(['patient_member_id' => 'ADULT01'])
            ->assertJsonFragment(['member_id' => 'SIBLING01']);

        $this->actingAs($this->mobileUser('adult@example.test', 'ADULT01'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.member_id', 'MEM001')
            ->assertJsonPath('data.0.mobile_details.patient_member_id', 'ADULT01')
            ->assertJsonPath('data.0.mobile_details.patient_first_name', 'Adult');

        $this->getJson('/api/v1/mobile/loa/requests/'.$createdRequest->json('request.id'))
            ->assertOk()
            ->assertJsonPath('request.member_id', 'MEM001')
            ->assertJsonPath('request.mobile_details.patient_member_id', 'ADULT01');

        $this->actingAs($this->mobileUser('sibling@example.test', 'SIBLING01'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.mobile_details.patient.member_id', 'SIBLING01');
    }

    public function test_principal_claim_history_does_not_include_a_dependent_account_own_requests(): void
    {
        $this->createLoaTables();
        $this->addMasterlistMember('ADULT01', 'CHILD', '1995-01-01');
        DB::connection('mysql')->table('mobile_configuration')->update(['config_value' => 'system']);

        $dependentPayload = $this->loaPayload();
        $dependentPayload['member_id'] = 'ADULT01';
        $dependentPayload['mobile_details'] = [
            'patient_member_id' => 'ADULT01',
            'patient_details_source' => 'personal',
            'patient_last_name' => 'Dependent',
            'patient_first_name' => 'Adult',
            'patient_birth_date' => '1995-01-01',
        ];

        $this->actingAs($this->mobileUser('adult@example.test', 'ADULT01'), 'mobile')
            ->withHeader('Idempotency-Key', '53c98094-0f65-45f2-8082-ef21c2b85408')
            ->postJson('/api/v1/mobile/loa/requests', $dependentPayload)
            ->assertCreated()
            ->assertJsonPath('request.member_id', 'ADULT01');

        $this->actingAs($this->mobileUser('employee@example.test', 'MEM001'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->mobileUser('adult@example.test', 'ADULT01'), 'mobile')
            ->getJson('/api/v1/mobile/loa/requests')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.member_id', 'ADULT01')
            ->assertJsonPath('data.0.mobile_details.patient.member_id', 'ADULT01');
    }

    private function mobileUser(string $email, ?string $memberId = null): MobileUser
    {
        return new MobileUser(['email' => $email, 'is_active' => true, 'member_id' => $memberId]);
    }

    private function addMasterlistMember(string $memberId, string $relation, string $birthDate): void
    {
        DB::connection('mysql_sync')->table('masterlist')->insert([
            'member_id' => $memberId,
            'birth_date' => $birthDate,
            'relation' => $relation,
            'company_code' => 'COMP01',
            'empcode' => 'EMP001',
        ]);
    }

    private function fakeClientCareLoaApi(): void
    {
        Http::fake(function (ClientRequest $request) {
            $payload = $request->data();
            if ($request->isMultipart()) {
                $payload = collect($payload)
                    ->filter(fn (array $part) => $part['name'] !== 'files[]')
                    ->mapWithKeys(fn (array $part) => [$part['name'] => $part['contents']])
                    ->all();
            }

            DB::connection('mysql_masterlist')
                ->table('app_portal_requests')
                ->insertGetId([
                    'member_id' => $payload['erCardNumber'],
                    'provider_id' => 1,
                    'provider' => 'Test Hospital',
                    'loa_type' => $payload['loaType'],
                    'complaint' => $payload['loaType'] === 'consultation'
                        ? $payload['complaint'][0]['label']
                        : 'Laboratory request',
                    'loa_status' => 'Pending Approval',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            return Http::response(['message' => 'Request accepted'], 200);
        });
    }

    private function loaPayload(array $overrides = []): array
    {
        return array_replace([
            'member_id' => 'MEM001',
            'provider_id' => 1,
            'loa_type' => 'consultation',
            'complaint_id' => 1,
            'mobile_details' => [
                'patient_member_id' => 'MEM001',
                'patient_details_source' => 'personal',
                'patient_last_name' => 'Patient',
                'patient_first_name' => 'Test',
                'patient_birth_date' => '1990-01-01',
            ],
        ], $overrides);
    }

    private function createLoaTables(): void
    {
        Schema::connection('mysql')->create('mobile_configuration', function (Blueprint $table) {
            $table->string('config_key');
            $table->string('config_value');
            $table->string('api_header')->nullable();
            $table->string('api_key')->nullable();
            $table->string('api_url')->nullable();
        });
        DB::connection('mysql')->table('mobile_configuration')->insert([
            'config_key' => 'loa_request_backend',
            'config_value' => 'third_party',
            'api_header' => 'CORPORATE-API-KEY',
            'api_key' => 'test-only-key',
            'api_url' => 'https://clientcare.example.test/api/portal',
        ]);
        Schema::connection('mysql')->create('mobile_loa_request_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('portal_request_id')->unique();
            $table->string('member_id');
            $table->json('details');
            $table->timestamps();
        });
        Schema::connection('mysql')->create('mobile_loa_request_submissions', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->string('member_id', 15);
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('portal_request_id')->nullable()->unique();
            $table->string('status', 20)->default('processing');
            $table->timestamps();
        });
        $migration = require base_path('Modules/ClientMobileApp/Database/migrations/2026_11_23_000001_add_details_to_mobile_loa_request_submissions.php');
        $migration->up();
        Schema::connection('mysql_sync')->create('masterlist', function (Blueprint $table) {
            $table->id();
            foreach (array_diff(Masterlist::PUBLIC_COLUMNS, ['id']) as $column) {
                $table->string($column)->nullable();
            }
        });
        DB::connection('mysql_sync')->table('masterlist')->insert([
            'member_id' => 'MEM001',
            'first_name' => 'Test',
            'last_name' => 'Patient',
            'birth_date' => '1990-01-01',
            'relation' => 'EMPLOYEE',
            'company_code' => 'COMP01',
            'empcode' => 'EMP001',
        ]);
        Schema::connection('mysql_sync')->create('hospitals', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('status');
            $table->boolean('accredited');
        });
        DB::connection('mysql_sync')->table('hospitals')->insert([
            'id' => 1,
            'name' => 'Test Hospital',
            'status' => 1,
            'accredited' => 1,
        ]);
        Schema::connection('mysql_masterlist')->create('app_portal_requests', function (Blueprint $table) {
            $table->id();
            $table->string('client_id')->nullable();
            $table->string('member_id');
            $table->unsignedBigInteger('provider_id');
            $table->string('provider');
            $table->unsignedBigInteger('doctor_id')->nullable();
            $table->string('doctor_name')->nullable();
            $table->string('loa_type');
            $table->string('provider_procedure_type')->nullable();
            $table->string('complaint');
            $table->string('diagnosis')->nullable();
            $table->string('loa_number')->nullable();
            $table->string('loa_attachment')->nullable();
            $table->string('approval_code')->nullable();
            $table->string('loa_status');
            $table->date('used_date')->nullable();
            $table->timestamps();
        });
        Schema::connection('mysql_masterlist')->create('app_portal_clients', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->text('remarks')->nullable();
            $table->text('provider_remarks')->nullable();
        });
    }
}
