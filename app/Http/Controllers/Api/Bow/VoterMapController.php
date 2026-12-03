<?php

namespace App\Http\Controllers\Api\Bow;

use App\Http\Controllers\Controller;
use App\Support\BowScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VoterMapController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = BowScope::applyBarangayFilter(
            DB::table('bow_tbl_recipients as voters'),
            $request->user(),
            'voters.barangay'
        );
        $total = (clone $query)->count();

        $points = $query
            ->whereBetween('voters.latitude', [-90, 90])
            ->whereBetween('voters.longitude', [-180, 180])
            ->leftJoin('bow_tbl_barangays as barangays', 'barangays.barangay_id', '=', 'voters.barangay')
            ->get([
                'voters.recipient_id',
                'voters.first_name',
                'voters.middle_name',
                'voters.last_name',
                'voters.extension',
                'voters.latitude',
                'voters.longitude',
                'barangays.barangay_name',
            ]);

        return response()->json([
            'success' => true,
            'data' => $points,
            'counts' => ['total' => $total],
        ])->header('Cache-Control', 'private, no-store');
    }
}
