<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Services\SalesActivity\Access;
use App\Services\SalesActivity\Reports;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Contact creation, versioned review integration, and the single follow-up lifecycle. */
class CustomerFollowups
{
    public function __construct(private readonly CustomerWorkspace $workspace, private readonly CustomerOwnership $ownership, private readonly Reports $reports, private readonly Access $salesAccess) {}

    public function customer(User $actor, int $id): Customer
    {
        $this->workspace->authorize($actor);
        $customer = Customer::whereKey($id)->lockForUpdate()->firstOrFail();
        abort_unless($this->ownership->visible(Customer::query(), $actor)->whereKey($id)->exists(), 404);

        return $customer;
    }

    public function record(User $actor, int $id, array $data): array
    {
        return DB::transaction(function () use ($actor, $id, $data) {
            $customer = $this->customer($actor, $id);
            abort_unless($customer->is_active, 422, 'مشتری غیرفعال است.');
            $hash = hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE));
            $previous = CustomerInteraction::where('request_key', $data['request_key'])->first();
            if ($previous) {
                abort_unless($previous->customer_id === $id && $previous->author_id === $actor->id && hash_equals($previous->request_hash, $hash), 409, 'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.');

                return [$previous, false];
            }
            $due = null;
            $owner = null;
            if (! empty($data['followup_title'])) {
                $due = Reports::dateTime($data['due_date']??'',$data['due_time']??'','due_date');
                $owner = $customer->assignment()->with('seller')->first()?->seller;
                if (! $owner || ! $owner->is_active || ! $owner->can_access_erp) {
                    throw ValidationException::withMessages(['followup_title' => 'برای پیگیری، مشتری باید مسئول فعال داشته باشد.']);
                }
            }
            $note = CustomerInteraction::create(['customer_id' => $id, 'author_id' => $actor->id, 'request_key' => $data['request_key'], 'request_hash' => $hash, 'kind' => $data['kind'], 'body' => $data['body']] + $this->reports->fields($actor,$id,$data));
            $task = $due ? CustomerFollowup::create(['customer_id' => $id, 'interaction_id' => $note->id, 'assigned_to' => $owner->id, 'title' => $data['followup_title'], 'due_at' => $due, 'kind' => $data['kind'], 'priority' => $data['priority'] ?? 'normal']) : null;
            ActivityLogger::logForActor($actor->id, 'customer_contact_recorded', $note, 'ثبت ارتباط با مشتری', ['customer_id' => $id, 'kind' => $note->kind, 'followup_id' => $task?->id]);

            return [$note, true];
        });
    }

    public function schedule(User $actor, int $customerId, array $data): array
    {
        return DB::transaction(function () use ($actor,$customerId,$data) {
            $customer=$this->customer($actor,$customerId);
            abort_unless($customer->is_active && $this->salesAccess->ownsCustomer($actor,$customerId),404);
            $hash=hash('sha256',json_encode($data,JSON_UNESCAPED_UNICODE));
            $previous=CustomerFollowup::where('schedule_request_key',$data['request_key'])->first();
            if ($previous) {
                abort_unless($previous->customer_id===$customerId && $previous->assigned_to===$actor->id && hash_equals($previous->schedule_request_hash,$hash),409,'درخواست تکراری با اطلاعات متفاوت.');
                return [$previous,false];
            }
            $task=CustomerFollowup::create(['customer_id'=>$customerId,'assigned_to'=>$actor->id,'title'=>$data['title'],'kind'=>$data['kind'],'priority'=>$data['priority'],'due_at'=>Reports::dateTime($data['due_date'],$data['due_time'],'due_date'),'schedule_request_key'=>$data['request_key'],'schedule_request_hash'=>$hash]);
            ActivityLogger::logForActor($actor->id,'customer_followup_scheduled',$task,'برنامه‌ریزی پیگیری مشتری',['customer_id'=>$customerId]);
            return [$task,true];
        });
    }

    public function close(User $actor, int $customerId, int $taskId, array $data): CustomerFollowup
    {
        return DB::transaction(function () use ($actor, $customerId, $taskId, $data) {
            $this->customer($actor, $customerId);
            $task = CustomerFollowup::where('customer_id', $customerId)->whereKey($taskId)->lockForUpdate()->firstOrFail();
            $this->salesAccess->authorizeTask($actor,$task,false);
            abort_unless($task->version === (int) $data['version'] && $task->status === 'open', 409, 'این پیگیری تغییر کرده یا بسته شده است؛ فهرست را تازه کنید.');
            if ($data['status']==='reschedule') {
                $reason=trim($data['reason']??'');
                if ($reason==='') throw ValidationException::withMessages(['reason'=>'دلیل تغییر موعد الزامی است.']);
                $old=$task->due_at->toDateTimeString();
                $task->update(['due_at'=>Reports::dateTime($data['due_date'],$data['due_time'],'due_date'),'reminded_at'=>null,'version'=>$task->version+1]);
                ActivityLogger::logForActor($actor->id,'customer_followup_rescheduled',$task,'تغییر موعد پیگیری مشتری',['old_due_at'=>$old,'new_due_at'=>$task->due_at->toDateTimeString(),'reason'=>$reason]);
                return $task;
            }
            $result=trim($data['result']??'');
            if ($result==='') throw ValidationException::withMessages(['result'=>'نتیجه یا دلیل لغو الزامی است.']);
            $completion=null;
            if ($data['status']==='done') {
                $kind=$data['kind'] ?? $task->kind ?? $task->interaction?->kind;
                if (!isset(CustomerInteraction::kinds()[$kind])) throw ValidationException::withMessages(['kind'=>'نوع ارتباط انجام‌شده را مشخص کنید.']);
                $reportData=array_intersect_key($data,array_flip(['request_key','outcome','next_action','activity_date','activity_time','sales_document'])) + ['kind'=>$kind,'body'=>$result];
                // The completion is a genuine new communication, not another scheduled task.
                [$completion,$created]=$this->record($actor,$customerId,$reportData);
                abort_unless($created,409,'این کلید ثبت قبلاً استفاده شده است.');
            }
            $task->update(['status' => $data['status'], 'result' => $result, 'closed_by' => $actor->id, 'closed_at' => now(), 'version' => $task->version + 1,'completion_interaction_id'=>$completion?->id]);
            ActivityLogger::logForActor($actor->id, 'customer_followup_closed', $task, 'تعیین تکلیف پیگیری مشتری', ['customer_id' => $customerId, 'status' => $task->status, 'result' => $task->result,'completion_interaction_id'=>$completion?->id]);
            return $task;
        });
    }

    public function listing(User $actor, string $scope)
    {
        $this->workspace->authorize($actor);
        $query = $this->salesAccess->ownTasks($actor)->with(['customer:id,first_name,last_name,name,crm_customer_id', 'assignee:id,name', 'closer:id,name']);

        return match ($scope) {
            'today' => $query->where('status', 'open')->whereBetween('due_at', [now()->startOfDay(), now()->endOfDay()]),
            'overdue' => $query->where('status', 'open')->where('due_at', '<', now()),
            'upcoming' => $query->where('status', 'open')->where('due_at', '>=', now()->addDay()->startOfDay()),
            'closed' => $query->whereIn('status',['done', 'cancelled']),
            default => $query->where('status','open'),
        };
    }
}
