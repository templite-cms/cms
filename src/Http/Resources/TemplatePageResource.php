<?php

namespace Templite\Cms\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Templite\Cms\Http\Resources\LibraryResource;

class TemplatePageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'settings' => $this->settings,
            'screen' => $this->when($this->relationLoaded('screenshot'), fn() => new FileResource($this->screenshot)),
            'libraries' => $this->when(
                $this->relationLoaded('libraries'),
                fn() => LibraryResource::collection($this->libraries)
            ),
            'fields' => $this->when(
                $this->relationLoaded('rootFields'),
                fn() => BlockFieldResource::collection($this->rootFields)
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
