<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['migration.enabled' => false, 'migration.password_recovery_enabled' => false,
            'migration.providers.cloud.enabled' => false, 'migration.providers.wordpress.enabled' => false, 'sso.management_writes_enabled' => false]);
    }
}
