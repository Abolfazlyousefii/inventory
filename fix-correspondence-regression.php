<?php
/** Targeted v2 correction for the already-applied correspondence recipient policy. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = $argv[1] ?? getcwd();
$files = [];
$originals = [];
$eols = [];
function loadSource(string $path): string {
    global $root, $files, $originals, $eols;
    if (isset($files[$path])) return $files[$path];
    $source = @file_get_contents($root.DIRECTORY_SEPARATOR.$path);
    if ($source === false) throw new RuntimeException("Missing source: $path");
    $originals[$path] = $source;
    $eols[$path] = str_contains($source, "\r\n") ? "\r\n" : "\n";
    return $files[$path] = str_replace("\r\n", "\n", $source);
}
function replaceOnce(string $path, string $before, string $after): void {
    global $files;
    $source = loadSource($path);
    if (substr_count($source, $after) === 1) {
        return;
    } elseif (substr_count($source, $before) === 1) {
        $files[$path] = str_replace($before, $after, $source);
    } else {
        throw new RuntimeException("Unexpected source in $path; no files written. Inspect the current Git diff.");
    }
}
try {
    $policy = 'app/Services/Correspondence/RecipientPolicy.php';
    $source = loadSource($policy);
    $old = '    private ?Collection $snapshot = null;' . "\n\n";
    if (str_contains($source, $old)) {
        if (substr_count($source, $old) !== 1) throw new RuntimeException('Unexpected snapshot declaration.');
        $files[$policy] = str_replace($old, '', $source);
    }
    replaceOnce($policy, '        return $this->snapshot ??= User::query()', '        // Always read the current chart; service instances can outlive a request.' . "\n" . '        return User::query()');

    $notice = 'tests/Feature/CorrespondenceNotificationTest.php';
    replaceOnce($notice,
        '    public function test_each_reply_notifies_only_other_active_participants_with_a_short_preview(): void',
        '    public function test_each_reply_revalidates_participants_and_notifies_others_with_a_short_preview(): void');
    replaceOnce($notice, <<<'OLD'
        $url = route('correspondence.reply', $letter);
        $this->actingAs($recipient)->post($url, ['body' => 'Reply '.str_repeat('x', 300)])->assertRedirect();
OLD, <<<'NEW'
        $url = route('correspondence.reply', $letter);
        // A legacy reply is visible to all mailbox participants. Block it atomically
        // if any participant is no longer eligible, even if notifications would be filtered.
        $this->actingAs($recipient)->post($url, ['body' => 'Blocked reply'])->assertSessionHasErrors('body');
        $this->assertSame(0, $letter->events()->where('type', 'reply')->count());
        $this->assertSame(0, $this->notices($sender)->count());
        $this->assertSame(1, $this->notices($cc)->count());
        $this->assertSame(1, $this->notices($revoked)->count());
        $this->assertSame(1, $this->notices($site)->count());
        $revoked->update(['is_active' => true]);
        $site->update(['can_access_erp' => true]);
        $this->post($url, ['body' => 'Reply '.str_repeat('x', 300)])->assertRedirect();
NEW);
    // Include neighboring lines to avoid changing assertions in the blocked path above.
    replaceOnce($notice, <<<'OLD'
        $this->assertSame(1, $this->notices($recipient)->count());
        $this->assertSame(1, $this->notices($revoked)->count());
        $this->assertSame(1, $this->notices($site)->count());
        $this->assertSame(0, $this->notices($outsider)->count());
OLD, <<<'NEW'
        $this->assertSame(1, $this->notices($recipient)->count());
        $this->assertSame(2, $this->notices($revoked)->count());
        $this->assertSame(2, $this->notices($site)->count());
        $this->assertSame(0, $this->notices($outsider)->count());
NEW);

    $sms = 'tests/Feature/CorrespondenceSmsTest.php';
    replaceOnce($sms, "            'can_access_erp' => true, 'organization_level' => 'staff',\n", "            'can_access_erp' => true, 'organization_level' => 'staff',\n            'department' => 'فروش', 'show_in_organization_chart' => true,\n");
    replaceOnce($sms, <<<'OLD'
        $this->actingAs($recipient)->post(route('correspondence.reply', $parent), ['body' => 'Private reply'])->assertRedirect();
        Http::assertSentCount(6);
OLD, <<<'NEW'
        $this->actingAs($recipient)->post(route('correspondence.reply', $parent), ['body' => 'Blocked reply'])->assertSessionHasErrors('body');
        Http::assertSentCount(4);
        $this->assertSame(0, $parent->events()->where('type', 'reply')->count());
        $inactive->update(['is_active' => true]);
        $revoked->update(['can_access_erp' => true]);
        $this->post(route('correspondence.reply', $parent), ['body' => 'Private reply'])->assertRedirect();
        Http::assertSentCount(8);
NEW);
    replaceOnce($sms, <<<'OLD'
        $this->assertSms('09120000003', 'پاسخ نامه', 'Bob');
    }
OLD, <<<'NEW'
        $this->assertSms('09120000003', 'پاسخ نامه', 'Bob');
        $this->assertSms('09120000004', 'پاسخ نامه', 'Bob');
        $this->assertSms('09120000005', 'پاسخ نامه', 'Bob');
    }
NEW);

    // Check all transformed files before writing anything; preserve other work and CRLF.
    $changed = [];
    foreach ($files as $path => $source) {
        $out = str_replace("\n", $eols[$path], $source);
        if ($out === $originals[$path]) continue;
        $tmp = tempnam(sys_get_temp_dir(), 'aria-php-');
        if ($tmp === false || file_put_contents($tmp, $out) === false) throw new RuntimeException('Cannot stage source.');
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($tmp), $lint, $status);
        unlink($tmp);
        if ($status !== 0) throw new RuntimeException("Syntax check failed: $path");
        $changed[$path] = $out;
    }
    foreach ($changed as $path => $source) {
        if (file_get_contents($root.DIRECTORY_SEPARATOR.$path) !== $originals[$path]) throw new RuntimeException("File changed during validation: $path");
    }
    $written = [];
    try {
        foreach ($changed as $path => $source) {
            $written[] = $path;
            if (file_put_contents($root.DIRECTORY_SEPARATOR.$path, $source) !== strlen($source)) throw new RuntimeException("Write failed: $path");
            echo "Updated: $path\n";
        }
    } catch (Throwable $e) {
        foreach ($written as $path) file_put_contents($root.DIRECTORY_SEPARATOR.$path, $originals[$path]);
        throw $e;
    }
    echo $changed ? "Done. Run the correspondence tests before committing.\n" : "Already applied. No file changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
