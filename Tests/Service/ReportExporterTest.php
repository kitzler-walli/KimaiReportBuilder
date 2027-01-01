<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Tests\Service;

use KimaiPlugin\ReportBuilderBundle\Model\ReportGroup;
use KimaiPlugin\ReportBuilderBundle\Model\ReportResult;
use KimaiPlugin\ReportBuilderBundle\Service\ReportExporter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

#[CoversClass(ReportExporter::class)]
class ReportExporterTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->files = [];
        parent::tearDown();
    }

    private function sut(): ReportExporter
    {
        // returns the translation keys, so the tests do not depend on a language
        return new ReportExporter(new IdentityTranslator());
    }

    /**
     * @param string[] $groups
     */
    private function report(ReportGroup $root, array $groups, bool $entries = false, bool $descriptions = true, bool $revenue = false, bool $cost = false, bool $profit = false): ReportResult
    {
        return new ReportResult(
            $root,
            new \DateTimeImmutable('2026-01-01 00:00:00'),
            new \DateTimeImmutable('2026-01-31 23:59:59'),
            $groups,
            $entries,
            $descriptions,
            $revenue,
            $cost,
            $profit,
            0,
            false,
            false,
            false,
        );
    }

    private function group(string $type, string $key, string $label, int $level, int $duration, float $revenue = 0.0, float $cost = 0.0, int $count = 1, ?string $currency = 'EUR'): ReportGroup
    {
        $group = new ReportGroup($type, $key, $label, $level);
        $group->duration = $duration;
        $group->revenue = $revenue;
        $group->cost = $cost;
        $group->entryCount = $count;
        $group->currencies = $currency === null ? [] : [$currency => true];

        return $group;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function entry(array $values = []): array
    {
        return array_merge([
            'id' => 1,
            'day' => '2026-01-05',
            'dayLabel' => 'Jan 5, 2026',
            'from' => '08:00',
            'to' => '09:30',
            'userId' => 1,
            'customerId' => 1,
            'projectId' => 1,
            'activityId' => 1,
            'user' => 'Anna',
            'customer' => 'Acme',
            'project' => 'Alpha',
            'activity' => 'Development',
            'tagIds' => [],
            'tags' => 'internal, urgent',
            'currency' => 'EUR',
            'duration' => 5400,
            'revenue' => 150.0,
            'cost' => 60.0,
            'billable' => true,
            'exported' => false,
            'description' => 'Did things',
        ], $values);
    }

    /**
     * Acme (Alpha 1:30 h + Apollo 0:20 h) and Beta (Bravo 2:00 h)
     */
    private function tree(): ReportGroup
    {
        $root = $this->group('total', 'total', '', -1, 13800, 400.0, 150.0, 4, null);
        $root->currencies = ['EUR' => true, 'USD' => true];

        $acme = $this->group('customer', '1', 'Acme', 0, 6600, 200.0, 90.0, 3);
        $alpha = $this->group('project', '1', 'Alpha', 1, 5400, 150.0, 60.0, 2);
        $apollo = $this->group('project', '2', 'Apollo', 1, 1200, 50.0, 30.0, 1);
        $beta = $this->group('customer', '2', 'Beta', 0, 7200, 200.0, 60.0, 1, 'USD');
        $bravo = $this->group('project', '3', 'Bravo', 1, 7200, 200.0, 60.0, 1, 'USD');

        $root->children = ['1' => $acme, '2' => $beta];
        $acme->children = ['1' => $alpha, '2' => $apollo];
        $beta->children = ['3' => $bravo];

        return $root;
    }

    public function testTableOfGroups(): void
    {
        $table = $this->sut()->toTable($this->report($this->tree(), ['customer', 'project']));

        self::assertSame(
            ['report_builder.group.customer', 'report_builder.group.project', 'report_builder.column.entries', 'report_builder.column.hours'],
            $table['header']
        );
        self::assertSame([3], $table['numeric']);
        self::assertSame([
            ['Acme', 'Alpha', 2, 1.5],
            ['Acme', 'Apollo', 1, 0.33],
            ['Beta', 'Bravo', 1, 2.0],
        ], $table['rows']);
    }

    public function testTableWithMoney(): void
    {
        $table = $this->sut()->toTable($this->report($this->tree(), ['customer', 'project'], revenue: true, cost: true, profit: true));

        self::assertSame(
            ['report_builder.group.customer', 'report_builder.group.project', 'report_builder.column.entries', 'report_builder.column.hours', 'report_builder.column.revenue', 'report_builder.column.cost', 'report_builder.column.profit', 'currency'],
            $table['header']
        );
        self::assertSame([3, 4, 5, 6], $table['numeric']);
        self::assertSame([
            ['Acme', 'Alpha', 2, 1.5, 150.0, 60.0, 90.0, 'EUR'],
            ['Acme', 'Apollo', 1, 0.33, 50.0, 30.0, 20.0, 'EUR'],
            ['Beta', 'Bravo', 1, 2.0, 200.0, 60.0, 140.0, 'USD'],
        ], $table['rows']);
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: bool, 3: string[], 4: array<int, float|string>}>
     */
    public static function getMoneyColumns(): iterable
    {
        yield 'revenue' => [true, false, false, ['report_builder.column.revenue', 'currency'], [150.0, 'EUR']];
        yield 'cost' => [false, true, false, ['report_builder.column.cost', 'currency'], [60.0, 'EUR']];
        yield 'profit' => [false, false, true, ['report_builder.column.profit', 'currency'], [90.0, 'EUR']];
        yield 'revenue and profit' => [true, false, true, ['report_builder.column.revenue', 'report_builder.column.profit', 'currency'], [150.0, 90.0, 'EUR']];
        yield 'none' => [false, false, false, [], []];
    }

    /**
     * @param string[] $header
     * @param array<int, float|string> $values
     */
    #[DataProvider('getMoneyColumns')]
    public function testMoneyColumns(bool $revenue, bool $cost, bool $profit, array $header, array $values): void
    {
        $root = $this->group('total', 'total', '', -1, 5400, 150.0, 60.0, 2);
        $root->children = ['1' => $this->group('project', '1', 'Alpha', 0, 5400, 150.0, 60.0, 2)];

        $table = $this->sut()->toTable($this->report($root, ['project'], revenue: $revenue, cost: $cost, profit: $profit));

        self::assertSame(array_merge(['report_builder.group.project', 'report_builder.column.entries', 'report_builder.column.hours'], $header), $table['header']);
        self::assertSame([array_merge(['Alpha', 2, 1.5], $values)], $table['rows']);
        self::assertCount(1 + \count($header) - ($header === [] ? 0 : 1), $table['numeric']);
    }

    public function testMoneyIsRoundedAndMixedCurrenciesHaveNoCurrency(): void
    {
        $root = $this->group('total', 'total', '', -1, 100, 0, 0, 1);
        $group = $this->group('project', '1', 'Alpha', 0, 100, 10.005, 3.333, 1);
        $group->currencies = ['EUR' => true, 'USD' => true];
        $root->children = ['1' => $group];

        $table = $this->sut()->toTable($this->report($root, ['project'], revenue: true, cost: true, profit: true));

        self::assertSame([['Alpha', 1, 0.03, 10.01, 3.33, 6.67, '']], $table['rows']);
    }

    public function testTableWithEntries(): void
    {
        $root = $this->group('total', 'total', '', -1, 9000, 250.0, 100.0, 2);
        $acme = $this->group('customer', '1', 'Acme', 0, 9000, 250.0, 100.0, 2);
        $acme->entries = [
            $this->entry(),
            $this->entry(['id' => 2, 'day' => '2026-01-06', 'from' => '10:00', 'to' => '11:00', 'user' => 'Tony', 'project' => 'Apollo', 'tags' => '', 'duration' => 3600, 'revenue' => 100.0, 'cost' => 40.0, 'description' => '']),
        ];
        $root->children = ['1' => $acme];

        $table = $this->sut()->toTable($this->report($root, ['customer'], entries: true, revenue: true));

        self::assertSame(
            ['report_builder.group.customer', 'date', 'begin', 'end', 'report_builder.group.user', 'report_builder.group.project', 'report_builder.group.activity', 'report_builder.column.tags', 'description', 'report_builder.column.hours', 'report_builder.column.revenue', 'currency'],
            $table['header']
        );
        self::assertSame([9, 10], $table['numeric']);
        self::assertSame([
            ['Acme', '2026-01-05', '08:00', '09:30', 'Anna', 'Alpha', 'Development', 'internal, urgent', 'Did things', 1.5, 150.0, 'EUR'],
            ['Acme', '2026-01-06', '10:00', '11:00', 'Tony', 'Apollo', 'Development', '', '', 1.0, 100.0, 'EUR'],
        ], $table['rows']);
    }

    public function testEntriesWithoutDescriptions(): void
    {
        $root = $this->group('total', 'total', '', -1, 5400, 0, 0, 1);
        $group = $this->group('user', '1', 'Anna', 0, 5400, 0, 0, 1);
        $group->entries = [$this->entry()];
        $root->children = ['1' => $group];

        $table = $this->sut()->toTable($this->report($root, ['user'], entries: true, descriptions: false));

        self::assertNotContains('description', $table['header']);
        self::assertSame([['Anna', '2026-01-05', '08:00', '09:30', 'Acme', 'Alpha', 'Development', 'internal, urgent', 1.5]], $table['rows']);
    }

    public function testGroupedColumnsAreNotRepeatedForEntries(): void
    {
        $root = $this->group('total', 'total', '', -1, 5400, 0, 0, 1);
        $levels = [['user', 'Anna'], ['customer', 'Acme'], ['project', 'Alpha'], ['activity', 'Development']];
        $parent = $root;
        foreach ($levels as $level => [$type, $label]) {
            $group = $this->group($type, '1', $label, $level, 5400, 0, 0, 1);
            $parent->children = ['1' => $group];
            $parent = $group;
        }
        $parent->entries = [$this->entry()];

        $table = $this->sut()->toTable($this->report($root, ['user', 'customer', 'project', 'activity'], entries: true));

        self::assertSame(
            ['report_builder.group.user', 'report_builder.group.customer', 'report_builder.group.project', 'report_builder.group.activity', 'date', 'begin', 'end', 'report_builder.column.tags', 'description', 'report_builder.column.hours'],
            $table['header']
        );
        self::assertSame([['Anna', 'Acme', 'Alpha', 'Development', '2026-01-05', '08:00', '09:30', 'internal, urgent', 'Did things', 1.5]], $table['rows']);
    }

    public function testTagsColumnIsLeftOutWhenGroupedByTag(): void
    {
        $root = $this->group('total', 'total', '', -1, 5400, 0, 0, 1);
        $urgent = $this->group('tag', '5', 'urgent', 0, 5400, 0, 0, 1);
        $urgent->entries = [$this->entry()];
        $none = $this->group('tag', '0', 'no tag', 0, 5400, 0, 0, 1);
        $none->entries = [$this->entry(['tags' => ''])];
        $root->children = ['5' => $urgent, '0' => $none];

        $table = $this->sut()->toTable($this->report($root, ['tag'], entries: true));

        self::assertNotContains('report_builder.column.tags', $table['header']);
        self::assertSame('report_builder.group.tag', $table['header'][0]);
        self::assertSame('urgent', $table['rows'][0][0]);
        self::assertSame('no tag', $table['rows'][1][0]);
        self::assertCount(\count($table['header']), $table['rows'][0]);
    }

    public function testEntriesWithoutGrouping(): void
    {
        $root = $this->group('total', 'total', '', -1, 5400, 150.0, 60.0, 1);
        $root->entries = [$this->entry()];

        $table = $this->sut()->toTable($this->report($root, [], entries: true));

        self::assertSame(
            ['date', 'begin', 'end', 'report_builder.group.user', 'report_builder.group.customer', 'report_builder.group.project', 'report_builder.group.activity', 'report_builder.column.tags', 'description', 'report_builder.column.hours'],
            $table['header']
        );
        self::assertSame([['2026-01-05', '08:00', '09:30', 'Anna', 'Acme', 'Alpha', 'Development', 'internal, urgent', 'Did things', 1.5]], $table['rows']);
    }

    public function testEmptyReport(): void
    {
        $root = new ReportGroup('total', 'total', '', -1);

        $table = $this->sut()->toTable($this->report($root, ['customer']));
        self::assertSame([], $table['rows']);
        self::assertSame(['report_builder.group.customer', 'report_builder.column.entries', 'report_builder.column.hours'], $table['header']);

        $table = $this->sut()->toTable($this->report($root, [], entries: true));
        self::assertSame([], $table['rows']);
    }

    public function testEveryRowHasAsManyColumnsAsTheHeader(): void
    {
        foreach ([[false, false], [true, false], [true, true], [false, true]] as [$entries, $money]) {
            $root = $this->tree();
            foreach ($root->children as $customer) {
                foreach ($customer->children as $project) {
                    $project->entries = [$this->entry(), $this->entry(['id' => 2])];
                }
            }
            $table = $this->sut()->toTable($this->report($root, ['customer', 'project'], entries: $entries, revenue: $money, cost: $money, profit: $money));

            self::assertNotEmpty($table['rows']);
            foreach ($table['rows'] as $row) {
                self::assertCount(\count($table['header']), $row);
            }
            foreach ($table['numeric'] as $column) {
                self::assertIsFloat($table['rows'][0][$column]);
            }
        }
    }

    public function testGroupLabel(): void
    {
        $sut = $this->sut();

        self::assertSame('yes', $sut->groupLabel(new ReportGroup('billable', '1', '1', 0)));
        self::assertSame('no', $sut->groupLabel(new ReportGroup('billable', '0', '0', 0)));
        self::assertSame('yes', $sut->groupLabel(new ReportGroup('exported', '1', '1', 0)));
        self::assertSame('no', $sut->groupLabel(new ReportGroup('exported', '0', '0', 0)));
        self::assertSame('Acme', $sut->groupLabel(new ReportGroup('customer', '1', 'Acme', 0)));
        self::assertSame('2026', $sut->groupLabel(new ReportGroup('year', '2026', '2026', 0)));
        // a customer that is called "1" is not a yes
        self::assertSame('1', $sut->groupLabel(new ReportGroup('customer', '1', '1', 0)));
    }

    public function testYesNoGroupsInTable(): void
    {
        $root = $this->group('total', 'total', '', -1, 7200, 0, 0, 2);
        $root->children = [
            '1' => $this->group('billable', '1', '1', 0, 3600, 0, 0, 1),
            '0' => $this->group('billable', '0', '0', 0, 3600, 0, 0, 1),
        ];

        $table = $this->sut()->toTable($this->report($root, ['billable']));

        self::assertSame([['yes', 1, 1.0], ['no', 1, 1.0]], $table['rows']);
    }

    public function testSpreadsheet(): void
    {
        $spreadsheet = $this->sut()->toSpreadsheet($this->report($this->tree(), ['customer', 'project'], revenue: true), 'Monthly overview');
        $sheet = $spreadsheet->getActiveSheet();

        self::assertSame('Monthly overview', $sheet->getTitle());
        self::assertSame('report_builder.group.customer', $sheet->getCell('A1')->getValue());
        self::assertSame('currency', $sheet->getCell('F1')->getValue());
        self::assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        self::assertTrue($sheet->getStyle('F1')->getFont()->getBold());
        self::assertFalse($sheet->getStyle('A2')->getFont()->getBold());
        self::assertSame('A2', $sheet->getFreezePane());

        self::assertSame('Acme', $sheet->getCell('A2')->getValue());
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
        self::assertSame(2, $sheet->getCell('C2')->getValue());
        self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C2')->getDataType());
        self::assertSame(1.5, $sheet->getCell('D2')->getValue());
        self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('D2')->getDataType());
        self::assertSame('0.00', $sheet->getStyle('D2')->getNumberFormat()->getFormatCode());
        self::assertSame('0.00', $sheet->getStyle('E4')->getNumberFormat()->getFormatCode());
        self::assertSame('USD', $sheet->getCell('F4')->getValue());
        self::assertSame(4, $sheet->getHighestDataRow());
        self::assertSame('F', $sheet->getHighestDataColumn());
        self::assertTrue($sheet->getColumnDimension('A')->getAutoSize());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getSheetTitles(): iterable
    {
        yield 'plain' => ['Overview', 'Overview'];
        yield 'empty' => ['', 'Report'];
        yield 'forbidden characters' => ['A*B:C/D\\E?F[G]H', 'A B C D E F G H'];
        yield 'too long' => [str_repeat('abcdefghij', 5), 'abcdefghijabcdefghijabcdefghija'];
        yield 'umlauts count as one character' => [str_repeat('ä', 40), str_repeat('ä', 31)];
    }

    #[DataProvider('getSheetTitles')]
    public function testSheetTitle(string $title, string $expected): void
    {
        $spreadsheet = $this->sut()->toSpreadsheet($this->report(new ReportGroup('total', 'total', '', -1), ['customer']), $title);

        self::assertSame($expected, $spreadsheet->getActiveSheet()->getTitle());
    }

    public function testTextThatLooksLikeAFormulaStaysTextInSpreadsheet(): void
    {
        $root = $this->group('total', 'total', '', -1, 3600, 0, 0, 1);
        $root->children = ['1' => $this->group('customer', '1', '=1+1', 0, 3600, 0, 0, 1)];

        $sheet = $this->sut()->toSpreadsheet($this->report($root, ['customer']), 'x')->getActiveSheet();

        self::assertSame('=1+1', $sheet->getCell('A2')->getValue());
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
        self::assertFalse($sheet->getCell('A2')->isFormula());
    }

    public function testWriteXlsx(): void
    {
        $this->files[] = $file = $this->sut()->writeXlsx($this->report($this->tree(), ['customer', 'project']), 'Overview');

        self::assertFileExists($file);
        $sheet = IOFactory::createReader('Xlsx')->load($file)->getActiveSheet();

        self::assertSame('Overview', $sheet->getTitle());
        self::assertSame([
            ['report_builder.group.customer', 'report_builder.group.project', 'report_builder.column.entries', 'report_builder.column.hours'],
            ['Acme', 'Alpha', 2, 1.5],
            ['Acme', 'Apollo', 1, 0.33],
            ['Beta', 'Bravo', 1, 2.0],
        ], $sheet->toArray(null, false, false));
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function readCsv(string $file): array
    {
        $content = (string) file_get_contents($file);
        self::assertStringStartsWith("\xEF\xBB\xBF", $content, 'The file starts with a byte order mark, so Excel reads it as UTF-8');

        $rows = [];
        $handle = fopen('php://memory', 'r+');
        self::assertIsResource($handle);
        fwrite($handle, substr($content, 3));
        rewind($handle);
        while (($row = fgetcsv($handle, null, ';', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    public function testWriteCsv(): void
    {
        $this->files[] = $file = $this->sut()->writeCsv($this->report($this->tree(), ['customer', 'project'], revenue: true), 'en');

        self::assertSame([
            ['report_builder.group.customer', 'report_builder.group.project', 'report_builder.column.entries', 'report_builder.column.hours', 'report_builder.column.revenue', 'currency'],
            ['Acme', 'Alpha', '2', '1.50', '150.00', 'EUR'],
            ['Acme', 'Apollo', '1', '0.33', '50.00', 'EUR'],
            ['Beta', 'Bravo', '1', '2.00', '200.00', 'USD'],
        ], $this->readCsv($file));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getLocales(): iterable
    {
        yield 'en' => ['en', '1234.50'];
        yield 'de' => ['de', '1234,50'];
        yield 'de_AT' => ['de_AT', '1234,50'];
        yield 'fr' => ['fr', '1234,50'];
        yield 'en_GB' => ['en_GB', '1234.50'];
    }

    #[DataProvider('getLocales')]
    public function testCsvUsesTheDecimalSeparatorOfTheLocale(string $locale, string $expected): void
    {
        $root = $this->group('total', 'total', '', -1, 4444200, 0, 0, 1);
        $root->children = ['1' => $this->group('customer', '1', 'Acme', 0, 4444200, 0, 0, 1)];

        $this->files[] = $file = $this->sut()->writeCsv($this->report($root, ['customer']), $locale);
        $rows = $this->readCsv($file);

        // no thousands separator, the entry counter stays a whole number
        self::assertSame(['Acme', '1', $expected], $rows[1]);
    }

    public function testCsvQuotesSpecialCharacters(): void
    {
        $root = $this->group('total', 'total', '', -1, 3600, 0, 0, 1);
        $group = $this->group('customer', '1', 'Semi;colon "quoted"', 0, 3600, 0, 0, 1);
        $group->entries = [$this->entry(['description' => "Line one\nLine two; with \"quotes\" and ümläuts €"])];
        $root->children = ['1' => $group];

        $this->files[] = $file = $this->sut()->writeCsv($this->report($root, ['customer'], entries: true), 'en');
        $rows = $this->readCsv($file);

        self::assertCount(2, $rows);
        self::assertSame('Semi;colon "quoted"', $rows[1][0]);
        self::assertSame("Line one\nLine two; with \"quotes\" and ümläuts €", $rows[1][8]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getFormulas(): iterable
    {
        yield 'equals' => ['=HYPERLINK("http://example.com")', '\'=HYPERLINK("http://example.com")'];
        yield 'plus' => ['+1+1', "'+1+1"];
        yield 'minus' => ['-1+1', "'-1+1"];
        yield 'at' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'tab' => ["\t=1+1", "'\t=1+1"];
        yield 'carriage return' => ["\r=1+1", "'\r=1+1"];
        yield 'harmless text' => ['Meeting = important', 'Meeting = important'];
        yield 'harmless minus' => ['Follow-up', 'Follow-up'];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('getFormulas')]
    public function testCsvNeutralisesFormulas(string $description, string $expected): void
    {
        $root = $this->group('total', 'total', '', -1, 3600, 0, 0, 1);
        $group = $this->group('customer', '1', $description === '' ? 'Acme' : $description, 0, 3600, 0, 0, 1);
        $group->entries = [$this->entry(['description' => $description])];
        $root->children = ['1' => $group];

        $this->files[] = $file = $this->sut()->writeCsv($this->report($root, ['customer'], entries: true), 'en');
        $rows = $this->readCsv($file);

        self::assertSame($expected, $rows[1][8], 'description');
        if ($description !== '') {
            self::assertSame($expected, $rows[1][0], 'group label');
        }
        // numbers are never changed, also not negative ones
        self::assertSame('1.50', $rows[1][9]);
    }

    public function testCsvKeepsNegativeNumbers(): void
    {
        $root = $this->group('total', 'total', '', -1, 3600, 0, 0, 1);
        $root->children = ['1' => $this->group('customer', '1', 'Acme', 0, 3600, 50.0, 80.0, 1)];

        $this->files[] = $file = $this->sut()->writeCsv($this->report($root, ['customer'], profit: true), 'de');

        self::assertSame(['Acme', '1', '1,00', '-30,00', 'EUR'], $this->readCsv($file)[1]);
    }

    public function testEmptyCsvOnlyHasTheHeader(): void
    {
        $this->files[] = $file = $this->sut()->writeCsv($this->report(new ReportGroup('total', 'total', '', -1), ['customer']), 'en');

        self::assertSame([['report_builder.group.customer', 'report_builder.column.entries', 'report_builder.column.hours']], $this->readCsv($file));
    }
}
