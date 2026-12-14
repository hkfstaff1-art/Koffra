<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordUpdateRequest;
use App\Http\Requests\Auth\RecoveryKeyRequest;
use App\Http\Requests\Auth\TotpCodeRequest;
use App\Services\AccountService;
use App\Services\ActivityLogger;
use App\Services\AuthSessionService;
use App\Services\DeviceService;
use App\Services\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly AuthSessionService $sessions,
        private readonly DeviceService $devices,
        private readonly ActivityLogger $logger,
        private readonly TotpService $totp,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->sessions->mePayload($request->user(), $request->attributes->get('device')));
    }

    /** Changement de mot de passe : nouvelle authKey + nouvelle enveloppe de la userKey. */
    public function updatePassword(PasswordUpdateRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->accounts->updatePassword($user, $request->validated());

        // Les autres sessions sont fermées ; la session courante est conservée.
        $this->devices->destroyUserSessions($user->id, $request->session()->getId());
        $request->session()->forget('reauth_at');
        $this->logger->log('security.password_changed', $user);

        return response()->json(['message' => 'Mot de passe modifié. Les autres sessions ont été fermées.']);
    }

    /** Nouvelle clé de récupération : l'ancienne est révoquée. */
    public function regenerateRecoveryKey(RecoveryKeyRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->accounts->storeRecovery($user, $request->validated('recovery'));
        $request->session()->forget('reauth_at');
        $this->logger->log('security.recovery_key_regenerated', $user);

        return response()->json(['message' => 'Nouvelle clé de récupération enregistrée. L’ancienne ne fonctionne plus.']);
    }

    /**
     * Double authentification, étape 1 : nouveau secret (pas encore actif) à scanner.
     * Exige une réauthentification récente.
     */
    public function totpSetup(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasTotp()) {
            return response()->json(['message' => 'La double authentification est déjà activée.', 'code' => 'totp_already_enabled'], 409);
        }

        $secret = $this->totp->generateSecret();
        $user->forceFill(['totp_secret' => $secret, 'totp_last_step' => null])->save();

        return response()->json(['secret' => $secret, 'uri' => $this->totp->provisioningUri($user, $secret)]);
    }

    /** Étape 2 : un premier code valide prouve que l'application est bien configurée. */
    public function totpEnable(TotpCodeRequest $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasTotp()) {
            return response()->json(['message' => 'La double authentification est déjà activée.', 'code' => 'totp_already_enabled'], 409);
        }
        if ($user->totp_secret === null) {
            return response()->json(['message' => 'Recommencez la configuration.', 'code' => 'totp_not_started'], 422);
        }
        if (! $this->totp->verify($user, $request->validated('code'))) {
            return response()->json(['message' => 'Code incorrect : vérifiez l’heure du téléphone et réessayez.', 'code' => 'totp_invalid'], 422);
        }

        $user->forceFill(['totp_enabled_at' => now()])->save();
        $request->session()->forget('reauth_at');
        $this->logger->log('security.totp_enabled', $user);

        return response()->json(['message' => 'Double authentification activée.', 'totp_enabled' => true]);
    }

    /** Désactivation : réauthentification récente ET code de l'application. */
    public function totpDisable(TotpCodeRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasTotp()) {
            return response()->json(['message' => 'La double authentification n’est pas activée.', 'code' => 'totp_not_enabled'], 409);
        }
        if (! $this->totp->verify($user, $request->validated('code'))) {
            return response()->json(['message' => 'Code incorrect.', 'code' => 'totp_invalid'], 422);
        }

        $user->forceFill(['totp_secret' => null, 'totp_enabled_at' => null, 'totp_last_step' => null])->save();
        $request->session()->forget('reauth_at');
        $this->logger->log('security.totp_disabled', $user);

        return response()->json(['message' => 'Double authentification désactivée.', 'totp_enabled' => false]);
    }
}
