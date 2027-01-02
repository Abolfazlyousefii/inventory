<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use App\Services\Correspondence\AttachmentStorage;
use Aws\Command;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use Tests\TestCase;

class CorrespondenceStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $sender;
    private User $recipient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.messenger_s3.bucket'=>'private-mail', 'filesystems.disks.arvan.bucket'=>'public-files']);
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('messenger_s3');
        $this->sender = $this->person();
        $this->recipient = $this->person(['manager_id'=>$this->sender->id, 'organization_level'=>'staff']);
        $this->actingAs($this->sender);
    }

    private function person(array $overrides = []): User
    {
        return User::factory()->create($overrides + [
            'organization_level'=>'department_manager', 'department'=>'واحد آزمایشی',
            'show_in_organization_chart'=>true, 'is_active'=>true, 'can_access_erp'=>true,
        ]);
    }

    private function payload(array $files, string $intent = 'send'): array
    {
        return ['submission_key'=>(string) Str::uuid(), 'intent'=>$intent,
            'subject'=>'آزمون پیوست', 'body'=>'متن آزمایشی', 'priority'=>'normal',
            'to'=>[$this->recipient->id], 'attachments'=>$files];
    }

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('رسید.pdf', "%PDF-1.4\nReceipt\n%%EOF");
    }

    private function cloudOutage(): void
    {
        $transport = new RequestException('cURL error 60: test certificate', new Request('PUT', 'https://example.invalid'));
        $sdk = new S3Exception('Connection failed', new Command('PutObject'), [], $transport);
        $cloud = Mockery::mock(FilesystemAdapter::class);
        $cloud->shouldReceive('putFileAs')->once()->andThrow(UnableToWriteFile::atLocation('test', '', $sdk));
        $cloud->shouldReceive('delete')->andReturn(true);
        Storage::set('messenger_s3', $cloud);
    }

    public function test_tls_failure_saves_private_files_with_same_access_and_retries_cloud_for_next_letter(): void
    {
        $this->cloudOutage();
        $this->post('/correspondence', $this->payload([$this->receipt(), $this->receipt()]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $letter = Letter::sole();
        $this->assertNotNull($letter->sent_at);
        $this->assertCount(2, $letter->attachments);
        foreach ($letter->attachments as $file) {
            $this->assertStringStartsWith('correspondence/private/', $file->path);
            Storage::disk('local')->assertExists($file->path);
            Storage::disk('public')->assertMissing($file->path);
            // Flysystem reads POSIX mode bits, which are not exposed by Windows.
            if (PHP_OS_FAMILY !== 'Windows') {
                $this->assertSame('private', Storage::disk('local')->getVisibility($file->path));
            }
        }

        Storage::fake('messenger_s3');
        $this->post('/correspondence', $this->payload([$this->receipt()]))->assertSessionHasNoErrors();
        $next = Letter::whereKeyNot($letter->id)->sole()->attachments()->sole();
        $this->assertStringStartsWith(AttachmentStorage::PREFIX, $next->path);
        Storage::disk('messenger_s3')->assertExists($next->path);
        $file = $letter->attachments->first();
        $url = route('correspondence.download', [$letter, $file->id]);
        $this->actingAs($this->person(['organization_level'=>'staff']))->get($url)->assertForbidden();
        $result = $this->actingAs($this->recipient)->get($url)->assertOk()->assertDownload()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        // The first filename is the ASCII fallback. Check the UTF-8 filename used by browsers.
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode('رسید.pdf'), $result->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->assertSame("%PDF-1.4\nReceipt\n%%EOF", $result->streamedContent());
    }

    public function test_form_preserves_input_and_no_letter_is_committed_when_both_stores_fail(): void
    {
        $this->cloudOutage();
        $local = Mockery::mock(FilesystemAdapter::class);
        $local->shouldReceive('putFileAs')->twice()->andReturnUsing(
            fn ($dir, $file, $name) => "$dir/$name", fn () => false
        );
        $local->shouldReceive('size')->once()->andReturn(strlen("%PDF-1.4\nReceipt\n%%EOF"));
        $local->shouldReceive('delete')->twice()->andReturn(true);
        Storage::set('local', $local);

        $payload = $this->payload([$this->receipt(), $this->receipt()]);
        $this->from('/correspondence/create')->post('/correspondence', $payload)
            ->assertRedirect('/correspondence/create')->assertSessionHasErrors('attachments')
            ->assertSessionHasInput('body', $payload['body'])->assertSessionHasInput('to', $payload['to'])
            ->assertSessionHasInput('submission_key', $payload['submission_key'])
            ->assertSessionHasInput('subject', $payload['subject']);
        $this->assertDatabaseCount('letters', 0);
        $this->assertDatabaseCount('letter_attachments', 0);
        $this->get('/correspondence/create')->assertOk()->assertSee('پیوست ذخیره نشد')
            ->assertSee($payload['body'])->assertDontSee('cURL error');
    }

    public function test_deleting_draft_removes_fallback_file_and_validation_does_not_leave_orphans(): void
    {
        $this->cloudOutage();
        $this->post('/correspondence', $this->payload([$this->receipt()], 'draft'))->assertSessionHasNoErrors();
        $draft = Letter::sole();
        $key = $draft->attachments()->sole()->path;
        $this->delete(route('correspondence.destroy', $draft))->assertRedirect();
        Storage::disk('local')->assertMissing($key);

        $this->cloudOutage();
        $this->post('/correspondence', ['to'=>[$this->sender->id]] + $this->payload([$this->receipt()]))
            ->assertSessionHasErrors('to');
        $this->assertSame([], Storage::disk('local')->allFiles('correspondence/private'));
        $this->assertDatabaseCount('letters', 0);
    }

    public function test_invalid_private_bucket_never_falls_back_or_writes_to_public_disk(): void
    {
        config(['filesystems.disks.messenger_s3.bucket'=>'public-files']);
        $this->post('/correspondence', $this->payload([$this->receipt()]))->assertSessionHasErrors('attachments');
        $this->assertDatabaseCount('letters', 0);
        foreach (['public', 'local', 'messenger_s3'] as $name) {
            $this->assertSame([], Storage::disk($name)->allFiles());
        }
    }

    public function test_private_key_cannot_point_to_a_legacy_cloud_or_unrelated_local_file(): void
    {
        foreach (['correspondence/private/../legacy.pdf', 'correspondence/private/not-a-uuid',
            'correspondence/private/nested/'.Str::uuid(), 'correspondence/s3/../'.Str::uuid(),
            'correspondence/..', 'correspondence/private/'.Str::uuid().'.php'] as $path) {
            try {
                AttachmentStorage::diskFor($path);
                $this->fail('Invalid attachment path was accepted.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('Invalid', $error->getMessage());
            }
        }
    }

    public function test_old_cloud_file_in_outage_remains_authorized_and_returns_retry_message_without_debug_details(): void
    {
        $this->post('/correspondence', $this->payload([$this->receipt()]))->assertSessionHasNoErrors();
        $letter = Letter::sole();
        $key = $letter->attachments()->sole();
        $url = route('correspondence.download', [$letter, $key->id]);
        $cloud = Mockery::mock(FilesystemAdapter::class);
        $cloud->shouldReceive('exists')->once()->andReturn(true);
        $cloud->shouldReceive('readStream')->once()->andThrow(new \RuntimeException('sensitive message'));
        Storage::set('messenger_s3', $cloud);
        $this->actingAs($this->person(['organization_level'=>'staff']))->get($url)->assertForbidden();
        $this->actingAs($this->recipient)->get($url)->assertStatus(503)->assertHeader('Retry-After','60')
            ->assertSee('دریافت پیوست')->assertDontSee('sensitive message');
        $this->assertSame($key->path, $key->fresh()->path);
    }
}
