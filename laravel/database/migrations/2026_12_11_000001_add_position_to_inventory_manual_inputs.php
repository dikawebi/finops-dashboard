<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_manual_inputs', function (Blueprint $table): void {
            $table->string('position', 10)->nullable()->after('location');
        });

        DB::table('inventory_manual_inputs')->whereNull('position')
            ->whereIn('location', ['kunz', 'transitPort', 'transitKunz', 'transitBuaWp', 'transitBuaPort', 'transitWpPort'])
            ->update(['position' => 'before']);
        DB::table('inventory_manual_inputs')->whereNull('position')->update(['position' => 'after']);
    }

    public function down(): void
    {
        Schema::table('inventory_manual_inputs', function (Blueprint $table): void {
            $table->dropColumn('position');
        });
    }
};
