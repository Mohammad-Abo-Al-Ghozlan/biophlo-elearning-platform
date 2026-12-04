<?php

namespace App\Enums;

enum PrerequisiteOverrideDecision: string
{
    case Grant = 'grant';
    case Revoke = 'revoke';
}
