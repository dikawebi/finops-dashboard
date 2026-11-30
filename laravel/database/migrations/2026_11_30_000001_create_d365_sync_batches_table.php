<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('d365_sync_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('trigger', 20)->default('manual')->index();
            $table->string('entity_key', 64)->default('all');
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->string('status', 20)->default('queued')->index();
            $table->string('writeback_status', 20)->nullable();
            $table->text('writeback_message')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['date_from', 'status']);
        });

        Schema::table('d365_sync_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('batch_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('d365_sync_logs', function (Blueprint $table): void {
            $table->dropIndex(['batch_id']);
            $table->dropColumn('batch_id');
        });
        Schema::dropIfExists('d365_sync_batches');
    }
};
