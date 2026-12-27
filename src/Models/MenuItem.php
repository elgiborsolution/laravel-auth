<?php

namespace ElgiborSolution\Authentication\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One menu row. tenant_id null = base row (config items synced by authentication:sync-menu, or global
 * custom links); tenant_id set = that tenant's override of a base row (same key, source `override`) or its
 * own custom link. `tenant_scope` mirrors tenant_id ('' for base rows) so the unique index also covers base rows.
 *
 * @property int $id
 * @property string $key
 * @property string|null $tenant_id
 * @property string $source
 * @property string|null $label
 * @property string|null $icon
 * @property string|null $route
 * @property string|null $url
 * @property string|null $parent_key
 * @property int|null $order
 * @property list<string>|null $permission
 * @property string $context
 * @property string|null $badge
 * @property bool $hidden
 */
class MenuItem extends Model
{
    public const SOURCE_CONFIG = 'config';

    public const SOURCE_CUSTOM = 'custom';

    public const SOURCE_OVERRIDE = 'override';

    protected $table = 'menu_items';

    protected $guarded = ['id', 'tenant_scope'];

    protected $hidden = ['tenant_scope'];

    protected $casts = [
        'permission' => 'array',
        'hidden' => 'boolean',
        'order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(fn (MenuItem $item) => $item->setAttribute('tenant_scope', (string) $item->tenant_id));
    }

    public function isBase(): bool
    {
        return $this->tenant_id === null;
    }
}
