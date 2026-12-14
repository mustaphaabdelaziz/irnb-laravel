<?php

namespace App\Models;

use App\Models\Concerns\SerializesClubDates;
use App\Support\Media;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    use SerializesClubDates;

    protected static function booted(): void
    {
        // Accounts created outside the users form (seeder, legacy import)
        // sign in with their email, as before usernames existed.
        static::creating(function (User $user) {
            if (blank($user->username) && filled($user->email)) {
                $user->username = $user->email;
            }
        });

        // The display name is never typed: it follows firstname + lastname.
        static::saving(function (User $user) {
            $full = trim(trim((string) $user->firstname).' '.trim((string) $user->lastname));
            if ($full !== '') {
                $user->name = $full;
            }
        });

        // Coaches of kind "user" show the account's name.
        static::updated(function (User $user) {
            if ($user->wasChanged(['name', 'firstname', 'lastname'])) {
                Coach::syncUserName($user);
            }
        });
    }

    /** Normalise the stored photo URL to a host-relative /media path (web + desktop). */
    protected function pictureUrl(): Attribute
    {
        return Attribute::make(get: fn ($value) => Media::path($value));
    }

    /** Usernames are case-insensitive: stored trimmed and lowercased. */
    protected function username(): Attribute
    {
        return Attribute::make(set: fn ($value) => $value === null ? null : mb_strtolower(trim((string) $value)));
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'membership_id',
        'firstname',
        'lastname',
        'phones',
        'birthdate',
        'gender',
        'picture_url',
        'picture_filename',
        'is_user',
        'is_active',
        'approved',
        'state',
        'city',
        'is_student',
        'member_job_id',
        'category_id',
        'team',
        'position',
        'skill_level',
        'health',
        'privileges',
        'role_id',
        'permission_overrides',
        'preferred_lng',
        'logged_in_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_method',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
    ];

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
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'phones' => 'array',
            'birthdate' => 'date',
            'is_user' => 'boolean',
            'is_active' => 'boolean',
            'approved' => 'boolean',
            'is_student' => 'boolean',
            'skill_level' => 'integer',
            'health' => 'array',
            'privileges' => 'array',
            'permission_overrides' => 'array',
            'logged_in_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isSuperadmin(): bool
    {
        return in_array('superadmin', $this->privileges ?? [], true);
    }

    /** Legacy admin/superadmin privilege grants full access during transition. */
    public function isGodAdmin(): bool
    {
        return (bool) array_intersect(['admin', 'superadmin'], $this->privileges ?? []);
    }

    /** Resolve the effective permission matrix: role ∪ grant − revoke (god ⇒ all). */
    public function effectivePermissions(): array
    {
        if ($this->isGodAdmin()) {
            return Role::allPermissions();
        }

        $perms = $this->role?->permissions ?? [];
        $overrides = $this->permission_overrides ?? [];

        foreach (($overrides['grant'] ?? []) as $module => $actions) {
            $perms[$module] = array_values(array_unique([...($perms[$module] ?? []), ...$actions]));
        }

        foreach (($overrides['revoke'] ?? []) as $module => $actions) {
            if (isset($perms[$module])) {
                $perms[$module] = array_values(array_diff($perms[$module], $actions));
                if ($perms[$module] === []) {
                    unset($perms[$module]);
                }
            }
        }

        return $perms;
    }

    public function hasPermission(string $module, string $action): bool
    {
        if ($this->isGodAdmin()) {
            return true;
        }

        return in_array($action, $this->effectivePermissions()[$module] ?? [], true);
    }

    public function memberJob(): BelongsTo
    {
        return $this->belongsTo(MemberJob::class, 'member_job_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    /** A filled email that is not the `@local.invalid` placeholder given to accounts without one. */
    public function hasRealEmail(): bool
    {
        $email = mb_strtolower(trim((string) $this->email));

        return $email !== '' && ! str_ends_with($email, '@local.invalid');
    }

    public function hasConfirmedApp(): bool
    {
        return filled($this->two_factor_secret) && $this->two_factor_confirmed_at !== null;
    }

    /**
     * How this user proves a new device: 'app' (authenticator), 'email' (code by
     * mail) or 'enroll' (no email and no app yet: must link an app first).
     */
    public function twoFactorChannel(): string
    {
        if ($this->two_factor_method === 'app' && $this->hasConfirmedApp()) {
            return 'app';
        }

        if ($this->hasRealEmail()) {
            return 'email';
        }

        return $this->hasConfirmedApp() ? 'app' : 'enroll';
    }

    public function recordedTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'recorded_by_user_id');
    }

    public function receivedTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'received_by_user_id');
    }

    public function equipmentHistories(): HasMany
    {
        return $this->hasMany(EquipmentHistory::class, 'user_id');
    }

    public function websiteConfigUpdates(): HasMany
    {
        return $this->hasMany(WebsiteConfig::class, 'last_modified_by_user_id');
    }

    public function equipmentRentals(): MorphMany
    {
        return $this->morphMany(EquipmentRental::class, 'rentable');
    }

    public function getFullnameAttribute(): string
    {
        $full = trim((string) ($this->firstname.' '.$this->lastname));

        if ($full !== '') {
            return $full;
        }

        return (string) ($this->name ?? '');
    }
}
