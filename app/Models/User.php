<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'laboratory_id', 'visitor_id', 'id_number', 'department', 'photo_path', 'is_active', 'status', 'must_change_password', 'dashboard_widget_order'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $attributes = [
        'is_active' => true,
        'status' => 'active',
        'failed_attempts' => 0,
        'must_change_password' => false,
    ];

    protected static function booted(): void
    {
        static::saving(static function (User $user): void {
            if ($user->exists && $user->isDirty('status') && ! $user->isDirty('is_active')) {
                $user->is_active = $user->status === UserStatus::Active;
            } elseif ($user->exists && $user->isDirty('is_active') && ! $user->isDirty('status')) {
                $user->status = $user->is_active ? UserStatus::Active : UserStatus::Disabled;
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'dashboard_widget_order' => 'array',
            'status' => UserStatus::class,
            'failed_attempts' => 'integer',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function digitalIds(): HasMany
    {
        return $this->hasMany(DigitalId::class);
    }

    public function member(): HasOne
    {
        return $this->hasOne(Member::class, 'institutional_id', 'id_number');
    }

    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function mobileAccessTokens(): HasMany
    {
        return $this->hasMany(MobileAccessToken::class);
    }

    public function zoneAuthorizations(): HasMany
    {
        return $this->hasMany(UserZoneAuthorization::class);
    }

    public function accessEvents(): HasMany
    {
        return $this->hasMany(AccessEvent::class);
    }

    public function gateTransactions(): HasMany
    {
        return $this->hasMany(GateTransaction::class, 'actor_id');
    }
}
