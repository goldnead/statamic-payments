<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_withdrawals', function (Blueprint $table) {
            $table->boolean('confirmation_event_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('payment_withdrawals', fn (Blueprint $table) => $table->dropColumn('confirmation_event_pending'));
    }
};
