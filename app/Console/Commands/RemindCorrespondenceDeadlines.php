<?php

namespace App\Console\Commands;

use App\Models\Letter;
use App\Services\Correspondence\LetterService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RemindCorrespondenceDeadlines extends Command
{
    protected $signature = 'correspondence:remind';
    protected $description = 'Notify eligible recipients about action deadlines within 24 hours';

    public function handle(LetterService $service): int
    {
        $near = fn ($q) => $q->whereBetween('due_at',[now(),now()->addDay()]);
        Letter::whereNotNull('sent_at')->whereNull('closed_at')->where(fn ($q)=>$near($q)->orWhereHas('referrals',$near))->chunkById(100,function ($letters) use ($service,$near) {
            foreach ($letters as $item) {
                DB::transaction(function () use ($item,$service,$near) {
                    $letter=Letter::whereKey($item->id)->lockForUpdate()->first();
                    if (!$letter || $letter->closed_at) return;
                    if ($letter->due_at && $letter->due_at->between(now(),now()->addDay())) {
                        $ids=$letter->mailboxes()->whereIn('status',['pending','reviewing'])->pluck('user_id')->all();
                        $service->notify($letter,$ids,'due-'.$letter->due_at->timestamp,'نزدیک شدن مهلت اقدام نامه');
                    }
                    foreach ($near($letter->referrals())->whereIn('status',['pending','reviewing'])->get() as $referral) {
                        $service->notify($letter,[$referral->to_user_id],'referral-due-'.$referral->id.'-'.$referral->due_at->timestamp,'نزدیک شدن مهلت ارجاع');
                    }
                },3);
            }
        });
        return self::SUCCESS;
    }
}
