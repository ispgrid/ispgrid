<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many customers were online on each NAS every 5 minutes, kept for 7 days, for the dashboard's 24-hour charts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('nas_id');
            $table->dateTime('taken_at');
            $table->unsignedInteger('online');
            $table->foreign('nas_id')->references('id')->on('nas')->cascadeOnDelete();
            $table->index(['taken_at', 'nas_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_snapshots');
    }
};
