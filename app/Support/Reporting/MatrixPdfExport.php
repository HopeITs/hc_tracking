<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Enums\Locale;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Monthly Matrix table as an A4 landscape PDF, from the same table as the CSV.
 *
 * mPDF shapes and reorders Arabic itself, so the HTML keeps logical text.
 * Fonts: with autoLangToFont, Arabic text is set in XB Riyaz and Latin text in
 * DejaVu Sans, both bundled with mPDF; the app's Somar Sans ships as WOFF2 only
 * and mPDF needs TTF. Text direction comes from the `dir` attributes and the
 * body CSS of the pdf.matrix partials.
 */
final class MatrixPdfExport
{
    /**
     * The most data rows a PDF holds; mPDF is too slow beyond it (about 160 s
     * for 3,000 rows), so the page refuses and points to Excel or CSV.
     * Column widths may differ slightly between chunks (accepted).
     */
    public const int MAX_ROWS = 500;

    private const int ROWS_PER_CHUNK = 100;

    /**
     * MAX_ROWS, unless config('reports.pdf_max_rows') overrides it (tests).
     */
    public static function maxRows(): int
    {
        return (int) config('reports.pdf_max_rows', self::MAX_ROWS);
    }

    /**
     * @param  array{name: string, headings: list<string>, rows: list<list<string>>, preamble: list<list<string>>, figureFrom?: int, beneficiaries?: array{title: string, headings: list<string>, rows: list<list<string>>}|null}  $table
     */
    public static function download(array $table): StreamedResponse
    {
        $content = self::render($table);

        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $table['name'].'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /**
     * The PDF bytes.
     *
     * @param  array{name: string, headings: list<string>, rows: list<list<string>>, preamble: list<list<string>>, figureFrom?: int, beneficiaries?: array{title: string, headings: list<string>, rows: list<list<string>>}|null}  $table
     */
    public static function render(array $table): string
    {
        $tempDir = storage_path('app/mpdf');

        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tempDir,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 8,
            'margin_bottom' => 8,
        ]);

        // One WriteHTML() over a big matrix breaks pcre.backtrack_limit and
        // mPDF buffers a whole table in memory, so the partials the full page
        // includes are written as a run of short tables of ROWS_PER_CHUNK rows
        // (heading repeated on each).
        $data = self::viewData($table);
        $pdf->WriteHTML(view('pdf.matrix.styles', $data)->render(), HTMLParserMode::HEADER_CSS);
        $pdf->WriteHTML(view('pdf.matrix.preamble', $data)->render(), HTMLParserMode::HTML_BODY);

        foreach (array_chunk($table['rows'], self::ROWS_PER_CHUNK) ?: [[]] as $rows) {
            $pdf->WriteHTML(view('pdf.matrix.table', $data + ['rows' => $rows])->render(), HTMLParserMode::HTML_BODY);
        }

        if (($table['beneficiaries'] ?? null) !== null) {
            $pdf->WriteHTML(view('pdf.matrix.beneficiaries', $data)->render(), HTMLParserMode::HTML_BODY);
        }

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * The page mPDF draws, with the text as written.
     *
     * @param  array{name: string, headings: list<string>, rows: list<list<string>>, preamble: list<list<string>>, figureFrom?: int, beneficiaries?: array{title: string, headings: list<string>, rows: list<list<string>>}|null}  $table
     */
    public static function html(array $table): string
    {
        return view('pdf.monthly-matrix', self::viewData($table))->render();
    }

    /**
     * @param  array{name: string, headings: list<string>, rows: list<list<string>>, preamble: list<list<string>>, figureFrom?: int, beneficiaries?: array{title: string, headings: list<string>, rows: list<list<string>>}|null}  $table
     * @return array{table: array<string, mixed>, direction: string, locale: string}
     */
    private static function viewData(array $table): array
    {
        $locale = self::locale();

        return ['table' => $table, 'direction' => $locale->direction(), 'locale' => $locale->value];
    }

    private static function locale(): Locale
    {
        return Locale::tryFrom(app()->getLocale()) ?? Locale::English;
    }
}
