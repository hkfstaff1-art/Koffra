<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Enveloppe d'une clé d'espace pour un utilisateur (confirmée par userKey, ou scellée). */
class SpaceKeyGrant extends Model
{
    public const TYPE_CONFIRMED = 'confirmed';

    public const TYPE_SEALED = 'sealed';

    protected $fillable = ['space_id', 'user_id', 'type', 'encrypted_key', 'granted_by'];

    protected $hidden = ['id', 'space_id', 'user_id', 'granted_by'];

    public function space(): BelongsTo
    {
        return $this->belongsTo(Space::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
