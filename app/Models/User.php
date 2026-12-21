<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    // Deleted users with records stay in the table (deleted_at): hidden and unable to log in
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = ['name', 'username', 'password', 'role', 'active'];
    protected $hidden   = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'active'   => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isSuperAdmin(): bool
    {
        return $this->username === 'admin';
    }

    public function isViewer(): bool
    {
        return $this->role === 'viewer';
    }

    public function isQuality(): bool
    {
        return $this->role === 'quality';
    }

    /** Page a user lands on after login */
    public function homeRoute(): string
    {
        return match (true) {
            $this->isAdminOrBackoffice() => 'admin.dashboard',
            $this->isViewer()            => 'viewer.index',
            $this->isQuality()           => 'quality.index',
            default                      => 'location',
        };
    }

    public function isBackoffice(): bool
    {
        return $this->role === 'backoffice';
    }

    public function isAdminOrBackoffice(): bool
    {
        return in_array($this->role, ['admin', 'backoffice']);
    }

    public function inventoryRecords()
    {
        return $this->hasMany(InventoryRecord::class);
    }

    /** Name shown in lists and filters, marked when the user was deleted */
    public function getDisplayNameAttribute(): string
    {
        return $this->name . ($this->trashed() ? ' (eliminato)' : '');
    }
}
