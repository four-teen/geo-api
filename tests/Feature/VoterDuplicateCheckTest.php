<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\RegistersVoterRequests;
use Tests\TestCase;

class VoterDuplicateCheckTest extends TestCase
{
    use RegistersVoterRequests;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        foreach ([
            '2026_03_05_000010_create_bow_tbl_recipients_table.php',
            '2026_05_25_000001_create_bow_tbl_tribes_and_add_tribe_id_to_recipients_table.php',
            '2026_08_04_000001_create_bow_households_tables.php',
            '2026_08_05_000002_add_house_picture_to_bow_tbl_recipients_table.php',
            '2026_08_05_000003_add_residence_coordinates_to_bow_tbl_recipients_table.php',
            '2026_08_06_000001_add_household_residence_coordinates.php',
            '2026_12_18_000002_create_household_work_events.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }
        Schema::create('bow_tbl_barangays', function (Blueprint $table) {
            $table->increments('barangay_id');
            $table->string('barangay_name');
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
            ['barangay_id' => 1, 'barangay_name' => 'Test Barangay A'],
            ['barangay_id' => 2, 'barangay_name' => 'Test Barangay B'],
        ]);
        DB::table('bow_tbl_puroks')->insert([
            'purok_id' => 10, 'barangay_id' => 1, 'purok_name' => 'Test Purok',
        ]);
        $this->signIn(10);
    }

    public function test_reordered_and_misspelled_names_with_same_birthdate_are_blocked_across_barangays(): void
    {
        $this->voter(1, ['first_name' => 'José Antonio', 'middle_name' => 'De La Paz']);

        $this->registerVoter('/api/bow/voters', $this->form([
            'first_name' => 'CRUZ', 'middle_name' => 'DE-LA PAZ', 'last_name' => 'Josè Antnio', 'barangay_id' => 2,
            'duplicate_review_token' => 'client-claimed-reviewed',
        ]))->assertStatus(409)
            ->assertJsonPath('code', 'voter_duplicate_check')
            ->assertJsonPath('matches.0.recipient_id', 1)
            ->assertJsonPath('matches.0.birthdate_match', true)
            ->assertJsonPath('matches.0.barangay', 'Test Barangay A')
            ->assertJsonPath('matches.0.location_match', 0)
            ->assertJsonPath('matches.0.blocked', true)
            ->assertJsonPath('review_token', null);

        $this->assertDatabaseCount('bow_tbl_recipients', 1);
    }

    public function test_voter_id_with_different_spacing_is_blocked_via_both_create_routes(): void
    {
        $this->voter(1, ['voters_id_number' => 'TEST-12345', 'birthdate' => null]);
        foreach (['/api/bow/voters', '/api/bow/recipients'] as $route) {
            $this->registerVoter($route, $this->form([
                'first_name' => 'Unrelated', 'middle_name' => '__NONE__', 'last_name' => 'Person',
                'voters_id_number' => 'test 12345', 'barangay_id' => 2,
            ]))->assertStatus(409)
                ->assertJsonPath('matches.0.voter_id_match', true)
                ->assertJsonPath('matches.0.blocked', true)
                ->assertJsonPath('review_token', null);
        }
        $this->assertDatabaseCount('bow_tbl_recipients', 1);
    }

    public function test_borderline_matches_require_confirmation_for_this_user_and_match_set(): void
    {
        $this->voter(1, ['birthdate' => '1983-04-23', 'purok' => 10]);
        $form = $this->form(['purok_id' => 10]);
        $response = $this->registerVoter('/api/bow/voters', $form)->assertStatus(409)
            ->assertJsonPath('matches.0.blocked', false)
            ->assertJsonPath('matches.0.location_match', 2)
            ->assertJsonPath('matches.0.birthdate_match', false);
        $token = $response->json('review_token');
        $this->assertNotEmpty($token);
        $this->assertDatabaseCount('bow_tbl_recipients', 1);

        $this->signIn(20);
        $this->registerVoter('/api/bow/voters', $form + ['duplicate_review_token' => $token])->assertStatus(409);
        $this->signIn(10);
        $this->registerVoter('/api/bow/voters', $this->form(['barangay_id' => 2]) + [
            'duplicate_review_token' => $token,
        ])->assertStatus(409);

        $this->voter(2, ['birthdate' => '1995-04-23']);
        $currentToken = $this->registerVoter('/api/bow/voters', $form + ['duplicate_review_token' => $token])
            ->assertStatus(409)->assertJsonCount(2, 'matches')->json('review_token');

        $this->registerVoter('/api/bow/voters', $form + ['duplicate_review_token' => $currentToken])->assertCreated();
        $this->registerVoter('/api/bow/voters', $form + ['duplicate_review_token' => $currentToken])
            ->assertStatus(409)->assertJsonPath('review_token', null);
        $this->assertDatabaseCount('bow_tbl_recipients', 3);
    }

    public function test_birthday_and_location_alone_do_not_block_a_different_name(): void
    {
        $this->voter(1);

        $this->registerVoter('/api/bow/voters', $this->form([
            'first_name' => 'Alberto', 'middle_name' => 'Reyes', 'last_name' => 'Cruz',
        ]))->assertCreated();
        $this->assertDatabaseCount('bow_tbl_recipients', 2);
    }

    public function test_a_long_list_of_namesakes_remains_reviewable(): void
    {
        for ($id = 1; $id <= 30; $id++) {
            $this->voter($id, ['birthdate' => (1900 + $id) . '-04-23']);
        }

        $token = $this->registerVoter('/api/bow/voters', $this->form())->assertStatus(409)
            ->assertJsonCount(30, 'matches')->json('review_token');
        $this->assertNotEmpty($token);
        $this->registerVoter('/api/bow/voters', $this->form(['duplicate_review_token' => $token]))->assertCreated();
    }

    public function test_cross_barangay_conflicts_never_disclose_restricted_records(): void
    {
        $this->voter(1, ['barangay' => 2]);
        DB::table('user_barangays')->insert(['user_id' => 10, 'barangay_id' => 1]);
        $this->signIn(10, 'staff');

        $this->registerVoter('/api/bow/voters', $this->form())
            ->assertStatus(409)
            ->assertJsonPath('matches', [])
            ->assertJsonPath('match_count', null)
            ->assertJsonPath('review_token', null)
            ->assertDontSee('Test Barangay B');
        $this->assertDatabaseCount('bow_tbl_recipients', 1);
    }

    private function signIn(int $id, string $role = 'administrator'): void
    {
        $user = new User(['role' => $role, 'barangay_scope' => 'SPECIFIC', 'is_active' => true]);
        $user->id = $id;
        $user->setRelation('permissions', collect([(object) ['code' => 'bow.manage_geo']]));
        Sanctum::actingAs($user);
    }

    private function voter(int $id, array $changes = []): void
    {
        DB::table('bow_tbl_recipients')->insert($changes + [
            'recipient_id' => $id, 'first_name' => 'Carlos', 'middle_name' => 'Santos', 'last_name' => 'Cruz',
            'birthdate' => '1987-04-23', 'barangay' => 1,
        ]);
    }

    private function form(array $changes = []): array
    {
        return $changes + [
            'first_name' => 'Carlos', 'middle_name' => 'Santos', 'last_name' => 'Cruz',
            'birthdate' => '1987-04-23', 'barangay_id' => 1,
        ];
    }
}
