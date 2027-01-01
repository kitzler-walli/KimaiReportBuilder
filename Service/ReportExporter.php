<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Service;

use KimaiPlugin\ReportBuilderBundle\Model\ReportGroup;
use KimaiPlugin\ReportBuilderBundle\Model\ReportResult;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns a report into a flat table: one line per innermost group, or one line per time entry
 * if the report lists the entries. Durations are exported as decimal hours.
 */
final class ReportExporter
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * @return array{header: string[], rows: array<int, array<int, string|int|float|null>>, numeric: int[]}
     */
    public function toTable(ReportResult $result): array
    {
        $header = [];
        foreach ($result->groups as $type) {
            $header[] = $this->trans('report_builder.group.' . $type);
        }

        if ($result->showEntries) {
            $header[] = $this->trans('date');
            $header[] = $this->trans('begin');
            $header[] = $this->trans('end');
            foreach ($this->entryColumns($result) as $type) {
                $header[] = $this->trans('report_builder.group.' . $type);
            }
            if (!\in_array(ReportSettings::GROUP_TAG, $result->groups, true)) {
                $header[] = $this->trans('report_builder.column.tags');
            }
            if ($result->showDescriptions) {
                $header[] = $this->trans('description');
            }
        } else {
            $header[] = $this->trans('report_builder.column.entries');
        }

        $numeric = [];
        $numeric[] = \count($header);
        $header[] = $this->trans('report_builder.column.hours');

        if ($result->showRevenue) {
            $numeric[] = \count($header);
            $header[] = $this->trans('report_builder.column.revenue');
        }
        if ($result->showCost) {
            $numeric[] = \count($header);
            $header[] = $this->trans('report_builder.column.cost');
        }
        if ($result->showProfit) {
            $numeric[] = \count($header);
            $header[] = $this->trans('report_builder.column.profit');
        }
        if ($result->hasMoney()) {
            $header[] = $this->trans('currency');
        }

        $rows = [];
        $this->collect($result, $result->root, [], $rows);

        return ['header' => $header, 'rows' => $rows, 'numeric' => $numeric];
    }

    /**
     * User, customer, project and activity of an entry, without the ones that are already a grouping column.
     *
     * @return string[]
     */
    private function entryColumns(ReportResult $result): array
    {
        return array_values(array_diff(
            [ReportSettings::GROUP_USER, ReportSettings::GROUP_CUSTOMER, ReportSettings::GROUP_PROJECT, ReportSettings::GROUP_ACTIVITY],
            $result->groups
        ));
    }

    /**
     * @param string[] $labels
     * @param array<int, array<int, string|int|float|null>> $rows
     */
    private function collect(ReportResult $result, ReportGroup $group, array $labels, array &$rows): void
    {
        if ($group->children !== []) {
            foreach ($group->children as $child) {
                $this->collect($result, $child, array_merge($labels, [$this->groupLabel($child)]), $rows);
            }

            return;
        }

        if ($group->entryCount === 0) {
            return;
        }

        if ($result->showEntries) {
            foreach ($group->entries as $entry) {
                $row = $labels;
                $row[] = $entry['day'];
                $row[] = $entry['from'];
                $row[] = $entry['to'];
                foreach ($this->entryColumns($result) as $type) {
                    $row[] = $entry[$type];
                }
                if (!\in_array(ReportSettings::GROUP_TAG, $result->groups, true)) {
                    $row[] = $entry['tags'];
                }
                if ($result->showDescriptions) {
                    $row[] = $entry['description'];
                }
                $row[] = round($entry['duration'] / 3600, 2);
                $this->addMoney($result, $row, $entry['revenue'], $entry['cost'], $entry['currency']);
                $rows[] = $row;
            }

            return;
        }

        $row = $labels;
        $row[] = $group->entryCount;
        $row[] = round($group->duration / 3600, 2);
        $this->addMoney($result, $row, $group->revenue, $group->cost, $group->getCurrency());
        $rows[] = $row;
    }

    /**
     * @param array<int, string|int|float|null> $row
     */
    private function addMoney(ReportResult $result, array &$row, float $revenue, float $cost, ?string $currency): void
    {
        if ($result->showRevenue) {
            $row[] = round($revenue, 2);
        }
        if ($result->showCost) {
            $row[] = round($cost, 2);
        }
        if ($result->showProfit) {
            $row[] = round($revenue - $cost, 2);
        }
        if ($result->hasMoney()) {
            $row[] = $currency ?? '';
        }
    }

    public function groupLabel(ReportGroup $group): string
    {
        if ($group->type === ReportSettings::GROUP_BILLABLE || $group->type === ReportSettings::GROUP_EXPORTED) {
            return $this->trans($group->key === '1' ? 'yes' : 'no');
        }

        return $group->label;
    }

    public function toSpreadsheet(ReportResult $result, string $title): Spreadsheet
    {
        $table = $this->toTable($result);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        // sheet titles are limited to 31 characters and must not contain some special characters
        $sheetTitle = mb_substr(str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $title), 0, 31);
        $sheet->setTitle($sheetTitle === '' ? 'Report' : $sheetTitle);

        foreach ($table['header'] as $column => $label) {
            $sheet->setCellValueExplicit([$column + 1, 1], $label, DataType::TYPE_STRING);
        }
        $sheet->getStyle([1, 1, max(1, \count($table['header'])), 1])->getFont()->setBold(true);

        $line = 2;
        foreach ($table['rows'] as $row) {
            foreach ($row as $column => $value) {
                if (\is_int($value) || \is_float($value)) {
                    $sheet->setCellValueExplicit([$column + 1, $line], $value, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit([$column + 1, $line], (string) $value, DataType::TYPE_STRING);
                }
            }
            ++$line;
        }

        foreach ($table['numeric'] as $column) {
            $sheet->getStyle([$column + 1, 2, $column + 1, max(2, $line - 1)])->getNumberFormat()->setFormatCode('0.00');
        }
        foreach (array_keys($table['header']) as $column) {
            $sheet->getColumnDimensionByColumn($column + 1)->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        return $spreadsheet;
    }

    /**
     * @return string path of a temporary file, the caller has to delete it
     */
    public function writeXlsx(ReportResult $result, string $title): string
    {
        $file = $this->tempFile();
        (new Xlsx($this->toSpreadsheet($result, $title)))->save($file);

        return $file;
    }

    /**
     * Semicolon separated and with the decimal separator of the given locale, which is what
     * spreadsheet applications expect when they open a CSV file directly.
     *
     * @return string path of a temporary file, the caller has to delete it
     */
    public function writeCsv(ReportResult $result, string $locale): string
    {
        $table = $this->toTable($result);
        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $decimal = $formatter->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        $decimal = $decimal === '' ? '.' : $decimal;

        $file = $this->tempFile();
        $handle = fopen($file, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Could not write the export file');
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $table['header'], ';', '"', '');

        foreach ($table['rows'] as $row) {
            $line = [];
            foreach ($row as $column => $value) {
                if (\is_float($value) || (\is_int($value) && \in_array($column, $table['numeric'], true))) {
                    $line[] = number_format((float) $value, 2, $decimal, '');
                } elseif (\is_int($value)) {
                    $line[] = (string) $value;
                } else {
                    $value = (string) $value;
                    // CSV has no cell types: neutralise text that a spreadsheet application would run as a formula
                    if ($value !== '' && \in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        $value = "'" . $value;
                    }
                    $line[] = $value;
                }
            }
            fputcsv($handle, $line, ';', '"', '');
        }

        fclose($handle);

        return $file;
    }

    private function tempFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'kimai-report-');
        if ($file === false) {
            throw new \RuntimeException('Could not create a temporary file for the export');
        }

        return $file;
    }

    private function trans(string $key): string
    {
        return $this->translator->trans($key);
    }
}
