<?php

namespace Langsys\Laravel\Tests\Fixtures\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/** Laravel's own Password rule with every requirement it checks and rules of its own, one requirement worded by the app. */
class PasswordRequest extends FormRequest
{
    public function rules(): array
    {
        $password = Password::min(8);

        // Laravel 10.0's Password has no maximum.
        if (method_exists($password, 'max')) {
            $password = $password->max(12);
        }

        return ['pin' => [$password->letters()->numbers()->symbols()->mixedCase()->uncompromised()->rules(['confirmed', new MaxWords(1), new TranslatedCodeRule()])]];
    }

    public function messages(): array
    {
        return ['pin.password.numbers' => 'Add a number to :attribute.'];
    }
}
