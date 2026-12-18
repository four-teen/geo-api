<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\HouseholdWork;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\RegistersVoterRequests;
use Tests\TestCase;

class HouseholdResidenceTest extends TestCase
{
    use RegistersVoterRequests;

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
            '2026_12_17_000001_add_is_deceased_to_bow_tbl_recipients.php',
            '2026_12_18_000001_index_assistance_items_by_recipient.php',
            '2026_12_18_000002_create_household_work_events.php',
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
        $first = $this->registerVoter('/api/bow/voters', $this->voterForm())
            ->assertCreated()->json('data.recipient_id');
        $household = $this->getJson("/api/bow/voters/$first/household")->assertOk()->json('data.household_id');
        $this->assertDatabaseHas(HouseholdWork::TABLE, [
            'household_id' => $household, 'user_id' => 10, 'action' => HouseholdWork::CREATED,
        ]);
        $this->patchJson("/api/bow/households/$household/location", ['latitude' => 6.63, 'longitude' => 124.59])->assertOk();
        $this->registerVoter('/api/bow/voters', $this->voterForm() + [
            'household_action' => 'join', 'household_id' => 999, 'relationship_to_head' => 'Child',
        ])->assertUnprocessable()->assertJsonValidationErrors('household_id');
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

    public function test_new_voter_requires_each_registration_field_and_both_photos(): void
    {
        foreach (['/api/bow/voters', '/api/bow/recipients'] as $route) {
            $this->postJson($route, ['first_name' => '   ', 'barangay_id' => 0])
                ->assertUnprocessable()->assertJsonValidationErrors([
                    'precinct_no', 'voters_id_number', 'first_name', 'middle_name', 'last_name', 'extension',
                    'birthdate', 'occupation', 'barangay_id', 'purok_id', 'marital_status', 'phone_number',
                    'religion', 'tribe_id', 'sex', 'status', 'household_action', 'profile_picture', 'house_picture',
                ]);
        }
        $this->assertDatabaseCount('bow_tbl_recipients', 0);
    }

    public function test_new_household_member_requires_a_relationship_and_accepts_explicit_absence_values(): void
    {
        $this->voter(1, 1);
        $household = $this->createHousehold(1, []);
        $details = [
            'first_name' => 'Ana', 'last_name' => 'Reyes', 'barangay_id' => 2,
            'household_action' => 'join', 'household_id' => $household,
        ];
        $this->registerVoter('/api/bow/voters', $details + ['relationship_to_head' => '  '])
            ->assertUnprocessable()->assertJsonValidationErrors('relationship_to_head');

        $recipient = $this->registerVoter('/api/bow/voters', $details + ['relationship_to_head' => 'Niece'])
            ->assertCreated()->json('data');
        $id = $recipient['recipient_id'];
        $this->assertDatabaseHas('bow_tbl_recipients', [
            'recipient_id' => $id, 'middle_name' => null, 'extension' => null, 'phone_number' => null,
            'religion' => null, 'tribe_id' => null, 'purok' => null,
        ]);
        $this->assertDatabaseHas('bow_tbl_household_members', [
            'recipient_id' => $id, 'household_id' => $household, 'relationship_to_head' => 'Niece',
        ]);
        $this->assertFileExists(public_path($recipient['profile_picture']));
        $this->assertFileExists(public_path($recipient['house_picture']));
    }

