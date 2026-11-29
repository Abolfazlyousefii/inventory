<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // MySQL DDL can survive a failed migration. Validate existing tables
        // before creating any missing ones; do not reconstruct official history.
        $expected = [
            'letter_sequences' => ['year', 'last_number'],
            'letters' => ['id', 'sender_id', 'submission_key', 'number', 'subject', 'body', 'priority', 'due_at', 'sent_at', 'closed_at', 'related_letter_id', 'relation_type', 'created_at', 'updated_at'],
            'letter_recipients' => ['id', 'letter_id', 'user_id', 'kind'],
            'letter_mailboxes' => ['id', 'letter_id', 'user_id', 'read_at', 'archived_at', 'status'],
            'letter_referrals' => ['id', 'letter_id', 'parent_referral_id', 'from_user_id', 'to_user_id', 'note', 'result', 'status', 'due_at', 'created_at', 'updated_at'],
            'letter_attachments' => ['id', 'letter_id', 'path', 'name', 'size', 'removed_at', 'created_at', 'updated_at'],
            'letter_versions' => ['id', 'letter_id', 'user_id', 'version', 'snapshot', 'created_at'],
            'letter_events' => ['id', 'letter_id', 'user_id', 'type', 'data', 'created_at'],
        ];
        $missing = [];
        foreach ($expected as $table => $columns) {
            if (!Schema::hasTable($table)) {
                $missing[] = $table;
            } elseif (!Schema::hasColumns($table, $columns)) {
                throw new RuntimeException('Unexpected correspondence schema in '.$table.'; recovery refused.');
            }
        }
        if ($missing !== []) {
            foreach (array_keys($expected) as $table) {
                if ($table !== 'letter_sequences' && Schema::hasTable($table) && DB::table($table)->exists()) {
                    throw new RuntimeException('Correspondence has existing letters or history; recovery refused because tables are missing: '.implode(', ', $missing).'. Restore or reconcile the missing history before continuing.');
                }
            }
        }

        $this->createMissing('letter_sequences', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary();
            $table->unsignedBigInteger('last_number')->default(0);
        });
        $this->createMissing('letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submission_key');
            $table->string('number', 40)->nullable()->unique();
            $table->string('subject', 255)->default('');
            $table->longText('body')->nullable();
            $table->string('priority', 16)->default('normal');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('related_letter_id')->nullable()->constrained('letters')->restrictOnDelete();
            $table->string('relation_type', 16)->nullable();
            $table->timestamps();
            $table->unique(['sender_id', 'submission_key']);
            $table->index(['sent_at', 'due_at']);
        });
        $this->createMissing('letter_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 8);
            $table->unique(['letter_id', 'user_id']);
        });
        $this->createMissing('letter_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unique(['letter_id', 'user_id']);
            $table->index(['user_id', 'archived_at', 'read_at']);
        });
        $this->createMissing('letter_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('parent_referral_id')->nullable()->constrained('letter_referrals')->restrictOnDelete();
            $table->foreignId('from_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->restrictOnDelete();
            $table->text('note');
            $table->text('result')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('due_at')->nullable();
            $table->timestamps();
            $table->index(['to_user_id', 'status', 'due_at']);
        });
        $this->createMissing('letter_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->cascadeOnDelete();
            $table->string('path')->unique();
            $table->string('name');
            $table->unsignedBigInteger('size');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
        $this->createMissing('letter_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['letter_id', 'version']);
        });
        $this->createMissing('letter_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 32);
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['letter_id', 'id']);
        });
    }

    private function createMissing(string $table, \Closure $definition): void
    {
        if (!Schema::hasTable($table)) {
            Schema::create($table, $definition);
        }
    }

    public function down(): void
    {
        if (DB::table('letters')->exists()) {
            throw new RuntimeException('Correspondence contains records; rollback refused to preserve official history.');
        }
        foreach (['letter_events', 'letter_versions', 'letter_attachments', 'letter_referrals', 'letter_mailboxes', 'letter_recipients', 'letters', 'letter_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
