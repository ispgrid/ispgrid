<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a NAS was last heard and since when it counts as down (nas:check-down). FreeRADIUS reads neither column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nas', function (Blueprint $table) {
            $table->dateTime('last_heard_at')->nullable()->after('require_message_auth');
            $table->dateTime('down_since')->nullable()->after('last_heard_at');
        });
    }

    public function down(): void
    {
        Schema::table('nas', function (Blueprint $table) {
            $table->dropColumn(['last_heard_at', 'down_since']);
        });
    }
};
