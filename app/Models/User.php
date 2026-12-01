<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasUuids, LogsActivity;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'avatar',
        'department_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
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
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === \App\Enums\Role::ADMIN->value;
    }

    public function isManager(): bool
    {
        return $this->role === \App\Enums\Role::MANAGER->value;
    }

    public function isStaff(): bool
    {
        return $this->role === \App\Enums\Role::STAFF->value;
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function taggedEvents()
    {
        return $this->belongsToMany(Event::class, 'event_user_tags')
            ->using(EventUserTag::class)
            ->withPivot('id', 'status')
            ->withTimestamps();
    }
}
