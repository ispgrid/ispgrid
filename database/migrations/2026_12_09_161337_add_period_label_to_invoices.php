<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The label an invoice prints next to its period (Billing settings, empty: Bill period). Stored on each invoice like
 * its title, so changing the setting leaves issued invoices as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('period_label', 20)->nullable()->after('period_to');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('period_label');
        });
    }
};
