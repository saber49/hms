<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks workers who still use the office-generated initial password.
 *
 * SECURITY MODEL — enforcement is client-side on purpose: the worker app
 * reads the flag from the login response and forces a password change
 * before entering. App versions predating that flow simply ignore the
 * flag and keep working, so rolling this out can never lock a worker out
 * of a device that is already in the field. Only NEW workers created
 * after this column exists get the flag set; existing rows stay 0.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        if (!Schema::connection('tenant')->hasTable('mitarbeiter')) {
            return;
        }
        Schema::connection('tenant')->table('mitarbeiter', function (Blueprint $table) {
            if (!Schema::connection('tenant')->hasColumn('mitarbeiter', 'must_change_password')) {
                $table->tinyInteger('must_change_password')->default(0)->after('app_zugang');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::connection('tenant')->hasTable('mitarbeiter')) {
            return;
        }
        Schema::connection('tenant')->table('mitarbeiter', function (Blueprint $table) {
            if (Schema::connection('tenant')->hasColumn('mitarbeiter', 'must_change_password')) {
                $table->dropColumn('must_change_password');
            }
        });
    }
};
