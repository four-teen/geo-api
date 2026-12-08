<?php

namespace App\Http\Controllers\Api\Bow;

use App\Http\Controllers\Controller;
use App\Models\BowAssistance;
use App\Support\BowScope;
use App\Support\HouseholdDirectory;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HouseholdAssistanceController extends Controller
{
    public function index(Request $request, int $id): JsonResponse
    {
        $scope = BowScope::allowedBarangayIds($request->user());
        abort_unless($this->household($scope, $id)->exists(), 404, 'Household unavailable.');

        $page = DB::table('bow_tbl_household_assistance_visits')
            ->where('household_id', $id)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->cursorPaginate(15);

        return response()->json([
            'data' => $this->serializeVisits($page->getCollection(), $scope),
            'next_cursor' => $page->nextCursor()?->encode(),
            'can_record' => $request->user()->hasPermissionCode('bow.manage_geo')
                || $request->user()->hasPermissionCode('bow.edit_geo'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $scope = BowScope::allowedBarangayIds($request->user());
        $user = $request->user();
        $validated = $request->validate([
            'request_id' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*' => ['array:assistance_id,recipient_id,quantity,amount'],
            'items.*.assistance_id' => ['required', 'integer', 'min:1'],
            'items.*.recipient_id' => ['nullable', 'integer', 'min:1'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'items.*.amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);
        $items = collect(array_values($validated['items']))->map(fn (array $item) => [
            'assistance_id' => (int) $item['assistance_id'],
            'recipient_id' => isset($item['recipient_id']) ? (int) $item['recipient_id'] : null,
            'quantity' => isset($item['quantity']) ? (int) $item['quantity'] : null,
            'amount' => isset($item['amount']) ? number_format((float) $item['amount'], 2, '.', '') : null,
        ]);
        $hash = hash('sha256', $items->toJson(JSON_THROW_ON_ERROR));

        [$visit, $status] = DB::transaction(function () use ($scope, $id, $user, $validated, $items, $hash) {
            abort_unless($this->household($scope, $id)->lockForUpdate()->first(['households.household_id']), 404, 'Household unavailable.');
            $visits = DB::table('bow_tbl_household_assistance_visits');
            $existing = (clone $visits)->where('household_id', $id)->where('request_id', $validated['request_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->recorded_by === (int) $user->getKey() && hash_equals($existing->request_hash, $hash),
                    409, 'This save was already submitted with different details.');

                return [$existing, 200];
            }

            $rows = $this->resolveItems($items, $id, $scope);
            $visitId = $visits->insertGetId([
                'household_id' => $id,
                'recorded_by' => $user->getKey(),
                'recorded_by_name' => $user->name ?: ($user->username ?: 'Staff #' . $user->getKey()),
                'recorded_at' => now('UTC'),
                'request_id' => $validated['request_id'],
                'request_hash' => $hash,
            ]);
            DB::table('bow_tbl_household_assistance_items')->insert($rows->map(fn (array $row) => $row + ['visit_id' => $visitId])->all());

            return [$visits->find($visitId), 201];
        }, 3);

        return response()->json(['data' => $this->serializeVisits(collect([$visit]), $scope)->first()], $status)
            ->header('Cache-Control', 'private, no-store');
    }

    private function household(?array $scope, int $id): Builder
    {
        return HouseholdDirectory::query($scope)->where('households.household_id', $id);
    }

    private function resolveItems(Collection $items, int $householdId, ?array $scope): Collection
    {
        $types = BowAssistance::query()->where('status', 'ACTIVE')
            ->whereIntegerInRaw('assistance_id', $items->pluck('assistance_id')->unique()->all())
            ->sharedLock()->pluck('assistance_name', 'assistance_id');
        $recipientIds = $items->pluck('recipient_id')->filter()->unique()->all();
        $members = collect();
        if ($recipientIds !== []) {
            $query = DB::table('bow_tbl_household_members as members')
                ->join('bow_tbl_recipients as voters', 'voters.recipient_id', '=', 'members.recipient_id')
                ->where('members.household_id', $householdId)->whereIntegerInRaw('members.recipient_id', $recipientIds);
            if ($scope !== null) {
                $query->whereIntegerInRaw('voters.barangay', $scope);
            }
            $members = $query->sharedLock()->get(['voters.recipient_id', 'voters.barangay',
                'voters.first_name', 'voters.middle_name', 'voters.last_name', 'voters.extension'])->keyBy('recipient_id');
        }

        $seen = [];
        return $items->map(function (array $item, int $index) use ($types, $members, &$seen) {
            $type = $types->get($item['assistance_id']);
            $member = $item['recipient_id'] === null ? null : $members->get($item['recipient_id']);
            if ($type === null) {
                throw ValidationException::withMessages(["items.$index.assistance_id" => 'Select an active assistance type.']);
            }
            if ($item['recipient_id'] !== null && $member === null) {
                throw ValidationException::withMessages(["items.$index.recipient_id" => 'Select a household member you can access.']);
            }
            $key = $item['assistance_id'] . ':' . $item['recipient_id'];
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["items.$index.assistance_id" => 'This assistance type and recipient are already listed in this visit.']);
            }
            $seen[$key] = true;

            return $item + [
                'assistance_name' => $type,
                'recipient_name' => $member ? trim(implode(' ', array_filter([
                    $member->first_name, $member->middle_name, $member->last_name, $member->extension,
                ]))) : null,
                'recipient_barangay_id' => (int) ($member->barangay ?? 0) ?: null,
            ];
        });
    }

    private function serializeVisits(Collection $visits, ?array $scope): Collection
    {
        $items = DB::table('bow_tbl_household_assistance_items')
            ->whereIntegerInRaw('visit_id', $visits->pluck('id')->all())
            ->orderBy('id')->get()->groupBy('visit_id');

        return $visits->map(fn ($visit) => [
            'id' => (int) $visit->id,
            'recorded_at' => Carbon::parse($visit->recorded_at, 'UTC')->toIso8601String(),
            'recorded_by_name' => $visit->recorded_by_name,
            'items' => $items->get($visit->id, collect())->map(fn ($item) => [
                'id' => (int) $item->id,
                'assistance_name' => $item->assistance_name,
                'recipient' => $item->recipient_id === null
                    ? 'Household'
                    : ($scope === null || in_array((int) $item->recipient_barangay_id, $scope, true)
                        ? ($item->recipient_name ?: 'Household member')
                        : 'Restricted household member'),
                'quantity' => $item->quantity === null ? null : (int) $item->quantity,
                'amount' => $item->amount === null ? null : number_format((float) $item->amount, 2, '.', ''),
            ])->values(),
        ])->values();
    }
}
