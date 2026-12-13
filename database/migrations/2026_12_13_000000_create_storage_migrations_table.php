<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks a run of the S3 -> MarvX file move.
 *
 * The container has no queue worker (supervisor runs only php-fpm, nginx and
 * cron) and QUEUE_CONNECTION=sync, so a dispatched job would run inline and hit
 * the 300s request cap. The admin screen therefore works the file list down in
 * small batches over repeated AJAX calls, and this row is the shared state that
 * makes the run resumable if the tab is closed or a batch fails.
 */
class CreateStorageMigrationsTable extends Migration {
    public function up() {
        if (Schema::hasTable('storage_migrations')) {
            return;
        }

        Schema::create('storage_migrations', function (Blueprint $table) {
            $table->id();
            // pending | running | completed | failed | cancelled
            $table->string('status', 20)->default('pending');
            $table->string('source', 20)->default('s3');
            $table->string('destination', 20)->default('marvx');

            $table->unsignedInteger('total_files')->default(0);
            $table->unsignedInteger('moved_files')->default(0);
            $table->unsignedInteger('skipped_files')->default(0);
            $table->unsignedInteger('failed_files')->default(0);
            $table->unsignedBigInteger('moved_bytes')->default(0);

            // keys still to process, consumed a batch at a time
            $table->longText('queued_keys')->nullable();
            // [{key, error}] so a partial run can be explained, not just counted
            $table->longText('failures')->nullable();

            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down() {
        Schema::dropIfExists('storage_migrations');
    }
}
