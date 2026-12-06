<?php

namespace App\Services;

use App\Http\Middleware\AssignRequestId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SecurityAudit
{
    /** @param array<string, bool|int|string|null> $details Deliberately selected fields, never a request or provider payload. */
    public function write(string $action, ?string $actor = null, ?string $target = null, array $details = []): void
    {
        $requestId = app()->bound('request') ? request()->attributes->get(AssignRequestId::ATTRIBUTE) : null;
        DB::table('biophlo.security_audit')->insert([
            'id' => (string) Str::uuid7(),
            'actor_id' => $actor,
            'target_id' => $target,
            'request_id' => is_string($requestId) && Str::isUuid($requestId) ? $requestId : null,
            'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ]);
    }
}
