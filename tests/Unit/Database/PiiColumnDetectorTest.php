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

namespace KonradMichalik\SyncTool\Tests\Unit\Database;

use KonradMichalik\SyncTool\Config\AnonymizationRule;
use KonradMichalik\SyncTool\Database\{PiiColumn, PiiColumnDetector};
use KonradMichalik\SyncTool\Enum\AnonymizationStrategy;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * PiiColumnDetectorTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final class PiiColumnDetectorTest extends TestCase
{
    #[Test]
    #[DataProvider('personalNamesProvider')]
    public function flagsColumnNamesThatLookPersonal(string $column): void
    {
        self::assertSame(['t.'.$column], $this->found([['t', $column]]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function personalNamesProvider(): iterable
    {
        yield 'email' => ['email'];
        yield 'mail in snake case' => ['sender_mail'];
        yield 'camel case' => ['senderMail'];
        yield 'phone' => ['phone'];
        yield 'telephone' => ['telephone'];
        yield 'german phone' => ['telefon'];
        yield 'mobile' => ['mobile'];
        yield 'first name' => ['first_name'];
        yield 'first name camel case' => ['firstName'];
        yield 'german first name' => ['vorname'];
        yield 'german last name' => ['nachname'];
        yield 'real name' => ['realName'];
        yield 'sender name' => ['sender_name'];
        yield 'street' => ['street'];
        yield 'german street' => ['strasse'];
        yield 'zip' => ['zip'];
        yield 'german zip' => ['plz'];
        yield 'city' => ['city'];
        yield 'birthday' => ['birthday'];
        yield 'iban' => ['iban'];
        yield 'ip address' => ['ip_address'];
        yield 'address' => ['address'];
        yield 'birth date' => ['birth_date'];
        yield 'date of birth' => ['date_of_birth'];
        yield 'postal code' => ['postal_code'];
        yield 'compound e-mail' => ['emailaddress'];
        yield 'compound phone' => ['phonenumber'];
        yield 'compound zip' => ['zipcode'];
    }

    #[Test]
    #[DataProvider('harmlessNamesProvider')]
    public function ignoresColumnNamesThatOnlyContainAFragment(string $column): void
    {
        self::assertSame([], $this->found([['t', $column]]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmlessNamesProvider(): iterable
    {
        yield 'mailer' => ['mailer_id'];
        yield 'zipper' => ['zipper'];
        yield 'plain name' => ['name'];
        yield 'title' => ['title'];
        yield 'username is left to the preset' => ['username'];
        yield 'password is no personal data here' => ['password'];
        yield 'tip' => ['tip'];
        yield 'capital' => ['capital'];
    }

    #[Test]
    public function skipsAColumnThatHasARule(): void
    {
        $found = $this->found(
            [['fe_users', 'email'], ['fe_users', 'telephone']],
            rules: [new AnonymizationRule('fe_users', 'email', AnonymizationStrategy::Email)],
        );

        self::assertSame(['fe_users.telephone'], $found);
    }

    #[Test]
    public function matchesRulesCaseInsensitively(): void
    {
        $found = $this->found(
            [['FE_USERS', 'Email']],
            rules: [new AnonymizationRule('fe_users', 'email', AnonymizationStrategy::Email)],
        );

        self::assertSame([], $found);
    }

    #[Test]
    public function skipsTablesThatAreNotDumped(): void
    {
        $found = $this->found([['sys_log', 'ip'], ['tt_address', 'email']], skipTables: ['sys_log']);

        self::assertSame(['tt_address.email'], $found);
    }

    #[Test]
    public function aSchemaQualifiedIgnoreOrTablesEntryStillMatchesTheBareTableName(): void
    {
        $skipped = $this->found([['sys_log', 'ip'], ['tt_address', 'email']], skipTables: ['public.sys_log']);
        $only = $this->found([['sys_log', 'ip'], ['tt_address', 'email']], onlyTables: ['public.tt_address']);

        self::assertSame(['tt_address.email'], $skipped);
        self::assertSame(['tt_address.email'], $only);
    }

    #[Test]
    public function checksOnlyTheExportedTablesWhenTheDumpIsNarrowed(): void
    {
        $found = $this->found([['sys_log', 'ip'], ['tt_address', 'email']], onlyTables: ['tt_address']);

        self::assertSame(['tt_address.email'], $found);
    }

    #[Test]
    public function honoursIgnorePatterns(): void
    {
        $found = $this->found(
            [['tx_news', 'mail_template'], ['sys_template', 'email'], ['sys_template', 'phone'], ['tt_address', 'email']],
            ignore: ['tx_news.mail_template', 'sys_template.*'],
        );

        self::assertSame(['tt_address.email'], $found);
    }

    #[Test]
    public function aColumnWildcardInTheIgnoreListMatchesAnyTable(): void
    {
        $found = $this->found([['a', 'email'], ['b', 'email'], ['b', 'phone']], ignore: ['*.email']);

        self::assertSame(['b.phone'], $found);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function suggestionProvider(): iterable
    {
        yield 'email' => ['email', 'email'];
        yield 'mail' => ['sender_mail', 'email'];
        yield 'phone' => ['mobile', 'fake:phone'];
        yield 'person name' => ['last_name', "{strategy: static, value: 'Redacted'}"];
        yield 'anything else is blanked, which works on NOT NULL columns' => ['city', "{strategy: static, value: ''}"];
    }

    #[Test]
    #[DataProvider('suggestionProvider')]
    public function suggestsAStrategyThatFitsTheColumn(string $column, string $expected): void
    {
        $findings = (new PiiColumnDetector())->find([['t', $column]], [], [], [], []);

        self::assertSame($expected, $findings[0]->suggestion);
    }

    #[Test]
    public function reportsEveryFindingWithItsSuggestionAndCapsALongList(): void
    {
        $columns = [];

        for ($i = 1; $i <= 22; ++$i) {
            $columns[] = ['t'.$i, 'email'];
        }

        $report = (new PiiColumnDetector())->report((new PiiColumnDetector())->find($columns, [], [], [], []));

        self::assertStringContainsString('22 columns look personal and have no anonymize rule', $report);
        self::assertStringContainsString('t1.email', $report);
        self::assertStringContainsString('suggestion: email', $report);
        self::assertStringContainsString('t20.email', $report);
        self::assertStringNotContainsString('t21.email', $report);
        self::assertStringContainsString('and 2 more', $report);
        self::assertStringContainsString('pii_ignore', $report);
    }

    #[Test]
    public function aSingleFindingReadsInTheSingular(): void
    {
        $report = (new PiiColumnDetector())->report([new PiiColumn('tt_address', 'email', 'email')]);

        self::assertStringContainsString('1 column looks personal and has no anonymize rule', $report);
    }

    /**
     * @param list<array{string, string}> $columns
     * @param list<AnonymizationRule>     $rules
     * @param list<string>                $ignore
     * @param list<string>                $skipTables
     * @param list<string>                $onlyTables
     *
     * @return list<string>
     */
    private function found(array $columns, array $rules = [], array $ignore = [], array $skipTables = [], array $onlyTables = []): array
    {
        return array_map(
            static fn (PiiColumn $finding): string => $finding->table.'.'.$finding->column,
            (new PiiColumnDetector())->find($columns, $rules, $ignore, $skipTables, $onlyTables),
        );
    }
}
