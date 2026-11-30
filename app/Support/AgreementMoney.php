<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\TransfersTracking;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one definition of an agreement's money, in SQL, so a figure reads the
 * same in a row, a sort, a total and an export.
 *
 * Only transfers sent in the agreement's own currency are set against its
 * budget; a transfer in another currency is counted apart, never converted.
 *
 * "Scheduled" is the installment schedule Finance set, never the transfers
 * recorded (financial manager, 2026-11-30). perAgreementSchedule() sums each
 * agreement's installments; DonorProposal::joinMoney() joins it as
 * `schedule` beside `money`, so every page agrees with the agreement page.
 */
final class AgreementMoney
{
    /** What the installments cover. Reads the joined alias `schedule`. */
    public const SCHEDULED_SQL = 'coalesce(schedule.s_scheduled, 0)';

    /** The part of the budget no installment covers yet. Reads the joined alias `schedule`. */
    public const UNSCHEDULED_SQL = '(case when donor_proposal.budget > coalesce(schedule.s_scheduled, 0) then donor_proposal.budget - coalesce(schedule.s_scheduled, 0) else 0 end)';

    /** Installment amounts above the agreement budget. */
    public const OVERSCHEDULED_SQL = '(case when coalesce(schedule.s_scheduled, 0) > donor_proposal.budget then coalesce(schedule.s_scheduled, 0) - donor_proposal.budget else 0 end)';

    /** Installments scheduled in the selected year. */
    public const DUE_IN_YEAR_SQL = 'coalesce(schedule.s_due_in_year, 0)';

    /** First unpaid installment, with the transfer date as a fallback for legacy records. */
    public const NEXT_DUE_SQL = 'coalesce(schedule.s_next_due, money.m_next_due)';

    /**
     * One row per agreement: its installments in its own currency. In
     * year-only mode only the installments dated in that year.
     */
    public static function perAgreementSchedule(?int $year = null, bool $yearOnly = false): Builder
    {
        $bounds = self::yearBounds($year);
        $limitToYear = $yearOnly && $bounds !== null;
        $nextDue = FundingAgreementInstallment::query()
            ->join('donor_proposal as agreement', 'agreement.id', '=', 'funding_agreement_installments.funding_agreement_id')
            ->whereColumn('funding_agreement_installments.currency', 'agreement.currency')
            ->unpaid()
            ->when($limitToYear, fn ($query) => $query->whereBetween('scheduled_date', $bounds))
            ->groupBy('funding_agreement_id')
            ->selectRaw('funding_agreement_id, min(scheduled_date) as s_next_due');

        return DB::table('funding_agreement_installments as i')
            ->join('donor_proposal as agreement', 'agreement.id', '=', 'i.funding_agreement_id')
            ->leftJoinSub($nextDue, 'unpaid_installments', 'unpaid_installments.funding_agreement_id', '=', 'i.funding_agreement_id')
            ->whereColumn('i.currency', 'agreement.currency')
            ->when($limitToYear, fn (Builder $query) => $query->whereBetween('i.scheduled_date', $bounds))
            ->groupBy('i.funding_agreement_id')
            ->selectRaw('i.funding_agreement_id, sum(i.amount) as s_scheduled, max(unpaid_installments.s_next_due) as s_next_due')
            ->when(
                $bounds !== null,
                fn (Builder $query) => $query->selectRaw('sum(case when i.scheduled_date between ? and ? then i.amount else 0 end) as s_due_in_year', $bounds),
                fn (Builder $query) => $query->selectRaw('0 as s_due_in_year'),
            );
    }

    /**
     * Not fully scheduled, for a WHERE with no `schedule` join: the
     * installments cover less than the budget.
     */
    public static function notFullyScheduledSql(): string
    {
        return 'donor_proposal.budget > (select coalesce(sum(i.amount), 0) from funding_agreement_installments i'
            .' where i.funding_agreement_id = donor_proposal.id and i.currency = donor_proposal.currency)';
    }

    /** The part of the budget not yet received, counted in payment amounts so fees are not owed again. */
    public const OUTSTANDING_SQL = '(case when donor_proposal.budget > coalesce(money.m_received_gross, 0) then donor_proposal.budget - coalesce(money.m_received_gross, 0) else 0 end)';

