<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssistanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (require database_path('migrations/2026_12_07_000001_create_bow_tbl_assistance_types.php'))->up();
    }

    public function test_the_eight_assistance_types_are_available_to_viewers(): void
    {
        $this->signIn('viewer', 'bow.view_geo');

        $response = $this->getJson('/api/bow/assistance')->assertOk()->assertJsonCount(8, 'data');
        $this->assertSame([
            'Burial assistance',
            'Financial assistance',
            'Medical assistance',
            'Medicine assistance',
            'Mortuary assistance',
            'Nego kart',
            'Sari sari store dagdag puhunan',
            'Tupad',
        ], array_column($response->json('data'), 'assistance_name'));
        $this->assertSame(['ACTIVE'], array_values(array_unique(array_column($response->json('data'), 'status'))));
        $this->postJson('/api/bow/assistance', $this->entry('Test assistance'))->assertForbidden();
        $this->putJson('/api/bow/assistance/1', $this->entry('Edited assistance'))->assertForbidden();
        $this->deleteJson('/api/bow/assistance/1')->assertForbidden();
    }

    public function test_managers_can_add_edit_deactivate_and_delete_assistance_types(): void
    {
        $this->signIn('administrator');
        $endpoint = '/api/bow/assistance';

        $this->postJson($endpoint, $this->entry('Financial assistance'))
            ->assertUnprocessable()->assertJsonValidationErrors('assistance_name');
        $id = $this->postJson($endpoint, $this->entry('Test assistance'))
            ->assertCreated()->json('data.assistance_id');
        $this->putJson("$endpoint/$id", $this->entry('Test assistance', 'INACTIVE'))
            ->assertOk()->assertJsonPath('data.status', 'INACTIVE');
        $this->patchJson("$endpoint/$id", $this->entry('Renamed assistance', 'INACTIVE'))
            ->assertOk()->assertJsonPath('data.assistance_name', 'Renamed assistance');
        $this->deleteJson("$endpoint/$id")->assertOk();

        $this->assertDatabaseCount('bow_tbl_assistance_types', 8);
    }

    public function test_edit_and_delete_permissions_match_existing_reference_data(): void
    {
        $endpoint = '/api/bow/assistance';
        $this->signIn('voter_editor', 'bow.edit_geo');
        $this->putJson("$endpoint/1", $this->entry('Tupad', 'INACTIVE'))->assertOk();
        $this->postJson($endpoint, $this->entry('Test assistance'))->assertForbidden();
        $this->deleteJson("$endpoint/1")->assertForbidden();

        $this->signIn('staff', 'bow.manage_geo');
        $this->deleteJson("$endpoint/1")->assertForbidden();
        $this->assertDatabaseHas('bow_tbl_assistance_types', ['assistance_id' => 1, 'status' => 'INACTIVE']);
    }

    private function signIn(string $role, string $permission = ''): void
    {
        $user = new User(['role' => $role, 'is_active' => true]);
        $user->id = 10;
        $user->setRelation('permissions', collect([(object) ['code' => $permission]]));
        Sanctum::actingAs($user);
    }

    private function entry(string $name, string $status = 'ACTIVE'): array
    {
        return ['assistance_name' => $name, 'status' => $status];
    }
}
