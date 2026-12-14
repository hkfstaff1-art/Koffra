<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\ApiRequest;

/** Activation de l'espace d'un collaborateur : clé d'espace générée par le navigateur de l'admin. */
class SpaceCreateRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            // UUID choisi par le navigateur : il est lié à la clé (données associées, message scellé)
            'space_uuid' => ['required', 'uuid', 'unique:spaces,uuid'],
            ...$this->envelopeRules('own_grant', 200),
            'sealed_grants' => ['required', 'array', 'min:1'],
            'sealed_grants.*.user_uuid' => ['required', 'uuid', 'distinct'],
            'sealed_grants.*.sealed_key' => ['required', 'string', 'size:'.self::SEALED_SPACE_KEY_CHARS, self::B64],
        ];
    }
}
