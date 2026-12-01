<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LaboratoryActivityLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['laboratory_id', 'laboratory_attendance_id', 'performed_by', 'action', 'description', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function attendance(): BelongsTo
    {
        return $this->belongsTo(LaboratoryAttendance::class, 'laboratory_attendance_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
