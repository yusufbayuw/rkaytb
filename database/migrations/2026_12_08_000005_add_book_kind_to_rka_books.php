<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('rka_books', fn (Blueprint $table) =>
            $table->string('kind', 20)->default('closing'));
    }

    public function down(): void
    {
        if (DB::table('rka_books')->where('kind', 'planning')->exists()) {
            throw new RuntimeException('Rollback ditolak: jenis dokumen RKA perencanaan tidak boleh hilang.');
        }
        Schema::table('rka_books', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
