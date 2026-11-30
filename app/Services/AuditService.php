<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AuditService
{
    public function log(
        string $action,
        string $actorType = 'system',
        ?int $actorId = null,
        ?string $actorEmail = null,
        ?string $targetType = null,
        ?int $targetId = null,
        array $metadata = [],
        ?Request $request = null
    ): void {
        $req = $request ?? request();

        AuditLog::create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_email' => $actorEmail,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip_address' => $req?->ip(),
            'user_agent' => $req ? substr((string) $req->userAgent(), 0, 500) : null,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);

        Log::info("audit.{$action}", [
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'ip' => $req?->ip(),
        ]);
    }
}
