<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** A new letter or reply with its already-authorized native notification recipients. */
final class CorrespondenceMessageSent implements ShouldDispatchAfterCommit
{
    public const LETTER = 'letter';
    public const REPLY = 'reply';

    /** @param list<int> $recipientIds */
    public function __construct(
        public readonly int $letterId,
        public readonly int $letterEventId,
        public readonly int $senderId,
        public readonly string $senderName,
        public readonly string $kind,
        public readonly array $recipientIds,
    ) {}
}
