<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\ApiRequest;
use App\Models\User;
use Illuminate\Validation\Rule;

class InvitationStoreRequest extends ApiRequest
{
    public function rules(): array
    {
        return [
            'email' => $this->emailRules(),
            'role' => ['sometimes', 'string', Rule::in(User::ROLES)],
        ];
    }
}
