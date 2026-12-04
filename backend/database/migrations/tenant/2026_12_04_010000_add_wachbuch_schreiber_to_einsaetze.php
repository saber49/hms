<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasColumn('einsaetze', 'wachbuch_schreiber')) {
            $schema->table('einsaetze', fn (Blueprint $table) => $table->string('wachbuch_schreiber', 10)->nullable());
        }
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('einsaetze', fn (Blueprint $table) => $table->dropColumn('wachbuch_schreiber'));
    }
};
