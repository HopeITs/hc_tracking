<?php

use App\Models\Account;
use App\Models\Activity;
use App\Models\ActivityPlanBatch;
use App\Models\ActivityPlanFollowUp;
use App\Models\ActivityPlanItem;
use App\Models\ActivityPlanItemCity;
use App\Models\ActivityPlanMilestone;
use App\Models\AiRequest;
use App\Models\Assumption;
use App\Models\DonorProposal;
use App\Models\FundingAgreementInstallment;
use App\Models\HrCenter;
use App\Models\HrCity;
use App\Models\HrContract;
use App\Models\HrDepartment;
use App\Models\HrEmployee;
use App\Models\HrJobLevel;
use App\Models\HrPosition;
use App\Models\HrProgram;
use App\Models\HrUser;
use App\Models\Indicator;
use App\Models\IndicatorProgress;
use App\Models\KnownDevice;
use App\Models\LocationActivityStatus;
use App\Models\Media;
use App\Models\MonthlyReportActivityEntry;
use App\Models\MonthlyReportAnswer;
use App\Models\MonthlyReportBeneficiary;
use App\Models\MonthlyReportFieldValue;
use App\Models\MonthlyReportFile;
use App\Models\MonthlyReportLine;
use App\Models\MonthlyReportLineBreakdown;
use App\Models\MonthlyReportLineShare;
use App\Models\MonthlyReportNote;
use App\Models\MonthlyReportReopenRequest;
use App\Models\MonthlyReportRisk;
use App\Models\NotificationMute;
use App\Models\Permission;
use App\Models\PlanIndicator;
use App\Models\PlanUpdateFile;
use App\Models\PlanUpdateNumber;
use App\Models\PlanUpdateQuestion;
use App\Models\PlanUpdateWeek;
use App\Models\ProgramTemplateField;
use App\Models\ProposalAttentionDismissal;
use App\Models\ProposalChangeRequest;
use App\Models\ProposalChangeRequestReview;
use App\Models\ProposalLocationCenter;
use App\Models\ProposalReviewer;
use App\Models\ProposalStatusNote;
use App\Models\ReportFile;
use App\Models\ReportTemplateChangeRequest;
use App\Models\ReportTemplateComment;
use App\Models\ReportTemplateField;
use App\Models\ReportTemplateFiller;
use App\Models\ReportTemplateLine;
use App\Models\ReportTemplateQuestion;
use App\Models\ReportTemplateWatcher;
use App\Models\Result;
use App\Models\Role;
use App\Models\ScheduleBaseline;
use App\Models\ScheduleBaselineItem;
use App\Models\ScheduleDependency;
use App\Models\StrategicPlanTarget;
use App\Models\StrategicPlanYear;
use App\Models\TaskAssignee;
use App\Models\TaskAttachment;
use App\Models\TransfersTracking;
use App\Models\TrustedDevice;
use App\Models\UserNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;

/*
| Every kind of record the application stores has a decided access rule:
| either a policy class, or an entry below naming the permission module
| that guards it (module => null for records only ever touched by their
| own user or never written here), with the reason. A new model added
| without either fails this test, so nobody forgets to decide.
*/

/**
 * Models without a policy: model class => [permission module or null, why].
 *
 * @return array<class-string<Model>, array{0: string|null, 1: string}>
 */
