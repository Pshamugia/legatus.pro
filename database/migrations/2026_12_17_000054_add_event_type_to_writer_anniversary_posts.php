<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('writer_anniversary_posts', function (Blueprint $table): void {
            $table->string('event_type', 16)->default('birth')->after('writer_name');
            $table->integer('event_year')->nullable()->after('event_type');
            $table->unsignedInteger('years_ago')->nullable()->after('event_year');
        });
    }

    public function down(): void
    {
        Schema::table('writer_anniversary_posts', function (Blueprint $table): void {
            $table->dropColumn(['event_type', 'event_year', 'years_ago']);
        });
    }
};
