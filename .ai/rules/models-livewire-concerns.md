---
paths:
  - '{app/Support/AgreementMoney.php,app/Models/DonorProposal.php,app/Livewire/Concerns/**}'
---

# Models Livewire Concerns

## "Scheduled" and "not scheduled" come from installments everywhere
Since 2026-11-30, scheduled = the sum of an agreement's installments in its own currency, never the sum of its transfers. SQL: AgreementMoney::scheduledSql()/unscheduledSql() (year-aware); PHP: DonorProposal::scheduledInInstallments()/unscheduledInInstallments() — eager-load installments:id,funding_agreement_id,sequence,amount,currency wherever agreements are listed. A late installment also puts an agreement under "Needs attention" (ReadsAgreementRegister::whereNeedsAttention and AgreementHealth read late_installments_count), and unpaid installments appear on the Desk agenda. This supersedes the 2026-09-22 "not yet scheduled = budget − Σ payment_amount" rule.
