<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $s = Schema::connection('tenant');
        $s->table('qm_terminals', function (Blueprint $t) use ($s) {
            if (!$s->hasColumn('qm_terminals', 'betriebsart')) $t->string('betriebsart', 20)->default('schicht');
            if (!$s->hasColumn('qm_terminals', 'leitung_dienst_nr')) $t->string('leitung_dienst_nr', 10)->nullable();
            if (!$s->hasColumn('qm_terminals', 'kontext_version')) $t->unsignedInteger('kontext_version')->default(1);
            if (!$s->hasColumn('qm_terminals', 'objektbuch_ab')) $t->timestamp('objektbuch_ab')->nullable();
        });
        if (!$s->hasColumn('qm_wb_blaetter', 'objektbuch_tag')) {
            $s->table('qm_wb_blaetter', function (Blueprint $t) {
                $t->date('objektbuch_tag')->nullable();
            });
        }
        if (!$s->hasIndex('qm_wb_blaetter', 'qm_objektbuch_tag_unique')) {
            $s->table('qm_wb_blaetter', function (Blueprint $t) {
                $t->unique(['obj_id', 'objektbuch_tag'], 'qm_objektbuch_tag_unique');
            });
        }
    }

    public function down(): void
    {
        // Never drop shared books or their uniqueness boundary on a rollback.
        throw new RuntimeException('Objektbuch-Daten bleiben erhalten. Rollback nur nach manueller Prüfung.');
    }
};
