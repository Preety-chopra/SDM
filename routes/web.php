<?php

use App\Enums\UserPermission;
use App\Http\Controllers\AftCashCheckReportController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\CmcSdmSummaryController;
use App\Http\Controllers\ContractorController;
use App\Http\Controllers\ContractStationMappingController;
use App\Http\Controllers\DashboardChartMemosController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DesignationController;
use App\Http\Controllers\EmployeeHistoryController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\LineController;
use App\Http\Controllers\LineManagerDashboardMemosController;
use App\Http\Controllers\LineSectionsController;
use App\Http\Controllers\MemoApprovalAttachmentController;
use App\Http\Controllers\MemoAttachmentController;
use App\Http\Controllers\MemoPenaltyLifecycleController;
use App\Http\Controllers\MemoPrivateDocumentController;
use App\Http\Controllers\MemoWorkflowController;
use App\Http\Controllers\MergeLinesController;
use App\Http\Controllers\OutsourcedStaffController;
use App\Http\Controllers\OutsourcedStaffImportController;
use App\Http\Controllers\PenaltyLetterRegisterController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RecallLetterController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SdmOutsourcedStaffLookupController;
use App\Http\Controllers\ServiceContractController;
use App\Http\Controllers\ServiceDeficiencyMemoController;
use App\Http\Controllers\SsoController;
use App\Http\Controllers\StationController;
use App\Http\Controllers\StationHierarchyController;
use App\Http\Controllers\TableOutputController;
use App\Http\Controllers\UserActivityController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\SsoResponseHeaders;
use Illuminate\Support\Facades\Route;

Route::middleware([
    SsoResponseHeaders::class,
    'throttle:30,1,sso:',
])->group(function () {
    Route::get('/sso/start', [SsoController::class, 'start'])
        ->name('sso.start');

    Route::get('/sso-login', [SsoController::class, 'login'])
        ->name('sso.login');
});
Route::get('/', [AuthenticatedSessionController::class, 'create'])
    ->middleware('guest');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'enabled', 'verified'])
    ->name('dashboard');

Route::get('/dashboard/line-sdms', LineManagerDashboardMemosController::class)
    ->middleware(['auth', 'enabled', 'verified'])
    ->name('dashboard.line-sdms');

Route::get('/dashboard/chart-sdms', DashboardChartMemosController::class)
    ->middleware(['auth', 'enabled', 'verified'])
    ->name('dashboard.chart-sdms');

Route::middleware(['auth', 'enabled', 'verified'])->prefix('dashboard/sdm-summary')->name('dashboard.sdm-summary.')
    ->controller(CmcSdmSummaryController::class)->group(function () {
        Route::get('/download', 'download')->name('download');
        Route::get('/print', 'print')->name('print');
    });

