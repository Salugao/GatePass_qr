<?php

namespace App\Models;

use Database\Factories\LaboratoryAttendanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LaboratoryAttendance extends Model
{
    /** @use HasFactory<LaboratoryAttendanceFactory> */
    use HasFactory;

    protected $fillable = [
        'laboratory_id', 'identification_type', 'person_id_number', 'full_name', 'course_or_program',
        'year_level', 'section', 'person_department', 'contact_number', 'organization', 'person_to_visit',
        'purpose', 'entered_at', 'exited_at', 'duration_minutes', 'status',
    ];

    protected function casts(): array
    {
        return ['entered_at' => 'datetime', 'exited_at' => 'datetime', 'duration_minutes' => 'integer'];
    }

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(LaboratoryActivityLog::class);
    }
}