    public function test_map_search_finds_registered_voters_by_name_or_id_within_barangay_scope(): void
    {
        $this->voter(1, 1, ['voters_id_number' => 'REG-63 19']);
        $this->voter(2, 2, ['voters_id_number' => 'REG-63 20']);
        $this->voter(3, 1, ['precinct_no' => 'REG6319']);

        $search = '/api/bow/voters?view=registry&search_by=identity&search=';
        $this->getJson($search . rawurlencode('Voter 1, Test'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.recipient_id', 1);
        $this->getJson($search . 'REG6319')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.recipient_id', 1);
        $this->getJson('/api/bow/voters/map')->assertOk()->assertJsonCount(0, 'data');

        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->signIn('staff', 'bow.view_geo');
        $this->getJson($search . 'REG6320')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($search . 'REG63')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.recipient_id', 1);
    }

    public function test_deceased_flag_round_trips_through_voter_and_household_details(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 1, ['status' => 'INACTIVE']);
        $householdId = $this->createHousehold(1, [2]);

        $this->getJson("/api/bow/households/$householdId")->assertOk()
            ->assertJsonPath('data.members.1.is_deceased', false);
        $this->putJson('/api/bow/voters/2', $this->voterForm() + ['is_deceased' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_deceased');
        $this->putJson('/api/bow/voters/2', $this->voterForm() + ['is_deceased' => '1'])
            ->assertOk()->assertJsonPath('data.is_deceased', true)
            ->assertJsonPath('data.status', 'INACTIVE');
        $this->putJson('/api/bow/voters/2', $this->voterForm())
            ->assertOk()->assertJsonPath('data.is_deceased', true);

        $voters = $this->getJson('/api/bow/voters?view=registry')->assertOk()->json('data');
        $votersById = array_column($voters, null, 'recipient_id');
        $this->assertFalse($votersById[1]['is_deceased']);
        $this->assertTrue($votersById[2]['is_deceased']);
        $this->getJson('/api/bow/voters/1/household')->assertOk()
            ->assertJsonPath('data.members.1.is_deceased', true);
        $this->getJson("/api/bow/households/$householdId")->assertOk()
            ->assertJsonPath('data.members.1.is_deceased', true);

        $this->putJson('/api/bow/voters/2', $this->voterForm() + ['is_deceased' => '0'])
            ->assertOk()->assertJsonPath('data.is_deceased', false);
        $this->getJson("/api/bow/households/$householdId")->assertOk()
            ->assertJsonPath('data.members.1.is_deceased', false);
    }

    public function test_household_directory_search_matches_heads_and_members_without_duplicate_households(): void
    {
        DB::table('bow_tbl_recipients')->insert([
            ['recipient_id' => 1, 'first_name' => 'Ana', 'last_name' => 'De Guzman', 'barangay' => 1],
            ['recipient_id' => 2, 'first_name' => 'Milo', 'last_name' => 'Reyes', 'barangay' => 1],
            ['recipient_id' => 3, 'first_name' => 'Milo', 'last_name' => 'Reyes', 'barangay' => 1],
            ['recipient_id' => 4, 'first_name' => 'Luis', 'last_name' => 'Santos', 'barangay' => 1],
            ['recipient_id' => 5, 'first_name' => 'Milo', 'last_name' => 'Reyes', 'barangay' => 1],
            ['recipient_id' => 6, 'first_name' => 'Mara', 'last_name' => 'Navarro', 'barangay' => 1],
            ['recipient_id' => 7, 'first_name' => 'Tomas', 'last_name' => 'Ramos', 'barangay' => 1],
        ]);
        $first = $this->createHousehold(1, [2, 3, 6, 7]);
        $second = $this->createHousehold(4, [5]);
        $search = '/api/bow/households?search_members=1&search=';
        $members = $search . rawurlencode('Reyes, Mil');
        $this->getJson($members . '&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.household_id', $first)->assertJsonPath('data.0.matching_member.recipient_id', 2);
        $this->getJson($members . '&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.household_id', $second)->assertJsonPath('data.0.matching_member.recipient_id', 5);
        $this->getJson($search . rawurlencode('De Guzman, Ana'))->assertOk()
            ->assertJsonPath('data.0.household_id', $first)->assertJsonPath('data.0.matching_member', null);
        $this->getJson($search . rawurlencode("Household #$second"))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.household_id', $second);
        $this->getJson($search . rawurlencode('Mara Ramos'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($search . rawurlencode('%_'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/bow/households?search=Milo')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/bow/households')->assertOk()->assertJsonPath('total_voters', 7);
    }

    public function test_household_directory_search_only_uses_members_and_households_in_barangay_scope(): void
    {
        DB::table('bow_tbl_recipients')->insert([
            ['recipient_id' => 1, 'first_name' => 'Ana', 'last_name' => 'Santos', 'barangay' => 1],
            ['recipient_id' => 2, 'first_name' => 'Elena', 'last_name' => 'Navarro', 'barangay' => 2],
            ['recipient_id' => 3, 'first_name' => 'Luis', 'last_name' => 'Reyes', 'barangay' => 2],
            ['recipient_id' => 4, 'first_name' => 'Ernesto', 'last_name' => 'Navarro', 'barangay' => 1],
            ['recipient_id' => 5, 'first_name' => 'Mara', 'last_name' => 'Navarro', 'barangay' => 1],
        ]);
        $available = $this->createHousehold(1, [2, 5]);
        $restricted = $this->createHousehold(3, [4]);
        $search = '/api/bow/households?search_members=1&search=';
        $this->getJson($search . 'Elena')->assertOk()->assertJsonPath('data.0.matching_member.first_name', 'Elena');

        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->signIn('staff', 'bow.view_geo');
        $this->getJson($search . 'Elena')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($search . 'Ernesto')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($search . $restricted)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($search . 'Navarro')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.household_id', $available)->assertJsonPath('data.0.matching_member.first_name', 'Mara')
            ->assertDontSee('Elena')->assertDontSee('Ernesto');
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
        $this->postJson($url, ['request_id' => $date, 'items' => [
            ['assistance_id' => 1, 'recipient_ids' => [1, 2]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.recipient_ids');
        $this->signIn('viewer', 'bow.view_geo');
        $this->getJson($url)->assertOk()->assertJsonPath('can_record', false);
        $this->postJson($url, $payload)->assertForbidden();
        $this->assertDatabaseCount('bow_tbl_household_assistance_visits', 1);
        $this->assertDatabaseCount('bow_tbl_household_assistance_items', 1);
    }

    public function test_one_visit_can_record_multiple_assistance_types_for_all_members_individually(): void
    {
        $members = range(1, 55);
        foreach ($members as $id) {
            $this->voter($id, 1);
        }
        $household = $this->createHousehold(1, array_slice($members, 1));
        $url = "/api/bow/households/$household/assistance-visits";
        $visit = [
            'request_id' => (string) Str::uuid(),
            'items' => [
                ['assistance_id' => 2, 'recipient_ids' => $members, 'amount' => '500.00'],
                ['assistance_id' => 5, 'recipient_ids' => $members, 'quantity' => 2],
            ],
        ];

        $id = $this->postJson($url, $visit)->assertCreated()->assertJsonCount(110, 'data.items')
            ->assertJsonPath('data.items.0.recipient', 'Test Voter 1')
            ->assertJsonPath('data.items.54.recipient', 'Test Voter 55')
            ->assertJsonPath('data.items.109.quantity', 2)->json('data.id');
        $this->postJson($url, $visit)->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson($url)->assertOk()->assertJsonCount(110, 'data.0.items');
        $this->assertDatabaseHas('bow_tbl_household_assistance_items', [
            'visit_id' => $id, 'recipient_id' => 55, 'assistance_id' => 2, 'amount' => 500,
        ]);
        $this->assertDatabaseHas('bow_tbl_household_assistance_items', [
            'visit_id' => $id, 'recipient_id' => 55, 'assistance_id' => 5, 'quantity' => 2,
        ]);
        $this->assertDatabaseCount('bow_tbl_household_assistance_visits', 1);
        $this->assertDatabaseCount('bow_tbl_household_assistance_items', 110);
    }

    public function test_member_selections_reject_empty_duplicate_and_non_household_lists(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 1);
        $this->voter(3, 1);
        $household = $this->createHousehold(1, [2]);
        $url = "/api/bow/households/$household/assistance-visits";
        $visit = ['request_id' => (string) Str::uuid()];
        $this->postJson($url, $visit + ['items' => [
            ['assistance_id' => 1, 'recipient_ids' => []],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.recipient_ids');
        $this->postJson($url, $visit + ['items' => [
            ['assistance_id' => 1, 'recipient_ids' => [1], 'recipient_id' => 2],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.recipient_ids');
        $this->postJson($url, $visit + ['items' => [
            ['assistance_id' => 1, 'recipient_ids' => [1, 2]],
            ['assistance_id' => 1, 'recipient_ids' => [2]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.1.assistance_id');
        $this->postJson($url, $visit + ['items' => [
            ['assistance_id' => 1, 'recipient_ids' => [1, 3]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.recipient_ids');
        $this->assertDatabaseCount('bow_tbl_household_assistance_visits', 0);
        $this->assertDatabaseCount('bow_tbl_household_assistance_items', 0);
    }

    public function test_member_history_includes_individual_records_from_current_and_previous_households(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 1);
        $this->voter(3, 1);
        $this->voter(4, 1);
        DB::table('bow_tbl_recipients')->where('recipient_id', 3)->update(['last_name' => 'Voter 2']);
        $first = $this->createHousehold(1, [2, 3]);
        $this->travelTo(Carbon::parse('2026-12-08 01:15:00', 'Asia/Manila'));
        $this->postJson("/api/bow/households/$first/assistance-visits", [
            'request_id' => (string) Str::uuid(),
            'items' => [
                ['assistance_id' => 2, 'recipient_id' => 2, 'amount' => '1200.50'],
                ['assistance_id' => 5, 'recipient_id' => 3, 'quantity' => 4],
                ['assistance_id' => 1, 'quantity' => 1],
            ],
        ])->assertCreated();
        $this->putJson('/api/bow/voters/1/household', ['members' => [['recipient_id' => 3]]])->assertOk();
        $second = $this->createHousehold(4, [2]);
        $this->travelTo(Carbon::parse('2026-12-09 08:00:00', 'Asia/Manila'));
        $this->postJson("/api/bow/households/$second/assistance-visits", [
            'request_id' => (string) Str::uuid(),
            'items' => [['assistance_id' => 5, 'recipient_ids' => [2, 4], 'quantity' => 2]],
        ])->assertCreated();

        $this->getJson('/api/bow/voters/2/assistance-history')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.recorded_at', '2026-12-09T00:00:00+00:00')
            ->assertJsonPath('data.0.quantity', 2)
            ->assertJsonPath('data.1.assistance_name', 'Financial assistance')
            ->assertJsonPath('data.1.recorded_at', '2026-12-07T17:15:00+00:00')
            ->assertJsonPath('data.1.amount', '1200.50')
            ->assertJsonPath('next_cursor', null);
        $this->getJson('/api/bow/voters/1/assistance-history')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_member_history_cursor_preserves_order_for_equal_recorded_dates(): void
    {
        $this->voter(1, 1);
        $household = $this->createHousehold(1, []);
        $this->travelTo(Carbon::parse('2026-12-18 09:00:00', 'Asia/Manila'));
        foreach (range(1, 17) as $quantity) {
            $this->postJson("/api/bow/households/$household/assistance-visits", [
                'request_id' => (string) Str::uuid(),
                'items' => [['assistance_id' => 5, 'recipient_ids' => [1], 'quantity' => $quantity]],
            ])->assertCreated();
        }

        $url = '/api/bow/voters/1/assistance-history';
        $first = $this->getJson($url)->assertOk()->assertJsonCount(15, 'data')->json();
        $second = $this->getJson($url . '?cursor=' . rawurlencode($first['next_cursor']))
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('next_cursor', null)->json();
        $this->assertSame(range(17, 1), array_column(array_merge($first['data'], $second['data']), 'quantity'));
    }

    public function test_member_assistance_history_respects_both_current_and_recorded_barangay_scope(): void
    {
        $this->voter(1, 1);
        $this->voter(2, 2);
        $this->voter(3, 2);
        $household = $this->createHousehold(1, [2, 3]);
        $url = "/api/bow/households/$household/assistance-visits";
        $this->postJson($url, [
            'request_id' => (string) Str::uuid(),
            'items' => [['assistance_id' => 2, 'recipient_ids' => [2, 3], 'amount' => '250.00']],
        ])->assertCreated();
        DB::table('bow_tbl_recipients')->where('recipient_id', 2)->update(['barangay' => 1]);
        $this->postJson($url, [
            'request_id' => (string) Str::uuid(),
            'items' => [['assistance_id' => 5, 'recipient_ids' => [2], 'quantity' => 2]],
        ])->assertCreated();

        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->signIn('viewer', 'bow.view_geo');
        $this->getJson('/api/bow/voters/2/assistance-history')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.quantity', 2)
            ->assertDontSee('Financial assistance');
        $this->getJson('/api/bow/voters/3/assistance-history')->assertNotFound();
        $this->signIn('viewer');
        $this->getJson('/api/bow/voters/2/assistance-history')->assertForbidden();
    }

    public function test_admin_report_credits_household_creation_first_tag_and_real_pin_changes_separately(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username');
            $table->string('role');
            $table->boolean('is_active');
        });
        DB::table('users')->insert([
            ['id' => 11, 'name' => 'Aida', 'username' => 'aida', 'role' => 'staff', 'is_active' => true],
            ['id' => 12, 'name' => 'Luis', 'username' => 'luis', 'role' => 'voter_editor', 'is_active' => true],
            ['id' => 13, 'name' => 'Maya', 'username' => 'maya', 'role' => 'staff', 'is_active' => false],
        ]);
        DB::table('user_barangays')->insert([
            ['user_id' => 11, 'barangay_id' => 1], ['user_id' => 12, 'barangay_id' => 1],
        ]);
        $this->voter(1, 1);
        $this->voter(2, 1);

        $this->travelTo(Carbon::parse('2026-12-18 00:15:00', 'Asia/Manila'));
        $this->signIn('staff', 'bow.edit_geo', 11, 'Aida');
        $household = $this->createHousehold(1, []);
        $this->createHousehold(1, [2]);

        $this->travelTo(Carbon::parse('2026-12-18 01:20:00', 'Asia/Manila'));
        $this->signIn('voter_editor', 'bow.edit_geo', 12, 'Luis');
        $location = "/api/bow/households/$household/location";
        $this->patchJson($location, ['latitude' => 6.6345678, 'longitude' => 124.61])->assertOk();
        $this->patchJson($location, ['latitude' => 6.63456784, 'longitude' => 124.61, 'location_accuracy_meters' => 6])->assertOk();
        $this->patchJson($location, ['latitude' => 0, 'longitude' => 0])->assertUnprocessable();

        $this->travelTo(Carbon::parse('2026-12-19 00:00:00', 'Asia/Manila'));
        $this->signIn('staff', 'bow.edit_geo', 11, 'Aida');
        $this->patchJson($location, ['latitude' => 6.634568, 'longitude' => 124.61])->assertOk();
        $this->assertDatabaseCount(HouseholdWork::TABLE, 3);
        $report = '/api/admin/household-tagging';
        foreach (['households', 'staff', 'staff/11/history'] as $section) {
            $this->getJson("$report/$section")->assertForbidden();
        }

        $this->signIn('administrator');
        $this->getJson("$report/households?search=Test%20Voter")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.created.name', 'Aida')
            ->assertJsonPath('data.0.tagged.name', 'Luis')->assertJsonPath('data.0.corrected.name', 'Aida');
        $this->getJson("$report/households?date_from=2026-12-19&date_to=2026-12-19")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("$report/households?date_from=2026-12-20")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$report/staff")->assertOk()
            ->assertJsonPath('data.0.households_created', 1)->assertJsonPath('data.0.pin_corrections', 1)
            ->assertJsonPath('data.1.locations_tagged', 1)
            ->assertJsonPath('data.2.account_status', 'Inactive')->assertJsonPath('data.2.locations_tagged', 0);
        $this->getJson("$report/staff?date_from=2026-12-18&date_to=2026-12-18")->assertOk()
            ->assertJsonPath('data.0.households_created', 1)->assertJsonPath('data.0.pin_corrections', 0)
            ->assertJsonPath('data.1.locations_tagged', 1);
        $this->getJson("$report/staff/11/history")->assertOk()
            ->assertJsonPath('data.0.action', HouseholdWork::CORRECTED)
            ->assertJsonPath('data.0.occurred_at', '2026-12-18T16:00:00+00:00')
            ->assertJsonPath('data.1.action', HouseholdWork::CREATED);
        DB::table('users')->where('id', 12)->delete();
        $this->getJson("$report/staff?search=Luis")->assertOk()
            ->assertJsonPath('data.0.account_status', 'Former account')->assertJsonPath('data.0.locations_tagged', 1);
    }

    public function test_older_locations_show_exact_audit_saves_without_claiming_first_tag_credit(): void
    {
        Schema::create('bow_tbl_account_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('username');
            $table->string('entity_id');
            $table->string('action_status');
            $table->string('event_code');
            $table->string('request_method');
            $table->string('request_path');
            $table->text('extra_data')->nullable();
            $table->dateTime('created_at');
        });
        $this->voter(1, 1);
        $household = DB::table('bow_tbl_households')->insertGetId([
            'household_head_recipient_id' => 1, 'latitude' => 6.63, 'longitude' => 124.61,
            'created_at' => '2026-08-10 09:00:00',
        ]);
        $base = [
            'user_id' => 55, 'entity_id' => (string) $household, 'action_status' => 'SUCCESS',
            'event_code' => 'UPDATE_HOUSEHOLDS', 'request_method' => 'PATCH', 'request_path' => '/households',
        ];
        DB::table('bow_tbl_account_logs')->insert([
            ['username' => 'old-staff', 'extra_data' => json_encode(['api_path' => "/api/bow/households/$household/location"]),
                'created_at' => '2026-08-10 10:00:00'] + $base,
            ['username' => 'unrelated-staff', 'extra_data' => json_encode(['api_path' => "/api/bow/households/$household"]),
                'created_at' => '2026-08-10 11:00:00'] + $base,
        ]);

        $this->getJson('/api/admin/household-tagging/households')->assertOk()
            ->assertJsonPath('data.0.created', null)->assertJsonPath('data.0.tagged', null)
            ->assertJsonPath('data.0.earlier_location_save.name', 'old-staff')
            ->assertJsonPath('data.0.earlier_location_save.occurred_at', '2026-08-10T10:00:00+08:00');
        $this->assertDatabaseCount(HouseholdWork::TABLE, 0);

        $this->travelTo(Carbon::parse('2026-12-18 09:00:00', 'Asia/Manila'));
        $this->patchJson("/api/bow/households/$household/location", ['latitude' => 6.64, 'longitude' => 124.61])->assertOk();
        DB::table('bow_tbl_account_logs')->insert([
            'username' => 'later-correction', 'extra_data' => json_encode(['api_path' => "/api/bow/households/$household/location"]),
            'created_at' => '2026-12-18 09:00:00',
        ] + $base);
        $this->getJson('/api/admin/household-tagging/households')->assertOk()
            ->assertJsonPath('data.0.tagged', null)
            ->assertJsonPath('data.0.corrected.name', 'Account #10')
            ->assertJsonPath('data.0.earlier_location_save.name', 'old-staff');
    }

    private function signIn(string $role, string $permission = '', int $id = 10, ?string $name = null): void
    {
        $user = new User(['role' => $role, 'name' => $name, 'barangay_scope' => 'SPECIFIC', 'is_active' => true]);
        $user->id = $id;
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
