<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('writer_anniversary_posts', function (Blueprint $table): void {
            $table->foreignId('product_id')->nullable()->after('agent_id')->constrained()->nullOnDelete();
            $table->text('product_title')->nullable()->after('writer_name');
            $table->text('product_url')->nullable()->after('product_title');
        });
    }

    public function down(): void
    {
        Schema::table('writer_anniversary_posts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn(['product_title', 'product_url']);
        });
    }
};
