<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $s = Schema::connection('tenant');
        if (!$s->hasTable('qm_terminal_zugaenge')) {
            $s->create('qm_terminal_zugaenge', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('terminal_id');
                $t->string('dienst_nr', 10);
                $t->string('pin_hash')->nullable();
                $t->boolean('aktiv')->default(true);
                $t->unsignedInteger('created_by')->nullable();
                $t->timestamps();
                $t->unique(['terminal_id', 'dienst_nr'], 'qm_tzugang_terminal_dn_unique');
                $t->index('terminal_id', 'qm_tzugang_terminal_idx');
            });
        }
        // Move the original single-leader credential into the new table. The
        // hash is copied, so an already issued leader PIN keeps working and
        // no office action or re-login is required for the cutover.
        if ($s->hasColumn('qm_terminals', 'leitung_dienst_nr')) {
            foreach (DB::connection('tenant')->table('qm_terminals')
                ->where('betriebsart', 'objektbuch')->whereNotNull('leitung_dienst_nr')->get() as $t) {
                $exists = DB::connection('tenant')->table('qm_terminal_zugaenge')
                    ->where('terminal_id', $t->id)->where('dienst_nr', $t->leitung_dienst_nr)->exists();
                if (!$exists) {
                    DB::connection('tenant')->table('qm_terminal_zugaenge')->insert([
                        'terminal_id' => $t->id, 'dienst_nr' => $t->leitung_dienst_nr,
                        'pin_hash' => $t->pin_hash, 'aktiv' => 1, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                // Open Objektbuch sessions carry no dienst_nr yet — there was
                // exactly one possible writer, so attribute them to him.
                DB::connection('tenant')->table('qm_terminal_sitzungen')
                    ->where('terminal_id', $t->id)->whereNull('ende')->whereNull('dienst_nr')
                    ->update(['dienst_nr' => $t->leitung_dienst_nr]);
            }
        }
    }

    public function down(): void
    {
        // Leader credentials and session attribution must not be dropped by a rollback.
        throw new RuntimeException('Teamleitungs-Zugänge bleiben erhalten. Rollback nur nach manueller Prüfung.');
    }
};
