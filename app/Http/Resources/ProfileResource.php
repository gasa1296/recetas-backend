<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class ProfileResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $certificateExpiresAt = $this->certificate_expires_at
            ? Carbon::parse($this->certificate_expires_at)->toIso8601String()
            : null;

        return [
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'identification' => $this->identification,
            'phone' => $this->phone,
            'email' => $this->email,
            'saved_signature' => $this->saved_signature,
            'medic_verified_at' => $this->medic_verified_at?->toIso8601String(),
            'is_medic_verified' => ! is_null($this->medic_verified_at),
            'certificate_expires_at' => $certificateExpiresAt,
            'has_valid_certificate' => $this->hasValidCertificate(),
            'rooms' => $this->whenLoaded('rooms', fn () => RoomResource::collection($this->rooms)),
            'specialty' => $this->whenLoaded('specialty', fn () => new SpecialtyResource($this->specialty)),
        ];
    }
}
