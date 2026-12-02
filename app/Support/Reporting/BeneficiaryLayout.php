<?php

declare(strict_types=1);

namespace App\Support\Reporting;

use App\Enums\BeneficiaryKind;
use App\Models\MonthlyReport;
use App\Models\ProgramTemplate;
use App\Models\ReportTemplate;

/**
 * Which rows a monthly report's beneficiaries table has: always
 * "Beneficiaries", "People reached this month" unless the program turned it
 * off, and one row per age group when the program splits by age. A report
 * follows its template until its first beneficiaries save, which snapshots
 * the layout on the report so later template changes never rewrite saved rows.
 */
final class BeneficiaryLayout
{
    public const DEFAULT_AGE_GROUPS = ['0–5', '6–12', '13–17', '18–24', '25–35', '36–59', '60+'];

    /**
     * @return array{people_reached: bool, age_groups: list<string>|null}
     */
    public static function forReport(MonthlyReport $report): array
    {
        $snapshot = $report->beneficiary_layout;

        if ($snapshot !== null) {
            return $snapshot;
        }

        return self::forTemplate($report->template);
    }

    /**
     * @return array{people_reached: bool, age_groups: list<string>|null}
     */
    public static function forTemplate(ReportTemplate|ProgramTemplate $template): array
    {
        $groups = array_values(array_filter(array_map(strval(...), $template->age_groups ?? []), fn (string $group): bool => $group !== ''));

        return [
            'people_reached' => (bool) $template->tracks_people_reached,
            'age_groups' => $template->splits_by_age ? ($groups !== [] ? $groups : self::DEFAULT_AGE_GROUPS) : null,
        ];
    }

    /**
     * The rows in display order: each kind, then each age group.
     *
     * @param  array{people_reached: bool, age_groups: list<string>|null}  $layout
     * @return list<array{kind: BeneficiaryKind, age_group: string|null, index: int}>
     */
    public static function rows(array $layout): array
    {
        $kinds = $layout['people_reached'] ? BeneficiaryKind::cases() : [BeneficiaryKind::Completed];
        $groups = $layout['age_groups'] ?? [null];
        $rows = [];

        foreach ($kinds as $kind) {
            foreach ($groups as $index => $group) {
                $rows[] = ['kind' => $kind, 'age_group' => $group, 'index' => $index];
            }
        }

        return $rows;
    }

    /**
     * The groups a comma separated list names, trimmed and without repeats.
     *
     * @return list<string>
     */
    public static function parseGroups(string $text): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[,،]/u', $text) ?: []), fn (string $group): bool => $group !== '')));
    }
}
