<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A pre-release transfer may have been edited on the legacy side since copying.
        // Do not silently infer a safe cutover from a historic audit event.
        if (DB::table('rka_audit_events')->where('action', 'budget.legacy_imported')->exists()) {
            throw new RuntimeException('Ditemukan transfer legacy sebelum penguncian tersedia. Rekonsiliasi salinan dan sumber terlebih dahulu; jangan mengaktifkan cutover otomatis.');
        }
        Schema::create('rka_legacy_cutovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_unit_id')->constrained('units')->restrictOnDelete();
            $table->foreignId('source_category_id')->constrained('rka_categories')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained('rka_organizations')->restrictOnDelete();
            $table->foreignId('cycle_id')->constrained('rka_cycles')->restrictOnDelete();
            $table->foreignId('target_unit_id')->constrained('rka_units')->restrictOnDelete();
            $table->string('target_category', 80);
            $table->string('source_fingerprint', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['source_unit_id', 'source_category_id'], 'rka_legacy_cutover_scope');
        });
    }

    public function down(): void
    {
        if (DB::table('rka_legacy_cutovers')->exists()) {
            throw new RuntimeException('Rollback ditolak: penguncian legacy yang sudah dialihkan tidak boleh hilang.');
        }
        Schema::dropIfExists('rka_legacy_cutovers');
    }
};
