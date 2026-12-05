<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        Schema::connection('mysql')->create('oidc_portal_memberships', function (Blueprint $table) {
            $table->id();
            $table->char('identity_key', 64)->index();
            $table->unsignedBigInteger('tenant_id');
            $table->string('portal', 16);
            $table->unsignedBigInteger('account_id');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            // A legacy account cannot belong to two different identities.
            $table->unique(['tenant_id', 'portal', 'account_id'], 'oidc_portal_account');
        });
    }

    public function down(): void
    {
        Schema::connection('mysql')->dropIfExists('oidc_portal_memberships');
    }
};
