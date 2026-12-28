<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') { return; }
        Schema::table('subscription_orders', function (Blueprint $table): void {
            $table->boolean('immediate_tier_change')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') { return; }
        Schema::table('subscription_orders', function (Blueprint $table): void {
            $table->dropColumn('immediate_tier_change');
        });
    }
};
