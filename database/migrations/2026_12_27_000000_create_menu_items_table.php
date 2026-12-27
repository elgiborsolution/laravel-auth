<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menu_items')) {
            Schema::create('menu_items', function (Blueprint $table) {
                $table->id();
                $table->string('key', 191);
                $table->string('tenant_id', 64)->nullable()->comment('null = base row (all tenants)');
                $table->string('tenant_scope', 64)->default('')->comment('tenant_id or empty: unique with key (NULLs are never equal)');
                $table->string('source', 16)->default('config')->comment('config | custom | override');
                $table->string('label', 100)->nullable()->comment('null on a tenant override = keep the base label');
                $table->string('icon', 100)->nullable();
                $table->string('route', 191)->nullable();
                $table->string('url', 2048)->nullable();
                $table->string('parent_key', 191)->nullable();
                $table->integer('order')->nullable();
                $table->json('permission')->nullable()->comment('list of abilities, any of');
                $table->string('context', 16)->default('all')->comment('global | tenant | all');
                $table->string('badge', 191)->nullable()->comment('MenuBadge class, config items only');
                $table->boolean('hidden')->default(false);
                $table->timestamps();

                $table->unique(['tenant_scope', 'key']);
                $table->index(['tenant_id', 'parent_key', 'order']);
            });
        }

        // The cold menu build reads a role's permission names; PostgreSQL does not index foreign keys itself.
        if (Schema::hasTable('role_permissions') && ! Schema::hasIndex('role_permissions', ['roles_id'])) {
            Schema::table('role_permissions', fn (Blueprint $table) => $table->index('roles_id'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_items');
    }
};
