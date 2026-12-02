<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Results of the live demo: heartbeat runs of the real scheduler, and "run it twice" clicks.
     */
    public function up(): void
    {
        Schema::create('demo_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('run_id', 64)->unique();
            $table->string('session', 64)->nullable()->index();
            $table->string('host')->nullable();
            $table->timestamp('slot')->nullable();
            $table->unsignedSmallInteger('progress')->default(0);
            $table->string('lease_expires_at', 40)->nullable();
            $table->string('result', 20)->nullable();
            $table->timestamps();

            $table->index(['kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_runs');
    }
};
