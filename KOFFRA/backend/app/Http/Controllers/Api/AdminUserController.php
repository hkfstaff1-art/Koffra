<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SpaceCreateRequest;
use App\Http\Requests\Auth\SpaceGrantConfirmRequest;
use App\Http\Requests\Auth\VaultGrantConfirmRequest;
use App\Http\Requests\Auth\VaultGrantStoreRequest;
use App\Models\Space;
use App\Models\SpaceKeyGrant;
use App\Models\User;
use App\Models\VaultKey;
use App\Models\VaultKeyGrant;
use App\Services\ActivityLogger;
use App\Services\DeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Comptes (admins et collaborateurs) et partage des clés :
 *  - admin : clé du coffre commun + clés de tous les espaces ;
 *  - collaborateur : clé de son seul espace, créée par un admin après vérification de l'empreinte.
 */
class AdminUserController extends Controller
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly ActivityLogger $logger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = VaultKey::current()?->version;

        $users = User::with(['vaultKeyGrants:id,user_id,key_version,type', 'space:id,uuid,owner_id', 'spaceKeyGrants:id,user_id,space_id,type'])
            ->orderBy('created_at')->get()
            ->map(function (User $u) use ($current, $request) {
                $grants = $u->vaultKeyGrants->where('key_version', $current);
                $spaceGrants = $u->space ? $u->spaceKeyGrants->where('space_id', $u->space->id) : collect();

                return [
                    'uuid' => $u->uuid,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->role,
                    'status' => $u->status,
                    'public_key' => $u->public_key,
                    // Admin : accès au coffre commun. Collaborateur : accès à son espace.
                    'vault_access' => $u->isAdmin()
                        ? self::access($grants)
                        : ($u->space ? self::access($spaceGrants) : 'none'),
                    'space_uuid' => $u->space?->uuid,
                    'totp_enabled' => $u->hasTotp(),
                    'is_me' => $u->id === $request->user()->id,
                    'last_login_at' => $u->last_login_at?->toIso8601String(),
                    'created_at' => $u->created_at?->toIso8601String(),
                ];
            });

        return response()->json(['data' => $users, 'current_vault_key_version' => $current]);
    }

    private static function access($grants): string
    {
        return match (true) {
            $grants->contains('type', 'confirmed') => 'confirmed',
            $grants->contains('type', 'sealed') => 'pending_confirmation',
            default => 'none',
        };
    }

    /**
     * Donne l'accès au coffre à un admin : clé du coffre ET clé de chaque espace, scellées pour
     * SA clé publique. L'invitant doit avoir comparé l'empreinte hors bande (affichée par l'interface).
     */
    public function grantVault(VaultGrantStoreRequest $request, string $uuid): JsonResponse
    {
        $target = User::where('uuid', $uuid)->firstOrFail();
        $version = (int) $request->validated('key_version');
        $me = $request->user();

        if ($target->id === $me->id || ! $target->isActive() || ! $target->isAdmin()) {
            return response()->json(['message' => 'Action impossible pour ce compte.', 'code' => 'invalid_target'], 422);
        }
        if (! VaultKey::where('version', $version)->where('status', VaultKey::STATUS_ACTIVE)->exists()) {
            return response()->json(['message' => 'Version de clé inconnue.', 'code' => 'invalid_key_version'], 422);
        }
        if (! $me->vaultKeyGrants()->where('key_version', $version)->where('type', VaultKeyGrant::TYPE_CONFIRMED)->exists()) {
            return response()->json(['message' => 'Vous n’avez pas accès à cette version du coffre.', 'code' => 'no_vault_access'], 403);
        }

        // Les enveloppes doivent couvrir exactement tous les espaces existants.
        $spaces = Space::pluck('id', 'uuid');
        $provided = collect($request->validated('space_grants') ?? [])->pluck('sealed_key', 'space_uuid');
        if ($spaces->keys()->sort()->values()->all() !== $provided->keys()->sort()->values()->all()) {
            return response()->json(['message' => 'Les clés de tous les espaces doivent être transmises. Rechargez la page.', 'code' => 'space_grants_mismatch'], 422);
        }

        DB::transaction(function () use ($target, $version, $request, $me, $spaces, $provided) {
            VaultKeyGrant::updateOrCreate(
                ['user_id' => $target->id, 'key_version' => $version, 'type' => VaultKeyGrant::TYPE_SEALED],
                ['encrypted_key' => $request->validated('sealed_key'), 'granted_by' => $me->id],
            );
            foreach ($provided as $spaceUuid => $sealed) {
                SpaceKeyGrant::updateOrCreate(
                    ['space_id' => $spaces[$spaceUuid], 'user_id' => $target->id, 'type' => SpaceKeyGrant::TYPE_SEALED],
                    ['encrypted_key' => $sealed, 'granted_by' => $me->id],
                );
            }
        });

        $request->session()->forget('reauth_at');
        $this->logger->log('vault.access_granted', $me, ['target' => $target->email, 'key_version' => $version]);

        return response()->json(['message' => 'Accès au coffre transmis. Il sera confirmé à la prochaine ouverture de l’admin.'], 201);
    }

    /**
     * Active l'espace d'un collaborateur : le navigateur de l'admin génère la clé d'espace et la scelle
     * pour le collaborateur (empreinte vérifiée hors bande) et pour chaque autre admin du coffre.
     */
    public function createSpace(SpaceCreateRequest $request, string $uuid): JsonResponse
    {
        $target = User::where('uuid', $uuid)->firstOrFail();
        $me = $request->user();
        $data = $request->validated();

        if (! $target->isActive() || $target->isAdmin()) {
            return response()->json(['message' => 'Action impossible pour ce compte.', 'code' => 'invalid_target'], 422);
        }

        $error = DB::transaction(function () use ($target, $me, $data) {
            if (Space::where('owner_id', $target->id)->lockForUpdate()->exists()) {
                return 'L’espace de ce collaborateur est déjà activé.';
            }
            $current = VaultKey::current();
            // Destinataires attendus : le collaborateur + tous les autres admins actifs du coffre.
            $admins = User::where('status', User::STATUS_ACTIVE)->where('role', User::ROLE_ADMIN)->where('id', '!=', $me->id)
                ->whereHas('vaultKeyGrants', fn ($q) => $q->where('key_version', $current?->version))
                ->pluck('id', 'uuid');
            $expected = $admins->put($target->uuid, $target->id);
            $provided = collect($data['sealed_grants'])->pluck('sealed_key', 'user_uuid');
            if ($expected->keys()->sort()->values()->all() !== $provided->keys()->sort()->values()->all()) {
                return 'Les clés doivent être transmises au collaborateur et à chaque administrateur. Rechargez la page.';
            }

            $space = new Space(['owner_id' => $target->id, 'created_by' => $me->id]);
            $space->uuid = $data['space_uuid'];
            $space->save();

            SpaceKeyGrant::create([
                'space_id' => $space->id, 'user_id' => $me->id, 'type' => SpaceKeyGrant::TYPE_CONFIRMED,
                'encrypted_key' => json_encode($data['own_grant']), 'granted_by' => $me->id,
            ]);
            foreach ($provided as $userUuid => $sealed) {
                SpaceKeyGrant::create([
                    'space_id' => $space->id, 'user_id' => $expected[$userUuid], 'type' => SpaceKeyGrant::TYPE_SEALED,
                    'encrypted_key' => $sealed, 'granted_by' => $me->id,
                ]);
            }

            return null;
        });

        if ($error !== null) {
            return response()->json(['message' => $error, 'code' => 'space_refused'], 422);
        }

        $request->session()->forget('reauth_at');
        $this->logger->log('space.created', $me, ['target' => $target->email]);

        return response()->json(['message' => 'Espace activé. Le collaborateur y aura accès à sa prochaine connexion.', 'space_uuid' => $data['space_uuid']], 201);
    }

    /** L'admin invité confirme son accès : ré-enveloppe la clé du coffre avec sa propre userKey. */
    public function confirmVault(VaultGrantConfirmRequest $request): JsonResponse
    {
        $user = $request->user();
        $version = (int) $request->validated('key_version');

        $confirmed = DB::transaction(function () use ($user, $version, $request) {
            $sealed = $user->vaultKeyGrants()->where('key_version', $version)->where('type', VaultKeyGrant::TYPE_SEALED)->lockForUpdate()->first();
            if ($sealed === null) {
                return false;
            }

            VaultKeyGrant::updateOrCreate(
                ['user_id' => $user->id, 'key_version' => $version, 'type' => VaultKeyGrant::TYPE_CONFIRMED],
                ['encrypted_key' => json_encode($request->validated('encrypted_key')), 'granted_by' => $sealed->granted_by],
            );
            $sealed->delete();

            return true;
        });

        if (! $confirmed) {
            return response()->json(['message' => 'Aucun accès en attente pour cette version.', 'code' => 'no_pending_grant'], 422);
        }

        $this->logger->log('vault.access_confirmed', $user, ['key_version' => $version]);

        return response()->json(['message' => 'Accès au coffre confirmé.']);
    }

    /** Confirme une clé d'espace reçue scellée (collaborateur ou admin) en la ré-enveloppant avec la userKey. */
    public function confirmSpace(SpaceGrantConfirmRequest $request): JsonResponse
    {
        $user = $request->user();
        $space = Space::where('uuid', $request->validated('space_uuid'))->first();

        $confirmed = $space !== null && DB::transaction(function () use ($user, $space, $request) {
            $sealed = $user->spaceKeyGrants()->where('space_id', $space->id)->where('type', SpaceKeyGrant::TYPE_SEALED)->lockForUpdate()->first();
            if ($sealed === null) {
                return false;
            }
            SpaceKeyGrant::updateOrCreate(
                ['space_id' => $space->id, 'user_id' => $user->id, 'type' => SpaceKeyGrant::TYPE_CONFIRMED],
                ['encrypted_key' => json_encode($request->validated('encrypted_key')), 'granted_by' => $sealed->granted_by],
            );
            $sealed->delete();

            return true;
        });

        if (! $confirmed) {
            return response()->json(['message' => 'Aucun accès en attente pour cet espace.', 'code' => 'no_pending_grant'], 422);
        }

        $this->logger->log('space.access_confirmed', $user, []);

        return response()->json(['message' => 'Accès à l’espace confirmé.']);
    }

    /** Désactive un compte : sessions fermées, appareils révoqués, toutes ses clés retirées. Ses entrées restent visibles des admins. */
    public function disable(Request $request, string $uuid): JsonResponse
    {
        $target = User::where('uuid', $uuid)->firstOrFail();

        if ($target->id === $request->user()->id) {
            return response()->json(['message' => 'Vous ne pouvez pas désactiver votre propre compte.', 'code' => 'invalid_target'], 422);
        }
        if (! $target->isActive()) {
            return response()->json(['message' => 'Compte déjà désactivé.', 'code' => 'invalid_target'], 422);
        }

        DB::transaction(function () use ($target) {
            $target->forceFill(['status' => User::STATUS_DISABLED, 'disabled_at' => now()])->save();
            $target->devices()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $target->vaultKeyGrants()->delete();
            $target->spaceKeyGrants()->delete();
            $this->devices->destroyUserSessions($target->id);
        });

        $request->session()->forget('reauth_at');
        $this->logger->log('admin.disabled', $request->user(), ['target' => $target->email, 'role' => $target->role]);

        return response()->json([
            'message' => $target->isAdmin()
                ? 'Compte désactivé. Recommandé : effectuer une rotation de la clé du coffre.'
                : 'Compte désactivé. Ses entrées restent visibles par les administrateurs.',
            'rotation_recommended' => $target->isAdmin(),
        ]);
    }
}
