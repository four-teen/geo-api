<?php

namespace App\Http\Controllers\Api\Bow;

use App\Http\Controllers\Controller;
use App\Models\BowRecipient;
use App\Support\BowScope;
use App\Support\HouseholdDirectory;
use App\Support\HouseholdWork;
use App\Support\RecipientPhotos;
use App\Support\ResidenceCoordinates;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HouseholdController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'search_members' => ['nullable', 'boolean'],
        ]);

        $scope = BowScope::allowedBarangayIds($request->user());
        $query = HouseholdDirectory::query($scope);

        $search = trim($validated['search'] ?? '');
        $matchingMembers = null;
        if ($search !== '' && !empty($validated['search_members'])) {
            if (preg_match('/^(?:household\s+)?#?\s*(\d+)$/iD', $search, $number)) {
                $query->where('households.household_id', (int) $number[1]);
            } else {
                $words = preg_split('/[\s,]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [$search];
                $matchingMembers = DB::table('bow_tbl_household_members as membership')
                    ->join('bow_tbl_recipients as voters', 'voters.recipient_id', '=', 'membership.recipient_id')
                    ->whereColumn('membership.household_id', 'households.household_id')
                    ->whereColumn('membership.recipient_id', '<>', 'households.household_head_recipient_id')
                    ->select('membership.recipient_id');
                if ($scope !== null) {
                    $matchingMembers->whereIntegerInRaw('voters.barangay', $scope);
                }
                $this->matchDirectoryName($matchingMembers, 'voters', $words);
                $query->where(fn (Builder $match) => $match
                    ->where(fn (Builder $head) => $this->matchDirectoryName($head, 'heads', $words))
                    ->addWhereExistsQuery($matchingMembers, 'or'));
            }
        } elseif ($search !== '') {
            foreach (preg_split('/\s+/', $search) as $word) {
                $query->where(function ($match) use ($word) {
                    $match->where('heads.first_name', 'like', "%{$word}%")
                        ->orWhere('heads.last_name', 'like', "%{$word}%")
                        ->orWhere('heads.middle_name', 'like', "%{$word}%");
                    if (ctype_digit($word)) {
                        $match->orWhere('households.household_id', (int) $word);
                    }
                });
            }
        }

        $listing = (clone $query)
            ->leftJoin('bow_tbl_barangays as barangays', 'barangays.barangay_id', '=', 'heads.barangay')
            ->orderBy('heads.last_name')
            ->orderBy('heads.first_name')
            ->orderBy('households.household_id')
            ->select([
                'households.household_id',
                'heads.first_name',
                'heads.middle_name',
                'heads.last_name',
                'heads.extension',
                'heads.profile_picture',
                'barangays.barangay_name',
            ]);
        if ($matchingMembers !== null) {
            $listing->addSelect(['matching_member_id' => (clone $matchingMembers)->orderBy('membership.recipient_id')->limit(1)]);
        }
        $paginator = $listing->paginate($validated['per_page'] ?? 20, ['*'], 'page', $validated['page'] ?? 1);
        $rows = $paginator->getCollection();
        if ($matchingMembers !== null) {
            $this->attachDirectoryMatches($rows, $scope);
        }

        $totalVoters = $search === '' ? $query
            ->join('bow_tbl_household_members as members', 'members.household_id', '=', 'households.household_id')
            ->join('bow_tbl_recipients as voters', 'voters.recipient_id', '=', 'members.recipient_id')
            ->when($scope !== null, fn (Builder $members) => $members->whereIntegerInRaw('voters.barangay', $scope))
            ->distinct()
            ->count('members.recipient_id') : null;

        return response()->json([
            'success' => true,
            'data' => $rows->all(),
            'total_voters' => $totalVoters,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function matchDirectoryName(Builder $query, string $alias, array $words): void
    {
        foreach ($words as $word) {
            $pattern = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->where(fn (Builder $name) => $name
                ->whereRaw("$alias.first_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("$alias.middle_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("$alias.last_name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("$alias.extension LIKE ? ESCAPE '!'", [$pattern]));
        }
    }

    private function attachDirectoryMatches(Collection $rows, ?array $scope): void
    {
        $memberIds = $rows->pluck('matching_member_id')->filter()->unique()->all();
        $members = $memberIds === [] ? collect() : DB::table('bow_tbl_household_members as membership')
            ->join('bow_tbl_recipients as voters', 'voters.recipient_id', '=', 'membership.recipient_id')
            ->whereIntegerInRaw('membership.recipient_id', $memberIds)
            ->when($scope !== null, fn (Builder $match) => $match->whereIntegerInRaw('voters.barangay', $scope))
            ->get(['membership.household_id', 'voters.recipient_id', 'voters.first_name', 'voters.middle_name',
                'voters.last_name', 'voters.extension'])->keyBy('recipient_id');

        foreach ($rows as $row) {
            $member = $members->get($row->matching_member_id);
            $row->matching_member = $member && (int) $member->household_id === (int) $row->household_id ? $member : null;
            unset($row->matching_member_id);
        }
    }

    public function qrLabels(Request $request)
    {
        $validated = $request->validate([
            'household_ids' => ['required', 'array', 'min:1', 'max:100'],
            'household_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $ids = array_map('intval', $validated['household_ids']);
        $labels = HouseholdDirectory::query(BowScope::allowedBarangayIds($request->user()))
            ->whereIntegerInRaw('households.household_id', $ids)
            ->leftJoin('bow_tbl_barangays as barangays', 'barangays.barangay_id', '=', 'heads.barangay')
            ->leftJoin('bow_tbl_puroks as puroks', function ($join) {
                $join->on('puroks.purok_id', '=', 'heads.purok')
                    ->on('puroks.barangay_id', '=', 'heads.barangay');
            })
            ->get([
                'households.household_id',
                'heads.first_name', 'heads.middle_name', 'heads.last_name', 'heads.extension',
                'heads.precinct_no', 'heads.phone_number', 'barangays.barangay_name', 'puroks.purok_name',
            ])->keyBy('household_id');

        if ($labels->count() !== count($ids)) {
            throw new HttpException(404, 'Some selected households are unavailable. Refresh the list and select them again.');
        }

        return response()->json([
            'success' => true,
            'data' => array_values(array_map(fn (int $id) => $labels[$id], $ids)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function details(Request $request, int $id)
    {
        $household = $this->householdById($request, $id, true);
        if ($household === null) {
            throw new HttpException(404, 'Household not found.');
        }

        $profiles = BowScope::applyBarangayFilter(BowRecipient::query(), $request->user(), 'barangay')
            ->whereIn('recipient_id', array_column($household['members'], 'recipient_id'))
            ->with(['barangayRecord:barangay_id,barangay_name', 'purokRecord:purok_id,purok_name'])
            ->get(['recipient_id', 'profile_picture', 'precinct_no', 'barangay', 'purok', 'birthdate', 'sex'])
            ->keyBy('recipient_id');

        $household['members'] = array_map(function (array $member) use ($profiles) {
            $profile = $profiles->get($member['recipient_id']);
            if (!$profile) {
                unset($member['voters_id_number']);
                return $member;
            }

            $member['profile'] = [
                'profile_picture' => $profile->profile_picture,
                'profile_picture_url' => RecipientPhotos::url($profile->profile_picture),
                'precinct_no' => $profile->precinct_no,
                'barangay_name' => $profile->barangayRecord?->barangay_name,
                'purok_name' => $profile->purokRecord?->purok_name,
                'birthdate' => $profile->birthdate?->toDateString(),
                'sex' => $profile->sex,
            ];

            return $member;
        }, $household['members']);

        return response()->json([
            'success' => true,
            'data' => $household,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $id)
    {
        $recipient = $this->findAccessibleRecipient($request, $id);
        $household = $this->householdForRecipient($request, $recipient->recipient_id);

        return response()->json([
            'success' => true,
            'data' => $household,
            'legacy_location' => $household === null && $recipient->legacy_location_retired_at === null
                ? ResidenceCoordinates::fromRecord($recipient)
                : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateLocation(Request $request, int $id)
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_accuracy_meters' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'location_captured_at' => ['nullable', 'date'],
        ]);
        $location = ResidenceCoordinates::fromRecord((object) $validated);
        if ($location === null || (round($location['latitude'], 7) == 0 && round($location['longitude'], 7) == 0)) {
            throw ValidationException::withMessages(['latitude' => ['Enter a valid residence point.']]);
        }

        $savedLocation = DB::transaction(function () use ($request, $id, $location) {
            $household = DB::table('bow_tbl_households')->where('household_id', $id)->lockForUpdate()->first();
            abort_if(!$household, 404, 'Household not found.');
            $head = BowRecipient::query()->lockForUpdate()->findOrFail($household->household_head_recipient_id);
            $this->ensureRecipientAccess($request, $head);

            $capturedAt = $location['location_captured_at'];
            $location['location_captured_at'] = $capturedAt
                ? Carbon::parse($capturedAt)->setTimezone(config('app.timezone'))->toDateTimeString()
                : null;
            $location['latitude'] = round($location['latitude'], 7);
            $location['longitude'] = round($location['longitude'], 7);
            $previousPoint = ResidenceCoordinates::fromRecord((object) [
                'latitude' => $household->latitude,
                'longitude' => $household->longitude,
            ]);
            DB::table('bow_tbl_households')->where('household_id', $id)->update($location + ['updated_at' => now()]);
            if ($previousPoint === null) {
                HouseholdWork::record($id, $request->user(), $head, HouseholdWork::TAGGED);
            } elseif ($previousPoint['latitude'] !== $location['latitude'] || $previousPoint['longitude'] !== $location['longitude']) {
                HouseholdWork::record($id, $request->user(), $head, HouseholdWork::CORRECTED);
            }

            return ResidenceCoordinates::fromRecord(DB::table('bow_tbl_households')->where('household_id', $id)->first());
        }, 3);

        return response()->json([
            'success' => true,
            'data' => $savedLocation,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $id)
    {
        $recipient = $this->findAccessibleRecipient($request, $id);
        $validated = $request->validate([
            'members' => ['present', 'array', 'max:100'],
            'members.*.recipient_id' => ['required', 'integer', 'distinct'],
            'members.*.relationship_to_head' => ['nullable', 'string', 'max:80'],
            'head_recipient_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $membersByRecipientId = collect($validated['members'])
            ->keyBy(fn (array $member) => (int) $member['recipient_id']);
        $newHeadId = (int) ($validated['head_recipient_id'] ?? $recipient->recipient_id);
        $householdId = DB::transaction(function () use ($request, $recipient, $membersByRecipientId, $newHeadId) {
            return $this->saveMembers($request, $recipient, $membersByRecipientId, $newHeadId);
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Household updated successfully.',
            'data' => $this->householdById($request, $householdId),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function saveMembers(Request $request, BowRecipient $recipient, Collection $membersByRecipientId, int $newHeadId): int
    {
        $lockedRecipients = BowRecipient::query()
            ->whereIn('recipient_id', $membersByRecipientId->keys()->push($recipient->recipient_id)->unique()->all())
            ->orderBy('recipient_id')
            ->lockForUpdate()
            ->get(['recipient_id', 'barangay', 'first_name', 'middle_name', 'last_name', 'extension']);
        $lockedHead = $lockedRecipients->firstWhere('recipient_id', $recipient->recipient_id);
        abort_if(!$lockedHead, 404, 'Voter not found.');
        $this->ensureRecipientAccess($request, $lockedHead);

        $existingHouseholdId = DB::table('bow_tbl_household_members')
            ->where('recipient_id', $recipient->recipient_id)
            ->lockForUpdate()
            ->value('household_id');
        $household = $existingHouseholdId
            ? DB::table('bow_tbl_households')->where('household_id', $existingHouseholdId)->lockForUpdate()->first()
            : null;

        if ($existingHouseholdId && !$household) {
            DB::table('bow_tbl_household_members')->where('recipient_id', $recipient->recipient_id)->delete();
            $existingHouseholdId = null;
        }

        $headRecipientId = $household
            ? (int) $household->household_head_recipient_id
            : (int) $recipient->recipient_id;

        if ($headRecipientId !== (int) $recipient->recipient_id) {
            throw new HttpException(403, "Manage this household from the household head's voter record.");
        }

        if (!$membersByRecipientId->has($headRecipientId)) {
            $membersByRecipientId->put($headRecipientId, ['recipient_id' => $headRecipientId]);
        }
        if ($headRecipientId !== $newHeadId) {
            $memberCount = DB::table('bow_tbl_household_members')->where('household_id', $existingHouseholdId)->count();
            $accessibleCount = BowScope::applyBarangayFilter(
                DB::table('bow_tbl_household_members as members')
                    ->join('bow_tbl_recipients as voters', 'voters.recipient_id', '=', 'members.recipient_id')
                    ->where('members.household_id', $existingHouseholdId),
                $request->user(), 'voters.barangay'
            )->count();
            if (!$existingHouseholdId || !$membersByRecipientId->has($newHeadId) || $memberCount !== $accessibleCount) {
                throw ValidationException::withMessages([
                    'head_recipient_id' => ['Choose a member as the new head. Changing the head requires access to the entire household.'],
                ]);
            }
        }

        $recipientIds = $membersByRecipientId->keys()->map(fn ($memberId) => (int) $memberId)->values()->all();
        if ($lockedRecipients->count() !== count($recipientIds)) {
            throw ValidationException::withMessages([
                'members' => ['One or more selected voter records no longer exist.'],
            ]);
        }

        $lockedRecipients->each(fn (BowRecipient $selectedRecipient) => $this->ensureRecipientAccess($request, $selectedRecipient));

        $assignedElsewhere = DB::table('bow_tbl_household_members')
            ->whereIn('recipient_id', $recipientIds)
            ->when($existingHouseholdId, fn ($query) => $query->where('household_id', '<>', $existingHouseholdId))
            ->exists();

        if ($assignedElsewhere) {
            throw ValidationException::withMessages([
                'members' => ['A selected voter already belongs to another household. Remove or transfer that voter first.'],
            ]);
        }

        $now = now();
        $householdId = $existingHouseholdId ?: DB::table('bow_tbl_households')->insertGetId([
            'household_head_recipient_id' => $headRecipientId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($existingHouseholdId) {
            $removedIds = BowScope::applyBarangayFilter(
                DB::table('bow_tbl_household_members as members')
                    ->join('bow_tbl_recipients as voters', 'voters.recipient_id', '=', 'members.recipient_id')
                    ->where('members.household_id', $householdId)
                    ->whereIntegerNotInRaw('members.recipient_id', $recipientIds),
                $request->user(), 'voters.barangay'
            )->pluck('members.recipient_id')->all();
            BowRecipient::retireLegacyLocations($removedIds);
            DB::table('bow_tbl_household_members')->where('household_id', $householdId)
                ->whereIntegerInRaw('recipient_id', $removedIds)->delete();
            DB::table('bow_tbl_households')->where('household_id', $householdId)->update([
                'household_head_recipient_id' => $newHeadId,
                'updated_at' => $now,
            ]);
        }

        $rows = $membersByRecipientId->map(fn (array $member, int $memberRecipientId) => [
            'household_id' => $householdId,
            'recipient_id' => $memberRecipientId,
            'relationship_to_head' => $memberRecipientId === $newHeadId
                ? 'Household head'
                : $this->relationshipLabel($member['relationship_to_head'] ?? null),
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all();
        DB::table('bow_tbl_household_members')->upsert($rows, ['recipient_id'], ['relationship_to_head', 'updated_at']);
        if (!$existingHouseholdId) {
            HouseholdWork::record($householdId, $request->user(), $lockedHead, HouseholdWork::CREATED);
        }

        return (int) $householdId;
    }

    private function householdForRecipient(Request $request, int $recipientId): ?array
    {
        $householdId = DB::table('bow_tbl_household_members')
            ->where('recipient_id', $recipientId)
            ->value('household_id');

        return $householdId ? $this->householdById($request, (int) $householdId) : null;
    }

    private function householdById(Request $request, int $householdId, bool $details = false): ?array
    {
        $household = DB::table('bow_tbl_households')
            ->join('bow_tbl_recipients as head', 'head.recipient_id', '=', 'bow_tbl_households.household_head_recipient_id')
            ->where('bow_tbl_households.household_id', $householdId)
            ->first(['bow_tbl_households.*', 'head.barangay as head_barangay']);

        if (!$household) {
            return null;
        }

        $canViewLocation = BowScope::canAccessBarangay($request->user(), (int) $household->head_barangay);
        abort_if($details && !$canViewLocation, 403, 'You are not allowed to access this household.');
        $location = $canViewLocation ? ResidenceCoordinates::fromRecord($household) : null;
        $user = $request->user();
        $canEditLocation = $canViewLocation && ($user->isAdministrator()
            || $user->hasPermissionCode('bow.manage_geo') || $user->hasPermissionCode('bow.edit_geo'));

        $relationships = DB::table('bow_tbl_household_members')
            ->where('household_id', $householdId)
            ->pluck('relationship_to_head', 'recipient_id');
        $recipients = BowScope::applyBarangayFilter(BowRecipient::query(), $user, 'barangay')
            ->whereIn('recipient_id', $relationships->keys()->all())
            ->get()
            ->keyBy('recipient_id');
        $headRecipientId = (int) $household->household_head_recipient_id;
        $members = $recipients->map(function (BowRecipient $recipient) use ($relationships, $headRecipientId, $details, $canEditLocation, $location) {
            $recipientId = (int) $recipient->recipient_id;

            $member = [
                'recipient_id' => $recipientId,
                'voters_id_number' => $recipient->voters_id_number,
                'first_name' => $recipient->first_name,
                'middle_name' => $recipient->middle_name,
                'last_name' => $recipient->last_name,
                'extension' => $recipient->extension,
                'relationship_to_head' => $recipientId === $headRecipientId
                    ? 'Household head'
                    : (string) ($relationships[$recipientId] ?? 'Other'),
                'is_head' => $recipientId === $headRecipientId,
                'is_deceased' => (bool) $recipient->is_deceased,
            ];
            if ($details && $canEditLocation && $location === null && $recipient->legacy_location_retired_at === null) {
                $member['legacy_location'] = ResidenceCoordinates::fromRecord($recipient);
            }

            return $member;
        })->values()->all();

        usort($members, function (array $left, array $right): int {
            if ($left['is_head'] !== $right['is_head']) {
                return $left['is_head'] ? -1 : 1;
            }

            return strcasecmp(
                trim(sprintf('%s %s', $left['last_name'], $left['first_name'])),
                trim(sprintf('%s %s', $right['last_name'], $right['first_name']))
            );
        });

        return [
            'household_id' => (int) $household->household_id,
            'household_head_recipient_id' => $headRecipientId,
            'members' => $members,
            'location' => $location,
            'can_view_location' => $canViewLocation,
            'can_edit_location' => $canEditLocation,
        ];
    }

    private function findAccessibleRecipient(Request $request, int $recipientId): BowRecipient
    {
        $recipient = BowRecipient::query()->findOrFail($recipientId);
        $this->ensureRecipientAccess($request, $recipient);

        return $recipient;
    }

    private function ensureRecipientAccess(Request $request, BowRecipient $recipient): void
    {
        $allowedBarangayIds = BowScope::allowedBarangayIds($request->user());
        if ($allowedBarangayIds === null) {
            return;
        }

        if (!in_array((int) $recipient->barangay, $allowedBarangayIds, true)) {
            throw new HttpException(403, 'You are not allowed to access this voter.');
        }
    }

    private function relationshipLabel(?string $relationship): string
    {
        $normalized = trim((string) $relationship);

        return $normalized !== '' ? $normalized : 'Other household member';
    }
}
