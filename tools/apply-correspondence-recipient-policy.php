<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Apply the two small LetterService integrations without replacing the complete file.
 * This intentionally preserves unrelated main-branch changes (including SMS dispatch).
 * Run from the repository root: php tools/apply-correspondence-recipient-policy.php
 */

$path = getcwd().DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Services'.DIRECTORY_SEPARATOR.'Correspondence'.DIRECTORY_SEPARATOR.'LetterService.php';
if (! is_file($path)) {
    fwrite(STDERR, "LetterService.php was not found. Run this script from the inventory repository root.\n");
    exit(1);
}

$source = file_get_contents($path);
if ($source === false) {
    fwrite(STDERR, "Unable to read LetterService.php.\n");
    exit(1);
}

if (! str_contains($source, 'private ?RecipientPolicy $recipientPolicy = null;')) {
    $classPattern = '~(final class LetterService\s*\{\r?\n)~';
    $source = preg_replace_callback(
        $classPattern,
        fn (array $match): string => $match[1]."    private ?RecipientPolicy \$recipientPolicy = null;\n\n",
        $source,
        1,
        $count
    );
    if ($source === null || $count !== 1) {
        fwrite(STDERR, "Could not safely locate the LetterService class. No file was changed.\n");
        exit(1);
    }
}

$replyMarker = 'BEGIN_CORRESPONDENCE_RECIPIENT_POLICY_REPLY';
if (! str_contains($source, $replyMarker)) {
    $replyStart = strpos($source, 'public function reply(');
    $replyEnd = $replyStart === false ? false : strpos($source, 'public function status(', $replyStart);
    if ($replyStart === false || $replyEnd === false) {
        fwrite(STDERR, "Could not safely locate reply(). No file was changed.\n");
        exit(1);
    }

    $replyBlock = substr($source, $replyStart, $replyEnd - $replyStart);
    $replyPattern = <<<'REGEX'
~(Access::authorize\(\$actor,\s*['"]participate['"],\s*\$letter\);\r?\n)~
REGEX;
    $replyInsert = <<<'PHP'
            // BEGIN_CORRESPONDENCE_RECIPIENT_POLICY_REPLY
            $participants = $this->participantIds($letter, $actor);
            $policy = $this->recipientPolicy ??= app(RecipientPolicy::class);
            $invalid = $policy->invalidRecipientNames($actor, $participants);
            if ($invalid) {
                $names = implode('، ', array_slice($invalid, 0, 5));
                $more = count($invalid) > 5 ? ' و سایر افراد' : '';
                throw ValidationException::withMessages([
                    'body' => 'با توجه به چارت سازمانی فعلی، ارسال پاسخ برای همه مشارکت‌کنندگان این نامه مجاز نیست: '.$names.$more,
                ]);
            }
            // END_CORRESPONDENCE_RECIPIENT_POLICY_REPLY
PHP;
    $updatedBlock = preg_replace_callback(
        $replyPattern,
        fn (array $match): string => $match[1].$replyInsert."\n",
        $replyBlock,
        1,
        $count
    );
    if ($updatedBlock === null || $count !== 1) {
        fwrite(STDERR, "Could not safely locate the reply() authorization point. No file was changed.\n");
        exit(1);
    }
    $source = substr($source, 0, $replyStart).$updatedBlock.substr($source, $replyEnd);
}

$targetPattern = '~    private function targetIds\(User \$actor, array \$values, string \$field\): array\s*\{.*?\n    \}\s*\n\s*private function version\(Letter \$letter, User \$actor\): int~s';
$targetReplacement = <<<'PHP'
    private function targetIds(User $actor, array $values, string $field): array
    {
        $ids = array_values(array_unique(array_map('intval', $values)));
        $policy = $this->recipientPolicy ??= app(RecipientPolicy::class);
        $invalid = $policy->invalidRecipientNames($actor, $ids);
        if ($invalid) {
            $names = implode('، ', array_slice($invalid, 0, 5));
            $more = count($invalid) > 5 ? ' و سایر افراد' : '';
            throw ValidationException::withMessages([
                $field => 'گیرنده انتخاب‌شده با جایگاه یا واحد سازمانی شما در چارت مطابقت ندارد: '.$names.$more,
            ]);
        }
        return $ids;
    }

    private function version(Letter $letter, User $actor): int
PHP;
$updated = preg_replace($targetPattern, $targetReplacement, $source, 1, $count);
if ($updated === null || $count !== 1) {
    fwrite(STDERR, "Could not safely locate targetIds(). No file was changed.\n");
    exit(1);
}
$source = $updated;

if (file_put_contents($path, $source) === false) {
    fwrite(STDERR, "Unable to write LetterService.php.\n");
    exit(1);
}

fwrite(STDOUT, "LetterService.php updated safely. Existing unrelated code was preserved.\n");
