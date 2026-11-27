<?php

/**
 * F33: the flags module runs with tracking removed.
 *
 * src/ is copied to a scratch directory, every tracking file is deleted, and a fresh PHP process
 * autoloads from the copy and serves a flag through FlagsClient over a real socket. A static
 * import check could not see a class reference added later; deleting the files can, because the
 * autoloader then has nothing to load.
 *
 * Copyright 2026 Intempt Technologies
 * Licensed under the Apache License, Version 2.0.
 */

declare(strict_types=1);

namespace Intempt\Tests;

final class FlagsStandaloneTest extends TestCase
{
    private const TRACKING = [
        'Intempt', 'Buffer', 'BatchOptions', 'Delivery', 'DeliveryFailure', 'Consent', 'Ecommerce',
        'Choose', 'Choice', 'ChooseContext',
    ];

    private const CHILD = <<<'PHP'
        <?php
        declare(strict_types=1);
        [$_, $src, $host] = $argv;
        spl_autoload_register(static function (string $class) use ($src): void {
            $file = $src . '/' . substr($class, strlen('Intempt\\')) . '.php';
            if (str_starts_with($class, 'Intempt\\') && is_file($file)) {
                require $file;
            }
        });
        $flags = new Intempt\FlagsClient([
            'org' => 'acme', 'project' => 'web', 'apiKey' => 'pfx0123456789abcdef.sec0123456789abcdef',
            'host' => $host, 'scheme' => 'http', 'sourceId' => '1841503112918048768',
        ]);
        $context = new Intempt\FlagContext(userId: 'u-1');
        $value = $flags->boolVariation('new_checkout', $context, false);
        $all = $flags->allFlags($context);
        $read = $all['new_checkout'];
        $flags->close();
        $loaded = array_values(array_filter(
            get_declared_classes(),
            static fn (string $c): bool => str_starts_with($c, 'Intempt\\')
        ));
        echo json_encode(['value' => $value, 'read' => $read, 'loaded' => $loaded]);
        PHP;

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/intempt-flags-only-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src', 0o700, true);
        foreach (glob(dirname(__DIR__) . '/src/*.php') ?: [] as $file) {
            copy($file, $this->dir . '/src/' . basename($file));
        }
        foreach (self::TRACKING as $name) {
            @unlink($this->dir . '/src/' . $name . '.php');
        }
        file_put_contents($this->dir . '/child.php', self::CHILD);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/src/*.php') ?: [] as $file) {
            unlink($file);
        }
        @unlink($this->dir . '/child.php');
        @rmdir($this->dir . '/src');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function testNoTrackingFileIsLeftInTheCopyItRunsFrom(): void
    {
        $left = array_map(static fn (string $f) => basename($f, '.php'), glob($this->dir . '/src/*.php') ?: []);

        self::assertSame([], array_intersect(self::TRACKING, $left));
        self::assertContains('Flags', $left);
        self::assertContains('FlagsClient', $left);
    }

    public function testLoadsAndServesAFlagAndReportsAnExposure(): void
    {
        self::server()->expect(200, '{"key":"new_checkout","value":true,"valueType":"boolean","variationId":11}');
        self::server()->expect(200, '{"flags":[{"key":"new_checkout","value":true,"variationId":11}]}');
        self::server()->expect(202, '');

        $command = sprintf(
            'php %s %s %s 2>&1',
            escapeshellarg($this->dir . '/child.php'),
            escapeshellarg($this->dir . '/src'),
            escapeshellarg(self::server()->host())
        );
        exec($command, $output, $status);
        $raw = implode("\n", $output);
        self::assertSame(0, $status, $raw);
        $result = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($result['value']);
        self::assertTrue($result['read']);
        self::assertSame(
            ['/flags/evaluate', '/flags/all', '/flags/expose'],
            array_map(
                static fn (array $r): string => substr($r['path'], strlen('/v1/acme/projects/web')),
                self::server()->requests()
            )
        );
        self::assertContains('Intempt\\Flags', $result['loaded']);
        self::assertContains('Intempt\\FlagsClient', $result['loaded']);
    }
}
