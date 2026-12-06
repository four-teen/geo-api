<?php

namespace App\Http\Controllers\Api\Bow;

use App\Http\Controllers\Controller;
use App\Support\BowScope;
use App\Support\LoadProgress;
use App\Support\ResidenceCoordinates;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VoterMapController extends Controller
{
    public function index(Request $request): JsonResponse|StreamedResponse
    {
        if ($request->boolean('stream')) {
            return LoadProgress::stream(
                ['Counting voter records…', 'Reading household residences…', 'Checking earlier voter locations…'],
                'Receiving residence locations…',
                fn (Closure $advance) => $this->locations($request, $advance)
            );
        }

        return response()->json($this->locations($request))->header('Cache-Control', 'private, no-store');
    }

    private function locations(Request $request, ?Closure $advance = null): array
    {
        $query = BowScope::applyBarangayFilter(
            DB::table('bow_tbl_recipients as voters'),
            $request->user(),
            'voters.barangay'
        );
        $total = (clone $query)->count();
        $advance?->__invoke();

        $votersWithRegistration = $query
            ->leftJoin('bow_tbl_barangays as barangays', 'barangays.barangay_id', '=', 'voters.barangay')
            ->leftJoin('bow_tbl_puroks as puroks', 'puroks.purok_id', '=', 'voters.purok');
        $voterColumns = [
            'voters.recipient_id',
            'voters.first_name',
            'voters.middle_name',
            'voters.last_name',
            'voters.extension',
            'barangays.barangay_name',
            'puroks.purok_name',
        ];

        $households = ResidenceCoordinates::forQuery((clone $votersWithRegistration)
            ->join('bow_tbl_household_members as members', 'members.recipient_id', '=', 'voters.recipient_id')
            ->join('bow_tbl_households as households', 'households.household_id', '=', 'members.household_id')
            ->join('bow_tbl_recipients as heads', 'heads.recipient_id', '=', 'households.household_head_recipient_id'),
            'households');
        BowScope::applyBarangayFilter($households, $request->user(), 'heads.barangay');
        $householdRows = $households->get(array_merge($voterColumns, [
            'households.household_id',
            'households.household_head_recipient_id',
            'households.latitude',
            'households.longitude',
            'households.location_accuracy_meters',
        ]));

        $points = [];
        $memberFields = array_flip(['recipient_id', 'first_name', 'middle_name', 'last_name', 'extension', 'barangay_name', 'purok_name']);
        foreach ($householdRows as $row) {
            $id = (int) $row->household_id;
            if (!isset($points[$id])) {
                $points[$id] = [
                    'kind' => 'household',
                    'household_id' => $id,
                    'latitude' => (float) $row->latitude,
                    'longitude' => (float) $row->longitude,
                    'location_accuracy_meters' => $row->location_accuracy_meters,
                    'members' => [],
                ];
            }
            $member = array_intersect_key((array) $row, $memberFields);
            $member['is_head'] = (int) $row->recipient_id === (int) $row->household_head_recipient_id;
            $points[$id]['members'][] = $member;
        }
        $advance?->__invoke();

        $legacy = ResidenceCoordinates::forQuery($votersWithRegistration
            ->leftJoin('bow_tbl_household_members as members', 'members.recipient_id', '=', 'voters.recipient_id')
            ->whereNull('members.recipient_id')
            ->whereNull('voters.legacy_location_retired_at'), 'voters')
            ->get(array_merge($voterColumns, ['voters.latitude', 'voters.longitude', 'voters.location_accuracy_meters']))
            ->map(fn ($row) => ['kind' => 'legacy'] + (array) $row);

        return [
            'success' => true,
            'data' => array_merge(array_values($points), $legacy->all()),
            'counts' => [
                'total' => $total,
                'households_with_location' => count($points),
                'voters_with_location' => $householdRows->count() + $legacy->count(),
            ],
        ];
    }
}
