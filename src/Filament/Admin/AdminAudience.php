<?php

declare(strict_types=1);

namespace PelicanProvisioner\Filament\Admin;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The users a normal admin may assign a quota or a ban to. Users the panel protects from the actor are left out, such as root administrators.
 */
final class AdminAudience
{
    public static function selectableUsers(Builder $query): Builder
    {
        $actor = user();

        if ($actor?->isRootAdmin()) {
            return $query;
        }

        $query->whereDoesntHave('roles', fn (Builder $roles): Builder => $roles->where('name', Role::ROOT_ADMIN));

        // Since 1.0.1 the panel also protects users whose roles hold a permission the actor lacks. Node limits depend on all roles of a user together, so accepts() checks those.
        if ($actor instanceof User && method_exists($actor, 'holdsPermissionsOf')) {
            $stronger = Role::query()->get()->reject(fn (Role $role): bool => $actor->holdsPermissionsOf(collect([$role])))->modelKeys();

            $query->whereDoesntHave('roles', fn (Builder $roles): Builder => $roles->whereKey($stronger));
        }

        return $query;
    }

    public static function canSeeEmails(): bool
    {
        return user()?->can('viewList user') ?? false;
    }

    public static function accepts(mixed $userId): bool
    {
        $target = User::query()->find($userId);

        return $target instanceof User && (user()?->canTarget($target) ?? false);
    }

    public static function matchingUsers(Builder $query, string $search): void
    {
        $search = trim($search);

        if ($search === '' || mb_strlen($search) > 255) {
            return;
        }

        // The panel stores both columns in lower case, and only MySQL and PostgreSQL have an escape character by default.
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
        $withEmail = self::canSeeEmails();

        $query->whereHas('user', function (Builder $user) use ($like, $withEmail): void {
            $user->where(function (Builder $nested) use ($like, $withEmail): void {
                $nested->whereRaw("username like ? escape '!'", [$like]);

                if ($withEmail) {
                    $nested->orWhereRaw("email like ? escape '!'", [$like]);
                }
            });
        });
    }
}
