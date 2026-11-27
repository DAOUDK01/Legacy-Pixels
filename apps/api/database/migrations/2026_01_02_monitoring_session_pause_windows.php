<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closed pause windows of a tracking session ([{from, to}], RFC 3339 UTC). The window that is still
 * open is `paused_at`. They let the server reject evidence that claims a time inside a pause even
 * when it is uploaded after the session resumed (specification sections 10-12, AC05).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracking_sessions', function (Blueprint $t) {
            $t->json('pause_windows')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tracking_sessions', function (Blueprint $t) {
            $t->dropColumn('pause_windows');
        });
    }
};
