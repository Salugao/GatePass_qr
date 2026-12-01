<?php

namespace App\Models;

use Database\Factories\OccupancyClosureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OccupancyClosure extends Model
{
    /** @use HasFactory<OccupancyClosureFactory> */
    use HasFactory;

    protected $fillable = ['campus_date', 'checked_at', 'reset_at', 'pending_count', 'occupants'];

    protected function casts(): array
    {
        return [
            'campus_date' => 'date',
            'checked_at' => 'datetime',
            'reset_at' => 'datetime',
            'pending_count' => 'integer',
            'occupants' => 'array',
        ];
    }
}
