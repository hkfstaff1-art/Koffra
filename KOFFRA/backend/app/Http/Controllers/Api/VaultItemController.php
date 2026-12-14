<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vault\StoreVaultItemRequest;
use App\Http\Requests\Vault\UpdateVaultItemRequest;
use App\Http\Resources\VaultItemResource;
use App\Models\Category;
use App\Models\Space;
use App\Models\VaultItem;
use App\Services\ActivityLogger;
use App\Services\AttachmentStorage;
use App\Services\VaultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Entrées du coffre (commun ou espace d'un collaborateur). Le serveur ne manipule que du contenu chiffré ;
 * la recherche et le filtrage par type/titre se font dans le navigateur après déchiffrement.
 */
class VaultItemController extends Controller
{
    private const RELATIONS = ['category:id,uuid', 'space:id,uuid', 'attachments'];

    public function __construct(
        private readonly VaultService $vault,
        private readonly ActivityLogger $logger,
        private readonly AttachmentStorage $storage,
    ) {}

    /** Pagination serveur : le client charge toutes les pages pour sa recherche locale. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'trashed' => ['sometimes', 'in:only,with,without'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $query = $this->vault->scope(VaultItem::with(['category:id,uuid', 'space:id,uuid', 'attachments']), $request->user())->orderBy('id');
        match ($validated['trashed'] ?? 'without') {
            'only' => $query->onlyTrashed(),
            'with' => $query->withTrashed(),
            default => null,
        };

        return VaultItemResource::collection($query->paginate($validated['per_page'] ?? 200));
    }

    public function show(Request $request, string $uuid): VaultItemResource
    {
        return new VaultItemResource($this->find($request, $uuid, withTrashed: true)->load(self::RELATIONS));
    }

    public function store(StoreVaultItemRequest $request): JsonResponse
    {
        $data = $request->validated();
        $space = $this->vault->writableSpace($request->user(), $data['space_uuid'] ?? null);
        if ($space === false) {
            return $this->forbiddenSpace();
        }
        if (! $this->vault->isWritableVersionFor($space, (int) $data['key_version'])) {
            return $this->staleKey();
        }
        $categoryId = $this->categoryId($request, $data['category_uuid'] ?? null, $space);
        if ($categoryId === false) {
            return $this->invalidCategory();
        }

        $item = new VaultItem([
            'category_id' => $categoryId,
            'space_id' => $space?->id,
            'ciphertext' => $data['payload']['c'],
            'nonce' => $data['payload']['n'],
            'crypto_version' => $data['payload']['v'],
            'key_version' => $data['key_version'],
            'favorite' => $data['favorite'] ?? false,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        $item->uuid = $data['uuid'];
        $item->save();

        $this->logger->log('item.created', $request->user(), ['item' => $item->uuid]);

        return (new VaultItemResource($item->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(UpdateVaultItemRequest $request, string $uuid): JsonResponse
    {
        $data = $request->validated();

        $result = DB::transaction(function () use ($uuid, $data, $request) {
            $item = $this->vault->scope(VaultItem::query(), $request->user())->where('uuid', $uuid)->lockForUpdate()->first();
            if ($item === null) {
                return 404;
            }
            // L'espace d'une entrée ne change jamais : son contenu est lié à la clé de cet espace.
            if (isset($data['key_version']) && ! $this->vault->isWritableVersionFor($item->space, (int) $data['key_version'])) {
                return 410;
            }
            if ($item->revision !== (int) $data['revision']) {
                return 409;
            }

            if (isset($data['payload'])) {
                $item->ciphertext = $data['payload']['c'];
                $item->nonce = $data['payload']['n'];
                $item->crypto_version = $data['payload']['v'];
                $item->key_version = $data['key_version'];
            }
            if (array_key_exists('category_uuid', $data)) {
                $categoryId = $this->categoryId($request, $data['category_uuid'], $item->space);
                if ($categoryId === false) {
                    return 422;
                }
                $item->category_id = $categoryId;
            }
            if (array_key_exists('favorite', $data)) {
                $item->favorite = $data['favorite'];
            }
            if (array_key_exists('archived', $data)) {
                $item->archived_at = $data['archived'] ? ($item->archived_at ?? now()) : null;
            }
            $item->updated_by = $request->user()->id;
            $item->revision++;
            $item->save();

            return $item;
        });

        if ($result === 404) {
            return response()->json(['message' => 'Entrée introuvable.'], 404);
        }
        if ($result === 410) {
            return $this->staleKey();
        }
        if ($result === 422) {
            return $this->invalidCategory();
        }
        if ($result === 409) {
            return response()->json([
                'message' => 'Cette entrée a été modifiée entre-temps par un autre utilisateur. Rechargez-la avant de l’enregistrer.',
                'code' => 'revision_conflict',
            ], 409);
        }

        $this->logger->log('item.updated', $request->user(), ['item' => $uuid]);

        return (new VaultItemResource($result->load(self::RELATIONS)))->response();
    }

    /** Mise à la corbeille (restaurable). */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $item = $this->find($request, $uuid);
        $item->delete();
        $this->logger->log('item.trashed', $request->user(), ['item' => $uuid]);

        return response()->json(['message' => 'Entrée placée dans la corbeille.']);
    }

    public function restore(Request $request, string $uuid): JsonResponse
    {
        $item = $this->vault->scope(VaultItem::onlyTrashed(), $request->user())->where('uuid', $uuid)->firstOrFail();
        $item->restore();
        $this->logger->log('item.restored', $request->user(), ['item' => $uuid]);

        return (new VaultItemResource($item->load(self::RELATIONS)))->response();
    }

    /** Suppression définitive depuis la corbeille (réauthentification exigée). */
    public function forceDestroy(Request $request, string $uuid): JsonResponse
    {
        $item = $this->vault->scope(VaultItem::onlyTrashed(), $request->user())->where('uuid', $uuid)->firstOrFail();

        DB::transaction(function () use ($item) {
            foreach ($item->attachments as $attachment) {
                $this->storage->delete($attachment->storage_key);
            }
            $item->forceDelete();
        });

        $request->session()->forget('reauth_at');
        $this->logger->log('item.deleted_permanently', $request->user(), ['item' => $uuid]);

        return response()->json(['message' => 'Entrée supprimée définitivement.']);
    }

    /**
     * Suppression définitive de plusieurs entrées de la corbeille en une seule réauthentification
     * (« Vider la corbeille », suppression des données de test). Seules les entrées déjà en corbeille sont touchées.
     */
    public function purge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuids' => ['required', 'array', 'min:1', 'max:500'],
            'uuids.*' => ['required', 'uuid', 'distinct'],
        ]);

        $items = $this->vault->scope(VaultItem::onlyTrashed(), $request->user())->with('attachments')->whereIn('uuid', $data['uuids'])->get();

        DB::transaction(function () use ($items) {
            foreach ($items as $item) {
                foreach ($item->attachments as $attachment) {
                    $this->storage->delete($attachment->storage_key);
                }
                $item->forceDelete();
            }
        });

        $request->session()->forget('reauth_at');
        foreach ($items as $item) {
            $this->logger->log('item.deleted_permanently', $request->user(), ['item' => $item->uuid]);
        }

        return response()->json(['deleted' => $items->count()]);
    }

    private function find(Request $request, string $uuid, bool $withTrashed = false): VaultItem
    {
        return $this->vault->scope(VaultItem::query(), $request->user())
            ->when($withTrashed, fn ($q) => $q->withTrashed())->where('uuid', $uuid)->firstOrFail();
    }

    /** Catégorie du même emplacement que l'entrée (false si elle appartient à un autre espace). */
    private function categoryId(Request $request, ?string $uuid, ?Space $space): int|null|false
    {
        if ($uuid === null) {
            return null;
        }
        $category = $this->vault->scope(Category::query(), $request->user())->where('uuid', $uuid)->first();

        return $category !== null && $category->space_id === $space?->id ? $category->id : false;
    }

    private function forbiddenSpace(): JsonResponse
    {
        return response()->json(['message' => 'Vous ne pouvez pas enregistrer d’entrée à cet endroit.', 'code' => 'forbidden_space'], 403);
    }

    private function invalidCategory(): JsonResponse
    {
        return response()->json(['message' => 'Catégorie invalide pour cet espace.', 'code' => 'invalid_category'], 422);
    }

    private function staleKey(): JsonResponse
    {
        return response()->json([
            'message' => 'La clé du coffre a changé : rechargez le coffre avant d’enregistrer.',
            'code' => 'stale_key_version',
        ], 409);
    }
}
