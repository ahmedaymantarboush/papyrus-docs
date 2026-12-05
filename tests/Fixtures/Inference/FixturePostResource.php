<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

use Illuminate\Http\Resources\Json\JsonResource;

class FixturePostResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'       => $this->id,
            'title'    => $this->title,
            'status'   => $this->status,
            'views'    => $this->views,
            'author'   => new FixtureUserResource($this->whenLoaded('author')),
            'internal' => $this->when($this->is_admin, 'x'),
        ];
    }
}
