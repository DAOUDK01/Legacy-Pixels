<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Media domain (specification section 18): the upload broker persists the verified offset together
 * with the running SHA-256 state of the bytes it has acknowledged, so an interrupted upload resumes
 * without re-reading the spool.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upload_intents', function (Blueprint $t) {
            $t->text('hash_state')->nullable(); // serialized running SHA-256 context of the acknowledged bytes
            // Development only: chunks were declared as byte ranges (mock-style client), no real bytes were sent.
            $t->boolean('synthetic')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('upload_intents', function (Blueprint $t) {
            $t->dropColumn(['hash_state', 'synthetic']);
        });
    }
};
