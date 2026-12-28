<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One user per domain record (e.g. an approved registration).
        if (! Schema::hasTable('user_provisions')) {
            Schema::create('user_provisions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('subject_type');
                $table->string('subject_id', 64);
                $table->string('tenant_id', 64)->default('');
                $table->timestamps();
                $table->unique(['subject_type', 'subject_id']);
            });
        }

        // Pending activations: a row exists until the user activates (one per user).
        if (! Schema::hasTable('user_activations')) {
            Schema::create('user_activations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->unique();
                $table->string('tenant_id', 64)->default('');
                $table->string('code_hash', 64)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('locked_at')->nullable(); // set at max_attempts; only a new code from provisioning or an admin clears it
                $table->json('channels');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activations');
        Schema::dropIfExists('user_provisions');
    }
};
