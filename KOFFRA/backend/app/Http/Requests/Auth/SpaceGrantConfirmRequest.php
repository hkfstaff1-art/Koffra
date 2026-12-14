<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\ApiRequest;

class SpaceGrantConfirmRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'space_uuid' => ['required', 'uuid'],
            ...$this->envelopeRules('encrypted_key', 200),
        ];
    }
}
