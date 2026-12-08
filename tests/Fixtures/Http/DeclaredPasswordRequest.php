<?php

namespace Langsys\Laravel\Tests\Fixtures\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/** Laravel's own Password rule with a message the app declared for it, which Laravel prints in place of the rule's lines. */
class DeclaredPasswordRequest extends FormRequest
{
    public function rules(): array
    {
        return ['pin' => [Password::min(8)->mixedCase()->numbers()]];
    }

    public function messages(): array
    {
        return ['pin.' . Password::class => 'Choose a stronger :attribute.'];
    }
}
