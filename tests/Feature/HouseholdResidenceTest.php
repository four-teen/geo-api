<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HouseholdResidenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach ([
            '2026_03_05_000010_create_bow_tbl_recipients_table.php',
            '2026_05_25_000001_create_bow_tbl_tribes_and_add_tribe_id_to_recipients_table.php',
            '2026_08_04_000001_create_bow_households_tables.php',
            '2026_08_05_000002_add_house_picture_to_bow_tbl_recipients_table.php',
            '2026_08_05_000003_add_residence_coordinates_to_bow_tbl_recipients_table.php',
            '2026_08_06_000001_add_household_residence_coordinates.php',
            '2026_12_07_000001_create_bow_tbl_assistance_types.php',
            '2026_12_08_000001_create_household_assistance_visits.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        Schema::create('bow_tbl_barangays', function (Blueprint $table) {
            $table->increments('barangay_id');
            $table->string('barangay_name');
            $table->string('status')->default('ACTIVE');
        });
        Schema::create('bow_tbl_puroks', function (Blueprint $table) {
            $table->increments('purok_id');
            $table->unsignedInteger('barangay_id');
            $table->string('purok_name');
        });
        Schema::create('user_barangays', function (Blueprint $table) {
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('barangay_id');
        });

        DB::table('bow_tbl_barangays')->insert([
            ['barangay_id' => 1, 'barangay_name' => 'Dansuli'],
            ['barangay_id' => 2, 'barangay_name' => 'Kalawag III'],
        ]);
        DB::table('bow_tbl_puroks')->insert(['purok_id' => 1, 'barangay_id' => 1, 'purok_name' => 'Purok 1']);
        $this->signIn('administrator');
    }

    public function test_household_coordinates_replace_linked_voter_pins_and_keep_registration(): void
    {
        $this->voter(1, 1, ['latitude' => 6.63, 'longitude' => 124.59]);
        $this->voter(2, 2, ['latitude' => 6.65, 'longitude' => 124.60]);
        $this->voter(3, 1, ['latitude' => 6.64, 'longitude' => 124.61]);
        $this->voter(4, 1, ['latitude' => 0, 'longitude' => 0]);
        $id = $this->createHousehold(1, [2]);

        $this->getJson('/api/bow/voters/map')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.recipient_id', 3);
        $this->getJson("/api/bow/households/$id")->assertOk()
            ->assertJsonPath('data.members.0.legacy_location.latitude', 6.63)
            ->assertJsonPath('data.members.1.legacy_location.latitude', 6.65);
        $this->patchJson("/api/bow/households/$id/location", ['latitude' => 124.60, 'longitude' => 6.64])
            ->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->patchJson("/api/bow/households/$id/location", ['latitude' => 0, 'longitude' => 0])
            ->assertUnprocessable();
        $this->patchJson("/api/bow/households/$id/location", [
            'latitude' => 6.6243123, 'longitude' => 124.6012345,
            'location_accuracy_meters' => 4.25, 'location_captured_at' => '2026-08-06T06:00:00Z',
        ])->assertOk()
            ->assertJsonPath('data.latitude', 6.6243123)
            ->assertJsonPath('data.longitude', 124.6012345)
            ->assertJsonPath('data.location_captured_at', '2026-08-06T14:00:00+08:00');

        $data = $this->getJson('/api/bow/voters/map')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('counts.voters_with_location', 3)
            ->assertJsonPath('counts.households_with_location', 1)->json('data');
        $point = collect($data)->firstWhere('kind', 'household');
        $this->assertSame(6.6243123, $point['latitude']);
        $members = collect($point['members'])->keyBy('recipient_id');
        $this->assertSame('Dansuli', $members[1]['barangay_name']);
        $this->assertSame('Kalawag III', $members[2]['barangay_name']);
        $this->assertSame('Purok 1', $members[1]['purok_name']);
        $this->assertDatabaseHas('bow_tbl_recipients', ['recipient_id' => 1, 'latitude' => 6.63, 'barangay' => 1]);
    }

    public function test_voters_can_be_saved_without_gps_and_transferred_without_moving_the_household(): void
    {
        $first = $this->postJson('/api/bow/voters', $this->voterForm() + ['household_action' => 'create'])
            ->assertCreated()->json('data.recipient_id');
        $household = $this->getJson("/api/bow/voters/$first/household")->assertOk()->json('data.household_id');
        $this->patchJson("/api/bow/households/$household/location", ['latitude' => 6.63, 'longitude' => 124.59])->assertOk();
        $this->postJson('/api/bow/voters', $this->voterForm() + ['household_action' => 'join', 'household_id' => 999])
            ->assertUnprocessable();
        $this->assertDatabaseCount('bow_tbl_recipients', 1);

        $this->voter(8, 1, ['latitude' => 6.62, 'longitude' => 124.6]);
        $this->putJson('/api/bow/voters/8', $this->voterForm() + ['household_action' => 'join', 'household_id' => $household])
            ->assertOk();
        $this->putJson("/api/bow/voters/$first", $this->voterForm() + ['household_action' => 'create'])
            ->assertUnprocessable()->assertJsonValidationErrors('household_action');
        $this->putJson("/api/bow/voters/$first/household", [
            'members' => [['recipient_id' => $first], ['recipient_id' => 8]],
            'head_recipient_id' => 8,
        ])->assertOk()->assertJsonPath('data.household_head_recipient_id', 8);
        $this->putJson("/api/bow/voters/$first", $this->voterForm() + ['household_action' => 'create'])
            ->assertOk();
        $this->getJson('/api/bow/voters/map')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.latitude', 6.63)
            ->assertJsonPath('data.0.members.0.recipient_id', 8);
    }

    public function test_retired_coordinates_do_not_reappear_after_a_member_leaves(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 1, ['latitude' => 6.64, 'longitude' => 124.60]);
        $this->createHousehold(1, [2]);
        $this->putJson('/api/bow/voters/1/household', ['members' => []])->assertOk();
        $this->getJson('/api/bow/voters/2/household')->assertOk()->assertJsonPath('legacy_location', null);
        $this->getJson('/api/bow/voters/map')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('bow_tbl_recipients', ['recipient_id' => 2, 'latitude' => 6.64]);
    }

    public function test_household_coordinates_and_member_names_follow_barangay_scope(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 2);
        $this->voter(3, 2);
        $this->voter(4, 1, ['latitude' => 6.61, 'longitude' => 124.58]);
        $visible = $this->createHousehold(1, [2]);
        $outsideScope = $this->createHousehold(3, [4]);
        foreach ([$visible, $outsideScope] as $id) {
            $this->patchJson("/api/bow/households/$id/location", ['latitude' => 6.63, 'longitude' => 124.59])->assertOk();
        }
        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->signIn('staff', 'bow.edit_geo');

        $this->getJson('/api/bow/voters/map')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonCount(1, 'data.0.members')
            ->assertJsonPath('data.0.members.0.recipient_id', 1);
        $this->getJson('/api/bow/voters/4/household')->assertOk()
            ->assertJsonPath('data.location', null)->assertJsonPath('legacy_location', null);
        $this->getJson("/api/bow/households/$outsideScope")->assertForbidden();
        $this->patchJson("/api/bow/households/$outsideScope/location", ['latitude' => 6.62, 'longitude' => 124.58])->assertForbidden();
        $this->putJson('/api/bow/voters/1/household', ['members' => []])->assertOk();
        $this->assertDatabaseHas('bow_tbl_household_members', ['household_id' => $visible, 'recipient_id' => 2]);

        $this->signIn('staff', 'bow.view_geo');
        $this->patchJson("/api/bow/households/$visible/location", ['latitude' => 6.62, 'longitude' => 124.58])->assertForbidden();
    }

    public function test_dashboard_household_total_matches_directory_for_each_scope(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 2);
        $this->voter(3, 2);
        $this->voter(4, 1);
        $this->createHousehold(1, [2]);
        $this->createHousehold(3, [4]);
        DB::table('bow_tbl_households')->insert(['household_head_recipient_id' => 999]);

        $dashboard = '/api/bow/dashboard/voter-insights?view=coverage';
        $directory = '/api/bow/households?per_page=1';
        $this->getJson($dashboard)->assertOk()->assertJsonPath('snapshot.total_households', 2);
        $this->getJson($directory)->assertOk()->assertJsonPath('pagination.total', 2);

        $this->signIn('staff', 'bow.view_geo');
        $this->getJson($dashboard)->assertOk()->assertJsonPath('snapshot.total_households', 0);
        $this->getJson($directory)->assertOk()->assertJsonPath('pagination.total', 0);

        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->getJson($dashboard)->assertOk()->assertJsonPath('snapshot.total_households', 1);
        $this->getJson($directory)->assertOk()->assertJsonPath('pagination.total', 1);
    }

    public function test_qr_labels_return_only_requested_household_head_fields_in_selection_order(): void
    {
        $this->voter(1, 1, ['precinct_no' => '0123A', 'phone_number' => '09123456789']);
        $this->voter(2, 2, ['precinct_no' => '0223B', 'phone_number' => '09234567890']);
        $this->voter(3, 1, ['phone_number' => '09345678901']);
        $first = $this->createHousehold(1, [3]);
        $second = $this->createHousehold(2, []);

        $this->postJson('/api/bow/households/qr-labels', ['household_ids' => [$second, $first]])
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.household_id', $second)
            ->assertJsonPath('data.1.household_id', $first)
            ->assertJsonPath('data.1.last_name', 'Voter 1')
            ->assertJsonPath('data.1.precinct_no', '0123A')
            ->assertJsonPath('data.1.barangay_name', 'Dansuli')
            ->assertJsonPath('data.1.purok_name', 'Purok 1')
            ->assertJsonPath('data.1.phone_number', '09123456789')
            ->assertDontSee('09345678901');

        $this->postJson('/api/bow/households/qr-labels', ['household_ids' => [$first, $first]])
            ->assertUnprocessable();

        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->signIn('staff', 'bow.view_geo');
        $this->postJson('/api/bow/households/qr-labels', ['household_ids' => [$first]])
            ->assertOk()->assertJsonPath('data.0.household_id', $first);
        $this->postJson('/api/bow/households/qr-labels', ['household_ids' => [$first, $second]])
            ->assertNotFound()->assertDontSee('09234567890');
    }

    public function test_assistance_visit_records_multiple_items_and_retries_without_duplicates(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 1);
        $household = $this->createHousehold(1, [2]);
        $url = "/api/bow/households/$household/assistance-visits";
        $this->travelTo(Carbon::parse('2026-12-08 01:15:00', 'Asia/Manila'));
        $visit = [
            'request_id' => (string) Str::uuid(),
            'items' => [
                ['assistance_id' => 2, 'amount' => '1000.50'],
                ['assistance_id' => 5, 'recipient_id' => 2, 'quantity' => 1],
            ],
        ];

        $id = $this->postJson($url, $visit)->assertCreated()
            ->assertJsonPath('data.recorded_at', '2026-12-07T17:15:00+00:00')
            ->assertJsonPath('data.recorded_by_name', 'Staff #10')
            ->assertJsonPath('data.items.0.recipient', 'Household')
            ->assertJsonPath('data.items.0.amount', '1000.50')
            ->assertJsonPath('data.items.1.recipient', 'Test Voter 2')
            ->assertJsonPath('data.items.1.quantity', 1)->json('data.id');

        DB::table('bow_tbl_assistance_types')->where('assistance_id', 2)->update(['assistance_name' => 'Cash grant', 'status' => 'INACTIVE']);
        $this->postJson($url, $visit)->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.items.0.assistance_name', 'Financial assistance');
        $edited = $visit;
        $edited['items'][0]['amount'] = '3.00';
        $this->postJson($url, $edited)->assertConflict();
        $this->assertDatabaseCount('bow_tbl_household_assistance_visits', 1);
        $this->assertDatabaseCount('bow_tbl_household_assistance_items', 2);

        $this->travelTo(Carbon::parse('2026-12-08 09:00:00', 'Asia/Manila'));
        $latestId = $this->postJson($url, [
            'request_id' => (string) Str::uuid(),
            'items' => [['assistance_id' => 5, 'quantity' => 2]],
        ])->assertCreated()->json('data.id');
        $this->getJson($url)->assertOk()->assertJsonPath('can_record', true)
            ->assertJsonPath('data.0.id', $latestId)->assertJsonPath('data.1.id', $id);
    }

    public function test_assistance_visit_respects_permissions_and_rejects_the_entire_invalid_visit(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 2);
        $this->voter(3, 1);
        $household = $this->createHousehold(1, [2]);
        $url = "/api/bow/households/$household/assistance-visits";
        $payload = ['request_id' => (string) Str::uuid(), 'items' => [['assistance_id' => 1, 'recipient_id' => 2]]];
        $this->postJson($url, $payload)->assertCreated();
        $outside = $this->createHousehold(3, []);
        $date = (string) Str::uuid();
        $this->postJson($url, ['request_id' => $date, 'items' => [
            ['assistance_id' => 1], ['assistance_id' => 1, 'recipient_id' => 3],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.1.recipient_id');
        DB::table('bow_tbl_assistance_types')->where('assistance_id', 2)->update(['status' => 'INACTIVE']);
        $this->postJson($url, ['request_id' => $date, 'items' => [
            ['assistance_id' => 1], ['assistance_id' => 2],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.1.assistance_id');

        $this->signIn('staff', 'bow.edit_geo');
        $this->getJson("/api/bow/households/$outside/assistance-visits")->assertNotFound();
        $this->postJson($url, $payload)->assertNotFound();
        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.items.0.recipient', 'Restricted household member');
        $this->postJson($url, ['request_id' => $date, 'items' => $payload['items']])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.recipient_id');
        $this->signIn('viewer', 'bow.view_geo');
        $this->getJson($url)->assertOk()->assertJsonPath('can_record', false);
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertDatabaseCount('bow_tbl_household_assistance_visits', 1);
        $this->assertDatabaseCount('bow_tbl_household_assistance_items', 1);
    }

    private function signIn(string $role, string $permission = ''): void
    {
        $user = new User(['role' => $role, 'barangay_scope' => 'SPECIFIC', 'is_active' => true]);
        $user->id = 10;
        $user->setRelation('permissions', collect([(object) ['code' => $permission]]));
        Sanctum::actingAs($user);
    }

    private function voter(int $id, int $barangay, array $coordinates = []): void
    {
        DB::table('bow_tbl_recipients')->insert([
            'recipient_id' => $id, 'first_name' => 'Test', 'last_name' => "Voter $id",
            'barangay' => $barangay, 'purok' => $barangay === 1 ? 1 : null,
        ] + $coordinates);
    }

    private function voterForm(): array
    {
        return ['first_name' => 'Test', 'last_name' => 'Voter', 'barangay_id' => 1, 'purok_id' => 1];
    }

    private function createHousehold(int $head, array $members): int
    {
        return $this->putJson("/api/bow/voters/$head/household", [
            'members' => array_map(fn ($member) => ['recipient_id' => $member], $members),
        ])->assertOk()->json('data.household_id');
    }
}
