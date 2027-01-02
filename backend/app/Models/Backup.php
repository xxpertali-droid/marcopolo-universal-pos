<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Backup extends Model
{
    protected $fillable = [
        'filename',
        'type',
        'scope',
        'size_bytes',
        'status',
        'created_by',
        'notes',
        'expires_at',
        'error',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'expires_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getPathAttribute(): ?string
    {
        return $this->filename
            ? app(\App\Services\BackupService::class)->dir().DIRECTORY_SEPARATOR.$this->filename
            : null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
