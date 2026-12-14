<?php

namespace App\Services;

use App\Models\Space;
use App\Models\SpaceKeyGrant;
use App\Models\User;
use App\Models\VaultKey;
use App\Models\VaultKeyGrant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Règles d'accès au coffre (contrôlées côté serveur, en plus du chiffrement) :
 *  - admin : coffre commun (space_id NULL) + tous les espaces dont il détient la clé ;
 *  - collaborateur : uniquement son propre espace, jamais le coffre commun.
 */
class VaultService
{
    /** Un admin accède au coffre commun s'il détient un accès confirmé à la version active de la clé. */
    public function canAccess(User $user): bool
    {
        $current = VaultKey::current();

        return $user->isAdmin() && $current !== null && $user->isActive() && $user->vaultKeyGrants()
            ->where('key_version', $current->version)
            ->where('type', VaultKeyGrant::TYPE_CONFIRMED)
            ->exists();
    }

    /** Accès aux routes du coffre : admin avec la clé commune, ou collaborateur avec la clé de son espace. */
    public function canUse(User $user): bool
    {
        if (! $user->isActive()) {
            return false;
        }
        if ($user->isAdmin()) {
            return $this->canAccess($user);
        }
        $space = $user->space;

        return $space !== null && $this->hasSpaceKey($user, $space);
    }

    public function hasSpaceKey(User $user, Space $space): bool
    {
        return $user->spaceKeyGrants()->where('space_id', $space->id)->where('type', SpaceKeyGrant::TYPE_CONFIRMED)->exists();
    }

    /**
     * Identifiants des espaces lisibles par l'utilisateur (hors coffre commun).
     *
     * @return list<int>
     */
    public function readableSpaceIds(User $user): array
    {
        if (! $user->isAdmin()) {
            $space = $user->space;

            return $space !== null && $this->hasSpaceKey($user, $space) ? [$space->id] : [];
        }

        return $user->spaceKeyGrants()->where('type', SpaceKeyGrant::TYPE_CONFIRMED)
            ->pluck('space_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Restreint une requête (entrées ou catégories) à ce que l'utilisateur peut voir.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function scope(Builder $query, User $user): Builder
    {
        $spaces = $this->readableSpaceIds($user);

        return $query->where(function (Builder $q) use ($user, $spaces) {
            if ($user->isAdmin()) {
                $q->whereNull('space_id');
            } else {
                $q->whereRaw('1 = 0');
            }
            if ($spaces !== []) {
                $q->orWhereIn('space_id', $spaces);
            }
        });
    }

    /**
     * Espace cible d'une écriture : null = coffre commun (admin uniquement).
     * Renvoie false si l'utilisateur ne peut pas écrire à cet endroit.
     */
    public function writableSpace(User $user, ?string $spaceUuid): Space|null|false
    {
        if ($spaceUuid === null) {
            return $user->isAdmin() ? null : false;
        }
        $space = Space::where('uuid', $spaceUuid)->first();
        if ($space === null || ! in_array($space->id, $this->readableSpaceIds($user), true)) {
            return false;
        }

        return $space;
    }

    /** Versions de clé acceptées pour écrire : la version active et, pendant une rotation, la nouvelle. */
    public function writableKeyVersions(): array
    {
        return VaultKey::whereIn('status', [VaultKey::STATUS_ACTIVE, VaultKey::STATUS_ROTATING])
            ->pluck('version')->map(fn ($v) => (int) $v)->all();
    }

    public function isWritableVersion(int $version): bool
    {
        return in_array($version, $this->writableKeyVersions(), true);
    }

    /** Version de clé valide pour l'emplacement : clé commune active/rotation, ou version unique d'un espace. */
    public function isWritableVersionFor(?Space $space, int $version): bool
    {
        return $space === null ? $this->isWritableVersion($version) : $version === Space::KEY_VERSION;
    }
}
