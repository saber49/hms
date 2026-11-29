<?php

namespace App\Support;

use App\Models\CentralUser;
use App\Models\TenantRole;

final class UserAdministration
{
    public static function rank(string $role): int
    {
        return match ($role) {
            'owner' => 100,
            'admin' => 90,
            'manager' => 70,
            'dispo', 'buchhaltung' => 60,
            'viewer', 'user' => 40,
            default => 50,
        };
    }

    public static function role(object $user): string
    {
        if (!empty($user->is_owner)) return 'owner';
        if (in_array($user->role ?? '', ['tenant_admin', 'super_admin'], true)) return 'admin';
        return ($user->ui_role ?? null) ?: ($user->role ?? 'viewer');
    }

    public static function canAssignRole(CentralUser $actor, string $role): bool
    {
        return $actor->aktiv && ($actor->isOwner()
            || self::rank($role) < self::rank(self::role($actor)));
    }

    /** Delegation must never create access the actor does not hold. */
    public static function canGrantPermissions(CentralUser $actor, array $permissions): bool
    {
        return $actor->aktiv && ($actor->isOwner()
            || !array_diff($permissions, $actor->getEffectivePermissions()));
    }

    /** NULL is company-wide access; an empty list is no access. */
    public static function canGrantBereiche(CentralUser $actor, ?array $bereiche): bool
    {
        if (!$actor->aktiv) return false;
        $allowed = BereichScope::for($actor);
        if ($allowed === null) return true;
        if ($bereiche === null) return false;
        foreach ($bereiche as $bereich) {
            if (!in_array(mb_strtolower(trim($bereich)), $allowed, true)) return false;
        }
        return true;
    }

    public static function canManageUser(?CentralUser $actor, object $target): bool
    {
        if (!$actor || !$actor->aktiv || !$actor->hasPermission('users.manage')
            || (int) $actor->tenant_id !== (int) $target->tenant_id) {
            return false;
        }
        if ($actor->isOwner()) return true;
        if ((int) $actor->id === (int) $target->id || !self::canAssignRole($actor, self::role($target))) {
            return false;
        }

        $user = $target instanceof CentralUser
            ? $target : (new CentralUser())->newFromBuilder((array) $target);
        // Inactive accounts still need their full access checked before a
        // password reset or reactivation can hand that access to the actor.
        $user = clone $user;
        $user->aktiv = true;
        $permissions = array_values(array_diff(
            array_intersect($user->getEffectivePermissions(), PermissionRegistry::all()),
            PermissionRegistry::OWNER_GRANT
        ));
        return self::canGrantPermissions($actor, $permissions)
            && self::canGrantBereiche($actor, BereichScope::for($user));
    }

    public static function canManageRole(CentralUser $actor, TenantRole $role): bool
    {
        if (!$actor->aktiv || !$actor->hasPermission('users.manage')
            || (int) $actor->tenant_id !== (int) $role->tenant_id) return false;
        if ($actor->isOwner()) return true;
        if ($actor->ui_role === $role->slug
            || !self::canGrantPermissions($actor, $role->resolvedPermissions())) return false;

        // Editing a shared role is an edit of every holder, including peers
        // or the actor himself, even though central_users is not updated.
        foreach (CentralUser::where('tenant_id', $role->tenant_id)->where('ui_role', $role->slug)->get() as $holder) {
            if (!self::canManageUser($actor, $holder)) return false;
        }
        return true;
    }
}
