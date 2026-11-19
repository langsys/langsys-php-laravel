<?php

namespace Langsys\Laravel\Tests\Fixtures\SyncMoved\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The control's failure: rendered and listed with no previous messages category. */
class CodeRequest extends FormRequest
{
    public function rules(): array
    {
        return ['code' => 'required'];
    }
}
