<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Support\HouseholdDirectory;
use App\Support\HouseholdWork;
use App\Support\ResidenceCoordinates;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HouseholdWorkReportController extends Controller
{
    private const MANILA = 'Asia/Manila';
    private const STAFF_ROLES = ['staff', 'voter_editor', 'municipal_staff'];
    private const AUDIT_TABLE = 'bow_tbl_account_logs';

    public function households(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $query = HouseholdDirectory::query(null)
            ->leftJoin('bow_tbl_barangays as barangays', 'barangays.barangay_id', '=', 'heads.barangay')
            ->leftJoin('bow_tbl_puroks as puroks', 'puroks.purok_id', '=', 'heads.purok');
        if (isset($filters['search'])) {
            $keyword = $filters['search'];
            $query->where(function (Builder $search) use ($keyword) {
                foreach (preg_split('/\s+/', trim($keyword), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    $search->where(function (Builder $part) use ($word) {
                        $part->where('heads.first_name', 'like', "%$word%")
                            ->orWhere('heads.last_name', 'like', "%$word%")
                            ->orWhere('barangays.barangay_name', 'like', "%$word%")
                            ->orWhere('puroks.purok_name', 'like', "%$word%");
                        if (ctype_digit($word)) {
                            $part->orWhere('households.household_id', (int) $word);
                        }
                    });
                }
            });
        }
        if (isset($filters['date_from']) || isset($filters['date_to'])) {
            $workInRange = $this->dateRange(DB::table(HouseholdWork::TABLE), 'occurred_at', $filters);
            $query->where(fn (Builder $match) => $this->dateRange($match, 'households.created_at', $filters, self::MANILA)
                ->orWhereIn('households.household_id', $workInRange->select('household_id')));
        }
        $page = $query->orderByDesc('households.household_id')->paginate($filters['per_page'] ?? 20, [
            'households.household_id', 'households.created_at', 'households.latitude', 'households.longitude',
            'heads.first_name', 'heads.middle_name', 'heads.last_name', 'heads.extension',
            'barangays.barangay_name', 'puroks.purok_name',
        ]);
        $rows = $page->getCollection();
        $eventIds = DB::table(HouseholdWork::TABLE)->whereIntegerInRaw('household_id', $rows->pluck('household_id')->all())
            ->selectRaw('MAX(id)')->groupBy('household_id', 'action');
        $work = DB::table(HouseholdWork::TABLE)->whereIn('id', $eventIds)->get()->groupBy('household_id')
            ->map(fn (Collection $events) => $events->keyBy('action'));
        $olderSaves = $this->earlierLocationSaves($rows->filter(fn (object $row) =>
            ResidenceCoordinates::fromRecord($row) !== null && !$work->get($row->household_id)?->has(HouseholdWork::TAGGED)
        )->keyBy('household_id'));

        return $this->report($page, $rows->map(function (object $row) use ($work, $olderSaves) {
            $events = $work->get($row->household_id);

            return [
                'household_id' => (int) $row->household_id,
                'head_name' => trim(implode(' ', array_filter([$row->first_name, $row->middle_name, $row->last_name, $row->extension]))),
                'barangay_name' => $row->barangay_name,
                'purok_name' => $row->purok_name,
                'created_at' => $row->created_at ? Carbon::parse($row->created_at, self::MANILA)->toIso8601String() : null,
                'has_location' => ResidenceCoordinates::fromRecord($row) !== null,
                'created' => $this->attribution($events?->get(HouseholdWork::CREATED)),
                'tagged' => $this->attribution($events?->get(HouseholdWork::TAGGED)),
                'corrected' => $this->attribution($events?->get(HouseholdWork::CORRECTED)),
                'earlier_location_save' => $olderSaves->get($row->household_id),
            ];
        }));
    }

    public function staff(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $roster = DB::table('users')->whereIn('role', self::STAFF_ROLES)->select('id as user_id')
            ->union(DB::table(HouseholdWork::TABLE)->select('user_id'));
        $latest = DB::table(HouseholdWork::TABLE)->selectRaw('user_id, MAX(id) as event_id')->groupBy('user_id');
        $totals = $this->dateRange(DB::table(HouseholdWork::TABLE), 'occurred_at', $filters)
            ->select('user_id')->groupBy('user_id')
            ->selectRaw('SUM(CASE WHEN action = ? THEN 1 ELSE 0 END) as households_created', [HouseholdWork::CREATED])
            ->selectRaw('SUM(CASE WHEN action = ? THEN 1 ELSE 0 END) as locations_tagged', [HouseholdWork::TAGGED])
            ->selectRaw('SUM(CASE WHEN action = ? THEN 1 ELSE 0 END) as pin_corrections', [HouseholdWork::CORRECTED]);
        $query = DB::query()->fromSub($roster, 'people')
            ->leftJoin('users as accounts', 'accounts.id', '=', 'people.user_id')
            ->leftJoinSub($latest, 'latest', 'latest.user_id', '=', 'people.user_id')
            ->leftJoin(HouseholdWork::TABLE . ' as work', 'work.id', '=', 'latest.event_id')
            ->leftJoinSub($totals, 'totals', 'totals.user_id', '=', 'people.user_id');
        if (isset($filters['search'])) {
            $keyword = $filters['search'];
            $query->where(fn (Builder $match) => $match->where('accounts.name', 'like', "%$keyword%")
                ->orWhere('accounts.username', 'like', "%$keyword%")
                ->orWhere('work.actor_name', 'like', "%$keyword%"));
        }
        $page = $query->orderByRaw("COALESCE(NULLIF(accounts.name, ''), NULLIF(accounts.username, ''), work.actor_name)")
            ->orderBy('people.user_id')->paginate($filters['per_page'] ?? 20, [
                'people.user_id', 'accounts.name', 'accounts.username', 'accounts.role', 'accounts.is_active',
                'work.actor_name', 'work.actor_role', 'totals.households_created', 'totals.locations_tagged', 'totals.pin_corrections',
            ]);

        return $this->report($page, $page->getCollection()->map(fn (object $row) => [
            'user_id' => (int) $row->user_id,
            'name' => $row->name ?: ($row->username ?: ($row->actor_name ?: 'Account #' . $row->user_id)),
            'role' => $row->role ?? $row->actor_role,
            'account_status' => $row->role === null ? 'Former account' : ((bool) $row->is_active ? 'Active' : 'Inactive'),
            'households_created' => (int) $row->households_created,
            'locations_tagged' => (int) $row->locations_tagged,
            'pin_corrections' => (int) $row->pin_corrections,
        ]));
    }

    public function staffHistory(Request $request, int $id): JsonResponse
    {
        $filters = $this->filters($request);
        $query = DB::table(HouseholdWork::TABLE . ' as work')->where('work.user_id', $id)
            ->leftJoin('bow_tbl_barangays as barangays', 'barangays.barangay_id', '=', 'work.barangay_id')
            ->leftJoin('bow_tbl_households as households', 'households.household_id', '=', 'work.household_id');
        $page = $this->dateRange($query, 'work.occurred_at', $filters)->orderByDesc('work.occurred_at')
            ->orderByDesc('work.id')->paginate($filters['per_page'] ?? 20, [
                'work.id', 'work.household_id', 'work.household_head_name', 'work.action', 'work.occurred_at',
                'barangays.barangay_name', 'households.household_id as current_household_id',
            ]);

        return $this->report($page, $page->getCollection()->map(fn (object $row) => [
            'id' => (int) $row->id,
            'household_id' => (int) $row->household_id,
            'head_name' => $row->household_head_name,
            'barangay_name' => $row->barangay_name,
            'action' => $row->action,
            'occurred_at' => Carbon::parse($row->occurred_at, 'UTC')->toIso8601String(),
            'current_household' => $row->current_household_id !== null,
        ]));
    }

    private function filters(Request $request): array
    {
        $endRules = ['nullable', 'date_format:Y-m-d'];
        if ($request->filled('date_from')) {
            $endRules[] = 'after_or_equal:date_from';
        }

        return $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => $endRules,
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
    }

    private function dateRange(Builder $query, string $column, array $filters, string $timezone = 'UTC'): Builder
    {
        if (isset($filters['date_from'])) {
            $from = Carbon::parse($filters['date_from'], self::MANILA)->startOfDay()->setTimezone($timezone);
            $query->where($column, '>=', $from);
        }
        if (isset($filters['date_to'])) {
            $until = Carbon::parse($filters['date_to'], self::MANILA)->addDay()->startOfDay()->setTimezone($timezone);
            $query->where($column, '<', $until);
        }

        return $query;
    }

    private function attribution(?object $event): ?array
    {
        return $event ? [
            'name' => $event->actor_name,
            'occurred_at' => Carbon::parse($event->occurred_at, 'UTC')->toIso8601String(),
        ] : null;
    }

    private function earlierLocationSaves(Collection $households): Collection
    {
        $columns = ['entity_id', 'user_id', 'username', 'request_path', 'created_at'];
        if ($households->isEmpty() || !Schema::hasColumns(self::AUDIT_TABLE, array_merge($columns, [
            'action_status', 'event_code', 'request_method',
        ]))) {
            return collect();
        }
        if (Schema::hasColumn(self::AUDIT_TABLE, 'extra_data')) {
            $columns[] = 'extra_data';
        }
        $cutoffs = DB::table(HouseholdWork::TABLE)->whereIntegerInRaw('household_id', $households->keys()->all())
            ->where('action', HouseholdWork::CORRECTED)->groupBy('household_id')
            ->selectRaw('household_id, MIN(occurred_at) as first_correction')->pluck('first_correction', 'household_id')
            ->map(fn (string $time) => Carbon::parse($time, 'UTC')->setTimezone(self::MANILA)->toDateTimeString());
        $results = collect();
        $logs = DB::table(self::AUDIT_TABLE)->select($columns)
            ->whereIn('entity_id', $households->keys()->map(fn ($id) => (string) $id)->all())
            ->whereNotNull('user_id')->where('action_status', 'SUCCESS')
            ->where('event_code', 'UPDATE_HOUSEHOLDS')->where('request_method', 'PATCH')->whereNotNull('created_at')
            ->orderByDesc('created_at')->cursor();

        foreach ($logs as $log) {
            $household = $households->get($log->entity_id);
            $existing = $results->get($log->entity_id);
            $cutoff = $cutoffs->get($log->entity_id);
            if (!$household || ($household->created_at && $log->created_at < $household->created_at)
                || ($cutoff && $log->created_at >= $cutoff)
                || ($existing && $log->created_at < $existing['created_at'])) {
                continue;
            }
            $metadata = json_decode($log->extra_data ?? '', true);
            $path = $metadata['api_path'] ?? $log->request_path;
            if (!preg_match('#^/?(?:api/)?bow/households/' . (int) $log->entity_id . '/location/?$#', (string) $path)) {
                continue;
            }
            if ($existing) {
                if ($existing['user_id'] !== (int) $log->user_id) {
                    $results->put($log->entity_id, $existing + ['ambiguous' => true]);
                }
                continue;
            }
            $results->put($log->entity_id, [
                'user_id' => (int) $log->user_id,
                'name' => $log->username ?: 'Account #' . $log->user_id,
                'created_at' => $log->created_at,
            ]);
        }

        return $results->reject(fn (array $save) => isset($save['ambiguous']))->map(fn (array $save) => [
            'name' => $save['name'],
            'occurred_at' => Carbon::parse($save['created_at'], self::MANILA)->toIso8601String(),
        ]);
    }

    private function report(LengthAwarePaginator $page, Collection $rows): JsonResponse
    {
        return response()->json([
            'data' => $rows->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
