<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('writer_anniversary_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agent_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('posting_time', 5)->default('10:00');
            $table->string('timezone', 64)->default('Asia/Tbilisi');
            $table->timestamp('last_attempted_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('writer_anniversary_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('writer_anniversary_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->date('anniversary_date');
            $table->string('provider', 32);
            $table->string('status', 24)->default('queued');
            $table->string('wikidata_id', 32);
            $table->text('writer_name');
            $table->integer('birth_year');
            $table->integer('death_year')->nullable();
            $table->text('quote');
            $table->string('quote_language', 16)->nullable();
            $table->text('quote_source_url');
            $table->text('quote_source_title');
            $table->text('biography_source_url');
            $table->text('image_url')->nullable();
            $table->text('image_source_url')->nullable();
            $table->text('image_license')->nullable();
            $table->text('image_creator')->nullable();
            $table->text('card_url');
            $table->longText('caption');
            $table->string('provider_post_id')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('failure_reason')->nullable();
            $table->json('source_payload')->nullable();
            $table->timestamps();

            $table->unique(
                ['writer_anniversary_schedule_id', 'anniversary_date', 'provider'],
                'writer_anniversary_provider_date_unique'
            );
            $table->index(['status', 'anniversary_date']);
            $table->index(['agent_id', 'wikidata_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('writer_anniversary_posts');
        Schema::dropIfExists('writer_anniversary_schedules');
    }
};
