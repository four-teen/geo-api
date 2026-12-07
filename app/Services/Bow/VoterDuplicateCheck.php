<?php

namespace App\Services\Bow;

use App\Models\BowBarangay;
use App\Models\BowPurok;
use App\Models\BowRecipient;
use App\Models\User;
use App\Support\BowScope;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class VoterDuplicateCheck
{
    private const BLOCK_NAME_SCORE = 80;
    private const REVIEW_NAME_SCORE = 70;
    private const ID_SEPARATORS = [' ', '-', '.', '/', '_'];
    private const SUFFIXES = [
        'jr' => 'jr', 'junior' => 'jr', 'sr' => 'sr', 'senior' => 'sr',
        'ii' => 'ii', 'iii' => 'iii', 'iv' => 'iv', 'v' => 'v', 'vi' => 'vi',
    ];

    // Every manual create checks the writer connection under the same registry lock.
    public function duringCreation(Closure $save): BowRecipient
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            return $save();
        }

        $name = 'bow.voter.create.' . substr(hash('sha256', $connection->getDatabaseName()), 0, 32);
        if ((int) $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$name], false)->acquired !== 1) {
            throw new HttpException(503, 'The voter registry is busy. Please try saving again.');
        }

        try {
            return $save();
        } finally {
            try {
                $connection->selectOne('SELECT RELEASE_LOCK(?)', [$name], false);
            } catch (\Throwable $error) {
                report($error);
            }
        }
    }

    public function ensureCanCreate(array $payload, User $user, ?string $token): void
    {
        $identity = $this->identity($payload);
        $scope = BowScope::allowedBarangayIds($user);
        $matches = [];
        $blocked = false;
        $restricted = false;
        $count = 0;
        $digest = hash_init('sha256');

        foreach ($this->candidates($identity) as $row) {
            $record = $this->identity((array) $row);
            $match = $this->compare($identity, $record);
            if ($match === null) {
                continue;
            }

            $count++;
            $blocked = $blocked || $match['blocked'];
            if ($scope !== null && !in_array($record['barangay'], $scope, true)) {
                $restricted = true;
                continue;
            }
            hash_update($digest, json_encode([$row->recipient_id, $record], JSON_THROW_ON_ERROR) . "\n");
            $matches[] = $match + [
                'recipient_id' => (int) $row->recipient_id,
                'name' => implode(' ', array_filter([$row->first_name, $row->middle_name, $row->last_name, $row->extension])),
                'birthdate' => $record['birthdate'],
                'barangay_id' => $record['barangay'],
                'purok_id' => $record['purok'],
            ];
        }

        if ($count === 0) {
            return;
        }

        $signature = hash('sha256', json_encode([$user->getKey(), $identity, hash_final($digest)], JSON_THROW_ON_ERROR));
        $canReview = !$blocked && !$restricted;
        if ($canReview && $this->confirms($token, $signature)) {
            return;
        }

        usort($matches, fn (array $a, array $b) =>
            [$b['blocked'], $b['birthdate_match'], $b['name_score'], $b['location_match'], -$b['recipient_id']]
            <=> [$a['blocked'], $a['birthdate_match'], $a['name_score'], $a['location_match'], -$a['recipient_id']]
        );
        $barangays = BowBarangay::query()->whereIn('barangay_id', array_column($matches, 'barangay_id'))->pluck('barangay_name', 'barangay_id');
        $puroks = BowPurok::query()->whereIn('purok_id', array_column($matches, 'purok_id'))->pluck('purok_name', 'purok_id');
        foreach ($matches as &$match) {
            $match['barangay'] = $barangays[$match['barangay_id']] ?? null;
            $match['purok'] = $puroks[$match['purok_id']] ?? null;
            unset($match['barangay_id'], $match['purok_id']);
        }
        unset($match);

        $message = match (true) {
            $blocked && $restricted => 'A likely duplicate prevents saving. Ask a registry administrator to review matches outside your barangay access.',
            $blocked => 'A likely duplicate prevents saving. Check the existing voter record and verify the details.',
            $restricted => 'A possible match is outside your barangay access. Ask a registry administrator to review it before adding this voter.',
            default => 'Review the matching records. Continue only if you confirm this is a different voter.',
        };
        throw new HttpResponseException(response()->json([
            'code' => 'voter_duplicate_check',
            'message' => $message,
            'matches' => $matches,
            'match_count' => $restricted ? null : $count,
            'review_token' => $canReview ? Crypt::encryptString((time() + 600) . ':' . $signature) : null,
        ], 409, ['Cache-Control' => 'private, no-store']));
    }

    private function candidates(array $identity): iterable
    {
        // Search the whole registry. A date, ID, or name fragment can qualify a candidate.
        $fragments = array_unique(array_map(
            fn (string $token) => substr($token, 0, 3),
            array_filter($identity['tokens'], fn (string $token) => strlen($token) >= 2)
        ));
        if (!$fragments && $identity['birthdate'] === null && $identity['id'] === null) {
            return [];
        }

        return BowRecipient::query()
            ->select('recipient_id', 'first_name', 'middle_name', 'last_name', 'extension', 'birthdate', 'voters_id_number', 'barangay', 'purok')
            ->where(function (Builder $query) use ($identity, $fragments) {
                if ($identity['birthdate'] !== null) {
                    $query->orWhere('birthdate', $identity['birthdate']);
                }
                if ($identity['id'] !== null) {
                    $column = 'voters_id_number';
                    foreach (self::ID_SEPARATORS as $separator) {
                        $column = "REPLACE({$column}, '{$separator}', '')";
                    }
                    $query->orWhereRaw("UPPER({$column}) = ?", [$identity['id']]);
                }
                foreach ($fragments as $fragment) {
                    foreach (['first_name', 'middle_name', 'last_name'] as $column) {
                        $query->orWhere($column, 'like', "%{$fragment}%");
                    }
                }
            })->toBase()->useWritePdo()->lazyById(1000, 'recipient_id');
    }

    private function identity(array $record): array
    {
        $name = implode(' ', [$record['first_name'] ?? '', $record['middle_name'] ?? '', $record['last_name'] ?? '']);
        $tokens = preg_split('/[^a-z0-9]+/', Str::ascii(mb_strtolower(str_replace(["'", '’'], '', $name))), -1, PREG_SPLIT_NO_EMPTY);
        $extension = trim(strtolower((string) ($record['extension'] ?? '')), " .\t\n\r");
        $suffix = self::SUFFIXES[$extension] ?? ($extension !== '' ? $extension : null);
        foreach ($tokens as $index => $token) {
            if (isset(self::SUFFIXES[$token])) {
                $suffix ??= self::SUFFIXES[$token];
                unset($tokens[$index]);
            }
        }
        sort($tokens);

        $birthdate = (string) ($record['birthdate'] ?? '');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthdate, $date)
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            $birthdate = null;
        }

        $id = strtoupper(str_replace(self::ID_SEPARATORS, '', trim((string) ($record['voters_id_number'] ?? ''))));
        return [
            'tokens' => $tokens,
            'suffix' => $suffix,
            'birthdate' => $birthdate,
            'id' => preg_match('/^[A-Z0-9]+$/', $id) && preg_match('/[1-9]/', $id) ? $id : null,
            'barangay' => max(0, (int) ($record['barangay'] ?? 0)) ?: null,
            'purok' => max(0, (int) ($record['purok'] ?? 0)) ?: null,
        ];
    }

    private function compare(array $incoming, array $existing): ?array
    {
        [$score, $strongTokens] = $this->nameScore($incoming['tokens'], $existing['tokens']);
        $idMatch = $incoming['id'] !== null && $incoming['id'] === $existing['id'];
        $birthdateMatch = $incoming['birthdate'] !== null && $incoming['birthdate'] === $existing['birthdate'];
        $sameBarangay = $incoming['barangay'] !== null && $incoming['barangay'] === $existing['barangay'];
        $samePurok = $sameBarangay && $incoming['purok'] !== null && $incoming['purok'] === $existing['purok'];
        $suffixConflict = $incoming['suffix'] !== null && $existing['suffix'] !== null && $incoming['suffix'] !== $existing['suffix'];
        $strongName = $score >= self::BLOCK_NAME_SCORE && $strongTokens >= 2;
        if (!$idMatch && !$strongName && !($strongTokens >= 1 && $score >= self::REVIEW_NAME_SCORE && ($sameBarangay || $birthdateMatch))) {
            return null;
        }

        return [
            'name_score' => $score,
            'birthdate_match' => $birthdateMatch,
            'voter_id_match' => $idMatch,
            'location_match' => $samePurok ? 2 : (int) $sameBarangay,
            'blocked' => $idMatch || ($strongName && $birthdateMatch && !$suffixConflict),
        ];
    }

    private function nameScore(array $left, array $right): array
    {
        $pairs = [];
        foreach ($left as $i => $token) {
            foreach ($right as $j => $other) {
                $length = max(strlen($token), strlen($other));
                $shortest = min(strlen($token), strlen($other));
                if ($token === $other) {
                    $similarity = 1;
                } elseif ($shortest === 1) {
                    $similarity = $token[0] === $other[0] ? 0.55 : 0;
                } else {
                    $similarity = 1 - levenshtein($token, $other) / $length;
                }
                if ($similarity >= 0.55) {
                    $substantive = $shortest >= 2 && $similarity >= 0.75
                        && !in_array($token, ['de', 'del', 'dela', 'la', 'los', 'las'], true);
                    $pairs[] = [$similarity, $substantive, $i, $j];
                }
            }
        }
        rsort($pairs);

        $usedLeft = $usedRight = [];
        $total = 0;
        $strongTokens = 0;
        foreach ($pairs as [$similarity, $substantive, $i, $j]) {
            if (isset($usedLeft[$i]) || isset($usedRight[$j])) {
                continue;
            }
            $usedLeft[$i] = $usedRight[$j] = true;
            $total += $similarity;
            $strongTokens += (int) $substantive;
        }

        return [(int) round(200 * $total / max(1, count($left) + count($right))), $strongTokens];
    }

    private function confirms(?string $token, string $signature): bool
    {
        if ($token === null) {
            return false;
        }
        try {
            [$expires, $confirmed] = array_pad(explode(':', Crypt::decryptString($token), 2), 2, '');
            return (int) $expires >= time() && hash_equals($signature, $confirmed);
        } catch (DecryptException $error) {
            return false;
        }
    }
}
