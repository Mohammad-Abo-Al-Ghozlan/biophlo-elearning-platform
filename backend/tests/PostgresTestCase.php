<?php

namespace Tests;

use Illuminate\Support\Facades\Config;

abstract class PostgresTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('BIOPHLO_DISPOSABLE_DB') !== '1'
            || Config::string('database.connections.pgsql.host') !== '127.0.0.1'
            || Config::string('database.connections.pgsql.database') !== 'biophlo_ci') {
            $this->fail('The postgres suite requires an explicitly disposable biophlo_ci database on 127.0.0.1.');
        }
    }
}