    /**
     * The first and last day of a year, or null without one.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function yearBounds(?int $year): ?array
    {
        return $year === null ? null : [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)];
    }

    /**
     * One row per agreement with every tranche figure. In year-only mode every
     * figure counts only the tranches scheduled in that year.
     */
    public static function perAgreement(?int $year = null, bool $yearOnly = false): Builder
    {
        $t = 'transfers_tracking';
        $own = "{$t}.amount_transfered_currency = agreement.currency";
        $state = fn (string $name): string => TransfersTracking::stateSql($name);
        $sum = fn (string $condition, ?string $column = null): string => "coalesce(sum(case when {$condition} then ".($column ?? "{$t}.payment_amount").' else 0 end), 0)';
        $count = fn (string $condition): string => "coalesce(sum(case when {$condition} then 1 else 0 end), 0)";
        $landed = "({$own} and ".TransfersTracking::settledSql().')';
        $bounds = self::yearBounds($year);

        $inYear = $bounds === null ? null : "between '{$bounds[0]}' and '{$bounds[1]}'";

        return DB::table($t)
            ->join('donor_proposal as agreement', 'agreement.id', '=', "{$t}.donor_proposal_id")
            ->when($yearOnly && $bounds !== null, fn (Builder $query) => $query->whereBetween("{$t}.scheduled_date", $bounds))
            ->groupBy("{$t}.donor_proposal_id")
            ->selectRaw(implode(', ', [
                "{$t}.donor_proposal_id as donor_proposal_id",
                'count(*) as m_tranches',
                $sum($landed, "{$t}.net_amount_received").' as m_received',
                $sum("{$own} and ".$state('received')).' as m_received_gross',
                $sum("{$own} and ".$state('transit')).' as m_in_transit',
                $sum("{$own} and ".$state('late')).' as m_overdue',
                $count("{$own} and ".$state('late')).' as m_overdue_count',
                $sum("{$own} and ".$state('upcoming')).' as m_upcoming',
                $sum("{$own} and ".$state('failed')).' as m_failed',
                $count(TransfersTracking::missingNetSql()).' as m_net_missing',
                $count("not ({$own})").' as m_other_currency',
                'min(case when '.$state('late').' or '.$state('upcoming')." then {$t}.scheduled_date end) as m_next_due",
                'max(case when '.$state('received')." then {$t}.receive_date end) as m_last_received",
                ($inYear === null ? '0' : $sum("{$own} and {$t}.scheduled_date {$inYear}")).' as m_due_in_year',
                ($inYear === null ? '0' : $sum("{$landed} and {$t}.receive_date {$inYear}", "{$t}.net_amount_received")).' as m_received_in_year',
            ]));
    }

    /**
     * The money columns withMoney() adds to an agreement, zero when it has no transfer.
     */
    public static function agreementColumns(): string
    {
        $zeroed = ['tranches', 'received', 'in_transit', 'overdue', 'overdue_count', 'upcoming', 'failed', 'net_missing', 'other_currency', 'received_in_year'];

        return implode(', ', [
            ...array_map(fn (string $name): string => "coalesce(money.m_{$name}, 0) as money_{$name}", $zeroed),
            self::NEXT_DUE_SQL.' as money_next_due',
            'money.m_last_received as money_last_received',
            self::SCHEDULED_SQL.' as money_scheduled',
            self::UNSCHEDULED_SQL.' as money_unscheduled',
            self::DUE_IN_YEAR_SQL.' as money_due_in_year',
            self::OUTSTANDING_SQL.' as money_outstanding',
        ]);
    }

    /**
     * Totals per currency over agreements joined to `money`; group by donor_proposal.currency.
     */
    public static function totalsSelect(): string
    {
        $sums = ['tranches', 'received', 'in_transit', 'overdue', 'failed', 'received_in_year'];

        return implode(', ', [
            'donor_proposal.currency as currency',
            'count(*) as agreements',
            'coalesce(sum(donor_proposal.budget), 0) as budget',
            ...array_map(fn (string $name): string => "coalesce(sum(money.m_{$name}), 0) as {$name}", $sums),
            'coalesce(sum('.self::SCHEDULED_SQL.'), 0) as scheduled',
            'coalesce(sum('.self::UNSCHEDULED_SQL.'), 0) as unscheduled',
            'coalesce(sum('.self::DUE_IN_YEAR_SQL.'), 0) as due_in_year',
            'coalesce(sum('.self::OUTSTANDING_SQL.'), 0) as outstanding',
        ]);
    }

