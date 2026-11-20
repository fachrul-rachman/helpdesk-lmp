<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_archives', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email', 254);
            $table->string('period', 10);
            $table->timestamp('start_at');
            $table->timestamp('until_at');
            $table->string('status', 20)->default('pending');
            $table->string('email_status', 20)->default('pending');
            $table->unsignedBigInteger('message_count')->default(0);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'idx_messages_archive_period');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('idx_messages_archive_period');
        });
        Schema::dropIfExists('conversation_archives');
    }
};
