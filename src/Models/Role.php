<?php

namespace ElgiborSolution\Authentication\Models;

use ElgiborSolution\Authentication\Models\Concerns\InvalidatesAuthCache;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    use InvalidatesAuthCache;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'roles';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'role_name',
        'role_description',
        'default',
        'can_delete',
        'login_destination',
        'context',
        'is_active',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'default' => 'boolean',
        'can_delete' => 'boolean',
        'is_active' => 'boolean',
        'user_count' => 'integer',
    ];

    /**
     * Get the permissions associated with the role.
     */
    public function permissions()
    {
        return $this->belongsToMany(
            Permission::class,
            'role_permissions',
            'roles_id',
            'permissions_id'
        );
    }

    /**
     * Get the users associated with the role.
     */
    public function users()
    {
        $userModel = config('auth.providers.users.model') ?: User::class;

        return $this->hasMany($userModel, 'roles_id');
    }

    /**
     * Get user count attribute.
     */
    public function getUserCountAttribute()
    {
        if (array_key_exists('user_count', $this->attributes)) {
            return (int) $this->attributes['user_count'];
        }

        if ($this->relationLoaded('users')) {
            return $this->users->count();
        }

        return 0;
    }
}
