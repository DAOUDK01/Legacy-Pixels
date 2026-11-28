<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional email + password sign-in (used where no identity provider is configured, e.g. the
 * cPanel deployment). Only a bcrypt/argon hash is stored; repeated failures lock the account briefly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('password')->nullable();
            $t->timestampTz('password_changed_at')->nullable();
            $t->unsignedSmallInteger('failed_logins')->default(0);
            $t->timestampTz('locked_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['password', 'password_changed_at', 'failed_logins', 'locked_until']);
        });
    }
};
