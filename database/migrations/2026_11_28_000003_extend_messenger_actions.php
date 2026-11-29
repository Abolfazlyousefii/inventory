<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // MySQL DDL commits independently: a previous attempt can leave tables behind.
        // Require the earlier migrations before making any schema changes.
        if (! Schema::hasTable('messenger_messages') || ! Schema::hasColumns('messenger_messages', ['recipient_id', 'image_key', 'image_mime', 'image_size', 'image_width', 'image_height', 'image_hash'])) {
            throw new RuntimeException('Run messenger migrations 000001 and 000002 before 000003.');
        }

        $this->createIfMissing('messenger_groups', ['id', 'name', 'created_at', 'updated_at'], function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamps();
        });
        $this->createIfMissing('messenger_group_members', ['group_id', 'user_id', 'is_admin', 'joined_after_id'], function (Blueprint $table) {
            $table->foreignId('group_id')->constrained('messenger_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('is_admin')->default(false);
            $table->unsignedBigInteger('joined_after_id')->default(0);
            $table->primary(['group_id', 'user_id']);
            $table->index(['user_id', 'group_id']);
        });
        $recipient = collect(Schema::getColumns('messenger_messages'))->firstWhere('name', 'recipient_id');
        if (! $recipient['nullable']) {
            Schema::table('messenger_messages', fn (Blueprint $table) => $table->unsignedBigInteger('recipient_id')->nullable()->change());
        }
        if (! Schema::hasColumn('messenger_messages', 'group_id')) {
            Schema::table('messenger_messages', fn (Blueprint $table) => $table->foreignId('group_id')->nullable()->constrained('messenger_groups')->restrictOnDelete());
        }
        // Also resume if MySQL created the column but not the foreign key.
        if (! collect(Schema::getForeignKeys('messenger_messages'))->contains(fn (array $key) => $key['columns'] === ['group_id'] && $key['foreign_table'] === 'messenger_groups')) {
            Schema::table('messenger_messages', fn (Blueprint $table) => $table->foreign('group_id')->references('id')->on('messenger_groups')->restrictOnDelete());
        }
        $columns = [
            'edited_at' => fn (Blueprint $table) => $table->timestamp('edited_at')->nullable(),
            'deleted_at' => fn (Blueprint $table) => $table->timestamp('deleted_at')->nullable(),
            'revision' => fn (Blueprint $table) => $table->unsignedInteger('revision')->default(0),
            'send_hash' => fn (Blueprint $table) => $table->string('send_hash', 64)->nullable(),
        ];
        foreach ($columns as $name => $definition) {
            if (! Schema::hasColumn('messenger_messages', $name)) {
                Schema::table('messenger_messages', $definition);
            }
        }
        if (! Schema::hasIndex('messenger_messages', 'messenger_messages_group_id_id_index')) {
            Schema::table('messenger_messages', fn (Blueprint $table) => $table->index(['group_id', 'id']));
        }
        $this->createIfMissing('messenger_group_reads', ['message_id', 'user_id', 'read_at'], function (Blueprint $table) {
            $table->foreignId('message_id')->constrained('messenger_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('read_at');
            $table->primary(['message_id', 'user_id']);
            $table->index(['user_id', 'message_id']);
        });
        $this->createIfMissing('messenger_profiles', ['user_id', 'display_name', 'image_key', 'image_mime', 'image_size', 'created_at', 'updated_at'], function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('display_name', 100)->nullable();
            $table->string('image_key')->nullable();
            $table->string('image_mime', 32)->nullable();
            $table->unsignedInteger('image_size')->nullable();
            $table->timestamps();
        });
    }

    private function createIfMissing(string $name, array $columns, callable $definition): void
    {
        if (! Schema::hasTable($name)) {
            Schema::create($name, $definition);
        } elseif (! Schema::hasColumns($name, $columns)) {
            // Do not silently accept an unknown/incompatible table or discard data.
            throw new RuntimeException("Existing {$name} has an unexpected schema; inspect it before retrying.");
        }
    }

    public function down(): void
    {
        // Never silently discard group history or edited/deleted message state.
        if (DB::table('messenger_groups')->exists() || DB::table('messenger_profiles')->exists() || DB::table('messenger_messages')->where('revision', '>', 0)->exists()) {
            throw new RuntimeException('Back up and explicitly resolve messenger extension data before rolling back.');
        }
        Schema::dropIfExists('messenger_profiles');
        Schema::dropIfExists('messenger_group_reads');
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->dropIndex(['group_id', 'id']);
            $table->dropConstrainedForeignId('group_id');
            $table->dropColumn(['edited_at', 'deleted_at', 'revision', 'send_hash']);
            $table->unsignedBigInteger('recipient_id')->nullable(false)->change();
        });
        Schema::dropIfExists('messenger_group_members');
        Schema::dropIfExists('messenger_groups');
    }
};
