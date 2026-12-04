<?php

use App\Actions\Auth\AttemptActiveLogin;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'username' => 'email',
    'email' => 'email',
    'lowercase_usernames' => false, // Normalize only after validating that the input is a string.
    'views' => false,
    'features' => [Features::registration(), Features::emailVerification()],
    'limiters' => ['login' => 'biophlo-login'],
    'pipelines' => ['login' => [AttemptActiveLogin::class, PrepareAuthenticatedSession::class]],
];
