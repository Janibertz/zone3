<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Zweiter Faktor für den Admin-Bereich (22.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('admin_mfa_secret')->nullable();
            $table->timestamp('admin_mfa_confirmed_at')->nullable();
            $table->unsignedBigInteger('admin_mfa_last_step')->nullable();
            $table->text('admin_mfa_recovery_codes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['admin_mfa_secret', 'admin_mfa_confirmed_at', 'admin_mfa_last_step', 'admin_mfa_recovery_codes']);
        });
    }
};
