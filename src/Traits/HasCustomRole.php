<?php

namespace ElgiborSolution\Authentication\Traits;

use ElgiborSolution\Authentication\Models\Role;

trait HasCustomRole
{
    /**
     * Get the role associated with the user.
     */
    public function role()
    {
        return $this->belongsTo(Role::class, 'roles_id');
    }

    /**
     * Determine if the user has a specific permission.
     *
     * @param  string  $permission
     * @return bool
     */
    public function hasPermissionTo(string $permission): bool
    {
        // Inactive roles and inactive permissions (status 9) grant nothing.
        if (!$this->role || $this->role->is_active === false) {
            return false;
        }

        return $this->role->permissions
            ->contains(fn ($p) => $p->name === $permission && (int) $p->status === 1);
    }

    /**
     * Check if user has the given role.
     *
     * @param  string  $roleName
     * @return bool
     */
    public function hasRole(string $roleName): bool
    {
        if (!$this->role) {
            return false;
        }

        return $this->role->role_name === $roleName;
    }
}
