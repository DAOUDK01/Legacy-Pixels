<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A submission may carry links (for example a Figma, Behance or cloud folder URL) next to or instead
 * of uploaded files. Stored as a JSON list of {id, url, label}; frozen with the version on submit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $t) {
            $t->json('links')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $t) {
            $t->dropColumn('links');
        });
    }
};
