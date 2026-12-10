<?php
// Fitur: Mode bandingkan model
// connect with ../../app/Models/Comparison.php, ../../app/Models/ComparisonAnswer.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('prompt');
            $table->string('preset', 20)->nullable();
            $table->json('weights')->nullable();
            // [{provider, model, passes, error}] for each judge of the latest scoring.
            $table->json('judges')->nullable();
            $table->string('best_key', 300)->nullable();
            $table->string('user_pick_key', 300)->nullable();
            $table->timestamp('judged_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('comparison_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comparison_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            // "provider::model", unique within one comparison.
            $table->string('key', 300);
            $table->string('provider', 40);
            $table->string('model', 200);
            $table->string('status', 10)->default('pending');
            $table->longText('text')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->json('checks')->nullable();
            $table->unsignedTinyInteger('checks_score')->nullable();
            $table->unsignedTinyInteger('judge_score')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->unsignedTinyInteger('rank')->nullable();
            $table->boolean('low_confidence')->default(false);
            $table->json('criteria')->nullable();
            $table->text('summary')->nullable();
            $table->timestamps();
            $table->unique(['comparison_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comparison_answers');
        Schema::dropIfExists('comparisons');
    }
};