    /**
     * One totals row, typed.
     *
     * @param  object|array<string, mixed>  $row
     * @return array{currency: string, agreements: int, tranches: int, budget: float, scheduled: float, received: float, in_transit: float, overdue: float, failed: float, unscheduled: float, outstanding: float, due_in_year: float, received_in_year: float}
     */
    public static function line(object|array $row): array
    {
        $row = (array) $row;
        $float = fn (string $key): float => (float) ($row[$key] ?? 0);

        return [
            'currency' => (string) $row['currency'],
            'agreements' => (int) ($row['agreements'] ?? 0),
            'tranches' => (int) ($row['tranches'] ?? 0),
            'budget' => $float('budget'),
            'scheduled' => $float('scheduled'),
            'received' => $float('received'),
            'in_transit' => $float('in_transit'),
            'overdue' => $float('overdue'),
            'failed' => $float('failed'),
            'unscheduled' => $float('unscheduled'),
            'outstanding' => $float('outstanding'),
            'due_in_year' => $float('due_in_year'),
            'received_in_year' => $float('received_in_year'),
        ];
    }

    /**
     * The same totals summed in PHP over agreements already loaded, for the
     * detail pages. An agreement loaded without withMoney() counts its budget
     * and, having no tranche figures, nothing else.
     *
     * @param  iterable<DonorProposal>  $agreements
     * @return list<array<string, mixed>>
     */
    public static function totals(iterable $agreements): array
    {
        $lines = [];

        foreach ($agreements as $agreement) {
            $values = $agreement->getAttributes();
            $currency = $agreement->currency->value;
            $lines[$currency] ??= ['currency' => $currency, 'agreements' => 0, 'tranches' => 0, 'budget' => 0.0, 'scheduled' => 0.0, 'received' => 0.0, 'in_transit' => 0.0, 'overdue' => 0.0, 'failed' => 0.0, 'unscheduled' => 0.0, 'outstanding' => 0.0, 'due_in_year' => 0.0, 'received_in_year' => 0.0];
            $lines[$currency]['agreements']++;
            $lines[$currency]['budget'] += (float) $agreement->budget;
            $lines[$currency]['tranches'] += (int) ($values['money_tranches'] ?? 0);

            foreach (['scheduled', 'received', 'in_transit', 'overdue', 'failed', 'unscheduled', 'outstanding', 'due_in_year', 'received_in_year'] as $key) {
                $lines[$currency][$key] += (float) ($values['money_'.$key] ?? 0);
            }
        }

        ksort($lines);

        return array_values($lines);
    }

    /**
     * The columns of the funding agreements register: what a person reading
     * the list needs, and nothing more.
     *
     * Every other figure — scheduled, in transit, overdue, failed, not
     * scheduled, outstanding, the tranche count, the reports — lives on the
     * agreement's own page, where there is room to explain it. A chosen year
     * adds its two columns, since that is the whole point of choosing one.
     *
     * The wider columns() below stays as it is: donors/show and proposals/show
     * show an agreement inside a bigger record and read every figure there.
     *
     * @return list<array{key: string, label: string, numeric: bool}>
     */
    public static function registerColumns(?int $year = null, bool $yearOnly = false): array
    {
        $yearOnly = $yearOnly && $year !== null;
        $column = fn (string $key, string $label, bool $numeric = true): array => ['key' => $key, 'label' => $label, 'numeric' => $numeric];

        return array_values(array_filter([
            $column('amount', $yearOnly ? __('finance_tables.budget_whole_agreement') : __('finance_tables.budget')),
            $column('received_share', __('finance_tables.received')),
            $year !== null && ! $yearOnly ? $column('due_in_year', __('finance_tables.due_in_year', ['year' => $year])) : null,
            $year !== null && ! $yearOnly ? $column('received_in_year', __('finance_tables.received_in_year', ['year' => $year])) : null,
            $column('next_due', __('finance_tables.next_due'), false),
        ]));
    }

