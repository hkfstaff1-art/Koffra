<?php

namespace Tests\Feature;

use App\Mail\OtpCodeMail;
use App\Models\ActivityLog;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithKoffraApi;
use Tests\TestCase;

class TotpTest extends TestCase
{
    use InteractsWithKoffraApi, RefreshDatabase;

    private string $key;

    private User $owner;

    private TotpService $totp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        Mail::fake();
        $this->totp = app(TotpService::class);
        $this->key = self::b64(32);
        $this->owner = $this->createAdmin($this->key, ['name' => 'Propriétaire']);
        $this->loginWithOtp($this->owner, $this->key);
    }

    private function reauth(): void
    {
        $this->api('POST', '/auth/reauth', ['auth_key' => $this->key])->assertOk();
    }

    /** Active la double authentification et renvoie le secret (l'heure avance ensuite d'un pas). */
    private function enableTotp(): string
    {
        $this->reauth();
        $secret = $this->api('POST', '/me/totp/setup')->assertOk()->json('secret');
        $this->api('POST', '/me/totp/enable', ['code' => $this->totp->codeAt($secret, $this->totp->currentStep())])
            ->assertOk()->assertJsonPath('totp_enabled', true);
        $this->travel(TotpService::PERIOD)->seconds();

        return $secret;
    }

    private function codeNow(string $secret): string
    {
        return $this->totp->codeAt($secret, $this->totp->currentStep());
    }

    private function login(string $device = 'PC'): array
    {
        return $this->api('POST', '/auth/login', ['email' => $this->owner->email, 'auth_key' => $this->key, 'device_label' => $device])
            ->assertStatus(202)->json();
    }

    public function test_rfc6238_reference_vectors(): void
    {
        // Secret ASCII « 12345678901234567890 » de la RFC 6238 (annexe B), codes tronqués à 6 chiffres.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', $this->totp->codeAt($secret, intdiv(59, 30)));
        $this->assertSame('081804', $this->totp->codeAt($secret, intdiv(1111111109, 30)));
        $this->assertSame('005924', $this->totp->codeAt($secret, intdiv(1234567890, 30)));
        $this->assertSame('279037', $this->totp->codeAt($secret, intdiv(2000000000, 30)));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $this->totp->generateSecret());
    }

    public function test_setup_requires_reauth_and_a_valid_first_code(): void
    {
        $this->api('POST', '/me/totp/setup')->assertStatus(403)->assertJsonPath('code', 'reauth_required');

        $this->reauth();
        $setup = $this->api('POST', '/me/totp/setup')->assertOk();
        $this->assertStringStartsWith('otpauth://totp/KOFFRA%3A', $setup->json('uri'));
        $this->assertStringContainsString('issuer=KOFFRA', $setup->json('uri'));

        // Pas encore actif tant qu'un code n'a pas été validé
        $this->api('GET', '/me')->assertJsonPath('user.totp_enabled', false);
        $this->api('POST', '/me/totp/enable', ['code' => '000000'])->assertStatus(422)->assertJsonPath('code', 'totp_invalid');
        $this->api('POST', '/me/totp/enable', ['code' => $this->codeNow($setup->json('secret'))])->assertOk();
        $this->api('GET', '/me')->assertJsonPath('user.totp_enabled', true);

        // Le secret est chiffré en base et jamais renvoyé
        $raw = DB::table('users')->where('id', $this->owner->id)->value('totp_secret');
        $this->assertStringNotContainsString($setup->json('secret'), (string) $raw);
        $this->assertStringNotContainsString($setup->json('secret'), $this->api('GET', '/me')->getContent());
        $this->assertTrue(ActivityLog::where('event_type', 'security.totp_enabled')->exists());
    }

    public function test_login_on_known_device_requires_the_app_code_and_no_email(): void
    {
        $secret = $this->enableTotp();
        $this->api('POST', '/auth/logout')->assertOk();
        Mail::fake();

        $this->assertTrue($this->login()['totp_required']);
        Mail::assertNotSent(OtpCodeMail::class);
        $this->api('GET', '/me')->assertStatus(401);

        // Le code email ne permet pas de contourner l'étape
        $this->api('POST', '/auth/otp/verify', ['challenge' => fake()->uuid(), 'code' => '123456'])->assertStatus(422);
        $this->api('POST', '/auth/otp/resend')->assertStatus(422);

        $this->api('POST', '/auth/totp/verify', ['code' => '000000'])->assertStatus(422)
            ->assertJsonPath('code', 'totp_invalid')->assertJsonPath('remaining_attempts', 4);
        $this->api('POST', '/auth/totp/verify', ['code' => $this->codeNow($secret)])->assertOk()
            ->assertJsonPath('user.totp_enabled', true);
        $this->api('GET', '/me')->assertOk();
    }

    public function test_new_device_is_approved_by_the_app_code_and_codes_cannot_be_replayed(): void
    {
        $secret = $this->enableTotp();
        $this->newBrowser();
        Mail::fake();

        $this->login('Téléphone');
        Mail::assertNotSent(OtpCodeMail::class);
        $code = $this->codeNow($secret);
        $this->api('POST', '/auth/totp/verify', ['code' => $code])->assertOk()->assertCookie('koffra_device');
        $this->assertNotNull(TrustedDevice::where('device_label', 'Téléphone')->value('approved_at'));

        // Même code, même fenêtre de temps : refusé (anti-rejeu)
        $this->newBrowser();
        $this->login('Autre PC');
        $this->api('POST', '/auth/totp/verify', ['code' => $code])->assertStatus(422);
        $this->assertNull(TrustedDevice::where('device_label', 'Autre PC')->value('approved_at'));
    }

    public function test_too_many_wrong_codes_cancel_the_login(): void
    {
        $secret = $this->enableTotp();
        $this->newBrowser();
        $this->login();

        for ($i = 4; $i >= 1; $i--) {
            $this->api('POST', '/auth/totp/verify', ['code' => '000000'])->assertJsonPath('remaining_attempts', $i);
        }
        $this->api('POST', '/auth/totp/verify', ['code' => '000000'])->assertJsonPath('code', 'totp_locked');
        // Même le bon code ne passe plus : il faut recommencer avec le mot de passe
        $this->api('POST', '/auth/totp/verify', ['code' => $this->codeNow($secret)])->assertStatus(422);
        $this->api('GET', '/me')->assertStatus(401);
        $this->assertSame(5, ActivityLog::where('event_type', 'auth.totp_failed')->count());
    }

    public function test_failures_are_also_limited_per_account_across_login_attempts(): void
    {
        $secret = $this->enableTotp();
        $this->newBrowser();
        $this->login();
        for ($i = 0; $i < 4; $i++) {
            $this->api('POST', '/auth/totp/verify', ['code' => '000000'])->assertStatus(422);
        }
        // Nouvelle tentative (nouveau navigateur) : le compteur du compte continue
        $this->newBrowser();
        $this->login();
        $this->api('POST', '/auth/totp/verify', ['code' => '000000'])->assertStatus(422);
        $this->api('POST', '/auth/totp/verify', ['code' => $this->codeNow($secret)])->assertStatus(429)
            ->assertJsonPath('code', 'totp_throttled');

        $this->travel(16)->minutes();
        $this->api('POST', '/auth/totp/verify', ['code' => $this->codeNow($secret)])->assertOk();
    }

    public function test_codes_from_adjacent_time_steps_are_accepted_but_not_older_ones(): void
    {
        $secret = $this->enableTotp();
        $this->travel(5 * TotpService::PERIOD)->seconds();
        $this->newBrowser();
        $this->login();
        $step = $this->totp->currentStep();
        $this->api('POST', '/auth/totp/verify', ['code' => $this->totp->codeAt($secret, $step - 3)])->assertStatus(422);
        $this->api('POST', '/auth/totp/verify', ['code' => $this->totp->codeAt($secret, $step - 1)])->assertOk();
    }

    public function test_disable_requires_reauth_and_a_code(): void
    {
        $secret = $this->enableTotp();
        $this->api('POST', '/me/totp/disable', ['code' => $this->codeNow($secret)])->assertStatus(403);
        $this->reauth();
        $this->api('POST', '/me/totp/disable', ['code' => '000000'])->assertStatus(422);
        $this->api('POST', '/me/totp/disable', ['code' => $this->codeNow($secret)])->assertOk()->assertJsonPath('totp_enabled', false);
        $this->assertNull($this->owner->fresh()->totp_secret);

        // Connexion de nouveau par code email
        $this->newBrowser();
        $this->loginWithOtp($this->owner, $this->key);
    }

    public function test_account_recovery_resets_two_factor(): void
    {
        $this->enableTotp();
        $recoveryAuth = self::b64(32);
        $this->reauth();
        $this->api('POST', '/me/recovery-key', ['recovery' => [
            'auth_key' => $recoveryAuth, 'encrypted_user_key' => self::envelope(), 'fingerprint' => bin2hex(random_bytes(16)),
        ]])->assertOk();

        $this->newBrowser();
        Mail::fake();
        $start = $this->api('POST', '/recovery/start', ['email' => $this->owner->email, 'recovery_auth_key' => $recoveryAuth])->assertStatus(202);
        $this->api('POST', '/recovery/verify', ['challenge' => $start->json('challenge'), 'code' => $this->lastOtpCode()])->assertOk();
        $newKey = self::b64(32);
        $m = self::accountMaterial($newKey);
        $this->api('POST', '/recovery/complete', [
            'auth_key' => $newKey, 'kdf_params' => $m['kdf_params'], 'encrypted_user_key' => $m['encrypted_user_key'],
            'recovery' => $m['recovery'], 'device_label' => 'Nouveau PC',
        ])->assertOk()->assertJsonPath('user.totp_enabled', false);

        $this->assertNull($this->owner->fresh()->totp_secret);
    }

    public function test_admins_see_who_has_two_factor(): void
    {
        $this->enableTotp();
        $this->api('GET', '/admins')->assertOk()->assertJsonPath('data.0.totp_enabled', true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
