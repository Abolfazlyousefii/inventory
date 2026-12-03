<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
class PersonnelAttendanceDemoController extends Controller {
    public function __invoke(Request $request) {
        $u=$request->user();
        abort_unless($u && $u->is_active && $u->can_access_erp && $u->isAdministrator(),403);
        if($request->routeIs('personnel.attendance-demo.clock')) return response()->json(['time'=>now()->toIso8601String()])->header('Cache-Control','no-store, private');
        return response()->view('personnel.attendance-demo')->header('Cache-Control','no-store, private');
    }
}
