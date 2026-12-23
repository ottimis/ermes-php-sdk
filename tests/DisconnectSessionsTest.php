<?php

declare(strict_types=1);

namespace Ottimis\Ermes\Tests;

use Ottimis\Ermes\NotificationClient;
use Ottimis\Ermes\Tests\Support\ClientTestCase;

final class DisconnectSessionsTest extends ClientTestCase
{
    public function testSessionIdsAreSentWithTenantApplicationAndProducerCredentials(): void
    {
        $this->http->queue(202, ['accepted' => 2]);

        $result  = $this->client()->disconnectSessions(['sess-1', 'sess-2'], 3600, ['timeout_ms' => 500]);
        $request = $this->http->lastRequest();

        $this->assertTrue($result['success']);
        $this->assertSame(['accepted' => 2], $result['body']);
        $this->assertSame('https://ermes.example.test/api/v1/sessions/disconnect', $request['url']);
        $this->assertSame([
            'tenant_key'     => 'myapp',
            'application_id' => 'my-backoffice',
            'session_ids'    => ['sess-1', 'sess-2'],
            'block_seconds'  => 3600,
        ], $request['data']);
        $this->assertContains('Authorization: Basic ' . base64_encode('ak_test:as_test'), $request['headers']);
        $this->assertSame(['timeout_ms' => 500], $request['opts']);
    }

    public function testBlockSecondsIsLeftToTheCoreWhenNull(): void
    {
        $this->http->queue(202, ['accepted' => 1]);

        $this->client()->disconnectSessions(['sess-1']);

        $this->assertArrayNotHasKey('block_seconds', (array) $this->http->lastRequest()['data']);
    }

    public function testIdsAreReindexedSoJsonEncodesAnArray(): void
    {
        $this->http->queue(202, ['accepted' => 1]);

        $this->client()->disconnectSessions([3 => 'sess-1']);

        $this->assertSame('["sess-1"]', json_encode($this->http->lastRequest()['data']['session_ids']));
    }

    /**
     * @dataProvider refusals
     */
    public function testARefusalIsNotASuccessAndDoesNotRaise(int $status, string $error): void
    {
        $this->http->queue($status, ['error' => $error]);

        $result = $this->client()->disconnectSessions(['sess-1']);

        $this->assertFalse($result['success']);
        $this->assertSame($status, $result['core_status']);
        $this->assertSame($error, $result['body']['error']);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function refusals(): array
    {
        return [
            'core older than 0.4.0' => [401, 'missing_authorization'],
            'rate limited'          => [429, 'rate_limited'],
            'redis unavailable'     => [502, 'live_publish_failed'],
            'not the 202 we expect' => [200, ''],
        ];
    }

    /**
     * @dataProvider invalidArguments
     *
     * @param array<int, mixed> $sessionIds
     */
    public function testInvalidArgumentsAreRejectedBeforeReachingTheNetwork(
        array $sessionIds,
        ?int $blockSeconds,
        string $expectedMessage,
    ): void {
        try {
            $this->client()->disconnectSessions($sessionIds, $blockSeconds);
            $this->fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
            $this->assertSame(0, $this->http->requestCount());
        }
    }

    /**
     * @return array<string, array{0: array<int, mixed>, 1: int|null, 2: string}>
     */
    public static function invalidArguments(): array
    {
        return [
            'no ids'         => [[], null, 'between 1 and 200 ids, got 0'],
            'too many ids'   => [array_fill(0, 201, 'sess'), null, 'between 1 and 200 ids, got 201'],
            'empty id'       => [['sess-1', ''], null, 'session_ids[1] is required'],
            'not a string'   => [[42], null, 'session_ids[0] is required'],
            'id too long'    => [[str_repeat('a', 256)], null, 'session_ids[0] must be at most 255'],
            'block too short' => [['sess-1'], 59, 'block_seconds must be between 60 and 2592000, got 59'],
            'block too long' => [['sess-1'], 2592001, 'block_seconds must be between 60 and 2592000'],
        ];
    }

    public function testTheLimitsThemselvesAreAccepted(): void
    {
        $ids = array_map(static fn (int $i): string => "sess-{$i}", range(1, NotificationClient::MAX_SESSION_IDS));

        foreach ([60, 2592000] as $blockSeconds) {
            $this->http->queue(202, ['accepted' => 200]);
            $this->assertTrue($this->client()->disconnectSessions($ids, $blockSeconds)['success']);
        }
    }

    public function testDisabledConfigSkipsTheCall(): void
    {
        $result = $this->client(['enabled' => false])->disconnectSessions(['sess-1']);

        $this->assertTrue($result['skipped']);
        $this->assertSame(0, $this->http->requestCount());
    }
}
