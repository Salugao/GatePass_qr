<?php

namespace App\Models;

use App\Enums\GateStatus;
use Database\Factories\GateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Gate extends Model
{
    /** @use HasFactory<GateFactory> */
    use HasFactory;

    protected $fillable = ['code', 'name', 'location', 'status'];

    protected function casts(): array
    {
        return ['status' => GateStatus::class];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(GateTransaction::class);
    }

    public function passes(): HasMany
    {
        return $this->hasMany(GatePass::class, 'allowed_gate_id');
    }
}
