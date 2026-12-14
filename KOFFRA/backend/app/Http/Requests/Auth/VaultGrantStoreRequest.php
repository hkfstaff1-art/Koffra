<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\ApiRequest;

class VaultGrantStoreRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'key_version' => ['required', 'integer', 'min:1'],
            // sealed box de 36 octets (version + clé) → 84 octets → 112 caractères
            'sealed_key' => ['required', 'string', 'size:112', self::B64],
            // Le nouvel admin reçoit aussi la clé de chaque espace de collaborateur.
            'space_grants' => ['sometimes', 'array'],
            'space_grants.*.space_uuid' => ['required', 'uuid', 'distinct'],
            'space_grants.*.sealed_key' => ['required', 'string', 'size:'.self::SEALED_SPACE_KEY_CHARS, self::B64],
        ];
    }
}
