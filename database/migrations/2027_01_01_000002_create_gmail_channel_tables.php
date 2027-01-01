<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('gmail_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('channel_connection_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('google_subject')->unique();
            $table->text('credentials');
            $table->text('cursor')->nullable();
            $table->timestamp('enabled_at');
            $table->timestamps();
        });
        Schema::create('gmail_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gmail_account_id')->constrained()->cascadeOnDelete();
            $table->string('call_key', 64);
            $table->string('tool');
            $table->string('status')->default('ready');
            $table->longText('payload');
            $table->timestamps();
            $table->unique(['gmail_account_id', 'call_key']);
        });
        Schema::create('gmail_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gmail_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id');
            $table->string('thread_id');
            $table->foreignId('conversation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('status')->default('received');
            $table->string('reply_id')->nullable();
            $table->text('reply')->nullable();
            $table->timestamps();
            $table->unique(['gmail_account_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gmail_events');
        Schema::dropIfExists('gmail_calls');
        Schema::dropIfExists('gmail_accounts');
    }
};
