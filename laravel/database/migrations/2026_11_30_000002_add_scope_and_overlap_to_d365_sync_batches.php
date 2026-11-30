<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('d365_sync_batches', function (Blueprint $table): void {
            $table->string('date_scope', 24)->nullable();
            $table->timestamp('overlap_since')->nullable();
            $table->unsignedInteger('overlap_rows')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('d365_sync_batches', function (Blueprint $table): void {
            $table->dropColumn(['date_scope', 'overlap_since', 'overlap_rows']);
        });
    }
};
