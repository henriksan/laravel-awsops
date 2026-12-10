<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The console's append-only audit log (LaravelAwsOps\Models\AuditEntry).
 * No foreign key to users: rows outlive the operator, and the display name
 * is kept. user_id is a string so string and UUID identifiers fit.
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
            $table->string('user_id', 64)->nullable()->index();
            $table->string('user_email', 255)->nullable();
            $table->string('action', 64)->index();
            $table->string('target', 255)->nullable();
            $table->string('reason', 255)->nullable();
            $table->json('details')->nullable();
            $table->string('status', 16);
            $table->string('step_up_method', 16)->nullable();
            $table->string('ip', 45);
            $table->string('user_agent', 255);
            $table->timestamp('created_at')->useCurrent()->index();
            $table->timestamp('finished_at')->nullable();
        });
    }

    /**
     * Deliberately empty. Rolling back never removes the audit log: it is the
     * record of what operators did, and it may have existed before this
     * package was installed. Remove it by hand when uninstalling.
     */
    public function down(): void {}

    private function tableName(): string
    {
        $name = config('ops.tables.audit');

        return is_string($name) && $name !== '' ? $name : 'ops_audit';
    }
};
