<?php

namespace App\Http\Controllers;

use App\Services\DashboardWorkspaceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DashboardPreferenceController extends Controller
{
    public function update(Request $request, DashboardWorkspaceService $workspace): JsonResponse
    {
        $catalog = $workspace->catalog($request->user());
        $data = $request->validate([
            'user_id' => 'prohibited',
            'shortcuts' => 'present|array|list|max:100',
            'shortcuts.*' => ['required', 'string', 'distinct', Rule::in(array_column($catalog, 'route'))],
        ], [
            'shortcuts.*.in' => 'دسترسی یکی از ابزارها تغییر کرده است؛ صفحه را تازه‌سازی کنید.',
            'shortcuts.*.distinct' => 'هر میانبر فقط یک بار قابل انتخاب است.',
        ]);
        $now = now();
        DB::table('user_dashboard_preferences')->upsert([[
            'user_id' => $request->user()->id,
            'shortcuts' => json_encode(array_values($data['shortcuts']), JSON_UNESCAPED_UNICODE),
            'created_at' => $now, 'updated_at' => $now,
        ]], ['user_id'], ['shortcuts', 'updated_at']);

        return response()->json(['selected' => $data['shortcuts']]);
    }
}
