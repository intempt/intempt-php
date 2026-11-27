<?php

/**
 * FlagsClient (F33): the flag surface on its own transport. Every method reaches the flag module,
 * and every one is refused after close(), as Intempt's are.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagContext;
use Intempt\FlagsClient;
use Intempt\Intempt;
use Intempt\IntemptConfigException;

final class FlagsClientTest extends TestCase
{
    /** @param array<string, mixed> $overrides */
    private function flags(array $overrides = []): FlagsClient
    {
        return new FlagsClient(array_merge([
            'org' => self::ORG,
            'project' => self::PROJECT,
            'apiKey' => self::API_KEY,
            'sourceId' => self::SOURCE,
            'host' => self::server()->host(),
            'scheme' => 'http',
            'logger' => $this->logger,
        ], $overrides));
    }

    private function context(): FlagContext
    {
        return new FlagContext(userId: 'u-1');
    }

    /** @return list<string> */
    private function routes(): array
    {
        $prefix = sprintf('/v1/%s/projects/%s', self::ORG, self::PROJECT);

        return array_map(
            static fn (array $r): string => substr($r['path'], strlen($prefix)),
            self::server()->requests()
        );
    }

    public function testEveryMethodReachesTheFlagModule(): void
    {
        $client = $this->flags();
        self::server()->expect(200, '{"key":"k","value":"v"}');
        self::assertSame('v', $client->variation('k', $this->context(), 'd'));
        self::server()->expect(200, '{"key":"k","value":"v","reason":"targeted"}');
        self::assertSame('targeted', $client->variationDetail('k', $this->context(), 'd')->reason);
        self::server()->expect(200, '{"key":"k","value":true}');
        self::assertTrue($client->boolVariation('k', $this->context(), false));
        self::server()->expect(200, '{"key":"k","value":"s"}');
        self::assertSame('s', $client->stringVariation('k', $this->context(), 'd'));
        self::server()->expect(200, '{"key":"k","value":4}');
        self::assertSame(4, $client->numberVariation('k', $this->context(), 0));
        self::server()->expect(200, '{"key":"k","value":{"a":1}}');
        self::assertSame(['a' => 1], $client->jsonVariation('k', $this->context(), []));
        self::server()->expect(200, '{"flags":[{"key":"k","value":"v","variationId":2}]}');
        self::assertSame(['k'], $client->allFlags($this->context())->keys());
        self::server()->expect(200, '{"flags":[{"key":"k","value":"x"}]}');
        self::assertSame('x', $client->variation('k', $this->context(), 'd', disableExposure: true));

        self::assertSame(
            array_merge(array_fill(0, 6, '/flags/evaluate'), ['/flags/all', '/flags/all']),
            $this->routes()
        );
    }

    public function testJsonVariationReturnsAJsonScalar(): void
    {
        self::server()->expect(200, '{"key":"k","value":"plain","valueType":"json"}');

        self::assertSame('plain', $this->flags()->jsonVariation('k', $this->context(), ['d' => 1]));
    }

    public function testFlushAndCloseSendTheQueuedExposures(): void
    {
        $client = $this->flags();
        self::server()->expect(200, '{"flags":[{"key":"a","value":1,"variationId":2},{"key":"b","value":2,"variationId":3}]}');
        $flags = $client->allFlags(new FlagContext(userId: 'u-1', sessionId: 's-1'));
        $flags['a'];
        self::assertSame(['/flags/all'], $this->routes());

        $client->flush();
        self::assertSame(['/flags/all', '/flags/expose'], $this->routes());
        self::assertSame('s-1', self::server()->requests()[1]['body']['sessionId']);

        $flags['b'];
        $client->close();
        self::assertSame(['/flags/all', '/flags/expose', '/flags/expose'], $this->routes());
        self::assertSame('b', self::server()->requests()[2]['body']['key']);
    }

    public function testItUsesTheFlagTimeout(): void
    {
        self::server()->expect(200, '{"key":"k","value":"late"}', delayMs: 1_500);

        $started = microtime(true);
        self::assertSame('d', $this->flags(['flagTimeout' => 0.2])->variation('k', $this->context(), 'd'));
        self::assertLessThan(1.2, microtime(true) - $started);
    }

    /** @return array<string, array{0: string, 1: list<mixed>}> */
    public static function calls(): array
    {
        $context = new FlagContext(userId: 'u-1');

        return [
            'variation' => ['variation', ['k', $context, 'd']],
            'variationDetail' => ['variationDetail', ['k', $context, 'd']],
            'boolVariation' => ['boolVariation', ['k', $context, false]],
            'stringVariation' => ['stringVariation', ['k', $context, 'd']],
            'numberVariation' => ['numberVariation', ['k', $context, 0]],
            'jsonVariation' => ['jsonVariation', ['k', $context, []]],
            'allFlags' => ['allFlags', [$context]],
        ];
    }

    /** @param list<mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function testTheFlagsClientRefusesEveryCallAfterClose(string $method, array $args): void
    {
        $client = $this->flags();
        $client->close();

        try {
            $client->{$method}(...$args);
            self::fail($method . ' must be refused after close()');
        } catch (IntemptConfigException $e) {
            self::assertStringContainsString('closed', $e->getMessage());
        }
        self::assertCount(0, self::server()->requests());
    }

    /** @param list<mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('calls')]
    public function testIntemptRefusesEveryFlagCallAfterClose(string $method, array $args): void
    {
        $client = $this->client();
        $client->close();

        try {
            $client->{$method}(...$args);
            self::fail($method . ' must be refused after close()');
        } catch (IntemptConfigException $e) {
            self::assertStringContainsString('closed', $e->getMessage());
        }
        self::assertCount(0, self::server()->requests());
    }

    public function testAMapReadAfterTheFlagsClientClosesSendsNoExposure(): void
    {
        self::server()->expect(200, '{"flags":[{"key":"k","value":"v","variationId":2}]}');
        $client = $this->flags();
        $flags = $client->allFlags($this->context());
        $client->close();

        self::assertSame('v', $flags['k']);
        self::assertSame(['/flags/all'], $this->routes());
        self::assertSame([], $this->logger->calls['warning']);
    }

    public function testIntemptAliasesTheWireVersion(): void
    {
        self::assertSame(\Intempt\Version::SDK, Intempt::VERSION);
        self::server()->expect(200, '{"key":"k","value":"v"}');
        $this->flags()->variation('k', $this->context(), 'd');

        self::assertSame('intempt-php/' . Intempt::VERSION, self::server()->requests()[0]['headers']['x-intempt-lib']);
    }
}
