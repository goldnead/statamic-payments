<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->boolean('event_pending')->default(false);
            $table->unsignedInteger('booked_cent')->nullable();
            $table->timestamp('reversed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', fn (Blueprint $table) => $table->dropColumn(['event_pending', 'booked_cent', 'reversed_at']));
    }
};
