<?php

namespace App\Models;

use Database\Factories\OfficeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Office extends Model
{
    /** @use HasFactory<OfficeFactory> */
    use HasFactory;

    protected $hidden = ['password_hash'];

    protected $attributes = [
        'is_confidential' => false,
        'restricted_roles' => '[]',
    ];

    protected $fillable = ['code', 'name', 'building', 'room', 'status', 'password_hash', 'is_confidential', 'restricted_roles'];

    protected function casts(): array
    {
        return [
            'is_confidential' => 'boolean',
            'restricted_roles' => 'array',
        ];
    }

    public function accessLogs(): HasMany
    {
        return $this->hasMany(OfficeAccessLog::class);
    }

    public function visitorRegistrations(): HasMany
    {
        return $this->hasMany(VisitorRegistration::class, 'destination_office_id');
    }
}
