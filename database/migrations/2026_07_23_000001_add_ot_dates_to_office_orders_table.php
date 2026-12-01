<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('office_orders', function (Blueprint $table) {
            $table->string('ot_schedule_mode', 30)->default('consecutive')->after('ot_end_date');
            $table->json('ot_dates')->nullable()->after('ot_schedule_mode');
            $table->json('ot_holiday_dates')->nullable()->after('is_holiday');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('office_orders', function (Blueprint $table) {
            $table->dropColumn([
                'ot_schedule_mode',
                'ot_dates',
                'ot_holiday_dates',
            ]);
        });
    }
};
