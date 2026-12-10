<?php

namespace App\Http\Controllers\Tracking;

use App\Http\Controllers\Controller;
use App\Services\Tracking\HallCorrespondence;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class HallCorrespondenceController extends Controller
{
    public function __construct()
    {
        if (app()->bound('debugbar')) {
            app('debugbar')->disable();
        }
    }

    private function response(array $data)
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')->header('Referrer-Policy', 'no-referrer');
    }

    public function data(Request $request, HallCorrespondence $service)
    {
        abort_unless(config('hall_display.correspondence_enabled'), 404);
        $d = $request->validate(['status' => ['sometimes', Rule::in(['all', 'open', 'pending', 'reviewing', 'answered', 'completed', 'sent', 'closed', 'overdue'])],
            'q' => ['nullable', 'string', 'max:100'], 'owner' => ['nullable', 'integer', 'min:1'], 'priority' => ['nullable', Rule::in(['normal', 'important', 'urgent', 'directive'])], 'page' => ['sometimes', 'integer', 'between:1,10000']]);

        return $this->response($service->snapshot($d + ['status' => 'open', 'page' => 1]));
    }

    public function history(Request $request, int $letter, HallCorrespondence $service)
    {
        abort_unless(config('hall_display.correspondence_enabled'), 404);
        $d = $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);

        return $this->response($service->history($letter, (int) ($d['page'] ?? 1)));
    }
}
