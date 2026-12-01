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
        Schema::create('cto_entry_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('cto_entry_id')->index();
            $table->uuid('office_order_id')->index();
            $table->decimal('hours', 6, 2);
            $table->timestamps();

            $table->foreign('cto_entry_id')->references('id')->on('cto_entries')->onDelete('cascade');
            $table->foreign('office_order_id')->references('id')->on('office_orders')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cto_entry_allocations');
    }
};
