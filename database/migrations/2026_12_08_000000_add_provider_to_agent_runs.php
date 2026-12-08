<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $t) {
            $t->string('provider')->nullable()->after('task');
            $t->string('model')->nullable()->after('provider');
            $t->text('api_key_encrypted')->nullable()->after('model');
        });
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $t) {
            $t->dropColumn(['provider', 'model', 'api_key_encrypted']);
        });
    }
};