function modelsGuardedWithoutPolicy(): array
{
    return [
        ActivityPlanBatch::class => ['annual-plans', 'Part of its annual plan (ActivityPlanPolicy::update); written only by SaveActivityPlanItem and CopyActivityPlanItemSettings.'],
        ActivityPlanMilestone::class => ['annual-plans', 'A checkpoint of a live annual plan: read under ManagePlanMilestones::mayView, written only by ManagePlanMilestones under mayManage.'],
        ActivityPlanFollowUp::class => ['annual-plans', 'Part of its annual plan (ActivityPlanPolicy::review); written only by ManageActivityPlanFollowUps.'],
        ActivityPlanItem::class => ['annual-plans', 'Part of its annual plan (ActivityPlanPolicy::update); written only by the App\Actions\AnnualPlans actions.'],
        ActivityPlanItemCity::class => ['annual-plans', 'Part of its annual plan item (ActivityPlanPolicy::update); written only by SaveActivityPlanItem.'],
        AiRequest::class => ['ai', 'The AI usage ledger: written only by App\Support\Ai\AiGateway, read only under ai.view-usage.'],
        Account::class => ['accounts', 'accounts.* permissions on the admin accounts page and the transfer forms.'],
        Activity::class => ['activity-log', 'The global log needs activity-log.view; a record\'s own Activity tab follows that record\'s page.'],
        Assumption::class => ['results', 'Part of its proposal\'s logical framework: written only by SaveAssumption under results.create or results.update and the framework lock; read through the proposal page.'],
        DonorProposal::class => ['funding-agreements', 'funding-agreements.* permissions (ManagesAgreementForm).'],
        FundingAgreementInstallment::class => ['funding-agreements', 'The payment schedule of an agreement: written only by SaveAgreementInstallments under funding-agreements.update (T09).'],
        HrCenter::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrCity::class => ['cities', 'cities.* permissions on the admin cities page.'],
        HrContract::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrDepartment::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrEmployee::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrJobLevel::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrPosition::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrProgram::class => [null, 'Read-only mirror of the HR database; never written here.'],
        HrUser::class => [null, 'Read-only mirror of the HR database; never written here.'],
        Indicator::class => ['indicators', 'indicators.* permissions on the indicators page.'],
        IndicatorProgress::class => ['indicators', 'Readings are recorded under indicators.* permissions.'],
        KnownDevice::class => [null, 'The signed-in user\'s own sign-in devices only.'],
        Media::class => [null, 'Files follow their owner\'s policy (proposal, center) and the download controllers check it.'],
        MonthlyReportActivityEntry::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update); written only by SaveMonthlyReportActivities.'],
        MonthlyReportRisk::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update); written only by SaveMonthlyReportRisks.'],
        MonthlyReportAnswer::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update); written only by SaveMonthlyReportAnswers.'],
        MonthlyReportFile::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update, fillMealLines); loaded through the report and downloaded through T17B\'s protected route.'],
        MonthlyReportLine::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update, fillMealLines); loaded through the report.'],
        MonthlyReportNote::class => ['reports', 'A program manager note on an approved monthly report: written only by AddMonthlyReportNote under MonthlyReportPolicy::addNote; read through the report.'],
        MonthlyReportLineBreakdown::class => ['reports', 'Part of its monthly report line (MonthlyReportPolicy::update, fillMealLines); loaded through the line.'],
        MonthlyReportLineShare::class => ['reports', 'Part of its monthly report line (MonthlyReportPolicy::update, fillMealLines); loaded through the line.'],
        MonthlyReportReopenRequest::class => ['reports', 'Raised and decided under MonthlyReportPolicy::requestReopen and decideReopen; never deleted.'],
        NotificationMute::class => [null, 'The signed-in user\'s own notification preferences only.'],
        Permission::class => ['access-management', 'access-management.* permissions and UserPolicy::grantPermission.'],
        PlanUpdateFile::class => ['annual-plans', 'Part of its monthly update (PlanUpdatePolicy); written only by ManagePlanUpdateFiles, opened through plan-updates.files.download.'],
        PlanUpdateNumber::class => ['annual-plans', 'Part of its monthly update (PlanUpdatePolicy::canFill); written only by SavePlanUpdate.'],
        PlanUpdateQuestion::class => ['annual-plans', 'Part of its monthly update (PlanUpdatePolicy); written only by ReviewPlanUpdate::ask and answer.'],
        PlanUpdateWeek::class => ['annual-plans', 'Part of its monthly update (PlanUpdatePolicy::canFill); written only by SavePlanUpdate.'],
        PlanIndicator::class => ['targets', 'targets.* permissions on the targets page.'],
        LocationActivityStatus::class => ['reports', 'Written only when a monthly report is validated or reopened (MonthlyReportPolicy::validate, decideReopen).'],
        ProposalAttentionDismissal::class => [null, 'The signed-in user\'s own hidden "Needs attention" items, written and read under ProposalPolicy::view (ReadsProposalAttention).'],
        ProposalStatusNote::class => ['proposals', 'Written only through a proposal status change (ProposalPolicy::update).'],
        ProposalChangeRequest::class => ['proposals', 'Written only by the change-request actions under ProposalPolicy::requestChange, decideChange and withdrawChange (Y-09, D-89a).'],
        ProposalChangeRequestReview::class => ['proposals', 'Part of its change request; written only by RequestProposalChange and ReviewProposalChange under ProposalPolicy::reviewChange (Y-09).'],
        ProposalReviewer::class => ['proposals', 'Written only by the review actions under ProposalPolicy::transition, manageReviewers and markReviewed (T07).'],
        ReportFile::class => ['reports', 'Follows its report (ReportPolicy); the download controllers check it.'],
        MonthlyReportBeneficiary::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update, locked through MonthlyReportGuard); written only by SaveMonthlyReportBeneficiaries.'],
        MonthlyReportFieldValue::class => ['reports', 'Part of its monthly report (MonthlyReportPolicy::update, locked through MonthlyReportGuard); written only by SaveMonthlyReportFieldValues.'],
        ProgramTemplateField::class => ['report-templates', 'Part of a program template: written only by the App\Actions\ProgramTemplates actions (SaveProgramTemplateField, ApplyProgramTemplate, DuplicateProgramTemplate) under ProgramTemplatePolicy::manage.'],
        ReportTemplateChangeRequest::class => ['report-templates', 'Part of a report template: raised by RequestReportTemplateChange under ReportTemplatePolicy::requestChange and decided by DecideReportTemplateChange under ReportTemplatePolicy::manage.'],
        ReportTemplateComment::class => ['report-templates', 'Part of a report template: written only by CommentOnReportTemplate under ReportTemplatePolicy::comment.'],
        ReportTemplateField::class => ['report-templates', 'Part of a report template: written only by the report template actions (SaveReportTemplateField, MoveReportTemplateField, RemoveReportTemplateField) under ReportTemplatePolicy::manage.'],
        ReportTemplateFiller::class => ['report-templates', 'Part of a report template: written only by SaveReportTemplateFillers under ReportTemplatePolicy::manage.'],
        ReportTemplateWatcher::class => ['report-templates', 'Part of a report template: written only by SaveReportTemplateWatchers under ReportTemplatePolicy::manage.'],
        ReportTemplateLine::class => ['report-templates', 'Part of a report template: written only by the report template actions under ReportTemplatePolicy::manage (T33).'],
        ReportTemplateQuestion::class => ['report-templates', 'Part of a report template: written only by the report template actions under ReportTemplatePolicy::manage (T33).'],
        Result::class => ['results', 'results.* permissions on the results page.'],
        Role::class => ['access-management', 'UserPolicy::manageRole, editRolePermissions and assignRole.'],
        ScheduleBaseline::class => ['proposals', 'Part of a center\'s schedule (ProposalLocationPolicy::update: proposals.manage-centers, or answering for the center).'],
        ScheduleBaselineItem::class => ['proposals', 'Part of a center\'s schedule (ProposalLocationPolicy::update: proposals.manage-centers, or answering for the center).'],
        ScheduleDependency::class => ['proposals', 'Part of a center\'s schedule (ProposalLocationPolicy::update: proposals.manage-centers, or answering for the center).'],
        StrategicPlanTarget::class => ['strategies', 'Part of its strategic plan year: written only by SaveStrategicPlan under StrategicPlanPolicy::write.'],
        StrategicPlanYear::class => ['strategies', 'Part of its strategic plan: written only by SaveStrategicPlan under StrategicPlanPolicy::write.'],
        ProposalLocationCenter::class => ['proposals', 'A center of a proposal location row: written only through SaveProposal and the link wrappers under ProposalLocationPolicy (W-34a).'],
        TaskAssignee::class => ['tasks', 'Follows its task (TaskPolicy).'],
        TaskAttachment::class => ['tasks', 'Follows its task (TaskPolicy); the download controllers check it.'],
        TransfersTracking::class => ['transfers', 'transfers.* permissions (ManagesTransferForm).'],
        TrustedDevice::class => [null, 'The signed-in user\'s own trusted browsers only.'],
        UserNotification::class => [null, 'Always read through forUser(): a user only ever reaches their own inbox.'],
    ];
}

