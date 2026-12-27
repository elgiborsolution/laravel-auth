<?php

namespace ElgiborSolution\Authentication\Models;

use ElgiborSolution\Authentication\Models\Concerns\InvalidatesAuthCache;
use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    use InvalidatesAuthCache;

    /**
     * Module.Resource.Action, each segment PascalCase (e.g. System.Users.Edit).
     */
    public const NAME_PATTERN = '/^[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*\.[A-Z][A-Za-z0-9]*$/';

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'permissions';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'description',
        'status',
        'context',
        'access_type',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'integer',
    ];

    /**
     * Get the roles associated with the permission.
     */
    public function roles()
    {
        return $this->belongsToMany(
            Role::class,
            'role_permissions',
            'permissions_id',
            'roles_id'
        );
    }
}
