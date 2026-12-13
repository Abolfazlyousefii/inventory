<?php

namespace App\Http\Controllers;

use App\Services\CustomerFollowups;
use App\Services\CustomerWorkspace;
use App\Services\SalesActivity\Access;
use App\Services\SalesActivity\Reports;
use App\Models\CustomerFollowup;
use Illuminate\Http\Request;

class CustomerFollowupController extends Controller
{
    public function __construct(private readonly CustomerFollowups $followups, private readonly CustomerWorkspace $workspace) {}

    public function store(Request $request, int $customer)
    {
        $this->workspace->customer($request->user(), $customer);
        foreach (['body', 'followup_title', 'due_date', 'due_time', 'next_action'] as $key) {
            if (is_string($request->input($key))) {
                $request->merge([$key => trim($request->input($key))]);
            }
        }
        $data = $request->validate(['request_key' => 'required|uuid', 'kind' => 'required|in:call,message,visit,note', 'body' => 'required|string|max:3000', 'followup_title' => 'nullable|string|max:200', 'due_date' => 'nullable|required_with:followup_title|string|max:10', 'due_time' => 'nullable|required_with:followup_title|date_format:H:i','priority'=>'nullable|in:normal,high,low'] + Reports::rules());
        [$note,$created] = $this->followups->record($request->user(), $customer, $data);

        return response()->json(['ok' => true, 'message' => 'ارتباط مشتری ثبت شد.', 'id' => $note->id], $created ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $customer, int $followup)
    {
        $this->workspace->customer($request->user(), $customer);
        $task=CustomerFollowup::where('customer_id',$customer)->findOrFail($followup);
        app(Access::class)->authorizeTask($request->user(),$task,false);
        $data=$request->validate(['version'=>'required|integer|min:0','status'=>'required|in:done,cancelled,reschedule']);
        // Stale versions must fail even when the submitted payload is no longer applicable.
        abort_unless($task->version===(int)$data['version'] && $task->status==='open',409,'این پیگیری تغییر کرده یا بسته شده است.');
        foreach (['result','reason','next_action'] as $key) if (is_string($request->input($key))) $request->merge([$key=>trim($request->input($key))]);
        if ($data['status']==='reschedule') {
            $data += $request->validate(['reason'=>'required|string|max:1500','due_date'=>'required|string|max:10','due_time'=>'required|date_format:H:i']);
        } else {
            $data += $request->validate(['result'=>'required|string|max:1500'] + ($data['status']==='done'?['request_key'=>'required|uuid','kind'=>'nullable|in:call,message,visit,note']+Reports::rules():[]));
        }
        $this->followups->close($request->user(), $customer, $followup, $data);
        return response()->json(['ok' => true, 'message' => 'وضعیت پیگیری ثبت شد.'])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $data = $request->validate(['scope' => 'nullable|in:today,overdue,upcoming,all,closed', 'page' => 'nullable|integer|min:1']);
        $scope = $data['scope'] ?? 'today';
        $tasks = $this->followups->listing($request->user(), $scope)->orderBy('due_at')->orderBy('id')->paginate(15)->withQueryString();
        $counts = collect(['today', 'overdue', 'upcoming'])->mapWithKeys(fn ($s) => [$s => $this->followups->listing($request->user(), $s)->count()])->all();

        return response()->view($request->ajax() ? 'commercial.customer-workspace.followup-list' : 'commercial.customer-workspace.followups', compact('tasks', 'scope', 'counts'))->header('Cache-Control','private, no-store');
    }
}
