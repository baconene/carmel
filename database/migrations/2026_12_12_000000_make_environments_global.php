<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Environments become an application-wide setting (Settings > Environments)
 * instead of belonging to the IWS tester, so any part of the app can call the
 * CCS environment the user is working against.
 *
 * - iws_environments  -> environments (iws_test_runs.iws_environment_id keeps its name)
 * - users.active_environment_id: the environment each user is currently using
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('iws_environments', 'environments');

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('active_environment_id')
                ->nullable()
                ->constrained('environments')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_environment_id');
        });

        Schema::rename('environments', 'iws_environments');
    }
};
