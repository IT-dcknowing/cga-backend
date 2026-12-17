<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Identifiants du dossier dans les applications Flow de DC-KNOWING (« Suivi des adhérents », décision 0025) :
 * RH Flow, Compta Flow et Sell Flow. Chacun désigne au plus un dossier par centre, puisque le lien d'accès
 * d'une application se demande par cet identifiant.
 */
return new class extends Migration
{
    private const COLUMNS = ['rhflow_id', 'comptaflow_id', 'sellflow_id'];

    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->string($column, 100)->nullable();
                $table->unique(['organization_id', $column]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                $table->dropUnique(['organization_id', $column]);
                $table->dropColumn($column);
            }
        });
    }
};
