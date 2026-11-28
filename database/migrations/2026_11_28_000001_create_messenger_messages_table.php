<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('messenger_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->uuid('client_id');
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['sender_id', 'client_id'], 'messenger_sender_client_unique');
            $table->index(['sender_id', 'recipient_id', 'id'], 'messenger_sender_peer');
            $table->index(['recipient_id', 'sender_id', 'id'], 'messenger_recipient_peer');
            $table->index(['recipient_id', 'read_at', 'sender_id'], 'messenger_unread');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messenger_messages');
    }
};
