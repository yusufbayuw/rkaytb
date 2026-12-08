<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('rka_budget_revisions', function (Blueprint $t) {
            $t->foreignId('destination_unit_id')->nullable()->constrained('rka_units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rka_budget_revisions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('destination_unit_id');
        });
    }
};
