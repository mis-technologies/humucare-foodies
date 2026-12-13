<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StorageMigration extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'queued_keys' => 'array',
        'failures'    => 'array',
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function getProcessedAttribute(): int
    {
        return $this->moved_files + $this->skipped_files + $this->failed_files;
    }

    public function getPercentAttribute(): int
    {
        if (!$this->total_files) {
            return 0;
        }

        return (int) min(100, round($this->processed / $this->total_files * 100));
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }
}
