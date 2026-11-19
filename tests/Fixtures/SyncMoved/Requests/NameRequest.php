<?php

namespace Langsys\Laravel\Tests\Fixtures\SyncMoved\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A failure the renamed messages category renders, and whose template `langsys:sync` lists. */
class NameRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => 'required'];
    }
}
