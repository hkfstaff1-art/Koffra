<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\ApiRequest;

/** Code à 6 chiffres de l'application d'authentification. */
class TotpCodeRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
        ];
    }
}
