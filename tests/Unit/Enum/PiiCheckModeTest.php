<?php

declare(strict_types=1);

/*
 * This file is part of the "php-sync-tool" Composer package.
 *
 * (c) 2026 Konrad Michalik <km@move-elevator.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KonradMichalik\SyncTool\Tests\Unit\Enum;

use KonradMichalik\SyncTool\Enum\PiiCheckMode;
use KonradMichalik\SyncTool\Exception\ConfigException;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;

/**
 * PiiCheckModeTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final class PiiCheckModeTest extends TestCase
{
    #[Test]
    public function anUnsetValueWarns(): void
    {
        self::assertSame(PiiCheckMode::Warn, PiiCheckMode::fromConfigValue(null));
    }

    #[Test]
    #[DataProvider('knownValuesProvider')]
    public function readsTheDocumentedValues(string $value, PiiCheckMode $expected): void
    {
        self::assertSame($expected, PiiCheckMode::fromConfigValue($value));
    }

    /**
     * @return iterable<string, array{string, PiiCheckMode}>
     */
    public static function knownValuesProvider(): iterable
    {
        yield 'off' => ['off', PiiCheckMode::Off];
        yield 'warn' => ['warn', PiiCheckMode::Warn];
        yield 'strict' => ['strict', PiiCheckMode::Strict];
        yield 'case and whitespace' => [' Strict ', PiiCheckMode::Strict];
    }

    #[Test]
    public function rejectsAnUnknownValue(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Unknown pii_check value: loud. Use off, warn or strict.');

        PiiCheckMode::fromConfigValue('loud');
    }
}
