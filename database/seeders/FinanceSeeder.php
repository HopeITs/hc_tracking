<?php

namespace Database\Seeders;

use App\Enums\DonorReportType;
use App\Enums\ProposalStatus;
use App\Enums\ReviewStage;
use App\Models\Account;
use App\Models\DonorProposal;
use App\Models\DonorReport;
use App\Models\FundingAgreementInstallment;
use App\Models\Proposal;
use App\Models\ProposalReviewer;
use App\Models\ProposalStatusNote;
use App\Models\TransfersTracking;
use Illuminate\Database\Seeder;

/**
 * The finance layer: bank accounts, payment tranches, the reports owed to
 * donors, the proposal status audit trail and its concept-note reviewers.
 *
 * Depends on DemoDeliverySeeder.
 */
class FinanceSeeder extends Seeder
{
    /**
     * Seed the finance tables.
     */
    public function run(): void
    {
        $operations = Account::factory()->create(['account_name' => 'Operations USD']);
        Account::factory()->create(['account_name' => 'Programmes EUR']);
        Account::factory()->closed()->create(['account_name' => 'Legacy USD']);

        DonorProposal::query()->each(function (DonorProposal $agreement) use ($operations): void {
            DonorReport::factory()->submitted()->create([
                'donor_proposal_id' => $agreement->id,
                'title' => 'Interim narrative report',
                'due_on' => now()->subMonths(2)->toDateString(),
            ]);

            DonorReport::factory()->create([
                'donor_proposal_id' => $agreement->id,
                'title' => 'Interim financial report',
                'type' => DonorReportType::Financial,
                'due_on' => now()->addMonth()->toDateString(),
            ]);

            $transfers = [
                TransfersTracking::factory()->received($operations)->create([
                    'donor_proposal_id' => $agreement->id,
                    'payment_amount' => round((float) $agreement->budget * 0.4, 2),
                    'amount_received' => round((float) $agreement->budget * 0.4, 2),
                ]),
                TransfersTracking::factory()->create([
                    'donor_proposal_id' => $agreement->id,
                    'payment_amount' => round((float) $agreement->budget * 0.6, 2),
                    'amount_received' => round((float) $agreement->budget * 0.6, 2),
                    'net_amount_received' => round((float) $agreement->budget * 0.6, 2),
                ]),
            ];

            // Every transfer pays one installment of the agreement's schedule.
            foreach ($transfers as $index => $transfer) {
                // The currency columns take their database default: read them back.
                $transfer->refresh();

                $installment = FundingAgreementInstallment::query()->create([
                    'funding_agreement_id' => $agreement->id,
                    'sequence' => $index + 1,
                    'amount' => $transfer->payment_amount,
                    'currency' => $transfer->amount_transfered_currency,
                    'scheduled_date' => ($transfer->scheduled_date ?? $transfer->transfer_date ?? now())->toDateString(),
                ]);

                $transfer->forceFill(['installment_id' => $installment->id])->save();
            }
        });

        Proposal::query()->each(function (Proposal $proposal): void {
            foreach ([ProposalStatus::ConceptNote, ProposalStatus::Submitted, ProposalStatus::Approved] as $status) {
                ProposalStatusNote::factory()->create([
                    'proposal_id' => $proposal->id,
                    'status' => $status,
                    'context' => 'Moved to '.$status->value.'.',
                ]);
            }

            // The responsibles of its places reviewed the concept note (T07).
            $proposal->locations()->pluck('responsible_employee_id')->filter()->unique()->each(fn (int|string $ownerId) => ProposalReviewer::factory()->seen()->create([
                'proposal_id' => $proposal->id,
                'stage' => ReviewStage::ConceptNote,
                'employee_id' => (int) $ownerId,
                'note' => 'Read and agreed with the problem statement.',
            ]));
        });
    }
}
