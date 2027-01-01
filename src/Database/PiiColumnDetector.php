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

use KonradMichalik\SyncTool\Config\AnonymizationRule;

use function array_slice;
use function count;
use function fnmatch;
use function implode;
use function in_array;
use function preg_replace;
use function sprintf;
use function strrpos;
use function strtolower;
use function substr;

/**
 * PiiColumnDetector.
 *
 * Finds columns that look personal by name only. It never sees a row: the caller
 * hands it the schema's text columns, and what it flags is a hint to write a rule.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final class PiiColumnDetector
{
    private const int MAX_LISTED = 20;

    private const string EMAIL = 'email';
    private const string PHONE = 'fake:phone';
    private const string NAME = "{strategy: static, value: 'Redacted'}";
    private const string BLANK = "{strategy: static, value: ''}";

    /**
     * Whole name parts, so `mail` matches `sender_mail` and not `mailer_id`. The
     * login columns `username` and `password` are left out on purpose: the `typo3`
     * preset keeps them so a synced copy stays usable.
     */
    private const array TOKENS = [
        'email' => self::EMAIL,
        'emailaddress' => self::EMAIL,
        'mail' => self::EMAIL,
        'phone' => self::PHONE,
        'tel' => self::PHONE,
        'telephone' => self::PHONE,
        'phonenumber' => self::PHONE,
        'telefon' => self::PHONE,
        'mobile' => self::PHONE,
        'mobil' => self::PHONE,
        'fax' => self::PHONE,
        'firstname' => self::NAME,
        'lastname' => self::NAME,
        'fullname' => self::NAME,
        'surname' => self::NAME,
        'vorname' => self::NAME,
        'nachname' => self::NAME,
        'street' => self::BLANK,
        'strasse' => self::BLANK,
        'address' => self::BLANK,
        'zip' => self::BLANK,
        'zipcode' => self::BLANK,
        'postal' => self::BLANK,
        'postcode' => self::BLANK,
        'plz' => self::BLANK,
        'city' => self::BLANK,
        'birth' => self::BLANK,
        'birthday' => self::BLANK,
        'birthdate' => self::BLANK,
        'geburtsdatum' => self::BLANK,
        'iban' => self::BLANK,
        'ip' => self::BLANK,
    ];

    /** A bare `name` is a product or a page, so it only counts after one of these. */
    private const array NAME_PREFIXES = ['first', 'last', 'full', 'family', 'given', 'sender', 'customer', 'contact', 'recipient', 'author', 'real'];

    /**
     * @param list<array{string, string}> $columns    table and column of every text column
     * @param list<AnonymizationRule>     $rules
     * @param list<string>                $ignore     `table.column` patterns, `*` matches anything
     * @param list<string>                $skipTables tables the dump leaves out
     * @param list<string>                $onlyTables when not empty, the only tables the dump holds
     *
     * @return list<PiiColumn>
     */
    public function find(array $columns, array $rules, array $ignore, array $skipTables, array $onlyTables): array
    {
        $covered = [];

        foreach ($rules as $rule) {
            $covered[strtolower($rule->table.'.'.$rule->column)] = true;
        }

        $skip = array_map(self::bareTable(...), $skipTables);
        $only = array_map(self::bareTable(...), $onlyTables);
        $patterns = array_map(strtolower(...), $ignore);
        $found = [];

        foreach ($columns as [$table, $column]) {
            $key = strtolower($table.'.'.$column);
            $lowerTable = strtolower($table);

            if (isset($covered[$key]) || in_array($lowerTable, $skip, true) || ([] !== $only && !in_array($lowerTable, $only, true))) {
                continue;
            }

            if (self::matchesAny($patterns, $key)) {
                continue;
            }

            $suggestion = self::suggestionFor($column);

            if (null !== $suggestion) {
                $found[] = new PiiColumn($table, $column, $suggestion);
            }
        }

        return $found;
    }

    /**
     * @param list<PiiColumn> $findings
     */
    public function report(array $findings): string
    {
        $count = count($findings);
        $lines = [sprintf(
            '%d column%s %s personal and %s no anonymize rule (checked by name on the origin, no data was read):',
            $count,
            1 === $count ? '' : 's',
            1 === $count ? 'looks' : 'look',
            1 === $count ? 'has' : 'have',
        )];

        foreach (array_slice($findings, 0, self::MAX_LISTED) as $finding) {
            $lines[] = sprintf('  %s.%s  suggestion: %s', $finding->table, $finding->column, $finding->suggestion);
        }

        if ($count > self::MAX_LISTED) {
            $lines[] = sprintf('  and %d more', $count - self::MAX_LISTED);
        }

        $lines[] = 'Add a rule, list the column under pii_ignore, or set pii_check: off.';

        return implode("\n", $lines);
    }

    /** The listing returns bare table names, while `tables` and `ignore_table` may carry a schema or database. */
    private static function bareTable(string $name): string
    {
        $dot = strrpos($name, '.');

        return strtolower(false === $dot ? $name : substr($name, $dot + 1));
    }

    /**
     * @param list<string> $patterns
     */
    private static function matchesAny(array $patterns, string $key): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $key)) {
                return true;
            }
        }

        return false;
    }

    private static function suggestionFor(string $column): ?string
    {
        $tokens = explode('_', strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $column)));

        foreach ($tokens as $index => $token) {
            if (isset(self::TOKENS[$token])) {
                return self::TOKENS[$token];
            }

            if ('name' === $token && $index > 0 && in_array($tokens[$index - 1], self::NAME_PREFIXES, true)) {
                return self::NAME;
            }
        }

        return null;
    }
}
