<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Artisan commands run from the console: what ran, who asked, how it ended
 * and its output. No foreign key to users, as the audit table.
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
            $table->string('user_id', 64)->nullable();
            $table->string('user_email', 255)->nullable();
            $table->string('command_line', 1000);
            $table->string('status', 16)->index();
            $table->integer('exit_code')->nullable();
            $table->longText('output')->nullable();
            $table->boolean('cancel_requested')->default(false);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Deliberately empty. Rolling back never removes the run history: it is
     * part of the console's record, and it may have existed before this
     * package was installed. Remove it by hand when uninstalling.
     */
    public function down(): void {}

    private function tableName(): string
    {
        $name = config('ops.tables.artisan_runs');

        return is_string($name) && $name !== '' ? $name : 'ops_artisan_runs';
    }
};