/**
 * Every concrete Eloquent model in app/Models.
 *
 * @return list<class-string<Model>>
 */
function everyApplicationModel(): array
{
    return collect(File::files(app_path('Models')))
        ->map(fn (SplFileInfo $file): string => 'App\\Models\\'.$file->getBasename('.php'))
        ->filter(fn (string $class): bool => class_exists($class)
            && is_subclass_of($class, Model::class)
            && ! (new ReflectionClass($class))->isAbstract())
        ->values()
        ->all();
}

test('every model has a policy or a recorded access rule', function () {
    $undecided = collect(everyApplicationModel())
        ->filter(fn (string $class): bool => Gate::getPolicyFor($class) === null && ! array_key_exists($class, modelsGuardedWithoutPolicy()))
        ->values()
        ->all();

    expect($undecided)->toBe([], "These models have no policy and no entry in modelsGuardedWithoutPolicy():\n".implode("\n", $undecided));
});

test('a model given a policy is taken off the list', function () {
    $both = collect(array_keys(modelsGuardedWithoutPolicy()))
        ->filter(fn (string $class): bool => class_exists($class) && Gate::getPolicyFor($class) !== null)
        ->values()
        ->all();

    expect($both)->toBe([]);
});

test('every listed model exists and every named module is in the permission catalog', function () {
    foreach (modelsGuardedWithoutPolicy() as $class => [$module]) {
        expect(class_exists($class))->toBeTrue("{$class} no longer exists");

        if ($module !== null) {
            expect(config('access-control.groups'))->toHaveKey($module);
        }
    }
});
