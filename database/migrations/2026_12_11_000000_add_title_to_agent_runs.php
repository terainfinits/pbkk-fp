<?php
// Fitur: Harness tugas coding
// connect with ../../app/Http/Controllers/HarnessController.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Nama tampilan di riwayat. Prompt asli tetap di kolom `task`.
        Schema::table('agent_runs', fn (Blueprint $t) => $t->string('title', 120)->nullable());
    }

    public function down(): void
    {
        Schema::table('agent_runs', fn (Blueprint $t) => $t->dropColumn('title'));
    }
};
