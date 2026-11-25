<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('letter_sequences', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary();
            $table->unsignedBigInteger('last_number')->default(0);
        });
        Schema::create('letters', function (Blueprint $table) {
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
        Schema::create('letter_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('kind', 8);
            $table->unique(['letter_id', 'user_id']);
        });
        Schema::create('letter_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unique(['letter_id', 'user_id']);
            $table->index(['user_id', 'archived_at', 'read_at']);
        });
        Schema::create('letter_referrals', function (Blueprint $table) {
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
        Schema::create('letter_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->cascadeOnDelete();
            $table->string('path')->unique();
            $table->string('name');
            $table->unsignedBigInteger('size');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('letter_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['letter_id', 'version']);
        });
        Schema::create('letter_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('letter_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 32);
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['letter_id', 'id']);
        });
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
