<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VisitorRegistration extends Model
{
    protected $attributes = [
        'party_size' => 1,
        'blacklist_flagged' => false,
    ];

    protected $fillable = [
        'tracking_code', 'visitor_id', 'name', 'contact_number', 'id_type', 'id_number', 'purpose', 'destination',
        'destination_office_id', 'decision_reason', 'visit_date', 'status', 'remarks', 'reviewed_by', 'reviewed_at',
        'party_size', 'blacklist_flagged', 'host_user_id', 'physical_id_failure_reason',
        'gate_status', 'office_status', 'office_arrived_at', 'office_completed_at',
    ];

    protected function casts(): array
    {
        return [
            'visit_date' => 'date',
            'reviewed_at' => 'datetime',
            'party_size' => 'integer',
            'blacklist_flagged' => 'boolean',
            'office_arrived_at' => 'datetime',
            'office_completed_at' => 'datetime',
        ];
    }

    public function gatePass(): HasOne
    {
        return $this->hasOne(GatePass::class);
    }

    public function accessEvents(): HasMany
    {
        return $this->hasMany(AccessEvent::class);
    }

    public function officeAccessLogs(): HasMany
    {
        return $this->hasMany(OfficeAccessLog::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function destinationOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'destination_office_id');
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }
}
