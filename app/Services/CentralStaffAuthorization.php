<?php

namespace App\Services;

use App\Models\CentralStaffAccess;
use App\Models\User;

class CentralStaffAuthorization
{
    public const PERMISSIONS = ['tenants', 'billing', 'billing.settings.manage', 'support', 'settings', 'audit'];

    /** @var array<string, list<string>> */
    private array $permissionsByUserId = [];

    public function isSuperAdmin(?User $user): bool
    {
        $owner = mb_strtolower(trim((string) config('operations.owner_email')));

        return $user !== null && $owner !== '' && hash_equals($owner, mb_strtolower((string) $user->email));
    }

    public function isPlatformOperator(?User $user): bool
    {
        return $this->isSuperAdmin($user) || $this->permissions($user) !== [];
    }

    public function can(?User $user, string $permission): bool
    {
        if (! in_array($permission, self::PERMISSIONS, true)) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }
        if (! $user) {
            return false;
        }

        return in_array($permission, $this->permissions($user), true);
    }

    /** @return list<string> */
    public function permissions(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $key = (string) $user->getKey();
        if (array_key_exists($key, $this->permissionsByUserId)) {
            return $this->permissionsByUserId[$key];
        }

        if ($this->isSuperAdmin($user)) {
            return $this->permissionsByUserId[$key] = self::PERMISSIONS;
        }

        $access = CentralStaffAccess::query()->where('user_id', $user->getKey())->first();
        $raw = $access instanceof CentralStaffAccess ? $access->permissions : [];

        return $this->permissionsByUserId[$key] = array_values(array_intersect($raw, self::PERMISSIONS));
    }
}
