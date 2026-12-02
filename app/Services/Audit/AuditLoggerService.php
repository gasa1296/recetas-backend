<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AuditLoggerService
{
    public function log(
        string $event,
        ?Model $auditable = null,
        array $metadata = [],
        ?User $actor = null,
        ?Request $request = null,
    ): AuditLog {
        $resolvedActor = $actor ?? auth('sanctum')->user() ?? auth()->user();
        $resolvedRequest = $request ?? (app()->bound('request') ? request() : null);

        return AuditLog::create([
            'user_id' => $resolvedActor?->id,
            'event' => $event,
            'auditable_type' => $auditable ? $auditable::class : null,
            'auditable_id' => $auditable?->getKey(),
            'ip_address' => $resolvedRequest?->ip(),
            'user_agent' => $resolvedRequest?->userAgent(),
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