Route::middleware(['auth', 'enabled'])->group(function () {
    Route::post('/tables/output', TableOutputController::class)->middleware('throttle:exports')->name('tables.output');
    Route::prefix('penalty-letters')->name('penalty-letters.')->controller(PenaltyLetterRegisterController::class)
        ->group(function () {
            Route::match(['get', 'post'], '/', 'index')->name('index');
            Route::post('/download', 'download')->middleware('throttle:exports')->name('download');
            Route::post('/print', 'print')->middleware('throttle:exports')->name('print');
        });
    Route::prefix('recall-letters')->name('recall-letters.')->controller(RecallLetterController::class)
        ->middleware(['can:'.UserPermission::ViewRecallLetters->value, 'cache.headers:private;no_store'])
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{letter}', 'show')->name('show');
            Route::get('/{letter}/print', 'print')->name('print');
            Route::get('/{letter}/download/{format}', 'download')->whereIn('format', ['docx', 'xlsx'])->name('download');
            Route::middleware('can:'.UserPermission::ManageRecallLetters->value)->group(function () {
                Route::get('/contracts/{contract}/create', 'create')->name('create');
                Route::post('/contracts/{contract}', 'store')->name('store');
                Route::post('/contracts/{contract}/staff-lookup', 'lookupStaff')->middleware('throttle:recall-staff-lookups')->name('staff-lookup');
                Route::patch('/{letter}', 'update')->name('update');
            });
        });
    Route::get('/employee-history', [EmployeeHistoryController::class, 'index'])->name('employee-history.index');
    Route::get('/employee-history/employee-numbers', [EmployeeHistoryController::class, 'employeeNumbers'])->name('employee-history.employee-numbers');
    Route::get('/employee-history/assessments', [EmployeeHistoryController::class, 'assessments'])->name('employee-history.assessments');
    Route::get('/employee-history/download', [EmployeeHistoryController::class, 'download'])->name('employee-history.download');
    Route::get('/employee-history/print', [EmployeeHistoryController::class, 'print'])->name('employee-history.print');
    Route::get('/sdm-memos/{sdm_memo}/employee-history', [EmployeeHistoryController::class, 'show'])->name('sdm-memos.employee-history');
    Route::post('/lines/merge', MergeLinesController::class)->name('lines.merge');
    Route::get('/lines/{line}/sections', [LineSectionsController::class, 'edit'])->name('lines.sections.edit');
    Route::put('/lines/{line}/sections', [LineSectionsController::class, 'update'])->name('lines.sections.update');
    Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('throttle:feedback')->name('feedback.store');
    Route::get('/feedback/replies', [FeedbackController::class, 'inbox'])->name('feedback.inbox');
    Route::get('/feedback/{feedback}/replies', [FeedbackController::class, 'thread'])->name('feedback.thread');
    Route::post('/feedback/{feedback}/replies', [FeedbackController::class, 'followUp'])->name('feedback.follow-up');
    Route::get('/admin/feedback', [FeedbackController::class, 'index'])->name('feedback.index');
    Route::get('/admin/feedback/{feedback}', [FeedbackController::class, 'show'])->name('feedback.show');
    Route::post('/admin/feedback/{feedback}/replies', [FeedbackController::class, 'reply'])->name('feedback.reply');
    Route::get('/admin/user-activity', [UserActivityController::class, 'index'])->name('user-activity.index');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');

    Route::resource('roles', RoleController::class)->except('show');
    Route::resource('designations', DesignationController::class)->only(['index', 'store', 'destroy']);

    Route::get('/sdm-hierarchy', [StationHierarchyController::class, 'index'])->name('hierarchies.index');
    Route::put('/sdm-hierarchy', [StationHierarchyController::class, 'update'])->name('hierarchies.update');

    Route::get('/users/create', [UserController::class, 'createAny'])->name('users.create_any');
    Route::get('/user-management/accounts', [UserController::class, 'index'])->name('users.all');
    Route::patch('/user-management/disable/{role?}', [UserController::class, 'bulkDisable'])->name('users.bulk_disable');
    Route::get('/users/{role}/create', [UserController::class, 'create'])->name('users.create');
    Route::get('/users/{role}', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::patch('/users/{user}/status', [UserController::class, 'status'])->name('users.status');

    Route::get('/aft-cash-check-reports/operator-suggestions', [AftCashCheckReportController::class, 'operatorSuggestions'])->middleware('throttle:operator-suggestions')->name('aft-cash-check-reports.operator-suggestions');
    Route::post('/aft-cash-check-reports/{aft_cash_check_report}/submit', [AftCashCheckReportController::class, 'submit'])->name('aft-cash-check-reports.submit');
    Route::post('/aft-cash-check-reports/{aft_cash_check_report}/workflow', [AftCashCheckReportController::class, 'workflow'])->name('aft-cash-check-reports.workflow');
    Route::resource('aft-cash-check-reports', AftCashCheckReportController::class)->except('destroy');

    Route::post('/sdm-memos/staff-lookup', SdmOutsourcedStaffLookupController::class)->middleware('throttle:sdm-staff-lookups')->name('sdm-memos.staff-lookup');
    Route::post('/sdm-memos/{sdm_memo}/staff-lookup', SdmOutsourcedStaffLookupController::class)->middleware('throttle:sdm-staff-lookups')->name('sdm-memos.staff-lookup-for-edit');
    Route::post('/sdm-memos/submit', [ServiceDeficiencyMemoController::class, 'storeAndSubmit'])->name('sdm-memos.store-and-submit');
    Route::post('/sdm-memos/bulk-forward', [MemoWorkflowController::class, 'bulkForward'])->name('sdm-memos.bulk-forward');
    Route::post('/sdm-memos/bulk-line-manager-handover', [ServiceDeficiencyMemoController::class, 'bulkHandoverLineManager'])->name('sdm-memos.bulk-line-manager-handover');
    Route::post('/sdm-memos/bulk-cmc-action', [MemoWorkflowController::class, 'bulkCmcAction'])->name('sdm-memos.bulk-cmc-action');
    Route::post('/sdm-memos/bulk-verify', [MemoWorkflowController::class, 'bulkVerify'])->name('sdm-memos.bulk-verify.store');
    Route::get('/sdm-memos/drafts', [ServiceDeficiencyMemoController::class, 'drafts'])->name('sdm-memos.drafts');
    Route::resource('sdm-memos', ServiceDeficiencyMemoController::class)->except('update');
    Route::post('/sdm-memos/{sdm_memo}', [ServiceDeficiencyMemoController::class, 'update'])->name('sdm-memos.update');
    Route::patch('/sdm-memos/{sdm_memo}/remarks', [ServiceDeficiencyMemoController::class, 'updateRemarks'])->name('sdm-memos.remarks.update');
    Route::patch('/sdm-memos/{sdm_memo}/urgent', [ServiceDeficiencyMemoController::class, 'markUrgent'])->name('sdm-memos.mark-urgent');
    Route::patch('/sdm-memos/{sdm_memo}/station-manager', [ServiceDeficiencyMemoController::class, 'updateStationManager'])->name('sdm-memos.station-manager.update');
    Route::patch('/sdm-memos/{sdm_memo}/line-manager', [ServiceDeficiencyMemoController::class, 'updateLineManager'])->name('sdm-memos.line-manager.update');
    Route::post('/sdm-memos/{sdm_memo}/submit', [ServiceDeficiencyMemoController::class, 'submit'])->name('sdm-memos.submit');
    Route::post('/sdm-memos/{sdm_memo}/workflow', [MemoWorkflowController::class, 'store'])->name('sdm-memos.workflow.store');
    Route::patch('/sdm-memos/{sdm_memo}/cmc-team-lead', [MemoWorkflowController::class, 'reassignCmcTeamLead'])->name('sdm-memos.cmc-team-lead.update');
    Route::patch('/sdm-memos/{sdm_memo}/cmc-assignment', [MemoWorkflowController::class, 'reassign'])->name('sdm-memos.cmc-assignment.update');
    Route::post('/sdm-memos/{sdm_memo}/penalty-letter', [MemoPenaltyLifecycleController::class, 'letter'])->name('sdm-memos.penalty-letter.store');
    Route::post('/sdm-memos/{sdm_memo}/objection', [MemoPenaltyLifecycleController::class, 'objection'])->name('sdm-memos.objection.store');
    Route::post('/sdm-memos/{sdm_memo}/no-objection', [MemoPenaltyLifecycleController::class, 'noObjection'])->name('sdm-memos.no-objection.store');
    Route::post('/sdm-memos/{sdm_memo}/deduction', [MemoPenaltyLifecycleController::class, 'deduction'])->name('sdm-memos.deduction.store');
    Route::get('/sdm-memos/{sdm_memo}/staff-signature', [MemoPrivateDocumentController::class, 'acknowledgement'])->name('sdm-memos.staff-signature.download');
    Route::get('/sdm-memos/{sdm_memo}/penalty-letters/{letter}', [MemoPrivateDocumentController::class, 'letter'])->name('sdm-memos.penalty-letter.download');
    Route::get('/sdm-memos/{sdm_memo}/objections/{objection}', [MemoPrivateDocumentController::class, 'objection'])->name('sdm-memos.objection.download');
    Route::get('/sdm-memos/{sdm_memo}/workflow-evidence/{attachment}', [MemoApprovalAttachmentController::class, 'download'])->name('sdm-memos.workflow-evidence.download');
    Route::get('/sdm-memos/{sdm_memo}/attachments/{attachment}', [MemoAttachmentController::class, 'download'])->name('sdm-memos.attachments.download');
    Route::post('/sdm-memos/{sdm_memo}/attachments', [MemoAttachmentController::class, 'store'])->name('sdm-memos.attachments.store');
    Route::delete('/sdm-memos/{sdm_memo}/attachments/{attachment}', [MemoAttachmentController::class, 'destroy'])->name('sdm-memos.attachments.destroy');

    Route::resource('lines', LineController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::resource('stations', StationController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::resource('contractors', ContractorController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('/outsourced-staff/import-template', [OutsourcedStaffImportController::class, 'template'])->name('outsourced-staff.import-template');
    Route::post('/outsourced-staff/import', OutsourcedStaffImportController::class)->middleware('throttle:imports')->name('outsourced-staff.import');
    Route::resource('outsourced-staff', OutsourcedStaffController::class)->except(['show', 'destroy']);
    Route::post('/contracts/{contract}/publish', [ServiceContractController::class, 'publish'])->name('contracts.publish');
    Route::post('/contracts/{contract}/revise', [ServiceContractController::class, 'revise'])->name('contracts.revise');
    Route::post('/contracts/{contract}/retire', [ServiceContractController::class, 'retire'])->name('contracts.retire');
    Route::get('/contracts/{contract}/source', [ServiceContractController::class, 'source'])->name('contracts.source');
    Route::resource('contracts', ServiceContractController::class);
    Route::get('/contract-station-mapping', [ContractStationMappingController::class, 'index'])->name('contract-station-mapping.index');
    Route::get('/contract-station-mapping/export', [ContractStationMappingController::class, 'export'])->name('contract-station-mapping.export');
    Route::get('/contract-station-mapping/{station}/{contract}', [ContractStationMappingController::class, 'edit'])->name('contract-station-mapping.edit');
    Route::patch('/contract-station-mapping/{station}/{contract}', [ContractStationMappingController::class, 'update'])->name('contract-station-mapping.update');
});

require __DIR__.'/auth.php';
