<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rka_shared_pool_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained('rka_organizations')->cascadeOnDelete();
            $t->foreignId('cycle_id')->constrained('rka_cycles')->cascadeOnDelete();
            $t->foreignId('pool_id')->constrained('rka_shared_pools')->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('status')->default('pending');
            $t->text('reason');
            $t->json('baseline');
            $t->json('proposed');
            $t->string('proposed_hash', 64);
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['pool_id', 'version']);
            $t->index(['organization_id', 'cycle_id', 'status'], 'rka_pool_revision_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rka_shared_pool_revisions');
    }
};
