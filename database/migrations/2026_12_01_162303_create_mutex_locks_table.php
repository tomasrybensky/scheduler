<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('mutex_locks', function (Blueprint $table) {
            $table->string('name', 191)->primary();
            $table->string('owner', 64);
            $table->unsignedBigInteger('expires_at')->index()->comment('Unix time in milliseconds');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mutex_locks');
    }
};
