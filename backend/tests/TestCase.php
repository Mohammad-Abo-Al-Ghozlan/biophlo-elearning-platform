<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Config;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Cookies and signed links need a real key; never use a deployed key for tests.
        Config::set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    }
}
