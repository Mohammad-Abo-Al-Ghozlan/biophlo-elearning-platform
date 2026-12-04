<?php

namespace App\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface ManualBadgeAwarder
{
    /**
     * Validate the active definition and learner, persist the award and audit reason atomically,
     * and return the award UUID. An identical retry must return the original award UUID.
     */
    public function award(Authenticatable $actor, string $badgeId, string $learnerId, string $reason, string $clientRequestId): string;
}
