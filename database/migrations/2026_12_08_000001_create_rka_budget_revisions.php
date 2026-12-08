<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rka_budget_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained('rka_organizations')->cascadeOnDelete();
            $t->foreignId('cycle_id')->constrained('rka_cycles')->cascadeOnDelete();
            $t->foreignId('unit_id')->constrained('rka_units')->restrictOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('status')->default('pending');
            $t->text('reason');
            $t->json('rows');
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'cycle_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rka_budget_revisions');
    }
};
