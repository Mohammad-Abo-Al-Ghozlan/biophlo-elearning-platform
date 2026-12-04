<?php

namespace App\Enums;

enum SecurityNotice: string
{
    case NewSignIn = 'New account sign-in';
    case PasswordChanged = 'Account password changed';
    case SessionRevoked = 'Account session revoked';
}
