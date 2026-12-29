<?php

namespace Templite\Cms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Templite\Cms\Services\ModuleRegistry;

class ManagerType extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'permissions',
        'dashboard',
    ];

    protected $casts = [
        'permissions' => 'json',
        'dashboard' => 'json',
    ];

    // --- Relationships ---

    public function managers(): HasMany
    {
        return $this->hasMany(Manager::class, 'type_id');
    }

    // --- Methods ---

    /**
     * Проверить, есть ли разрешение у типа.
     */
    public function hasPermission(string $permission): bool
    {
        return self::allows($this->permissions ?? [], $permission);
    }

    public static function allows(array $grants, string $permission): bool
    {
        $group = explode('.', $permission, 2)[0];

        return in_array('*', $grants, true)
            || in_array($group.'.*', $grants, true)
            || in_array($permission, $grants, true);
    }

    public static function assignablePermissions(): array
    {
        $keys = self::getAvailablePermissions() ?: config('cms.permissions', []);
        $groups = array_map(fn (string $key) => explode('.', $key, 2)[0].'.*', $keys);

        return array_unique(['*', ...$keys, ...$groups]);
    }

    /**
     * Список всех доступных прав в системе (из всех модулей).
     */
    public static function getAvailablePermissions(): array
    {
        return app(ModuleRegistry::class)->getPermissionKeys();
    }

    /**
     * Права доступа, сгруппированные по модулям.
     */
    public static function getAvailablePermissionsGrouped(): array
    {
        return app(ModuleRegistry::class)->getPermissionsGrouped();
    }
}
