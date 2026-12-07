<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The two rows of a monthly report's beneficiaries table: people who
 * completed the full service (counted only in the month they finish) and
 * people who received a service this month, finished or not.
 */
enum BeneficiaryKind: string
{
    case Completed = 'completed';
    case Reached = 'reached';

    public function label(): string
    {
        return __('monthly_reports.beneficiaries_kind_'.$this->value);
    }

    public function help(): string
    {
        return __('monthly_reports.beneficiaries_help_'.$this->value);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
