<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Monthly Matrix table as an .xlsx: the filter block, the heading row
 * and every row, written from the same table as the CSV. Figures are written as
 * numbers so they sum; every other cell is a plain string cell (openspout never
 * turns a string into a formula), so nothing a user typed can run.
 */
final class MatrixExcelExport
{
    /**
     * Figure columns (target, months, total, achieved) start at the table's
     * figureFrom; every column before it is text even when it is all digits.
     *
     * @param  array{name: string, headings: list<string>, rows: list<list<string>>, preamble: list<list<string>>, figureFrom?: int, beneficiaries?: array{title: string, headings: list<string>, rows: list<list<string>>}|null}  $table
     */
    public static function download(array $table): StreamedResponse
    {
        return response()->streamDownload(function () use ($table): void {
            $writer = new Writer;
            $writer->openToFile('php://output');

            foreach ($table['preamble'] as $line) {
                $writer->addRow(self::row($line));
            }

            $writer->addRow(self::row($table['headings']));

            self::addRows($writer, $table['rows'], $table['figureFrom'] ?? PHP_INT_MAX);

            if (($table['beneficiaries'] ?? null) !== null) {
                $writer->addNewSheetAndMakeItCurrent()->setName($table['beneficiaries']['title']);
                $writer->addRow(self::row($table['beneficiaries']['headings']));
                self::addRows($writer, $table['beneficiaries']['rows'], 1);
            }

            $writer->close();
        }, $table['name'].'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private static function addRows(Writer $writer, array $rows, int $firstFigure): void
    {
        foreach ($rows as $row) {
            $writer->addRow(self::row(array_map(fn (string $value, int $column): string|int|float => $column >= $firstFigure ? self::dataCell($value) : $value, $row, array_keys($row))));
        }
    }

    /**
     * A row whose strings are always string cells: openspout's own
     * Row::fromValues turns any string starting with "=" into a formula.
     *
     * @param  list<string|int|float>  $values
     */
    private static function row(array $values): Row
    {
        return new Row(array_map(
            fn (string|int|float $value): Cell => is_string($value) ? new StringCell($value) : Cell::fromValue($value),
            $values,
        ));
    }

    /**
     * A figure as a number; anything else, and codes with leading zeros, as text.
     */
    private static function dataCell(string $value): string|int|float
    {
        if (preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $value) !== 1) {
            return $value;
        }

        return str_contains($value, '.') ? (float) $value : (int) $value;
    }
}
