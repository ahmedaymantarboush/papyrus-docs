<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

use Illuminate\Foundation\Http\FormRequest;

class FixtureAllowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string']];
    }
}
