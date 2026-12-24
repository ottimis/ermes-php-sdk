<?php

declare(strict_types=1);

namespace Ottimis\Ermes\Tests;

use Ottimis\Ermes\Tests\Support\ClientTestCase;

final class PurgeNotificationsTest extends ClientTestCase
{
    private const PURGED = ['notifications' => 12, 'events' => 14, 'more' => true];

    public function testAgeIsSentWithTenantApplicationAndProducerCredentials(): void
    {
        $this->http->queue(200, self::PURGED);

        $result  = $this->client()->purgeNotifications(90);
        $request = $this->http->lastRequest();

        $this->assertTrue($result['success']);
        $this->assertSame(200, $result['core_status']);
        $this->assertSame(self::PURGED, $result['body']);
        $this->assertSame('https://ermes.example.test/api/v1/notifications/purge', $request['url']);
        $this->assertSame(
            ['tenant_key' => 'myapp', 'application_id' => 'my-backoffice', 'older_than_days' => 90],
            $request['data']
        );
        $this->assertContains('Authorization: Basic ' . base64_encode('ak_test:as_test'), $request['headers']);
    }

    public function testItWaitsLongerThanTheCoreWorksUnlessTheCallerDecides(): void
    {
        foreach ([[], ['timeout_ms' => 25000], ['connect_timeout_ms' => 500]] as $opts) {
            $this->http->queue(200, self::PURGED);
            $this->client()->purgeNotifications(90, $opts);
            $this->assertEquals($opts + ['timeout_ms' => 30000], $this->http->lastRequest()['opts']);
        }
    }

    public function testARefusalIsNotASuccessAndDoesNotRaise(): void
    {
        // Un core precedente alla 0.4.1 non conosce la rotta.
        $this->http->queue(401, ['error' => 'missing_authorization']);

        $result = $this->client()->purgeNotifications(90);

        $this->assertFalse($result['success']);
        $this->assertSame(401, $result['core_status']);
        $this->assertSame('missing_authorization', $result['body']['error']);
    }

    public function testUnderThirtyDaysNothingReachesTheNetwork(): void
    {
        foreach ([29, 0, -90] as $days) {
            try {
                $this->client()->purgeNotifications($days);
                $this->fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("at least 30, got {$days}", $e->getMessage());
            }
        }
        $this->assertSame(0, $this->http->requestCount());

        $this->http->queue(200, self::PURGED);
        $this->assertTrue($this->client()->purgeNotifications(30)['success']);
    }

    public function testDisabledConfigSkipsTheCall(): void
    {
        $result = $this->client(['enabled' => false])->purgeNotifications(90);

        $this->assertTrue($result['skipped']);
        $this->assertSame(0, $this->http->requestCount());
    }
}
