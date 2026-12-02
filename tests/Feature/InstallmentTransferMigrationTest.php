<?php

use App\Enums\ArStatus;
use App\Enums\Currency;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\TransfersTracking;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T27 found that this migration's down() failed on MariaDB (error 1553): it
 * dropped the unique index the installment foreign key still used.
 */
beforeEach(function () {
    $this->installmentMigration = require glob(database_path('migrations/*_add_source_installment_and_arrival_to_transfers_tracking_table.php'))[0];
    $this->manyTransfersMigration = require glob(database_path('migrations/*_let_installments_take_several_transfers.php'))[0];
});

test('rolling the migration back removes the installment link, and running it again restores it', function () {
    // MariaDB commits on ALTER TABLE, so close the RefreshDatabase transaction first.
    DB::rollBack();

    try {
        $this->manyTransfersMigration->down();
        $this->installmentMigration->down();

        expect(Schema::hasColumns('transfers_tracking', ['source', 'installment_id', 'arrival_date']))->toBeFalse()
            ->and(Schema::hasIndex('transfers_tracking', 'transfers_tracking_installment_id_unique'))->toBeFalse();

        $this->installmentMigration->up();

        $foreignKeys = collect(Schema::getForeignKeys('transfers_tracking'))->pluck('name');

        expect(Schema::hasColumns('transfers_tracking', ['source', 'installment_id', 'arrival_date']))->toBeTrue()
            ->and(Schema::hasIndex('transfers_tracking', 'transfers_tracking_installment_id_unique', 'unique'))->toBeTrue()
            ->and($foreignKeys)->toContain('transfers_tracking_installment_id_foreign');
    } finally {
        if (! Schema::hasColumn('transfers_tracking', 'installment_id')) {
            $this->installmentMigration->up();
        }

        $this->manyTransfersMigration->up();
        DB::beginTransaction();
    }
});

test('the cleanup removes untouched placeholders and preserves changes Finance recorded', function () {
    $agreement = DonorProposal::factory()->create();
    $installment = FundingAgreementInstallment::factory()->create([
        'funding_agreement_id' => $agreement->id,
        'amount' => '1000.00',
        'currency' => Currency::Usd,
        'scheduled_date' => '2026-02-15',
    ]);
    $generatedTransfer = fn (array $changes = []): TransfersTracking => TransfersTracking::factory()->create([
        'donor_proposal_id' => $agreement->id,
        'installment_id' => $installment->id,
        'source' => 'auto',
        'payment_amount' => '1000.00',
        'scheduled_date' => '2026-02-15',
        'amount_received' => null,
        'net_amount_received' => null,
        ...$changes,
    ]);

    $placeholder = $generatedTransfer();
    $failed = $generatedTransfer(['ar_status' => ArStatus::Failed]);
    $withFees = $generatedTransfer(['fees' => '50.00']);
    $editedAmount = $generatedTransfer(['payment_amount' => '900.00']);

    $this->manyTransfersMigration->up();

    $this->assertModelMissing($placeholder);
    $this->assertModelExists($failed);
    $this->assertModelExists($withFees);
    $this->assertModelExists($editedAmount);
});

test('the backfill links an exact amount and currency on the uniquely closest installment', function () {
    $agreement = DonorProposal::factory()->create();
    [$first, $second] = FundingAgreementInstallment::factory()->count(2)->sequence(
        ['sequence' => 1, 'scheduled_date' => '2026-02-10'],
        ['sequence' => 2, 'scheduled_date' => '2026-02-14'],
    )->create([
        'funding_agreement_id' => $agreement->id,
        'amount' => '1000.00',
        'currency' => Currency::Usd,
    ])->all();
    $legacyTransfers = TransfersTracking::factory()->count(3)->sequence(
        ['scheduled_date' => '2026-02-12', 'payment_amount' => '1000.00'],
        ['scheduled_date' => '2026-02-13', 'payment_amount' => '1000.00'],
        ['scheduled_date' => '2026-02-09', 'payment_amount' => '700.00'],
    )->create([
        'donor_proposal_id' => $agreement->id,
    ]);

    $this->manyTransfersMigration->up();

    expect($legacyTransfers[0]->fresh()->installment_id)->toBeNull()
        ->and($legacyTransfers[1]->fresh()->installment_id)->toBe($second->id)
        ->and($legacyTransfers[2]->fresh()->installment_id)->toBeNull()
        ->and($first->transfers()->exists())->toBeFalse();
});
