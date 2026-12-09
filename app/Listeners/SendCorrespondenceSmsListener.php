<?php

namespace App\Listeners;

use App\Events\CorrespondenceMessageSent;
use App\Models\LetterMailbox;
use App\Services\Correspondence\Eligibility;
use App\Services\Sms\SmsManager;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Automatically discovered by Laravel; intentionally synchronous after commit. */
final class SendCorrespondenceSmsListener
{
    public function __construct(private readonly SmsManager $sms) {}

    public function handle(CorrespondenceMessageSent $event): void
    {
        $pattern = trim((string) config('services.melipayamak.correspondence_body_id', ''));
        if ($pattern === '') {
            return;
        }

        $context = [
            'letter_id' => $event->letterId,
            'letter_event_id' => $event->letterEventId,
            'kind' => $event->kind,
        ];

        try {
            if (!ctype_digit($pattern) || (int) $pattern <= 0) {
                Log::warning('Correspondence SMS pattern is invalid.', $context);
                return;
            }
            $kind = match ($event->kind) {
                CorrespondenceMessageSent::LETTER => 'نامه جدید',
                CorrespondenceMessageSent::REPLY => 'پاسخ به نامه',
                default => null,
            };
            if ($kind === null || $event->recipientIds === []) {
                return;
            }

            // The REST fallback uses semicolons to separate template variables.
            $name = Str::limit(Str::squish(str_replace(';', ' ', $event->senderName)), 60, '');
            $parameters = [$kind, $name !== '' ? $name : 'همکار شما'];

            // Recheck access at dispatch, but never expand the original recipient set.
            $recipients = Eligibility::users()
                ->whereIn('id', $event->recipientIds)
                ->where('id', '!=', $event->senderId)
                ->whereIn('id', LetterMailbox::query()->where('letter_id', $event->letterId)->select('user_id'))
                ->get(['id', 'phone']);

            $attemptedPhones = [];
            foreach ($recipients as $recipient) {
                $phone = PhoneNormalizer::normalize((string) $recipient->phone);
                $recipientContext = $context + ['recipient_id' => (int) $recipient->id];
                if (!preg_match('/^09[0-9]{9}$/D', $phone)) {
                    Log::info('Correspondence SMS skipped: invalid or missing phone.', $recipientContext);
                    continue;
                }
                // Multiple ERP accounts may share a normalized phone. One attempt per event/phone.
                if (isset($attemptedPhones[$phone])) {
                    continue;
                }
                $attemptedPhones[$phone] = true;

                try {
                    $this->sms->sendPattern($phone, $pattern, $parameters);
                } catch (Throwable $exception) {
                    // No automatic retries: a timeout can occur after provider acceptance.
                    // Never expose numbers, message content, credentials or raw exception text.
                    Log::warning('Correspondence SMS failed.', $recipientContext + [
                        'error_type' => $exception::class,
                    ]);
                }
            }
        } catch (Throwable $exception) {
            // An already committed letter must not become a failed HTTP submission.
            Log::warning('Correspondence SMS dispatch failed.', $context + [
                'error_type' => $exception::class,
            ]);
        }
    }
}
