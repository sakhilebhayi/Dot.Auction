<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /**
     * A test that runs a request as production fills the list of trusted hosts, which is static: without this, every
     * later test in the same process is refused with "Untrusted Host".
     */
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        parent::tearDown();
    }
}
