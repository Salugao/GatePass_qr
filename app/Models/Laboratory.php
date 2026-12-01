<?php

namespace App\Models;

use Database\Factories\LaboratoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Laboratory extends Model
{
    /** @use HasFactory<LaboratoryFactory> */
    use HasFactory;

    protected $fillable = [
        'code', 'name', 'building', 'room', 'status', 'capacity', 'safety_checklist',
        'department_id', 'password_hash', 'must_change_password',
    ];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'safety_checklist' => 'array',
            'must_change_password' => 'boolean',
        ];
    }

    public function accessLogs(): HasMany
    {
        return $this->hasMany(LabAccessLog::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(LaboratoryAttendance::class);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(LaboratoryActivityLog::class);
    }

    public function account(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function permits(): HasMany
    {
        return $this->hasMany(LabPermit::class);
    }

    public function classSchedules(): HasMany
    {
        return $this->hasMany(LabClassSchedule::class);
    }
}
