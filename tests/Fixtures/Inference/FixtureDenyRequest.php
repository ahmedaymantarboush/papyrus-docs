<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

use Illuminate\Foundation\Http\FormRequest;

class FixtureDenyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function rules(): array
    {
        return [
            'name'  => ['required', 'string', 'max:255'],
            'email' => ['required', 'email'],
        ];
    }
}
