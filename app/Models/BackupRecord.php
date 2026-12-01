<?php

namespace App\Models;

use App\Enums\BackupRecordStatus;
use App\Enums\BackupRecordType;
use Database\Factories\BackupRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupRecord extends Model
{
    /** @use HasFactory<BackupRecordFactory> */
    use HasFactory;

    protected $fillable = [
        'type',
        'file',
        'checksum',
        'schema_version',
        'status',
        'at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => BackupRecordType::class,
            'status' => BackupRecordStatus::class,
            'at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
