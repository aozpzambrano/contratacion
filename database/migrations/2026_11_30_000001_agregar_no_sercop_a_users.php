<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Numero del certificado SERCOP del usuario: texto de 10 a 15 caracteres (opcional). */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('no_sercop', 15)->nullable();
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_no_sercop_largo CHECK (no_sercop IS NULL OR length(no_sercop) BETWEEN 10 AND 15)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_no_sercop_largo');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('no_sercop');
        });
    }
};
