<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

use Illuminate\Http\Resources\Json\JsonResource;

class FixtureUserResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'   => $this->id,
            'name' => $this->name,
        ];
    }
}
