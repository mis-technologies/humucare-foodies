<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which object store the storefront reads from, chosen at runtime.
 *
 * This lived in FILESYSTEM_DRIVER, which every container reads once at boot —
 * so flipping it meant a redeploy, and during a rolling one some containers
 * would still be serving from the old store. The database is shared state, so a
 * switch here takes effect everywhere at once and can be undone the same way.
 *
 * Null means "fall back to config/filesystems.php", so nothing changes until an
 * admin actually makes the switch.
 */
class AddStorageDriverToGeneralSettings extends Migration {
    public function up() {
        if (Schema::hasTable('general_settings') && !Schema::hasColumn('general_settings', 'storage_driver')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->string('storage_driver', 20)->nullable()->after('active_template');
            });
        }
    }

    public function down() {
        if (Schema::hasTable('general_settings') && Schema::hasColumn('general_settings', 'storage_driver')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->dropColumn('storage_driver');
            });
        }
    }
}
