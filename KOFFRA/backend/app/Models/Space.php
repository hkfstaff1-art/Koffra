<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Espace personnel d'un collaborateur. Ses entrées sont chiffrées avec une clé d'espace
 * (une seule version) que seuls le collaborateur et les admins détiennent.
 */
class Space extends Model
{
    use HasPublicUuid;

    /** Les données d'un espace sont chiffrées avec la version 1 de sa clé. */
    public const KEY_VERSION = 1;

    protected $fillable = ['owner_id', 'created_by'];

    protected $hidden = ['id', 'owner_id', 'created_by'];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function grants(): HasMany
    {
        return $this->hasMany(SpaceKeyGrant::class);
    }
}
