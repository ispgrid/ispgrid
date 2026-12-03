<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp through WAHA: a rule's other wordings and its attach switch, what a message is about (so the PDF is
 * rendered at send time, never stored), and the one WhatsApp session's state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_rules', function (Blueprint $table) {
            $table->json('other_texts')->nullable()->after('approved_text');
            $table->boolean('attach_document')->default(true)->after('other_texts');
        });

        Schema::table('notification_log', function (Blueprint $table) {
            $table->foreignId('recharge_id')->nullable()->after('account_id')->constrained()->nullOnDelete();
            $table->json('payment_ids')->nullable()->after('recharge_id');
            $table->boolean('scheduled')->default(false)->after('payment_ids');
        });

        Schema::create('waha_status', function (Blueprint $table) {
            $table->id();
            $table->string('status', 30)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('push_name', 100)->nullable();
            $table->boolean('reachable')->default(true);
            $table->dateTime('down_since')->nullable();
            $table->dateTime('limited_until')->nullable();
            $table->string('limited_kind', 20)->nullable();
            $table->dateTime('last_checked_at')->nullable();
            $table->dateTime('last_sent_at')->nullable();
            $table->unsignedSmallInteger('next_gap_seconds')->default(30);
            $table->text('webhook_secret')->nullable();
            $table->boolean('alerted_down')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waha_status');

        Schema::table('notification_log', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recharge_id');
            $table->dropColumn(['payment_ids', 'scheduled']);
        });

        Schema::table('notification_rules', function (Blueprint $table) {
            $table->dropColumn(['other_texts', 'attach_document']);
        });
    }
};
