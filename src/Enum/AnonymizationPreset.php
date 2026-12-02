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

use function array_fill_keys;
use function strtolower;
use function trim;

/**
 * AnonymizationPreset.
 *
 * A preset is only a shorthand for what the same project would otherwise
 * write out by hand: its rules use the same strategies and the same
 * `anonymize` shape, merged in before the rest of the block is parsed.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
enum AnonymizationPreset: string
{
    case Typo3 = 'typo3';

    public static function fromConfigValue(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    /**
     * The columns named here exist on `fe_users`/`be_users` in every TYPO3
     * version from 12.4 on (checked against the core `ext_tables.sql` and TCA of
     * 12.4, 13.4 and main). A schema that dropped or renamed one of them (or
     * doesn't have the table at all) makes the anonymize statement fail same as a
     * hand-written rule against the wrong column would: loudly, not silently
     * skipped, so nothing masked is ever mistaken for something that succeeded.
     *
     * TYPO3 declares its text columns `NOT NULL DEFAULT ''`, and NULL there fails
     * under strict SQL mode, so they are blanked with an empty string. Only the
     * `mfa` blobs are nullable. The login identifiers (`username`, `password`) stay
     * untouched, and so does `felogin_forgotHash`, because EXT:felogin is optional
     * and a rule on its column would fail without it: add that one by hand.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rules(): array
    {
        $blank = ['strategy' => 'static', 'value' => ''];
        $redacted = ['strategy' => 'static', 'value' => 'Redacted'];

        return match ($this) {
            self::Typo3 => [
                'fe_users' => [
                    'email' => 'email',
                    'name' => $redacted,
                    'first_name' => $redacted,
                    'last_name' => $redacted,
                    ...array_fill_keys(['middle_name', 'address', 'telephone', 'fax', 'zip', 'city', 'country', 'company', 'www', 'title', 'description'], $blank),
                    'mfa' => 'null',
                ],
                'be_users' => [
                    'email' => 'email',
                    'realName' => $redacted,
                    'description' => $blank,
                    'password_reset_token' => $blank,
                    'mfa' => 'null',
                ],
            ],
        };
    }
}
