<?php

namespace App\Models;

use Database\Factories\OccupancyStateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OccupancyState extends Model
{
    /** @use HasFactory<OccupancyStateFactory> */
    use HasFactory;

    protected $fillable = [
        'current_count',
        'last_reset_at',
        'student_capacity',
        'faculty_capacity',
        'staff_capacity',
        'visitor_daily_capacity',
    ];

    protected function casts(): array
    {
        return [
            'current_count' => 'integer',
            'last_reset_at' => 'datetime',
            'student_capacity' => 'integer',
            'faculty_capacity' => 'integer',
            'staff_capacity' => 'integer',
            'visitor_daily_capacity' => 'integer',
        ];
    }
}
