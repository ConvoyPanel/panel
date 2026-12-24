<?php

namespace Tests;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\AnswerContract;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['events']->listen(
            RequestHandled::class,
            fn (RequestHandled $event) => AnswerContract::check($event->request, $event->response),
        );

        config([
            // Each test process keeps its panel key outside the checkout. A test
            // that changes the key gives itself a directory of its own.
            'convoy.panel_identity.directory' => sys_get_temp_dir().'/convoy-test-identity-'.getmypid(),
            // Nothing serves TLS where the tests run. The one test of the
            // handshake starts a server and points this at it.
            'convoy.panel_identity.self_address' => '',
        ]);

        // No test looks a name up in DNS: every one has a public address unless fakeDns() says
        // otherwise.
        fakeDns();
        // Nor asks where a link leads.
        fakeRedirects();
    }
}
