<?php

namespace App\Models;

use App\Enums\EnrollmentStatus;
use App\Enums\MemberType;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory;

    protected $fillable = [
        'type',
        'institutional_id',
        'name',
        'department',
        'photo_url',
        'enrollment_status',
    ];

    protected function casts(): array
    {
        return [
            'type' => MemberType::class,
            'enrollment_status' => EnrollmentStatus::class,
        ];
    }

    public function digitalIds(): HasMany
    {
        return $this->hasMany(DigitalId::class);
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'id_number', 'institutional_id');
    }

    public function labAccessLogs(): HasMany
    {
        return $this->hasMany(LabAccessLog::class);
    }

    public function officeAccessLogs(): HasMany
    {
        return $this->hasMany(OfficeAccessLog::class);
    }

    public function labPermits(): HasMany
    {
        return $this->hasMany(LabPermit::class);
    }

    public function blacklists(): HasMany
    {
        return $this->hasMany(Blacklist::class);
    }
}
