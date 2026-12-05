<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection('tenant')->table('qm_objekt_einstellungen', function (Blueprint $table) {
            $table->string('wb_standard_frueh', 10)->nullable();
            $table->string('wb_standard_abend', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('qm_objekt_einstellungen', fn (Blueprint $table) =>
            $table->dropColumn(['wb_standard_frueh', 'wb_standard_abend']));
    }
};
