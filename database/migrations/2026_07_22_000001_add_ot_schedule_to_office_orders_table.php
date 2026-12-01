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
            $table->date('ot_start_date')->nullable()->after('valid_until');
            $table->date('ot_end_date')->nullable()->after('ot_start_date');
            $table->string('ot_start_time', 10)->nullable()->after('ot_end_date');
            $table->string('ot_end_time', 10)->nullable()->after('ot_start_time');
            $table->unsignedInteger('break_minutes')->default(0)->after('ot_end_time');
            $table->boolean('is_holiday')->default(false)->after('break_minutes');
            $table->decimal('estimated_cto_hours', 8, 2)->nullable()->after('is_holiday');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('office_orders', function (Blueprint $table) {
            $table->dropColumn([
                'ot_start_date',
                'ot_end_date',
                'ot_start_time',
                'ot_end_time',
                'break_minutes',
                'is_holiday',
                'estimated_cto_hours',
            ]);
        });
    }
};
