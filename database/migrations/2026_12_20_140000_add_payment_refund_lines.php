<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->json('lines')->nullable();
        });

        // One outstanding provider request per payment, including uncertain timeouts.
        Schema::create('payment_refund_requests', function (Blueprint $table) {
            $table->foreignId('payment_id')->primary();
            $table->uuid('token')->unique();
            $table->string('reference', 191)->nullable();
            $table->unsignedInteger('amount_cent');
            $table->json('lines');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refund_requests');
        Schema::table('payment_refunds', fn (Blueprint $table) => $table->dropColumn('lines'));
    }
};
