<?php

namespace Tests\Feature;

use App\Mail\InvitationMail;
use App\Models\Attachment;
use App\Models\Invitation;
use App\Models\Space;
use App\Models\SpaceKeyGrant;
use App\Models\User;
use App\Models\VaultItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithKoffraApi;
use Tests\TestCase;

/**
 * Rôle collaborateur : un espace personnel chiffré avec sa propre clé.
 * Le collaborateur ne voit QUE son espace ; les admins voient tout.
 */
class CollaboratorSpacesTest extends TestCase
{
    use InteractsWithKoffraApi, RefreshDatabase;

    private string $adminKey;

    private User $admin;

    private array $adminCookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        Mail::fake();
        Storage::fake('local');
        $this->adminKey = self::b64(32);
        $this->admin = $this->createAdmin($this->adminKey);
        $this->loginWithOtp($this->admin, $this->adminKey);
        $this->adminCookies = $this->browserCookies;
    }

    private static function sealedSpaceKey(): string
    {
        return self::b64(96); // 128 caractères
    }

    private function asAdmin(): void
    {
        $this->browserCookies = $this->adminCookies;
    }

    private function reauth(string $key): void
    {
        $this->api('POST', '/auth/reauth', ['auth_key' => $key])->assertOk();
    }

    /** Collaborateur connecté dont l'espace est activé et confirmé (état final du parcours). */
    private function collaboratorWithSpace(string $key): array
    {
        $user = User::factory()->create(['password' => $key]);
        $user->forceFill(['role' => User::ROLE_COLLABORATOR])->save();
        $space = new Space(['owner_id' => $user->id, 'created_by' => $this->admin->id]);
        $space->save();
        foreach ([$user, $this->admin] as $u) {
            SpaceKeyGrant::create(['space_id' => $space->id, 'user_id' => $u->id, 'type' => 'confirmed', 'encrypted_key' => json_encode(self::envelope())]);
        }

        return [$user, $space];
    }

    private function item(array $overrides = []): array
    {
        return ['uuid' => (string) Str::uuid(), 'key_version' => 1, 'payload' => self::envelope(), ...$overrides];
    }

    public function test_full_flow_invite_collaborator_activate_space_and_confirm(): void
    {
        // 1. Invitation « collaborateur » : ne consomme pas de place admin.
        $this->reauth($this->adminKey);
        $this->api('POST', '/invitations', ['email' => 'collab@example.test', 'role' => 'collaborator'])
            ->assertCreated()->assertJsonPath('role', 'collaborator');
        Mail::assertSent(InvitationMail::class, fn (InvitationMail $m) => $m->role === 'collaborator');
        $this->assertSame(1, $this->api('GET', '/me')->json('limits.used_seats'));

        // 2. Acceptation : le compte créé a le rôle collaborateur, sans aucun accès.
        $token = Str::after(Mail::sent(InvitationMail::class)->last()->acceptUrl, '#');
        $this->newBrowser();
        $start = $this->api('POST', '/invitations/accept/start', ['token' => $token])->assertOk()->assertJsonPath('role', 'collaborator');
        $collabKey = self::b64(32);
        $this->api('POST', '/invitations/accept', [
            ...self::accountMaterial($collabKey), 'name' => 'Paul Collab', 'device_label' => 'PC Paul',
        ])->assertCreated()->assertJsonPath('user.role', 'collaborator')->assertJsonPath('space_uuid', null);
        $collabCookies = $this->browserCookies;
        $collab = User::where('uuid', $start->json('user_uuid'))->firstOrFail();

        $this->api('GET', '/vault-items')->assertForbidden();
        $this->api('GET', '/admins')->assertForbidden();
        $this->api('GET', '/activity')->assertForbidden();
        $this->api('GET', '/invitations')->assertForbidden();

        // 3. Activation de l'espace par l'admin : les clés doivent couvrir le collaborateur (et les autres admins).
        $this->asAdmin();
        $spaceUuid = (string) Str::uuid();
        $this->reauth($this->adminKey);
        $this->api('POST', "/admins/{$collab->uuid}/space", [
            'space_uuid' => $spaceUuid, 'own_grant' => self::envelope(), 'sealed_grants' => [['user_uuid' => (string) Str::uuid(), 'sealed_key' => self::sealedSpaceKey()]],
        ])->assertStatus(422)->assertJsonPath('code', 'space_refused');
        $this->reauth($this->adminKey);
        $this->api('POST', "/admins/{$collab->uuid}/space", [
            'space_uuid' => $spaceUuid, 'own_grant' => self::envelope(), 'sealed_grants' => [['user_uuid' => $collab->uuid, 'sealed_key' => self::sealedSpaceKey()]],
        ])->assertCreated();
        $this->assertSame('pending_confirmation', collect($this->api('GET', '/admins')->json('data'))->firstWhere('uuid', $collab->uuid)['vault_access']);
        $this->assertSame($spaceUuid, collect($this->api('GET', '/me')->json('keys.space_grants'))->first()['space_uuid']);

        // 4. Le collaborateur confirme sa clé puis accède à son espace.
        $this->browserCookies = $collabCookies;
        $me = $this->api('GET', '/me')->assertOk()->assertJsonPath('space_uuid', $spaceUuid);
        $this->assertSame('sealed', $me->json('keys.space_grants.0.type'));
        $this->assertSame([], $me->json('keys.vault_key_grants'));
        $this->api('GET', '/vault-items')->assertForbidden();
        $this->api('POST', '/space-grants/confirm', ['space_uuid' => $spaceUuid, 'encrypted_key' => self::envelope()])->assertOk();
        $this->api('GET', '/vault-items')->assertOk()->assertJsonCount(0, 'data');
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $spaceUuid]))->assertCreated()->assertJsonPath('data.space_uuid', $spaceUuid);
    }

    public function test_collaborator_sees_and_touches_only_their_own_space(): void
    {
        // Entrée du coffre commun, créée par l'admin
        $common = $this->item();
        $this->api('POST', '/vault-items', $common)->assertCreated()->assertJsonPath('data.space_uuid', null);

        // Autre collaborateur et son entrée
        [$other, $otherSpace] = $this->collaboratorWithSpace(self::b64(32));
        $otherItem = $this->item(['space_uuid' => $otherSpace->uuid]);
        $this->api('POST', '/vault-items', $otherItem)->assertCreated();

        $key = self::b64(32);
        [$collab, $space] = $this->collaboratorWithSpace($key);
        $this->newBrowser();
        $this->loginWithOtp($collab, $key, 'PC collab');

        // Écriture : uniquement dans son espace, avec la version de clé de l'espace
        $this->api('POST', '/vault-items', $this->item())->assertForbidden()->assertJsonPath('code', 'forbidden_space');
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $otherSpace->uuid]))->assertForbidden();
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $space->uuid, 'key_version' => 2]))->assertStatus(409);
        $mine = $this->item(['space_uuid' => $space->uuid]);
        $this->api('POST', '/vault-items', $mine)->assertCreated();

        // Lecture : ni le coffre commun, ni l'espace d'un autre
        $list = $this->api('GET', '/vault-items?trashed=with')->assertOk();
        $this->assertSame([$mine['uuid']], array_column($list->json('data'), 'uuid'));
        foreach ([$common['uuid'], $otherItem['uuid']] as $uuid) {
            $this->api('GET', "/vault-items/$uuid")->assertNotFound();
            $this->api('PATCH', "/vault-items/$uuid", ['revision' => 1, 'favorite' => true])->assertNotFound();
            $this->api('DELETE', "/vault-items/$uuid")->assertNotFound();
        }
        $this->assertFalse(VaultItem::where('uuid', $common['uuid'])->value('favorite'));

        // Corbeille et suppression définitive : uniquement ses entrées
        $this->api('DELETE', "/vault-items/{$mine['uuid']}")->assertOk();
        $this->asAdmin();
        $this->api('DELETE', "/vault-items/{$common['uuid']}")->assertOk();
        $this->newBrowser();
        $this->loginWithOtp($collab, $key, 'PC collab 2');
        $this->reauth($key);
        $this->api('POST', '/vault-items/purge', ['uuids' => [$mine['uuid'], $common['uuid']]])->assertOk()->assertJsonPath('deleted', 1);
        $this->assertNotNull(VaultItem::withTrashed()->where('uuid', $common['uuid'])->first());

        // Administration et clé commune : refusées
        $this->api('GET', '/vault-keys/status')->assertForbidden();
        $this->api('GET', '/admins')->assertForbidden();
        $this->reauth($key);
        $this->api('POST', '/invitations', ['email' => 'x@example.test', 'role' => 'admin'])->assertForbidden();
    }

    public function test_categories_are_scoped_to_their_space(): void
    {
        $key = self::b64(32);
        [$collab, $space] = $this->collaboratorWithSpace($key);

        $commonCat = ['uuid' => (string) Str::uuid(), 'key_version' => 1, 'name' => self::envelope()];
        $this->api('POST', '/categories', $commonCat)->assertCreated()->assertJsonPath('data.space_uuid', null);

        $this->newBrowser();
        $this->loginWithOtp($collab, $key, 'PC collab');
        $this->api('POST', '/categories', [...$commonCat, 'uuid' => (string) Str::uuid()])->assertForbidden();
        $myCat = ['uuid' => (string) Str::uuid(), 'key_version' => 1, 'space_uuid' => $space->uuid, 'name' => self::envelope()];
        $this->api('POST', '/categories', $myCat)->assertCreated()->assertJsonPath('data.space_uuid', $space->uuid);

        $this->assertSame([$myCat['uuid']], array_column($this->api('GET', '/categories')->json('data'), 'uuid'));
        $this->api('PATCH', "/categories/{$commonCat['uuid']}", ['icon' => 'x'])->assertNotFound();
        $this->api('DELETE', "/categories/{$commonCat['uuid']}")->assertNotFound();

        // Une entrée ne peut pas être rangée dans la catégorie d'un autre emplacement
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $space->uuid, 'category_uuid' => $commonCat['uuid']]))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_category');
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $space->uuid, 'category_uuid' => $myCat['uuid']]))->assertCreated();
    }

    public function test_admin_sees_and_edits_every_space(): void
    {
        $key = self::b64(32);
        [$collab, $space] = $this->collaboratorWithSpace($key);
        $this->newBrowser();
        $this->loginWithOtp($collab, $key, 'PC collab');
        $theirs = $this->item(['space_uuid' => $space->uuid]);
        $this->api('POST', '/vault-items', $theirs)->assertCreated();

        $this->asAdmin();
        $common = $this->item();
        $this->api('POST', '/vault-items', $common)->assertCreated();
        $this->assertEqualsCanonicalizing([$theirs['uuid'], $common['uuid']], array_column($this->api('GET', '/vault-items')->json('data'), 'uuid'));

        // Modification par l'admin : version de l'espace exigée (le contenu reste lié à la clé de l'espace)
        $this->api('PATCH', "/vault-items/{$theirs['uuid']}", ['revision' => 1, 'payload' => self::envelope(), 'key_version' => 2])->assertStatus(409);
        $this->api('PATCH', "/vault-items/{$theirs['uuid']}", ['revision' => 1, 'payload' => self::envelope(), 'key_version' => 1])
            ->assertOk()->assertJsonPath('data.space_uuid', $space->uuid)->assertJsonPath('data.revision', 2);

        // L'admin peut aussi écrire dans l'espace du collaborateur
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $space->uuid]))->assertCreated();

        // Collaborateur désactivé : ses entrées restent visibles des admins
        $this->reauth($this->adminKey);
        $this->api('DELETE', "/admins/{$collab->uuid}")->assertOk()->assertJsonPath('rotation_recommended', false);
        $this->assertSame(0, $collab->spaceKeyGrants()->count());
        $this->assertCount(3, $this->api('GET', '/vault-items')->json('data'));
    }

    public function test_collaborator_cannot_read_attachments_of_other_spaces(): void
    {
        $common = $this->item();
        $this->api('POST', '/vault-items', $common)->assertCreated();
        $att = (string) Str::uuid();
        $blob = random_bytes(64);
        $this->apiMultipart("/vault-items/{$common['uuid']}/attachments", [
            'uuid' => $att, 'file' => UploadedFile::fake()->createWithContent('x.bin', $blob), 'ciphertext_sha256' => hash('sha256', $blob),
        ])->assertCreated();

        $key = self::b64(32);
        [$collab] = $this->collaboratorWithSpace($key);
        $this->newBrowser();
        $this->loginWithOtp($collab, $key, 'PC collab');
        $this->api('GET', "/attachments/$att")->assertNotFound();
        $this->api('DELETE', "/attachments/$att")->assertNotFound();
        $this->assertTrue(Attachment::where('uuid', $att)->exists());
        $this->apiMultipart("/vault-items/{$common['uuid']}/attachments", [
            'uuid' => (string) Str::uuid(), 'file' => UploadedFile::fake()->createWithContent('y.bin', $blob), 'ciphertext_sha256' => hash('sha256', $blob),
        ])->assertNotFound();
    }

    public function test_new_admin_must_receive_every_space_key_and_rotation_ignores_spaces(): void
    {
        [, $space] = $this->collaboratorWithSpace(self::b64(32));
        $this->api('POST', '/vault-items', $this->item(['space_uuid' => $space->uuid]))->assertCreated();

        $second = User::factory()->create();
        $this->reauth($this->adminKey);
        $this->api('POST', "/admins/{$second->uuid}/vault-grant", ['key_version' => 1, 'sealed_key' => self::b64(84), 'space_grants' => []])
            ->assertStatus(422)->assertJsonPath('code', 'space_grants_mismatch');
        $this->reauth($this->adminKey);
        $this->api('POST', "/admins/{$second->uuid}/vault-grant", [
            'key_version' => 1, 'sealed_key' => self::b64(84), 'space_grants' => [['space_uuid' => $space->uuid, 'sealed_key' => self::sealedSpaceKey()]],
        ])->assertCreated();
        $this->assertSame('sealed', $second->spaceKeyGrants()->value('type'));

        // Un collaborateur ne peut pas recevoir la clé du coffre commun
        [$collab] = $this->collaboratorWithSpace(self::b64(32));
        $this->reauth($this->adminKey);
        $this->api('POST', "/admins/{$collab->uuid}/vault-grant", ['key_version' => 1, 'sealed_key' => self::b64(84), 'space_grants' => []])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_target');

        // Rotation : seules les données du coffre commun sont à re-chiffrer
        $this->reauth($this->adminKey);
        $this->api('POST', '/vault-keys', ['version' => 2, 'own_grant' => self::envelope(), 'sealed_grants' => [['user_uuid' => $second->uuid, 'sealed_key' => self::b64(84)]]])
            ->assertCreated()->assertJsonPath('remaining.items', 0);
        $this->api('POST', '/vault-keys/2/activate')->assertOk();
    }

    public function test_collaborator_invitations_do_not_count_against_the_admin_limit(): void
    {
        config(['koffra.max_accounts' => 2]);
        $this->reauth($this->adminKey);
        $this->api('POST', '/invitations', ['email' => 'a2@example.test'])->assertCreated()->assertJsonPath('role', 'admin');
        $this->reauth($this->adminKey);
        $this->api('POST', '/invitations', ['email' => 'a3@example.test'])->assertStatus(422)->assertJsonPath('code', 'seat_limit');
        for ($i = 0; $i < 3; $i++) {
            $this->reauth($this->adminKey);
            $this->api('POST', '/invitations', ['email' => "c$i@example.test", 'role' => 'collaborator'])->assertCreated();
        }
        $this->reauth($this->adminKey);
        $this->api('POST', '/invitations', ['email' => 'z@example.test', 'role' => 'superadmin'])->assertStatus(422);
        $this->assertSame(3, Invitation::where('role', 'collaborator')->count());
    }
}
