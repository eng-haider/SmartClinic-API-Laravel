<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CaseCategoryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category_type' => $this->category_type,
            'is_orthodontic' => (bool) $this->is_orthodontic,
            'is_implant' => (bool) $this->is_implant,
            'is_active' => (bool) $this->is_active,
            'department_id' => $this->department_id,
            'order' => $this->order,
            'item_cost' => $this->item_cost,
            'without_detect_tooth' => (bool) $this->without_detect_tooth,
            'requires_tooth_detection' => $this->requiresToothDetection(),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
