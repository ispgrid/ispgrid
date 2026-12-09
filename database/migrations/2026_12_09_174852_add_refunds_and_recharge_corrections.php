<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money returned to a customer against an invoice (Correct recharge, when the corrected recharge costs less than was
 * paid), and on a recharge the one it corrected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('payment_method_id')->constrained();
            $table->decimal('amount', 13, 3);
            $table->string('reference', 100)->nullable();
            $table->string('note')->nullable();
            $table->dateTime('refunded_at');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->timestamps();
            $table->index(['account_id', 'refunded_at']);
            $table->index('refunded_at');
        });

        Schema::table('recharges', function (Blueprint $table) {
            $table->foreignId('corrects_id')->nullable()->after('invoice_id')->constrained('recharges');
        });
    }

    public function down(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corrects_id');
        });

        Schema::dropIfExists('refunds');
    }
};
