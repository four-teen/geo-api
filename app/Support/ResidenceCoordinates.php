<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

class ResidenceCoordinates
{
    public static function forQuery(Builder $query, string $alias): Builder
    {
        return $query->whereBetween("$alias.latitude", [-90, 90])
            ->whereBetween("$alias.longitude", [-180, 180])
            ->where(fn ($point) => $point->where("$alias.latitude", '<>', 0)
                ->orWhere("$alias.longitude", '<>', 0));
    }

    public static function fromRecord(object $record): ?array
    {
        $latitude = $record->latitude ?? null;
        $longitude = $record->longitude ?? null;
        if (!is_numeric($latitude) || !is_numeric($longitude)
            || abs((float) $latitude) > 90 || abs((float) $longitude) > 180
            || ((float) $latitude === 0.0 && (float) $longitude === 0.0)) {
            return null;
        }

        return [
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'location_accuracy_meters' => isset($record->location_accuracy_meters) ? (float) $record->location_accuracy_meters : null,
            'location_captured_at' => isset($record->location_captured_at)
                ? Carbon::parse($record->location_captured_at)->toIso8601String()
                : null,
        ];
    }
}
