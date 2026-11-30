<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('d365_typed_records', function (Blueprint $table): void {
            $table->dateTime('created_on')->nullable()->after('accounting_date');
            $table->dateTime('modified_on')->nullable()->after('created_on');
            $table->index(['entity_key', 'created_on']);
            $table->index(['entity_key', 'modified_on']);
        });
    }

    public function down(): void
    {
        Schema::table('d365_typed_records', function (Blueprint $table): void {
            $table->dropIndex(['entity_key', 'created_on']);
            $table->dropIndex(['entity_key', 'modified_on']);
            $table->dropColumn(['created_on', 'modified_on']);
        });
    }
};
