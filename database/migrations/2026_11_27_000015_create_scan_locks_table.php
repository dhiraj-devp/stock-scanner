<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_locks', function (Blueprint $table) {
            $table->id();
            $table->string('lock_key', 50)->unique();
            $table->string('acquired_by', 100);
            $table->timestamp('acquired_at')->nullable();
            $table->timestamp('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_locks');
    }
};
