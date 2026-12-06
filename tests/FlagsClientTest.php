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
            'token' => self::TOKEN,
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
        return array_map(static fn (array $r): string => $r['path'], self::server()->requests());
    }

    private function answer(string $flags): void
    {
        self::server()->expect(200, '{"choices":[],"flags":' . $flags . '}');
    }

    public function testEveryMethodReachesTheFlagModule(): void
    {
        $client = $this->flags();
        $this->answer('{"k":{"value":"v","valueType":"string","variationId":2}}');
        self::assertSame(['k'], $client->allFlags($this->context())->keys());
        $this->answer('{"k":{"value":"v","valueType":"string","variationId":1}}');
        self::assertSame('v', $client->variation('k', $this->context(), 'd'));
        $this->answer('{"k":{"value":"v","valueType":"string","variationId":1}}');
        self::assertSame('v', $client->variationDetail('k', $this->context(), 'd')->value);
        $this->answer('{"k":{"value":true,"valueType":"boolean","variationId":1}}');
        self::assertTrue($client->boolVariation('k', $this->context(), false));
        $this->answer('{"k":{"value":"s","valueType":"string","variationId":1}}');
        self::assertSame('s', $client->stringVariation('k', $this->context(), 'd'));
        $this->answer('{"k":{"value":4,"valueType":"number","variationId":1}}');
        self::assertSame(4, $client->numberVariation('k', $this->context(), 0));
        $this->answer('{"k":{"value":{"a":1},"valueType":"json","variationId":1}}');
        self::assertSame(['a' => 1], $client->jsonVariation('k', $this->context(), []));
        $this->answer('{"k":{"value":"x","valueType":"string","variationId":2}}');
        self::assertSame('x', $client->variation('k', $this->context(), 'd', disableExposure: true));

        self::assertSame(array_fill(0, 8, '/v1/choose'), $this->routes());
    }

    public function testJsonVariationReturnsAJsonScalar(): void
    {
        $this->answer('{"k":{"value":"plain","valueType":"json","variationId":1}}');

        self::assertSame('plain', $this->flags()->jsonVariation('k', $this->context(), ['d' => 1]));
    }

    public function testFlushAndCloseSendTheQueuedExposures(): void
    {
        $client = $this->flags();
        $this->answer('{"a":{"value":1,"valueType":"number","variationId":2},"b":{"value":2,"valueType":"number","variationId":3}}');
        $flags = $client->allFlags(new FlagContext(userId: 'u-1', sessionId: 's-1'));
        $flags['a'];
        self::assertSame(['/v1/choose'], $this->routes());

        $client->flush();
        self::assertSame(['/v1/choose', '/v1/expose'], $this->routes());
        self::assertSame('s-1', self::server()->requests()[1]['body']['sessionId']);
        self::assertSame([['key' => 'a', 'variationId' => 2]], self::server()->requests()[1]['body']['exposures']);

        $flags['b'];
        $client->close();
        self::assertSame(['/v1/choose', '/v1/expose', '/v1/expose'], $this->routes());
        self::assertSame([['key' => 'b', 'variationId' => 3]], self::server()->requests()[2]['body']['exposures']);
    }

    public function testItUsesTheFlagTimeout(): void
    {
        self::server()->expect(200, '{"choices":[],"flags":{"k":{"value":"late","variationId":1}}}', delayMs: 1_500);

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
        $this->answer('{"k":{"value":"v","valueType":"string","variationId":2}}');
        $client = $this->flags();
        $flags = $client->allFlags($this->context());
        $client->close();

        self::assertSame('v', $flags['k']);
        self::assertSame(['/v1/choose'], $this->routes());
        self::assertSame([], $this->logger->calls['warning']);
    }

    public function testIntemptAliasesTheWireVersion(): void
    {
        self::assertSame(\Intempt\Version::SDK, Intempt::VERSION);
        $this->answer('{"k":{"value":"v","variationId":1}}');
        $this->flags()->variation('k', $this->context(), 'd');

        self::assertSame('intempt-php/' . Intempt::VERSION, self::server()->requests()[0]['headers']['x-intempt-lib']);
    }
}