    /**
     * The money columns of an agreement table, in order.
     *
     * @return list<array{key: string, label: string, numeric: bool}>
     */
    public static function columns(bool $withTransfers = true, ?int $year = null, bool $yearOnly = false, bool $withFailed = false, bool $withReports = true): array
    {
        $yearOnly = $yearOnly && $year !== null;
        $column = fn (string $key, string $label, bool $numeric = true): array => ['key' => $key, 'label' => $label, 'numeric' => $numeric];

        $columns = [
            $column('currency', __('common.currency'), false),
            $column('budget', $yearOnly ? __('finance_tables.budget_whole_agreement') : __('finance_tables.budget')),
        ];

        if ($withTransfers) {
            $columns[] = $column('scheduled', __('finance_tables.scheduled'));
            $columns[] = $column('received', __('finance_tables.received'));
            $columns[] = $column('percent', __('finance_tables.percent_received'));

            if ($year !== null && ! $yearOnly) {
                $columns[] = $column('due_in_year', __('finance_tables.due_in_year', ['year' => $year]));
                $columns[] = $column('received_in_year', __('finance_tables.received_in_year', ['year' => $year]));
            }

            $columns[] = $column('in_transit', __('finance_tables.in_transit'));
            $columns[] = $column('overdue', __('finance_tables.overdue'));

            if ($withFailed) {
                $columns[] = $column('failed', __('finance_tables.failed'));
            }

            if (! $yearOnly) {
                $columns[] = $column('unscheduled', __('finance_tables.not_scheduled'));
                $columns[] = $column('outstanding', __('finance_tables.outstanding'));
            }

            $columns[] = $column('next_due', __('finance_tables.next_due'), false);
            $columns[] = $column('tranches', __('finance_tables.tranches'));
        }

        if ($withReports) {
            $columns[] = $column('reports', __('funding_agreements.donor_reports'), false);
        }

        return $columns;
    }

    /**
     * One row per donor or proposal and agreement currency. Without the
     * transfers permission no tranche is read: those figures are zero.
     */
    public static function perOwner(string $owner, ?int $year = null, bool $yearOnly = false, bool $withTransfers = true): Builder
    {
        if (! in_array($owner, ['donor_id', 'proposal_id'], true)) {
            throw new InvalidArgumentException("Unknown agreement owner [{$owner}].");
        }

        $base = [
            "donor_proposal.{$owner} as owner_id",
            'donor_proposal.currency as currency',
            'count(*) as o_agreements',
            'coalesce(sum(donor_proposal.budget), 0) as o_committed',
        ];

        $query = DB::table('donor_proposal')->groupBy("donor_proposal.{$owner}", 'donor_proposal.currency');

        if (! $withTransfers) {
            return $query->selectRaw(implode(', ', [...$base, '0 as o_tranches', '0 as o_received', '0 as o_outstanding', '0 as o_overdue', '0 as o_overdue_count', 'null as o_next_due', 'null as o_last_received', '0 as o_due_in_year', '0 as o_received_in_year']));
        }

        return $query
            ->leftJoinSub(self::perAgreement($year, $yearOnly), 'money', 'money.donor_proposal_id', '=', 'donor_proposal.id')
            ->selectRaw(implode(', ', [
                ...$base,
                'coalesce(sum(money.m_tranches), 0) as o_tranches',
                'coalesce(sum(money.m_received), 0) as o_received',
                'coalesce(sum('.self::OUTSTANDING_SQL.'), 0) as o_outstanding',
                'coalesce(sum(money.m_overdue), 0) as o_overdue',
                'coalesce(sum(money.m_overdue_count), 0) as o_overdue_count',
                'min(money.m_next_due) as o_next_due',
                'max(money.m_last_received) as o_last_received',
                'coalesce(sum(money.m_due_in_year), 0) as o_due_in_year',
                'coalesce(sum(money.m_received_in_year), 0) as o_received_in_year',
            ]));
    }

    /**
     * The perOwner() columns, joined as `money`, under their row names.
     */
    public static function ownerSelect(): string
    {
        $columns = ['agreements', 'committed', 'tranches', 'received', 'outstanding', 'overdue', 'overdue_count', 'next_due', 'last_received', 'due_in_year', 'received_in_year'];

        return implode(', ', ['money.currency as money_currency', ...array_map(fn (string $name): string => "money.o_{$name} as money_{$name}", $columns)]);
    }

    /**
     * Totals per currency over owners joined to perOwner() as `money`.
     */
    public static function ownerTotalsSelect(string $ownerKey): string
    {
        if (preg_match('/^[a-z_]+\.[a-z_]+$/', $ownerKey) !== 1) {
            throw new InvalidArgumentException("Invalid owner key [{$ownerKey}].");
        }

        return implode(', ', [
            'money.currency as currency',
            "count(distinct {$ownerKey}) as owners",
            ...array_map(fn (string $name): string => "coalesce(sum(money.o_{$name}), 0) as {$name}", ['agreements', 'committed', 'received', 'outstanding', 'overdue', 'due_in_year', 'received_in_year']),
        ]);
    }
}
