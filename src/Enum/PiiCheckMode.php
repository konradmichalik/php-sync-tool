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

namespace KonradMichalik\SyncTool\Enum;

use KonradMichalik\SyncTool\Exception\ConfigException;

use function sprintf;
use function strtolower;
use function trim;

/**
 * PiiCheckMode.
 *
 * What the sync does when a column that looks personal has no anonymize rule.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
enum PiiCheckMode: string
{
    case Off = 'off';
    case Warn = 'warn';
    case Strict = 'strict';

    public static function fromConfigValue(?string $value): self
    {
        if (null === $value) {
            return self::Warn;
        }

        return self::tryFrom(strtolower(trim($value)))
            ?? throw new ConfigException(sprintf('Unknown pii_check value: %s. Use off, warn or strict.', $value));
    }
}
