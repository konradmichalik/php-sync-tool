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

namespace KonradMichalik\SyncTool\Database;

/**
 * PiiColumn.
 *
 * A column whose name looks personal and that no anonymize rule covers.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final readonly class PiiColumn
{
    public function __construct(
        public string $table,
        public string $column,
        public string $suggestion,
    ) {}
}
