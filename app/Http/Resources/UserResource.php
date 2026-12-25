<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;

class UserResource extends JsonResource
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
            'email' => $this->email,
            'phone' => $this->phone,
            'roles' => $this->getRoleNames(), // Get roles from Spatie
            'permissions' => $this->getAllPermissions()->pluck('name'), // Get permissions
            'is_active' => $this->is_active,
            // Doctors and secretaries load the doctors list too: only those who manage
            // doctors see what share each one gets
            'profit_percentage' => $this->when(
                (bool) Auth::user()?->checkPermissionTo('edit-doctor'),
                fn () => $this->profit_percentage
            ),
            'profile_photo_url' => $this->whenLoaded('profilePhoto', fn () => $this->profilePhoto?->url),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
