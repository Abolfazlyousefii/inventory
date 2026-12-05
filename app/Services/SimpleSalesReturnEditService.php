<?php

namespace App\Services;

use App\Models\SalesReturnDocument;
use App\Support\InboundReviewVersion;
use App\Support\SalesReturnFinalization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SimpleSalesReturnEditService
{
    public function replace(SalesReturnDocument $document, array $data, int $actor, string $reason, string $version): SalesReturnDocument
    {
        return DB::transaction(function () use ($document, $data, $actor, $reason, $version) {
            $doc = SalesReturnDocument::lockForUpdate()->findOrFail($document->id);
            $intent = $data;
            unset($intent['submission_token'], $intent['document_version'], $intent['action']);
            $hash = hash('sha256', $doc->id.'|'.$version.'|'.json_encode($intent).'|'.$reason);
            $token = substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
            if ($existing = SalesReturnDocument::where('submission_token', $token)->first()) return $existing;
            SalesReturnFinalization::assertMutable($doc);
            if (!$doc->isSimpleWorkflow() || !($doc->isApplied() || $doc->isPendingWarehouse()) || !hash_equals(InboundReviewVersion::token($doc), $version)) {
                throw ValidationException::withMessages(['document_version'=>'وضعیت سند تغییر کرده است؛ صفحه را تازه کنید.']);
            }
            if (mb_strlen(trim($reason)) < 3) throw ValidationException::withMessages(['adjustment_reason'=>'دلیل ویرایش را وارد کنید.']);
            $returns = app(SalesReturnService::class);
            if ($doc->isApplied()) app(SalesReturnCorrectionService::class)->voidDirect($doc, $actor, $reason, $version);
            else $returns->cancelPending($doc, $actor, $reason, $version);
            $data['submission_token'] = $token;
            $replacement = $returns->apply($returns->createSimpleDraft($data, $actor), $actor);
            \App\Support\ActivityLogger::logForActor($actor,'sales_return.replaced',$replacement,'ویرایش برگشت از فروش با حفظ سند قبلی و ثبت یکپارچهٔ سند جایگزین',['previous_document_id'=>$doc->id,'replacement_document_id'=>$replacement->id,'reason'=>$reason]);
            return $replacement;
        });
    }
}
