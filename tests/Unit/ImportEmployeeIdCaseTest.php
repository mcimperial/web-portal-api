<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ClientMasterlist\App\Http\Controllers\ImportEnrolleeController;
use Tests\TestCase;

class ImportEmployeeIdCaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        DB::statement('CREATE TABLE cm_principal (
            id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, enrollment_id INTEGER NOT NULL,
            employee_id TEXT COLLATE NOCASE NOT NULL, first_name TEXT, status TEXT,
            employment_end_date DATE, back_date DATE, deleted_at DATETIME,
            created_at DATETIME, updated_at DATETIME
        )');
        Schema::create('cm_health_insurance', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('principal_id')->nullable();
        });
        Schema::create('cm_dependent', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('principal_id');
            $table->string('employee_id')->nullable();
            $table->string('member_id')->nullable();
            $table->string('first_name')->nullable();
            $table->date('birth_date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function test_principal_import_preserves_and_updates_employee_id_case(): void
    {
        $controller = new ImportEnrolleeController();
        $method = new \ReflectionMethod($controller, 'createOrUpdatePrincipalWithSoftDelete');
        $method->setAccessible(true);

        $method->invoke($controller, ['employee_id' => 'AbC001', 'first_name' => 'Jane'], 1, 'AbC001');
        $this->assertDatabaseHas('cm_principal', ['employee_id' => 'AbC001', 'first_name' => 'JANE']);
        $this->assertSame('AbC001', DB::table('cm_principal')->value('employee_id'));

        $method->invoke($controller, ['employee_id' => 'aBc001', 'first_name' => 'Jane'], 1, 'aBc001');
        $this->assertSame(1, DB::table('cm_principal')->count());
        $this->assertSame('aBc001', DB::table('cm_principal')->value('employee_id'));
    }

    public function test_dependent_import_preserves_and_updates_employee_id_case(): void
    {
        DB::table('cm_principal')->insert(['id' => 1, 'enrollment_id' => 1, 'employee_id' => 'AbC001']);
        $controller = new ImportEnrolleeController();

        foreach (['AbC001', 'aBc001'] as $employeeId) {
            $response = $controller->attachDependents(new Request([
                'enrollee_id' => 1,
                'dependents' => [[
                    'employee_id' => $employeeId,
                    'member_id' => 'member1',
                    'first_name' => 'Jane',
                ]],
            ]));
            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $this->assertSame($employeeId, DB::table('cm_dependent')->value('employee_id'));
        }

        $this->assertSame(1, DB::table('cm_dependent')->count());
        $this->assertSame('JANE', DB::table('cm_dependent')->value('first_name'));
    }
}
