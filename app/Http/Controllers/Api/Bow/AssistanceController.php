<?php

namespace App\Http\Controllers\Api\Bow;

use App\Http\Controllers\Controller;
use App\Models\BowAssistance;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssistanceController extends Controller
{
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => BowAssistance::query()->orderBy('assistance_name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $assistance = BowAssistance::query()->create($this->validated($request));

        return response()->json([
            'success' => true,
            'data' => $assistance,
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $assistance = BowAssistance::query()->findOrFail($id);
        $assistance->update($this->validated($request, $id));

        return response()->json([
            'success' => true,
            'data' => $assistance,
        ]);
    }

    public function destroy(int $id)
    {
        BowAssistance::query()->findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }

    private function validated(Request $request, ?int $id = null): array
    {
        $unique = Rule::unique('bow_tbl_assistance_types', 'assistance_name');
        return $request->validate([
            'assistance_name' => ['required', 'string', 'max:150', $id === null ? $unique : $unique->ignore($id, 'assistance_id')],
            'status' => ['required', Rule::in(['ACTIVE', 'INACTIVE'])],
        ]);
    }
}
