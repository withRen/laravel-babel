<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bibliotheques', function (Blueprint $table) {
            // `en_ligne` vu par l'annuaire : le pair s'est annoncé il y a moins de 15 minutes. Nul = jamais renseigné.
            $table->boolean('en_ligne_annuaire')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bibliotheques', function (Blueprint $table) {
            $table->dropColumn('en_ligne_annuaire');
        });
    }
};
