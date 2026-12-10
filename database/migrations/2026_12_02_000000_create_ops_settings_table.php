<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
            $table->string('key', 191)->unique();
            $table->text('value');
            $table->timestamps();
        });
    }

    /**
     * Deliberately empty. Rolling back never removes the settings table: it holds encrypted
     * secrets, and it may have existed before this package was installed. Remove it by hand
     * when uninstalling.
     */
    public function down(): void {}

    private function tableName(): string
    {
        $name = config('ops.tables.settings');

        return is_string($name) && $name !== '' ? $name : 'ops_settings';
    }
};
