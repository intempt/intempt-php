<?php

/**
 * variationDetail() reads the answer fields (F6) and checks the type against the default (F30).
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

use Intempt\FlagContext;

final class FlagDetailTest extends TestCase
{
    private function context(): FlagContext
    {
        return new FlagContext(userId: 'u-1');
    }

    /** @param array<string, mixed> $flag */
    private function expectFlag(array $flag): void
    {
        $key = $flag['key'] ?? 'k';
        unset($flag['key']);
        self::server()->expect(200, json_encode(['flags' => [$key => $flag]], JSON_THROW_ON_ERROR));
    }

    // -- F6: the answer fields -----------------------------------------------

    public function testAServedFlagCarriesEveryAnswerField(): void
    {
        $this->expectFlag([
            'key' => 'new-checkout', 'value' => true, 'variationId' => 1100, 'valueType' => 'boolean',
            'reason' => 'targeted', 'rule' => 2, 'variant' => 'on',
        ]);
        $detail = $this->client()->variationDetail('new-checkout', $this->context(), false);

        self::assertTrue($detail->value);
        self::assertSame('targeted', $detail->reason);
        self::assertSame(1100, $detail->variationId);
        self::assertSame('boolean', $detail->valueType);
        self::assertSame(2, $detail->rule);
        self::assertSame('on', $detail->variant);
        self::assertNull($detail->errorCode);
        self::assertNull($detail->error);
    }

    public function testAKilledFlagReturnsTheDefaultWithTheServerReason(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => null, 'valueType' => 'boolean', 'reason' => 'killed']);
        $detail = $this->client()->variationDetail('k', $this->context(), false);

        self::assertFalse($detail->value);
        self::assertSame('killed', $detail->reason);
        self::assertNull($detail->errorCode);
        self::assertNull($detail->variationId);
    }

    public function testAReasonThisSdkHasNeverSeenIsPassedThrough(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'v', 'reason' => 'brand_new_reason']);

        self::assertSame('brand_new_reason', $this->client()->variationDetail('k', $this->context(), 'd')->reason);
    }

    public function testAnOlderAnswerWithoutTheFieldsReadsOffAndNeverFails(): void
    {
        $this->expectFlag(['value' => 'v']);
        $detail = $this->client()->variationDetail('k', $this->context(), 'd');

        self::assertSame('v', $detail->value);
        self::assertSame('off', $detail->reason);
        self::assertNull($detail->variationId);
        self::assertNull($detail->valueType);
        self::assertNull($detail->rule);
        self::assertNull($detail->variant);
    }

    public function testAnEmptyReasonReadsOff(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'v', 'reason' => '']);

        self::assertSame('off', $this->client()->variationDetail('k', $this->context(), 'd')->reason);
    }

    public function testFieldsOfTheWrongTypeAreDroppedNotTrusted(): void
    {
        $this->expectFlag([
            'key' => 'k', 'value' => 'v', 'variationId' => '1100', 'valueType' => 7,
            'reason' => 3, 'rule' => '2', 'variant' => false,
        ]);
        $detail = $this->client()->variationDetail('k', $this->context(), 'd');

        self::assertSame('v', $detail->value);
        self::assertSame('off', $detail->reason);
        self::assertNull($detail->variationId);
        self::assertNull($detail->valueType);
        self::assertNull($detail->rule);
        self::assertNull($detail->variant);
    }

    public function testAnAnswerWithNoValueFieldKeepsTheServerReasonNotATypeError(): void
    {
        $this->expectFlag(['key' => 'k', 'reason' => 'not_in_rollout', 'valueType' => 'string']);
        $detail = $this->client()->variationDetail('k', $this->context(), 'd');

        self::assertSame('d', $detail->value);
        self::assertSame('not_in_rollout', $detail->reason);
        self::assertNull($detail->errorCode);
    }

    public function testADisableExposureReadCarriesTheSameFields(): void
    {
        $this->expectFlag([
            'key' => 'k', 'value' => 'blue', 'variationId' => 7, 'valueType' => 'string',
            'reason' => 'targeted', 'rule' => 1, 'variant' => 'b',
        ]);
        $detail = $this->client()->variationDetail('k', $this->context(), 'd', disableExposure: true);

        self::assertSame('blue', $detail->value);
        self::assertSame('targeted', $detail->reason);
        self::assertSame(7, $detail->variationId);
        self::assertSame('string', $detail->valueType);
        self::assertSame(1, $detail->rule);
        self::assertSame('b', $detail->variant);
    }

    public function testAKeyAbsentFromTheFlagsMapIsFlagNotFound(): void
    {
        self::server()->expect(200, '{"flags":{"other":{"value":1}}}');
        $detail = $this->client()->variationDetail('k', $this->context(), 'd');

        self::assertSame('d', $detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('FLAG_NOT_FOUND', $detail->errorCode);
        self::assertNull($detail->error);
    }

    public function testA404IsGeneralAndCarriesTheError(): void
    {
        self::server()->expect(404, '{"message":"not found"}');
        $detail = $this->client()->variationDetail('gone', $this->context(), 'd');

        self::assertSame('d', $detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('GENERAL', $detail->errorCode);
        self::assertNotNull($detail->error);
        self::assertSame(404, $detail->error->status);
        self::assertSame('bad_request', $detail->error->kind);
    }

    public function testA500IsGeneral(): void
    {
        self::server()->expect(500, '{}');
        $detail = $this->client()->variationDetail('k', $this->context(), 'd');

        self::assertSame('d', $detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('GENERAL', $detail->errorCode);
        self::assertSame('server', $detail->error?->kind);
    }

    // -- F30: the type comes from the default --------------------------------

    public function testBoolVariationOnAStringFlagIsTypeMismatch(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => 'false', 'valueType' => 'string', 'reason' => 'targeted']);
        $client = $this->client();
        $detail = $client->variationDetail('k', $this->context(), false);

        self::assertFalse($detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('TYPE_MISMATCH', $detail->errorCode);
        self::assertSame('string', $detail->valueType);
        self::assertNull($detail->error);

        $this->expectFlag(['key' => 'k', 'value' => 'false', 'valueType' => 'string']);
        self::assertFalse($client->boolVariation('k', $this->context(), false), '(bool) "false" is true: never coerced');
    }

    /** @return array<string, array{0: mixed, 1: mixed, 2: ?string}> */
    public static function mismatches(): array
    {
        return [
            'a bool default, a string value' => [false, 'true', null],
            'a string default, a number value' => ['d', 42, null],
            'a number default, a numeric string' => [0, '42', null],
            'a number default, a bool' => [0, true, null],
            'a number default, a bool declared number' => [0, true, 'number'],
            'a json default, a value declared string' => [[], 'x', 'string'],
            'a string default, a string declared json' => ['d', 'x', 'json'],
            'a bool default, a bool declared string' => [false, true, 'string'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mismatches')]
    public function testAMismatchReturnsTheDefaultWithTypeMismatch(mixed $default, mixed $value, ?string $valueType): void
    {
        $this->expectFlag(array_filter(['key' => 'k', 'value' => $value, 'valueType' => $valueType], static fn ($v) => $v !== null));
        $detail = $this->client()->variationDetail('k', $this->context(), $default);

        self::assertSame($default, $detail->value);
        self::assertSame('error', $detail->reason);
        self::assertSame('TYPE_MISMATCH', $detail->errorCode);
    }

    /** @return array<string, array{0: mixed, 1: mixed, 2: ?string}> */
    public static function typeMatches(): array
    {
        return [
            'bool' => [false, true, 'boolean'],
            'string' => ['d', 'x', 'string'],
            'int' => [0, 42, 'number'],
            'float' => [0, 1.5, 'number'],
            'an int for a float default' => [0.5, 3, null],
            'an object' => [[], ['tier' => 'gold'], 'json'],
            'an array' => [[], ['a', 'b'], 'json'],
            'a json scalar' => [[], 'x', 'json'],
            'any json value without a valueType' => [[], 7, null],
            'an object default without a valueType' => [new \stdClass(), 'x', null],
            'a null default expects no type' => [null, 'x', 'string'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typeMatches')]
    public function testAMatchingTypeIsServedWithNoErrorCode(mixed $default, mixed $value, ?string $valueType): void
    {
        $this->expectFlag(array_filter(
            ['key' => 'k', 'value' => $value, 'valueType' => $valueType, 'reason' => 'targeted'],
            static fn ($v) => $v !== null
        ));
        $detail = $this->client()->variationDetail('k', $this->context(), $default);

        self::assertSame($value, $detail->value);
        self::assertSame('targeted', $detail->reason);
        self::assertNull($detail->errorCode);
    }

    public function testTheTypedCallsReturnTheServedValue(): void
    {
        $client = $this->client();
        $this->expectFlag(['key' => 'k', 'value' => true]);
        self::assertTrue($client->boolVariation('k', $this->context(), false));
        $this->expectFlag(['key' => 'k', 'value' => 'x']);
        self::assertSame('x', $client->stringVariation('k', $this->context(), 'd'));
        $this->expectFlag(['key' => 'k', 'value' => 1.5]);
        self::assertSame(1.5, $client->numberVariation('k', $this->context(), 0));
        $this->expectFlag(['key' => 'k', 'value' => ['a' => 1]]);
        self::assertSame(['a' => 1], $client->jsonVariation('k', $this->context(), []));
        $this->expectFlag(['key' => 'k', 'value' => ['a', 'b']]);
        self::assertSame(['a', 'b'], $client->jsonVariation('k', $this->context(), []));
    }

    public function testTheTypedCallsReturnTheDefaultOnAMismatch(): void
    {
        $client = $this->client();
        $this->expectFlag(['key' => 'k', 'value' => 'true']);
        self::assertFalse($client->boolVariation('k', $this->context(), false));
        $this->expectFlag(['key' => 'k', 'value' => 42]);
        self::assertSame('d', $client->stringVariation('k', $this->context(), 'd'));
        $this->expectFlag(['key' => 'k', 'value' => '42']);
        self::assertSame(0, $client->numberVariation('k', $this->context(), 0));
    }

    /** @return array<string, array{0: mixed}> */
    public static function jsonValues(): array
    {
        return [
            'a string' => ['not-an-array'],
            'an integer' => [7],
            'a float' => [1.5],
            'false' => [false],
            'an object, as an associative array' => [['tier' => 'gold', 'limits' => ['perMinute' => 60]]],
            'an array' => [['a', 'b']],
            'an empty object' => [[]],
        ];
    }

    /** F30 #4, as Node, Python and Swift: any JSON value comes back through jsonVariation(). */
    #[\PHPUnit\Framework\Attributes\DataProvider('jsonValues')]
    public function testJsonVariationReturnsAnyJsonValue(mixed $value): void
    {
        $this->expectFlag(['key' => 'k', 'value' => $value, 'valueType' => 'json']);

        self::assertSame($value, $this->client()->jsonVariation('k', $this->context(), ['fallback' => true]));
    }

    public function testJsonVariationReturnsTheDefaultWhenTheFlagServesNull(): void
    {
        $this->expectFlag(['key' => 'k', 'value' => null, 'valueType' => 'json', 'reason' => 'off']);

        self::assertSame(['fallback' => true], $this->client()->jsonVariation('k', $this->context(), ['fallback' => true]));
    }

    public function testJsonVariationTakesAScalarOrNullDefault(): void
    {
        $client = $this->client();
        $this->expectFlag(['key' => 'k', 'value' => null, 'valueType' => 'json']);
        self::assertSame(3, $client->jsonVariation('k', $this->context(), 3));
        $this->expectFlag(['key' => 'k', 'value' => ['a' => 1], 'valueType' => 'json']);
        self::assertSame(['a' => 1], $client->jsonVariation('k', $this->context(), null));
        $this->expectFlag(['key' => 'k', 'value' => null, 'valueType' => 'json']);
        self::assertNull($client->jsonVariation('k', $this->context(), null));
    }

    public function testJsonVariationChecksTheTypeAgainstItsDefaultAsNodeAndPythonDo(): void
    {
        $client = $this->client();
        $this->expectFlag(['key' => 'k', 'value' => 7, 'valueType' => 'json']);
        self::assertSame(0, $client->jsonVariation('k', $this->context(), 0));
        $this->expectFlag(['key' => 'k', 'value' => 'x', 'valueType' => 'string']);
        self::assertSame([], $client->jsonVariation('k', $this->context(), []));
    }
}
