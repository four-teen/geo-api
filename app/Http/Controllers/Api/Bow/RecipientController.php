<?php

namespace App\Http\Controllers\Api\Bow;

use App\Http\Controllers\Controller;
use App\Models\BowBarangay;
use App\Models\BowPurok;
use App\Models\BowRecipient;
use App\Services\Bow\VoterDuplicateCheck;
use App\Support\BowScope;
use App\Support\HouseholdWork;
use App\Support\LoadProgress;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class RecipientController extends Controller
{
    private const NO_REGISTRATION_VALUE = '__NONE__';

    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'search_by' => ['nullable', Rule::in(['identity'])],
            'status' => ['nullable', 'string', 'max:50'],
            'barangay' => ['nullable', 'string', 'max:200'],
            'purok' => ['nullable', 'string', 'max:200'],
            'barangay_id' => ['nullable', 'integer', 'min:0'],
            'purok_id' => ['nullable', 'integer', 'min:0'],
            'precinct_no' => ['nullable', 'string', 'max:100'],
            'sort_by' => ['nullable', Rule::in(['updated_at', 'barangay', 'purok', 'precinct_no'])],
            'sort_dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'view' => ['nullable', Rule::in(['registry'])],
            'include_barangays' => ['nullable', 'boolean'],
        ]);

        if (($validated['view'] ?? null) === 'registry' && $request->boolean('stream')) {
            $steps = ['Counting matching voters…', 'Reading this page of voters…'];
            if (!empty($validated['include_barangays'])) {
                $steps[] = 'Reading barangay options…';
            }

            return LoadProgress::stream(
                $steps,
                'Receiving voter records…',
                fn (Closure $advance) => $this->listRecipients($request, $validated, $advance)
            );
        }

        return response()->json($this->listRecipients($request, $validated))->header('Cache-Control', 'private, no-store');
    }

    private function listRecipients(Request $request, array $validated, ?Closure $advance = null): array
    {
        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 20);
        $registry = ($validated['view'] ?? null) === 'registry';

        $barangayFilter = array_key_exists('barangay_id', $validated)
            ? $validated['barangay_id']
            : ($validated['barangay'] ?? null);

        $purokFilter = array_key_exists('purok_id', $validated)
            ? $validated['purok_id']
            : ($validated['purok'] ?? null);

        $allowedBarangayIds = BowScope::allowedBarangayIds($request->user());
        $scopedRecipients = BowRecipient::query();
        if ($allowedBarangayIds !== null) {
            $scopedRecipients->whereIntegerInRaw('bow_tbl_recipients.barangay', $allowedBarangayIds);
        }
        $totalCount = (clone $scopedRecipients)->count();

        $scopedQuery = $this->recipientListQuery($scopedRecipients);
        $query = clone $scopedQuery;

        if (!empty($validated['status'])) {
            $query->where('bow_tbl_recipients.status', (string) $validated['status']);
        }

        $this->applyBarangaySelectionFilter($query, $barangayFilter);
        $this->applyPurokSelectionFilter($query, $purokFilter);

        if (!empty($validated['precinct_no'])) {
            $query->where('bow_tbl_recipients.precinct_no', (string) $validated['precinct_no']);
        }

        $keyword = trim((string) ($validated['search'] ?? ''));
        $identityOnly = ($validated['search_by'] ?? null) === 'identity';
        $hasSearch = $identityOnly ? $keyword !== '' : !empty($validated['search']);
        if ($identityOnly && $hasSearch) {
            $this->applyIdentitySearch($query, $keyword);
        } elseif ($hasSearch) {
            $query->where(function (Builder $inner) use ($keyword) {
                $inner->where('bow_tbl_recipients.first_name', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.middle_name', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.last_name', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.voters_id_number', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.precinct_no', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.religion', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.barangay', 'like', "%{$keyword}%")
                    ->orWhere('bow_tbl_recipients.purok', 'like', "%{$keyword}%")
                    ->orWhere('recipient_barangay_lookup.barangay_name', 'like', "%{$keyword}%")
                    ->orWhere('recipient_purok_lookup.purok_name', 'like', "%{$keyword}%")
                    ->orWhere('recipient_tribe_lookup.tribe_name', 'like', "%{$keyword}%");

                if (Str::contains(Str::lower($keyword), ['un assigned', 'unassigned'])) {
                    $inner->orWhere(function (Builder $unassigned) {
                        $this->applyUnassignedLocationFilter($unassigned, 'bow_tbl_recipients.barangay', 'recipient_barangay_lookup.barangay_id');
                    });
                }
            });
        }

        $hasFilters = !empty($validated['status']) || !empty($validated['precinct_no']) || $hasSearch
            || !$this->isIgnoredFilterValue($barangayFilter) || !$this->isIgnoredFilterValue($purokFilter);
        $filteredCount = $hasFilters ? (clone $query)->count() : $totalCount;
        $advance?->__invoke();

        $sortBy = (string) ($validated['sort_by'] ?? 'updated_at');
        $sortDir = (string) ($validated['sort_dir'] ?? 'desc');

        $this->applySort($query, $sortBy, $sortDir);

        $rows = $filteredCount > 0 ? $query->forPage($page, $perPage)->get() : collect();
        $paginator = new LengthAwarePaginator($rows, $filteredCount, $perPage, $page);
        $data = collect($paginator->items())
            ->map(function (BowRecipient $recipient) use ($registry) {
                $data = $this->serializeRecipient($recipient);

                return $registry
                    ? Arr::except($data, ['import_id', 'source_record_no', 'source_full_name', 'source_address', 'row_fingerprint'])
                    : $data;
            })
            ->values();

        $result = [
            'success' => true,
            'data' => $data,
            'counts' => [
                'filtered' => $filteredCount,
                'total' => $totalCount,
                'display' => "{$filteredCount}/{$totalCount}",
            ],
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'has_more_pages' => $paginator->hasMorePages(),
            ],
        ];

        if (!$registry) {
            $result['filters'] = $this->recipientFilterOptions($scopedQuery);
        }

        if (!empty($validated['include_barangays'])) {
            $advance?->__invoke();
            $barangays = BowBarangay::query();
            if ($allowedBarangayIds !== null) {
                $barangays->whereIntegerInRaw('barangay_id', $allowedBarangayIds);
            }
            $result['barangays'] = $barangays->orderBy('barangay_name')->get(['barangay_id', 'barangay_name']);
        }

        return $result;
    }

    private function recipientFilterOptions(Builder $scopedQuery): array
    {
        $hasUnassignedBarangay = (clone $scopedQuery)
            ->where(function (Builder $inner) {
                $this->applyUnassignedLocationFilter($inner, 'bow_tbl_recipients.barangay', 'recipient_barangay_lookup.barangay_id');
            })
            ->exists();

        $barangayOptions = (clone $scopedQuery)
            ->whereNotNull('recipient_barangay_lookup.barangay_id')
            ->select('recipient_barangay_lookup.barangay_name as linked_barangay_name')
            ->distinct()
            ->orderBy('recipient_barangay_lookup.barangay_name')
            ->pluck('linked_barangay_name')
            ->map(fn ($value) => (string) $value)
            ->values()
            ->all();

        if ($hasUnassignedBarangay) {
            array_unshift($barangayOptions, 'Un Assigned');
        }

        $hasUnassignedPurok = (clone $scopedQuery)
            ->where(function (Builder $inner) {
                $this->applyUnassignedLocationFilter($inner, 'bow_tbl_recipients.purok', 'recipient_purok_lookup.purok_id');
            })
            ->exists();

        $purokOptions = (clone $scopedQuery)
            ->whereNotNull('recipient_purok_lookup.purok_id')
            ->select('recipient_purok_lookup.purok_name as linked_purok_name')
            ->distinct()
            ->orderBy('recipient_purok_lookup.purok_name')
            ->pluck('linked_purok_name')
            ->map(fn ($value) => (string) $value)
            ->values()
            ->all();

        if ($hasUnassignedPurok) {
            array_unshift($purokOptions, 'Un Assigned');
        }

        return [
            'barangay' => array_merge(['None'], $barangayOptions),
            'purok' => array_merge(['None'], $purokOptions),
        ];
    }

    public function store(Request $request, VoterDuplicateCheck $duplicates)
    {
        $validated = $request->validate([
            'precinct_no' => ['required', 'string', 'max:100'],
            'voters_id_number' => ['required', 'string', 'max:120'],
            'first_name' => ['required', 'string', 'max:150'],
            'middle_name' => ['required', 'string', 'max:150'],
            'last_name' => ['required', 'string', 'max:150'],
            'extension' => ['required', 'string', 'max:50'],
            'birthdate' => ['required', 'date'],
            'occupation' => ['required', 'string', 'max:200'],
            'barangay_id' => ['required', 'integer', 'min:1'],
            'purok_id' => ['required', 'integer', 'min:0'],
            'marital_status' => ['required', 'string', 'max:50'],
            'phone_number' => ['required', 'string', 'max:50'],
            'religion' => ['required', 'string', 'max:100'],
            'tribe_id' => ['required', 'integer', 'min:0',
                Rule::when($request->integer('tribe_id') > 0, [Rule::exists('bow_tbl_tribes', 'tribe_id')])],
            'sex' => ['required', 'string', 'max:20'],
            'profile_picture' => ['required', 'image', 'max:3072'],
            'house_picture' => ['required', 'image', 'max:3072'],
            'household_action' => ['required', Rule::in(['join', 'create'])],
            'household_id' => ['required_if:household_action,join', 'nullable', 'integer', 'min:1',
                Rule::when($request->input('household_action') === 'join', [Rule::exists('bow_tbl_households', 'household_id')])],
            'relationship_to_head' => ['required_if:household_action,join', 'nullable', 'string', 'max:80'],
            'status' => ['required', 'string', 'max:50'],
            'duplicate_review_token' => ['nullable', 'string', 'max:512'],
        ]);

        $location = $this->resolveRecipientLocationSelection($request, $validated);
        $optionalValue = static fn (string $field): ?string =>
            $validated[$field] === self::NO_REGISTRATION_VALUE ? null : $validated[$field];

        $payload = [
            'precinct_no' => $validated['precinct_no'],
            'voters_id_number' => $validated['voters_id_number'],
            'first_name' => $validated['first_name'],
            'middle_name' => $optionalValue('middle_name'),
            'last_name' => $validated['last_name'],
            'extension' => $optionalValue('extension'),
            'birthdate' => date('Y-m-d', strtotime($validated['birthdate'])),
            'occupation' => $validated['occupation'],
            'barangay' => $location['barangay_id'],
            'purok' => $location['purok_id'],
            'marital_status' => $validated['marital_status'],
            'phone_number' => $optionalValue('phone_number'),
            'religion' => $optionalValue('religion'),
            'tribe_id' => $this->normalizeLocationId($validated['tribe_id']),
            'sex' => $validated['sex'],
            'status' => $this->normalizeVoterStatus($validated['status']),
            'profile_picture' => null,
            'house_picture' => null,
        ];

        try {
            $recipient = $duplicates->duringCreation(function () use ($duplicates, $request, &$payload, $validated) {
                $duplicates->ensureCanCreate($payload, $request->user(), $validated['duplicate_review_token'] ?? null);
                if ($request->hasFile('profile_picture')) {
                    $payload['profile_picture'] = $this->storeProfilePicture($request->file('profile_picture'));
                }
                if ($request->hasFile('house_picture')) {
                    $payload['house_picture'] = $this->storeHousePicture($request->file('house_picture'));
                }

                return DB::transaction(function () use ($request, $payload, $validated) {
                    $recipient = new BowRecipient($payload);
                    $recipient->recipient_id = $this->nextLegacyId('bow_tbl_recipients', 'recipient_id');
                    $recipient->save();
                    $this->assignHousehold($request, $recipient, $validated);

                    return $recipient;
                }, 3);
            });
        } catch (\Throwable $error) {
            $this->removeRecipientImageFile($payload['profile_picture']);
            $this->removeRecipientImageFile($payload['house_picture']);
            throw $error;
        }

        return response()->json([
            'success' => true,
            'message' => 'Voter created successfully.',
            'data' => $this->serializeRecipient($recipient->loadMissing(['barangayRecord', 'purokRecord', 'tribeRecord'])),
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $recipient = BowRecipient::query()->findOrFail($id);
        $this->ensureRecipientAccess($request, $recipient);

        $validated = $request->validate([
            'precinct_no' => ['nullable', 'string', 'max:100'],
            'voters_id_number' => ['nullable', 'string', 'max:120'],
            'first_name' => ['required', 'string', 'max:150'],
            'middle_name' => ['nullable', 'string', 'max:150'],
            'last_name' => ['required', 'string', 'max:150'],
            'extension' => ['nullable', 'string', 'max:50'],
            'birthdate' => ['nullable', 'date'],
            'occupation' => ['nullable', 'string', 'max:200'],
            'barangay_id' => ['required', 'integer', 'min:0'],
            'purok_id' => ['nullable', 'integer', 'min:0'],
            'marital_status' => ['nullable', 'string', 'max:50'],
            'phone_number' => ['nullable', 'string', 'max:50'],
            'religion' => ['nullable', 'string', 'max:100'],
            'tribe_id' => ['nullable', 'integer', 'min:1', 'exists:bow_tbl_tribes,tribe_id'],
            'sex' => ['nullable', 'string', 'max:20'],
            'profile_picture' => ['nullable', 'image', 'max:3072'],
            'remove_profile_picture' => ['nullable', 'boolean'],
            'house_picture' => ['nullable', 'image', 'max:3072'],
            'remove_house_picture' => ['nullable', 'boolean'],
            'is_deceased' => ['sometimes', 'boolean'],
            'household_action' => ['nullable', Rule::in(['join', 'create', 'detach'])],
            'household_id' => ['required_if:household_action,join', 'nullable', 'integer', 'min:1'],
            'relationship_to_head' => ['nullable', 'string', 'max:80'],
            'status' => ['nullable', 'string', 'max:50'],
        ]);

        $location = $this->resolveRecipientLocationSelection($request, $validated);

        $payload = [
            'precinct_no' => $validated['precinct_no'] ?? null,
            'voters_id_number' => $validated['voters_id_number'] ?? null,
            'first_name' => $validated['first_name'],
            'middle_name' => $validated['middle_name'] ?? null,
            'last_name' => $validated['last_name'],
            'extension' => $validated['extension'] ?? null,
            'birthdate' => $validated['birthdate'] ?? null,
            'occupation' => $validated['occupation'] ?? null,
            'barangay' => $location['barangay_id'],
            'purok' => $location['purok_id'],
            'marital_status' => $validated['marital_status'] ?? null,
            'phone_number' => $validated['phone_number'] ?? null,
            'religion' => $validated['religion'] ?? null,
            'tribe_id' => $this->normalizeLocationId($validated['tribe_id'] ?? null),
            'sex' => $validated['sex'] ?? null,
            'status' => $this->normalizeVoterStatus($validated['status'] ?? (string) $recipient->status),
        ];
        if (array_key_exists('is_deceased', $validated)) {
            $payload['is_deceased'] = (bool) $validated['is_deceased'];
        }

        $removeOldPicture = false;
        if ($request->hasFile('profile_picture')) {
            $payload['profile_picture'] = $this->storeProfilePicture($request->file('profile_picture'));
            $removeOldPicture = true;
        } elseif ((bool) ($validated['remove_profile_picture'] ?? false)) {
            $payload['profile_picture'] = null;
            $removeOldPicture = true;
        }

        $removeOldHousePicture = false;
        if ($request->hasFile('house_picture')) {
            $payload['house_picture'] = $this->storeHousePicture($request->file('house_picture'));
            $removeOldHousePicture = true;
        } elseif ((bool) ($validated['remove_house_picture'] ?? false)) {
            $payload['house_picture'] = null;
            $removeOldHousePicture = true;
        }

        $oldPicturePath = (string) ($recipient->profile_picture ?? '');
        $oldHousePicturePath = (string) ($recipient->house_picture ?? '');

        try {
            DB::transaction(function () use ($request, $id, $payload, $validated) {
                $voter = BowRecipient::query()->lockForUpdate()->findOrFail($id);
                $this->ensureRecipientAccess($request, $voter);
                $voter->update($payload);
                $this->assignHousehold($request, $voter, $validated);
            }, 3);
        } catch (\Throwable $error) {
            $this->removeRecipientImageFile($payload['profile_picture'] ?? null);
            $this->removeRecipientImageFile($payload['house_picture'] ?? null);
            throw $error;
        }

        if ($removeOldPicture && $oldPicturePath !== '') {
            $this->removeRecipientImageFile($oldPicturePath);
        }

        if ($removeOldHousePicture && $oldHousePicturePath !== '') {
            $this->removeRecipientImageFile($oldHousePicturePath);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voter updated successfully.',
            'data' => $this->serializeRecipient($recipient->fresh(['barangayRecord', 'purokRecord', 'tribeRecord'])),
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $recipient = BowRecipient::query()->findOrFail($id);
        $this->ensureRecipientAccess($request, $recipient);

        $oldPicturePath = (string) ($recipient->profile_picture ?? '');
        $oldHousePicturePath = (string) ($recipient->house_picture ?? '');

        DB::transaction(function () use ($request, $id) {
            $voter = BowRecipient::query()->lockForUpdate()->findOrFail($id);
            $this->ensureRecipientAccess($request, $voter);
            $this->detachRecipientFromHousehold($id);
            $voter->delete();
        }, 3);

        if ($oldPicturePath !== '') {
            $this->removeRecipientImageFile($oldPicturePath);
        }

        if ($oldHousePicturePath !== '') {
            $this->removeRecipientImageFile($oldHousePicturePath);
        }

        return response()->json([
            'success' => true,
            'message' => 'Voter deleted successfully.',
        ]);
    }

    private function ensureRecipientAccess(Request $request, BowRecipient $recipient): void
    {
        $allowedBarangayIds = BowScope::allowedBarangayIds($request->user());
        if ($allowedBarangayIds === null) {
            return;
        }

        $recipientBarangayId = $this->normalizeLocationId($recipient->barangay);
        if ($recipientBarangayId === null || !in_array($recipientBarangayId, $allowedBarangayIds, true)) {
            throw new HttpException(403, 'You are not allowed to access this voter.');
        }
    }

    private function serializeRecipient(BowRecipient $recipient): array
    {
        $fullName = trim(implode(' ', array_filter([
            $recipient->first_name,
            $recipient->middle_name,
            $recipient->last_name,
            $recipient->extension,
        ])));

        $attributes = $recipient->attributesToArray();
        if ($recipient->legacy_location_retired_at !== null) {
            foreach (['latitude', 'longitude', 'location_accuracy_meters', 'location_captured_at'] as $field) {
                $attributes[$field] = null;
            }
        }
        unset(
            $attributes['legacy_location_retired_at'],
            $attributes['linked_barangay_id'],
            $attributes['linked_barangay_name'],
            $attributes['linked_purok_id'],
            $attributes['linked_purok_name'],
            $attributes['linked_tribe_id'],
            $attributes['linked_tribe_name']
        );

        $barangayId = $this->normalizeLocationId(
            $recipient->getAttribute('linked_barangay_id')
                ?? $recipient->barangayRecord?->barangay_id
                ?? $recipient->barangay
        );

        $barangayName = trim((string) (
            $recipient->getAttribute('linked_barangay_name')
                ?? $recipient->barangayRecord?->barangay_name
                ?? ''
        ));

        if ($barangayId === null && $barangayName === '') {
            $legacyBarangay = trim((string) $recipient->getRawOriginal('barangay'));
            if ($legacyBarangay !== '' && $this->toIntegerOrNull($legacyBarangay) === null) {
                $barangayName = $legacyBarangay;
            }
        }

        $purokId = $this->normalizeLocationId(
            $recipient->getAttribute('linked_purok_id')
                ?? $recipient->purokRecord?->purok_id
                ?? $recipient->purok
        );

        $purokName = trim((string) (
            $recipient->getAttribute('linked_purok_name')
                ?? $recipient->purokRecord?->purok_name
                ?? ''
        ));

        if ($purokId === null && $purokName === '') {
            $legacyPurok = trim((string) $recipient->getRawOriginal('purok'));
            if ($legacyPurok !== '' && $this->toIntegerOrNull($legacyPurok) === null) {
                $purokName = $legacyPurok;
            }
        }

        $barangayLabel = $barangayId === null
            ? 'Un Assigned'
            : ($barangayName !== '' ? $barangayName : 'Unknown Barangay');

        $purokLabel = $purokId === null
            ? 'Un Assigned'
            : ($purokName !== '' ? $purokName : 'Unknown Purok');

        $tribeId = $this->normalizeLocationId(
            $recipient->getAttribute('linked_tribe_id')
                ?? $recipient->tribeRecord?->tribe_id
                ?? $recipient->tribe_id
        );

        $tribeName = trim((string) (
            $recipient->getAttribute('linked_tribe_name')
                ?? $recipient->tribeRecord?->tribe_name
                ?? ''
        ));

        return array_merge($attributes, [
            'barangay' => $barangayLabel,
            'barangay_id' => $barangayId ?? 0,
            'barangay_name' => $barangayName !== '' ? $barangayName : null,
            'purok' => $purokLabel,
            'purok_id' => $purokId ?? 0,
            'purok_name' => $purokName !== '' ? $purokName : null,
            'tribe' => $tribeName !== '' ? $tribeName : null,
            'tribe_id' => $tribeId,
            'tribe_name' => $tribeName !== '' ? $tribeName : null,
            'is_unassigned' => $barangayId === null,
            'is_deceased' => (bool) $recipient->is_deceased,
            'full_name' => $fullName,
            'profile_picture_url' => $this->resolveProfilePictureUrl($recipient->profile_picture),
            'house_picture_url' => $this->resolveProfilePictureUrl($recipient->house_picture),
        ]);
    }

    private function resolveProfilePictureUrl(?string $path): ?string
    {
        $normalized = trim((string) $path);
        if ($normalized === '') {
            return null;
        }

        if (Str::startsWith($normalized, ['http://', 'https://', 'data:'])) {
            return $normalized;
        }

        return url('/' . ltrim($normalized, '/'));
    }

    private function storeProfilePicture(UploadedFile $file): string
    {
        return $this->storeRecipientImage($file, 'uploads/recipients');
    }

    private function storeHousePicture(UploadedFile $file): string
    {
        return $this->storeRecipientImage($file, 'uploads/recipients/houses');
    }

    private function storeRecipientImage(UploadedFile $file, string $relativeDirectory): string
    {
        $relativeDirectory = trim($relativeDirectory, '/');
        $directory = public_path($relativeDirectory);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Failed to create recipient image upload directory.');
        }

        $extension = $file->guessExtension() ?: ($file->getClientOriginalExtension() ?: 'jpg');
        $fileName = Str::uuid()->toString() . '.' . strtolower($extension);
        $file->move($directory, $fileName);

        return $relativeDirectory . '/' . $fileName;
    }

    private function removeRecipientImageFile(?string $path): void
    {
        $normalized = trim((string) $path);
        if ($normalized === '') {
            return;
        }

        if (Str::startsWith($normalized, ['http://', 'https://', 'data:'])) {
            return;
        }

        $absolutePath = public_path(ltrim($normalized, '/'));
        if (is_file($absolutePath)) {
            @unlink($absolutePath);
        }
    }

    private function nextLegacyId(string $table, string $idColumn): int
    {
        $maxId = DB::table($table)
            ->selectRaw("COALESCE(MAX({$idColumn}), 0) as max_id")
            ->lockForUpdate()
            ->value('max_id');

        return ((int) $maxId) + 1;
    }

    private function assignHousehold(Request $request, BowRecipient $recipient, array $validated): void
    {
        $action = $validated['household_action'] ?? null;
        if ($action === null) {
            return;
        }

        $recipientId = (int) $recipient->recipient_id;
        $members = DB::table('bow_tbl_household_members');
        $current = (clone $members)->where('recipient_id', $recipientId)->lockForUpdate()->first();
        $target = null;
        $relationship = trim($validated['relationship_to_head'] ?? '') ?: 'Other household member';
        if ($action === 'join') {
            $target = DB::table('bow_tbl_households')->where('household_id', $validated['household_id'])->lockForUpdate()->first();
            if (!$target) {
                throw ValidationException::withMessages(['household_id' => ['The selected household no longer exists.']]);
            }
            $head = BowRecipient::query()->lockForUpdate()->findOrFail($target->household_head_recipient_id);
            $this->ensureRecipientAccess($request, $head);

            if ((int) ($current->household_id ?? 0) === (int) $target->household_id) {
                if ((int) $target->household_head_recipient_id !== $recipientId && isset($validated['relationship_to_head'])) {
                    $members->where('recipient_id', $recipientId)->update([
                        'relationship_to_head' => $relationship,
                        'updated_at' => now(),
                    ]);
                }
                return;
            }
        }

        if ($current) {
            $this->detachRecipientFromHousehold($recipientId, false);
        }
        if ($current || $action === 'detach') {
            BowRecipient::retireLegacyLocations([$recipientId]);
        }

        if ($action === 'detach') {
            return;
        }

        $now = now();
        $householdId = $target->household_id ?? DB::table('bow_tbl_households')->insertGetId([
            'household_head_recipient_id' => $recipientId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $members->insert([
            'household_id' => $householdId,
            'recipient_id' => $recipientId,
            'relationship_to_head' => $action === 'create' ? 'Household head' : $relationship,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($action === 'create') {
            HouseholdWork::record($householdId, $request->user(), $recipient, HouseholdWork::CREATED);
        }
    }

    private function detachRecipientFromHousehold(int $recipientId, bool $allowHeadReplacement = true): void
    {
        $householdId = DB::table('bow_tbl_household_members')
            ->where('recipient_id', $recipientId)
            ->lockForUpdate()
            ->value('household_id');

        if (!$householdId) {
            return;
        }

        $household = DB::table('bow_tbl_households')->where('household_id', $householdId)->lockForUpdate()->first();
        $remainingMemberId = DB::table('bow_tbl_household_members')
            ->where('household_id', $householdId)
            ->where('recipient_id', '<>', $recipientId)
            ->orderBy('household_member_id')
            ->value('recipient_id');
        $isHead = $household && (int) $household->household_head_recipient_id === $recipientId;
        if (!$allowHeadReplacement && $isHead && $remainingMemberId) {
            throw ValidationException::withMessages([
                'household_action' => ['This voter heads a household with other members. Choose a new head in Manage household before moving this voter.'],
            ]);
        }
        DB::table('bow_tbl_household_members')->where('recipient_id', $recipientId)->delete();

        if (!$remainingMemberId) {
            DB::table('bow_tbl_households')->where('household_id', $householdId)->delete();
            return;
        }

        if ($isHead) {
            DB::table('bow_tbl_households')->where('household_id', $householdId)->update([
                'household_head_recipient_id' => $remainingMemberId,
                'updated_at' => now(),
            ]);
            DB::table('bow_tbl_household_members')
                ->where('household_id', $householdId)
                ->where('recipient_id', $remainingMemberId)
                ->update(['relationship_to_head' => 'Household head', 'updated_at' => now()]);
        }
    }

    private function applyIdentitySearch(Builder $query, string $keyword): void
    {
        $nameParts = preg_split('/[\s,]+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $compactId = preg_replace('/[\s-]+/u', '', $keyword) ?? $keyword;
        $literalLike = static fn (string $value): string => '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

        $query->where(function (Builder $identity) use ($nameParts, $compactId, $literalLike) {
            $identity->whereRaw(
                "REPLACE(REPLACE(bow_tbl_recipients.voters_id_number, ' ', ''), '-', '') LIKE ? ESCAPE '!'",
                [$literalLike($compactId !== '' ? $compactId : $keyword)]
            );
            if ($nameParts !== []) {
                $identity->orWhere(function (Builder $name) use ($nameParts, $literalLike) {
                    foreach ($nameParts as $part) {
                        $pattern = $literalLike($part);
                        $name->where(function (Builder $field) use ($pattern) {
                            $field->whereRaw("bow_tbl_recipients.first_name LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("bow_tbl_recipients.middle_name LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("bow_tbl_recipients.last_name LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("bow_tbl_recipients.extension LIKE ? ESCAPE '!'", [$pattern]);
                        });
                    }
                });
            }
        });
    }

    private function recipientListQuery(Builder $recipients): Builder
    {
        return $recipients
            ->leftJoin('bow_tbl_barangays as recipient_barangay_lookup', 'recipient_barangay_lookup.barangay_id', '=', 'bow_tbl_recipients.barangay')
            ->leftJoin('bow_tbl_puroks as recipient_purok_lookup', 'recipient_purok_lookup.purok_id', '=', 'bow_tbl_recipients.purok')
            ->leftJoin('bow_tbl_tribes as recipient_tribe_lookup', 'recipient_tribe_lookup.tribe_id', '=', 'bow_tbl_recipients.tribe_id')
            ->select([
                'bow_tbl_recipients.*',
                'recipient_barangay_lookup.barangay_id as linked_barangay_id',
                'recipient_barangay_lookup.barangay_name as linked_barangay_name',
                'recipient_purok_lookup.purok_id as linked_purok_id',
                'recipient_purok_lookup.purok_name as linked_purok_name',
                'recipient_tribe_lookup.tribe_id as linked_tribe_id',
                'recipient_tribe_lookup.tribe_name as linked_tribe_name',
            ]);
    }

    private function applyBarangaySelectionFilter(Builder $query, mixed $value): void
    {
        if ($this->isIgnoredFilterValue($value)) {
            return;
        }

        $selectedId = $this->toIntegerOrNull($value);
        if ($selectedId !== null) {
            if ($selectedId <= 0) {
                $this->applyUnassignedLocationFilter($query, 'bow_tbl_recipients.barangay', 'recipient_barangay_lookup.barangay_id');
                return;
            }

            $query->where('bow_tbl_recipients.barangay', $selectedId);
            return;
        }

        $normalized = trim((string) $value);
        if ($this->isUnassignedFilterLabel($normalized)) {
            $this->applyUnassignedLocationFilter($query, 'bow_tbl_recipients.barangay', 'recipient_barangay_lookup.barangay_id');
            return;
        }

        $query->where(function (Builder $inner) use ($normalized) {
            $inner->where('recipient_barangay_lookup.barangay_name', $normalized)
                ->orWhere('bow_tbl_recipients.barangay', $normalized);
        });
    }

    private function applyPurokSelectionFilter(Builder $query, mixed $value): void
    {
        if ($this->isIgnoredFilterValue($value)) {
            return;
        }

        $selectedId = $this->toIntegerOrNull($value);
        if ($selectedId !== null) {
            if ($selectedId <= 0) {
                $this->applyUnassignedLocationFilter($query, 'bow_tbl_recipients.purok', 'recipient_purok_lookup.purok_id');
                return;
            }

            $query->where('bow_tbl_recipients.purok', $selectedId);
            return;
        }

        $normalized = trim((string) $value);
        if ($this->isUnassignedFilterLabel($normalized)) {
            $this->applyUnassignedLocationFilter($query, 'bow_tbl_recipients.purok', 'recipient_purok_lookup.purok_id');
            return;
        }

        $query->where(function (Builder $inner) use ($normalized) {
            $inner->where('recipient_purok_lookup.purok_name', $normalized)
                ->orWhere('bow_tbl_recipients.purok', $normalized);
        });
    }

    private function applyUnassignedLocationFilter(Builder $query, string $column, string $joinedIdColumn): void
    {
        $query->where(function (Builder $inner) use ($column, $joinedIdColumn) {
            $inner->whereNull($column)
                ->orWhere($column, 0)
                ->orWhere($column, '0')
                ->orWhereNull($joinedIdColumn);
        });
    }

    private function applySort(Builder $query, string $sortBy, string $sortDir): void
    {
        if ($sortBy === 'updated_at') {
            $query->orderBy('bow_tbl_recipients.updated_at', $sortDir)
                ->orderBy('bow_tbl_recipients.recipient_id', $sortDir);
            return;
        }

        if ($sortBy === 'barangay') {
            $query->orderByRaw(
                'CASE WHEN bow_tbl_recipients.barangay IS NULL OR bow_tbl_recipients.barangay = 0 THEN 0 ELSE 1 END '
                . ($sortDir === 'asc' ? 'ASC' : 'DESC')
            )
                ->orderBy('recipient_barangay_lookup.barangay_name', $sortDir)
                ->orderBy('bow_tbl_recipients.barangay', $sortDir)
                ->orderByDesc('bow_tbl_recipients.recipient_id');
            return;
        }

        if ($sortBy === 'purok') {
            $query->orderByRaw(
                'CASE WHEN bow_tbl_recipients.purok IS NULL OR bow_tbl_recipients.purok = 0 THEN 0 ELSE 1 END '
                . ($sortDir === 'asc' ? 'ASC' : 'DESC')
            )
                ->orderBy('recipient_purok_lookup.purok_name', $sortDir)
                ->orderBy('bow_tbl_recipients.purok', $sortDir)
                ->orderByDesc('bow_tbl_recipients.recipient_id');
            return;
        }

        $query->orderBy('bow_tbl_recipients.precinct_no', $sortDir)
            ->orderByDesc('bow_tbl_recipients.recipient_id');
    }

    private function resolveRecipientLocationSelection(Request $request, array $validated): array
    {
        $barangayId = $this->normalizeLocationId($validated['barangay_id'] ?? null);
        $purokId = $this->normalizeLocationId($validated['purok_id'] ?? null);

        if ($barangayId === null) {
            if ($purokId !== null) {
                throw ValidationException::withMessages([
                    'purok_id' => ['You cannot assign a purok while the barangay is unassigned.'],
                ]);
            }

            $this->ensureUnassignedRecipientMutationAllowed($request);

            return [
                'barangay_id' => null,
                'purok_id' => null,
            ];
        }

        $barangay = BowBarangay::query()->findOrFail($barangayId);
        BowScope::ensureBarangayAccess($request->user(), $barangay->barangay_id);

        if ($purokId === null) {
            return [
                'barangay_id' => (int) $barangay->barangay_id,
                'purok_id' => null,
            ];
        }

        $purok = BowPurok::query()->findOrFail($purokId);
        if ((int) $purok->barangay_id !== (int) $barangay->barangay_id) {
            throw ValidationException::withMessages([
                'purok_id' => ['Selected purok does not belong to selected barangay.'],
            ]);
        }

        return [
            'barangay_id' => (int) $barangay->barangay_id,
            'purok_id' => (int) $purok->purok_id,
        ];
    }

    private function ensureUnassignedRecipientMutationAllowed(Request $request): void
    {
        if (BowScope::allowedBarangayIds($request->user()) !== null) {
            throw new HttpException(403, 'You are not allowed to assign voters to the unassigned location.');
        }
    }

    private function normalizeLocationId(mixed $value): ?int
    {
        $integer = $this->toIntegerOrNull($value);
        if ($integer === null || $integer <= 0) {
            return null;
        }

        return $integer;
    }

    private function toIntegerOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        $normalized = trim((string) $value);
        if ($normalized === '' || !preg_match('/^-?\d+$/', $normalized)) {
            return null;
        }

        return (int) $normalized;
    }

    private function isIgnoredFilterValue(mixed $value): bool
    {
        $normalized = trim((string) $value);
        return $normalized === '' || Str::lower($normalized) === 'none';
    }

    private function isUnassignedFilterLabel(string $value): bool
    {
        $normalized = Str::lower(trim($value));
        return $normalized === 'un assigned' || $normalized === 'unassigned';
    }

    private function normalizeVoterStatus(?string $status): string
    {
        $normalized = Str::upper(trim((string) $status));
        if ($normalized === 'ENACTIVE' || $normalized === 'INACTIVE' || $normalized === 'DISQUALIFIED') {
            return 'INACTIVE';
        }

        if ($normalized === 'VERIFIED' || $normalized === 'PENDING' || $normalized === '') {
            return 'ACTIVE';
        }

        return $normalized;
    }
}
