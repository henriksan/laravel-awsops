<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The console's fleet registry: one row per paired app, with the agent key
 * pinned at pairing, the scopes the console may send and the app's AWS
 * mapping. This console itself is shown as "self" and has no row. No
 * foreign key, as the audit table.
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = $this->tableName();

        if (Schema::hasTable($name)) {
            return; // additive: never alters a table that already exists, whoever created it
        }

        Schema::create($name, static function (Blueprint $table): void {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('name', 100);
            $table->string('base_url', 255);
            $table->string('environment', 32);
            $table->string('agent_public_key', 64);
            $table->string('agent_key_id', 64)->unique();
            $table->json('scopes');
            $table->string('aws_cluster', 255)->nullable();
            $table->json('aws_services')->nullable();
            $table->json('aws_log_groups')->nullable();
            $table->json('aws_queues')->nullable();
            $table->string('aws_role_arn', 1024)->nullable();
            $table->string('status', 16)->index();
            $table->string('untrusted_reason', 64)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('created_by', 255)->nullable();
            $table->string('updated_by', 255)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Deliberately empty. Rolling back never removes the registry: it holds
     * the pinned keys of every paired app, and losing it would mean pairing
     * each app again. Remove it by hand when uninstalling.
     */
    public function down(): void {}

    private function tableName(): string
    {
        $name = config('ops.tables.apps');

        return is_string($name) && $name !== '' ? $name : 'ops_apps';
    }
};
