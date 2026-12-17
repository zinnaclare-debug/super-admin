<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\TenantContextController;
use App\Http\Controllers\Api\MobileSchoolController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\Payments\PaystackWebhookController;
use App\Http\Controllers\Api\PublicSchoolWebsiteController;
use App\Http\Controllers\Api\PublicPlatformContentController;

use App\Http\Controllers\Api\SuperAdmin\SchoolController;
use App\Http\Controllers\Api\SuperAdmin\SchoolFeatureController;
use App\Http\Controllers\Api\SuperAdmin\DashboardController;
use App\Http\Controllers\Api\SuperAdmin\UserController;
use App\Http\Controllers\Api\SuperAdmin\LoginDetailsController as SuperAdminLoginDetailsController;
use App\Http\Controllers\Api\SuperAdmin\PaymentsController as SuperAdminPaymentsController;
use App\Http\Controllers\Api\SuperAdmin\SchoolSubscriptionController as SuperAdminSchoolSubscriptionController;
use App\Http\Controllers\Api\SuperAdmin\SchoolWebsiteController as SuperAdminSchoolWebsiteController;
use App\Http\Controllers\Api\SuperAdmin\PlatformContentController as SuperAdminPlatformContentController;

use App\Http\Controllers\Api\SchoolAdmin\RegistrationController;
use App\Http\Controllers\Api\SchoolAdmin\UserManagementController;
use App\Http\Controllers\Api\SchoolAdmin\LoginDetailsController;
use App\Http\Controllers\Api\SchoolAdmin\AcademicSessionController;
use App\Http\Controllers\Api\SchoolAdmin\AcademicStructureController;
use App\Http\Controllers\Api\SchoolAdmin\DashboardController as SchoolAdminDashboardController;
use App\Http\Controllers\Api\SchoolAdmin\SchoolSubscriptionController as SchoolAdminSubscriptionController;
use App\Http\Controllers\Api\SchoolAdmin\SchoolWebsiteController as SchoolAdminWebsiteController;
use App\Http\Controllers\Api\SchoolAdmin\GeneratedDocumentController as SchoolAdminGeneratedDocumentController;
use App\Http\Controllers\Api\School\FeatureAccessController;
use App\Http\Controllers\Api\SchoolAdmin\ClassManagementController;
use App\Http\Controllers\Api\SchoolAdmin\EnrollmentController;
use App\Http\Controllers\Api\SchoolAdmin\AcademicsController;
use App\Http\Controllers\Api\SchoolAdmin\PaymentsController as SchoolAdminPaymentsController;
use App\Http\Controllers\Api\SchoolAdmin\PromotionController;
use App\Http\Controllers\Api\SchoolAdmin\ReportsController;
use App\Http\Controllers\Api\SchoolAdmin\TranscriptController;
use App\Http\Controllers\Api\SchoolAdmin\AnnouncementController as SchoolAdminAnnouncementController;
use App\Http\Controllers\Api\SchoolAdmin\TeachingController as SchoolAdminTeachingController;
use App\Http\Controllers\Api\SchoolAdmin\AttendantController as SchoolAdminAttendantController;
use App\Http\Controllers\Api\SchoolAdmin\ClassProgressController as SchoolAdminClassProgressController;

use App\Http\Controllers\Api\Staff\TeacherResultsController;
use App\Http\Controllers\Api\Staff\StaffProfileController;

use App\Http\Controllers\Api\Staff\TeacherTopicsController;
use App\Http\Controllers\Api\Staff\ELibraryController as StaffELibraryController;
use App\Http\Controllers\Api\Staff\AnnouncementController as StaffAnnouncementController;
use App\Http\Controllers\Api\Staff\TeachingController as StaffTeachingController;
use App\Http\Controllers\Api\Staff\TeachingAiPlannerController;
use App\Http\Controllers\Api\Staff\AttendantController as StaffAttendantController;
use App\Http\Controllers\Api\Student\ELibraryController as StudentELibraryController;
use App\Http\Controllers\Api\Staff\VirtualClassesController as StaffVirtualClassesController;
use App\Http\Controllers\Api\Staff\QuestionBankController as StaffQuestionBankController;
use App\Http\Controllers\Api\Staff\CbtController as StaffCbtController;
use App\Http\Controllers\Api\Staff\AttendanceController as StaffAttendanceController;
use App\Http\Controllers\Api\Staff\BehaviourRatingController as StaffBehaviourRatingController;

use App\Http\Controllers\Api\Staff\ClassProgressController as StaffClassProgressController;
use App\Http\Controllers\Api\Staff\ClassActivitiesController as StaffClassActivitiesController;
use App\Http\Controllers\Api\Student\ClassActivitiesController as StudentClassActivitiesController;
use App\Http\Controllers\Api\Student\ResultsController as StudentResultsController;
use App\Http\Controllers\Api\Student\TopicsController as StudentTopicsController;
use App\Http\Controllers\Api\Student\VirtualClassesController as StudentVirtualClassesController;
use App\Http\Controllers\Api\Student\CbtController as StudentCbtController;
use App\Http\Controllers\Api\Student\SchoolFeesController as StudentSchoolFeesController;
use App\Http\Controllers\Api\Student\AnnouncementController as StudentAnnouncementController;



/*
|--------------------------------------------------------------------------
| AUTH
|--------------------------------------------------------------------------
*/
Route::post('/login', [LoginController::class, 'login']);
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth:sanctum');
Route::get('/tenant/context', [TenantContextController::class, 'show']);
Route::post('/mobile/schools/resolve', [MobileSchoolController::class, 'resolve']);
Route::get('/public/school-site', [PublicSchoolWebsiteController::class, 'show']);
Route::get('/public/platform-content', [PublicPlatformContentController::class, 'show']);
Route::get('/public/school-contents', [PublicSchoolWebsiteController::class, 'contents']);
Route::post('/public/apply-now', [PublicSchoolWebsiteController::class, 'applyNow']);
Route::post('/public/entrance-exam/lookup', [PublicSchoolWebsiteController::class, 'lookupEntranceExam']);
Route::post('/public/entrance-exam/submit', [PublicSchoolWebsiteController::class, 'submitEntranceExam']);
Route::post('/public/entrance-exam/verify-payment', [PublicSchoolWebsiteController::class, 'verifyEntranceExamPayment']);
Route::get('/public/entrance-exam/receipt', [PublicSchoolWebsiteController::class, 'entranceExamReceipt']);
Route::post('/public/verify-score', [PublicSchoolWebsiteController::class, 'verifyScore']);

Route::post('/payments/paystack/webhook', [PaystackWebhookController::class, 'handle']);

/*
|--------------------------------------------------------------------------
| SIGNED-IN NOTIFICATION ROUTES
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read', [NotificationController::class, 'markRead']);
    Route::get('/notifications/vapid-public-key', [NotificationController::class, 'publicKey']);
    Route::post('/notifications/subscriptions', [NotificationController::class, 'subscribe']);
    Route::delete('/notifications/subscriptions', [NotificationController::class, 'unsubscribe']);
});

/*
|--------------------------------------------------------------------------
| SUPER ADMIN ROUTES
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'role:super_admin'])->group(function () {

    Route::get('/super-admin/dashboard', [DashboardController::class, 'index']);
    Route::get('/super-admin/stats', [DashboardController::class, 'stats']);
    Route::get('/super-admin/platform-content', [SuperAdminPlatformContentController::class, 'show']);
    Route::put('/super-admin/platform-content', [SuperAdminPlatformContentController::class, 'update']);

    Route::get('/super-admin/users', [UserController::class, 'index']);
    Route::post('/super-admin/users', [UserController::class, 'store']);
    Route::post('/super-admin/users/{user}/reset-password', [UserController::class, 'resetSchoolAdminPassword']);
    Route::get('/super-admin/users/login-details', [SuperAdminLoginDetailsController::class, 'index']);
    Route::get('/super-admin/users/login-details/download', [SuperAdminLoginDetailsController::class, 'download']);
    Route::get('/super-admin/schools/{school}/students-by-level', [UserController::class, 'studentsByLevel']);
    Route::get('/super-admin/schools/{school}/reactivation-requests', [UserController::class, 'reactivationRequests']);
    Route::post('/super-admin/students/{student}/approve-reactivation', [UserController::class, 'approveReactivation']);

    Route::get('/super-admin/schools', [SchoolController::class, 'index']);
    Route::post('/super-admin/schools', [SchoolController::class, 'store']);
    Route::put('/super-admin/schools/{school}', [SchoolController::class, 'update']);
    Route::delete('/super-admin/schools/{school}', [SchoolController::class, 'destroy']);
    Route::patch('/super-admin/schools/{school}/toggle', [SchoolController::class, 'toggle']);
    Route::patch('/super-admin/schools/{school}/toggle-results', [SchoolController::class, 'toggleResultsPublish']);
    Route::get('/super-admin/schools/{school}/academic-sessions', [SchoolController::class, 'academicSessions']);
    Route::delete('/super-admin/schools/{school}/academic-sessions/{session}', [SchoolController::class, 'destroyAcademicSession']);
    Route::get('/super-admin/schools/{school}/information', [SchoolController::class, 'information']);
    Route::post('/super-admin/schools/{school}/information/branding', [SchoolController::class, 'upsertInformationBranding']);
    Route::put('/super-admin/schools/{school}/information/exam-record', [SchoolController::class, 'updateInformationExamRecord']);
    Route::put('/super-admin/schools/{school}/information/grading-schema', [SchoolController::class, 'updateInformationGradingSchema']);
    Route::put('/super-admin/schools/{school}/information/result-template', [SchoolController::class, 'updateInformationResultTemplate']);
    Route::put('/super-admin/schools/{school}/information/behaviour-rating-format', [SchoolController::class, 'updateBehaviourRatingFormat']);
    Route::put('/super-admin/schools/{school}/information/class-templates', [SchoolController::class, 'updateInformationClassTemplates']);
    Route::get('/super-admin/schools/{school}/information/history-import/template', [SchoolController::class, 'downloadHistoryImportTemplate']);
    Route::post('/super-admin/schools/{school}/information/history-import', [SchoolController::class, 'importHistory']);
    Route::put('/super-admin/schools/{school}/information/school-admin-login-limit', [SchoolController::class, 'updateSchoolAdminLoginLimit']);
    Route::delete('/super-admin/schools/{school}/information/school-admin-devices/{tokenId}', [SchoolController::class, 'destroySchoolAdminActiveDevice']);
    Route::get('/super-admin/schools/{school}/information/website', [SuperAdminSchoolWebsiteController::class, 'show']);
    Route::put('/super-admin/schools/{school}/information/website', [SuperAdminSchoolWebsiteController::class, 'upsert']);
    Route::get('/super-admin/schools/{school}/information/website/applications', [SuperAdminSchoolWebsiteController::class, 'applications']);
    Route::get('/super-admin/schools/{school}/information/billing', [SuperAdminSchoolSubscriptionController::class, 'show']);
    Route::put('/super-admin/schools/{school}/information/billing', [SuperAdminSchoolSubscriptionController::class, 'upsertSettings']);
    Route::get('/super-admin/schools/{school}/information/billing/invoice', [SuperAdminSchoolSubscriptionController::class, 'invoice']);
    Route::post('/super-admin/schools/{school}/subscription/receipts', [SuperAdminSchoolSubscriptionController::class, 'createReceiptForCycle']);
    Route::post('/super-admin/schools/{school}/subscription/invoices/{invoice}/receipts', [SuperAdminSchoolSubscriptionController::class, 'createReceipt']);
    Route::get('/super-admin/schools/{school}/subscription/invoices/{invoice}/receipts/{receipt}', [SuperAdminSchoolSubscriptionController::class, 'downloadReceipt']);
    Route::post('/super-admin/schools/{school}/subscription/invoices/{invoice}/status', [SuperAdminSchoolSubscriptionController::class, 'updateInvoiceStatus']);
    Route::delete('/super-admin/schools/{school}/subscription/invoices/{invoice}', [SuperAdminSchoolSubscriptionController::class, 'destroyInvoice']);

    Route::post('/super-admin/schools/create-with-admin', [SchoolController::class, 'createWithAdmin']);
    Route::post('/super-admin/schools/{school}/assign-admin', [SchoolController::class, 'assignAdmin']);

    Route::get('/super-admin/schools/{school}/features', [SchoolFeatureController::class, 'index']);
    Route::post('/super-admin/schools/{school}/features/toggle', [SchoolFeatureController::class, 'toggle']);

    Route::get('/super-admin/payments/schools', [SuperAdminPaymentsController::class, 'schools']);
    Route::get('/super-admin/payments', [SuperAdminPaymentsController::class, 'index']);
});

/*
|--------------------------------------------------------------------------
| SCHOOL ADMIN ROUTES
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'role:school_admin'])->group(function () {
    Route::get('/school-admin/stats', [SchoolAdminDashboardController::class, 'stats']);
    Route::put('/school-admin/general-behaviour', [SchoolAdminDashboardController::class, 'updateBehaviourSchema']);
    Route::put('/school-admin/grading-schema', [SchoolAdminDashboardController::class, 'updateGradingSchema']);
    Route::put('/school-admin/comment-only-learning-areas', [SchoolAdminDashboardController::class, 'updateCommentOnlyLearningAreas']);
    Route::get('/school-admin/generated-documents/{generatedDocument}', [SchoolAdminGeneratedDocumentController::class, 'show']);
    Route::get('/school-admin/generated-documents/{generatedDocument}/file', [SchoolAdminGeneratedDocumentController::class, 'download']);
    Route::post('/school-admin/logo', [SchoolAdminDashboardController::class, 'uploadLogo']);
    Route::post('/school-admin/branding', [SchoolAdminDashboardController::class, 'upsertBranding']);
    Route::put('/school-admin/results-publication', [SchoolAdminDashboardController::class, 'updateResultsPublication']);
    Route::get('/school-admin/exam-record', [SchoolAdminDashboardController::class, 'examRecord']);
    Route::put('/school-admin/exam-record', [SchoolAdminDashboardController::class, 'upsertExamRecord']);
    Route::get('/school-admin/department-templates', [SchoolAdminDashboardController::class, 'departmentTemplates']);
    Route::post('/school-admin/department-templates', [SchoolAdminDashboardController::class, 'storeDepartmentTemplate']);
    Route::patch('/school-admin/department-templates', [SchoolAdminDashboardController::class, 'updateDepartmentTemplate']);
    Route::delete('/school-admin/department-templates', [SchoolAdminDashboardController::class, 'deleteDepartmentTemplate']);
    Route::get('/school-admin/class-templates', [SchoolAdminDashboardController::class, 'classTemplates']);
    Route::put('/school-admin/class-templates', [SchoolAdminDashboardController::class, 'upsertClassTemplates']);

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ School features (school admin only)
    Route::get('/schools/features', [SchoolFeatureController::class, 'index']);

    Route::get('/school-admin/payments/config', [SchoolAdminPaymentsController::class, 'config'])
        ->middleware('feature:school fees');
    Route::put('/school-admin/payments/config', [SchoolAdminPaymentsController::class, 'upsertConfig'])
        ->middleware('feature:school fees');
    Route::get('/school-admin/payments', [SchoolAdminPaymentsController::class, 'index'])
        ->middleware('feature:school fees');
    Route::get('/school-admin/payments/download/pdf', [SchoolAdminPaymentsController::class, 'downloadPdf'])
        ->middleware('feature:school fees');
    Route::get('/school-admin/website', [SchoolAdminWebsiteController::class, 'showWebsite'])
        ->middleware('feature:website');
    Route::put('/school-admin/website', [SchoolAdminWebsiteController::class, 'updateWebsite'])
        ->middleware('feature:website');
    Route::get('/school-admin/website/contents', [SchoolAdminWebsiteController::class, 'contents'])
        ->middleware('feature:website');
    Route::post('/school-admin/website/contents', [SchoolAdminWebsiteController::class, 'storeContent'])
        ->middleware('feature:website');
    Route::patch('/school-admin/website/contents/{content}', [SchoolAdminWebsiteController::class, 'updateContent'])
        ->middleware('feature:website');
    Route::delete('/school-admin/website/contents/{content}', [SchoolAdminWebsiteController::class, 'destroyContent'])
        ->middleware('feature:website');
    Route::get('/school-admin/entrance-exam', [SchoolAdminWebsiteController::class, 'showEntranceExam'])
        ->middleware('feature:entrance_exam');
    Route::put('/school-admin/entrance-exam', [SchoolAdminWebsiteController::class, 'updateEntranceExam'])
        ->middleware('feature:entrance_exam');
      Route::patch('/school-admin/entrance-exam/applications/{application}/reset', [SchoolAdminWebsiteController::class, 'resetEntranceExamApplication'])
    ->middleware('feature:entrance_exam');
Route::patch('/school-admin/entrance-exam/applications/{application}/status', [SchoolAdminWebsiteController::class, 'updateApplicationStatus'])
    ->middleware('feature:entrance_exam');

    Route::get('/school-admin/entrance-exam/classes/{className}/questions', [SchoolAdminWebsiteController::class, 'classQuestions'])
        ->middleware('feature:entrance_exam');
        Route::get('/school-admin/entrance-exam/applications', [SchoolAdminWebsiteController::class, 'listApplications'])
    ->middleware('feature:entrance_exam');

    Route::post('/school-admin/entrance-exam/classes/{className}/questions/export', [SchoolAdminWebsiteController::class, 'exportClassQuestions'])
        ->middleware('feature:entrance_exam');
    Route::post('/school-admin/entrance-exam/classes/{className}/questions', [SchoolAdminWebsiteController::class, 'storeClassQuestion'])
        ->middleware('feature:entrance_exam');
    Route::delete('/school-admin/entrance-exam/classes/{className}/questions/{questionId}', [SchoolAdminWebsiteController::class, 'destroyClassQuestion'])
        ->middleware('feature:entrance_exam');
    Route::get('/school-admin/subscription', [SchoolAdminSubscriptionController::class, 'show']);
    Route::get('/school-admin/subscription/invoice', [SchoolAdminSubscriptionController::class, 'invoice']);
    Route::get('/school-admin/subscription/receipt', [SchoolAdminSubscriptionController::class, 'receipt']);
    Route::post('/school-admin/subscription/initialize', [SchoolAdminSubscriptionController::class, 'initializePaystack']);
    Route::post('/school-admin/subscription/bank-transfer', [SchoolAdminSubscriptionController::class, 'submitBankTransfer']);
    Route::get('/school-admin/subscription/verify', [SchoolAdminSubscriptionController::class, 'verify']);
    Route::get('/school-admin/payments/students/{user}/plan', [SchoolAdminPaymentsController::class, 'studentPlan'])
        ->middleware('feature:users');
    Route::put('/school-admin/payments/students/{user}/plan', [SchoolAdminPaymentsController::class, 'upsertStudentPlan'])
        ->middleware('feature:users');

    Route::get('/school-admin/announcements', [SchoolAdminAnnouncementController::class, 'index'])
        ->middleware('feature:announcements');
    Route::post('/school-admin/announcements', [SchoolAdminAnnouncementController::class, 'store'])
        ->middleware('feature:announcements');
    Route::patch('/school-admin/announcements/{announcement}', [SchoolAdminAnnouncementController::class, 'update'])
        ->middleware('feature:announcements');
    Route::delete('/school-admin/announcements/{announcement}', [SchoolAdminAnnouncementController::class, 'destroy'])
        ->middleware('feature:announcements');

    Route::get('/school-admin/teaching/context', [SchoolAdminTeachingController::class, 'context'])
        ->middleware('feature:teaching');
    Route::get('/school-admin/teaching/staff', [SchoolAdminTeachingController::class, 'staff'])
        ->middleware('feature:teaching');
    Route::get('/school-admin/teaching/materials', [SchoolAdminTeachingController::class, 'materials'])
        ->middleware('feature:teaching');
    Route::get('/school-admin/teaching/materials/{material}/download', [SchoolAdminTeachingController::class, 'download'])
        ->middleware('feature:teaching');

    Route::get('/school-admin/attendant/context', [SchoolAdminAttendantController::class, 'context'])
        ->middleware('feature:attendant');
    Route::put('/school-admin/attendant/settings', [SchoolAdminAttendantController::class, 'updateSettings'])
        ->middleware('feature:attendant');
    Route::get('/school-admin/attendant/holidays', [SchoolAdminAttendantController::class, 'holidays'])
        ->middleware('feature:attendant');
    Route::post('/school-admin/attendant/holidays', [SchoolAdminAttendantController::class, 'storeHoliday'])
        ->middleware('feature:attendant');
    Route::delete('/school-admin/attendant/holidays/{holiday}', [SchoolAdminAttendantController::class, 'destroyHoliday'])
        ->middleware('feature:attendant');
    Route::get('/school-admin/attendant/records', [SchoolAdminAttendantController::class, 'records'])
        ->middleware('feature:attendant');
    Route::get('/school-admin/attendant/history', [SchoolAdminAttendantController::class, 'history'])
        ->middleware('feature:attendant');
    Route::get('/school-admin/attendant/history/{term}/download/pdf', [SchoolAdminAttendantController::class, 'downloadTermPdf'])
        ->middleware('feature:attendant');
    Route::get('/school-admin/class-progress', [SchoolAdminClassProgressController::class, 'index'])
        ->middleware('feature:class progress');

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Registration
    Route::get('/school-admin/register/enrollment-options', [RegistrationController::class, 'enrollmentOptions'])
        ->middleware('feature:register');

    Route::post('/school-admin/register/preview', [RegistrationController::class, 'preview'])
        ->middleware('feature:register');

    Route::post('/school-admin/register/confirm', [RegistrationController::class, 'confirm'])
        ->middleware('feature:register');

    Route::post('/school-admin/register', [RegistrationController::class, 'register'])
        ->middleware('feature:register');
    Route::get('/school-admin/register/bulk/template', [RegistrationController::class, 'bulkTemplate'])
        ->middleware('feature:register');
    Route::post('/school-admin/register/bulk/preview', [RegistrationController::class, 'bulkPreview'])
        ->middleware('feature:register');
    Route::get('/school-admin/register/bulk/preview-page', [RegistrationController::class, 'bulkPreviewPage'])
        ->middleware('feature:register');
    Route::post('/school-admin/register/bulk/confirm', [RegistrationController::class, 'bulkConfirm'])
        ->middleware('feature:register');
    Route::get('/school-admin/register/bulk/imports/{bulkRegistrationImport}', [RegistrationController::class, 'bulkImportStatus'])
        ->middleware('feature:register');

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Users management
    Route::get('/school-admin/users', [UserManagementController::class, 'index'])
        ->middleware('feature:users');

    Route::get('/school-admin/users/login-details', [LoginDetailsController::class, 'index'])
        ->middleware('feature:users');
    Route::get('/school-admin/users/login-details/download', [LoginDetailsController::class, 'download'])
        ->middleware('feature:users');
    Route::get('/school-admin/users/login-details/download/pdf', [LoginDetailsController::class, 'downloadPdf'])
        ->middleware('feature:users');
    Route::get('/school-admin/users/download/pdf', [UserManagementController::class, 'downloadPdf'])
        ->middleware('feature:users');
    Route::get('/school-admin/users/{user}/id-card', [UserManagementController::class, 'downloadIdCard'])
        ->middleware('feature:users');

    Route::post('/school-admin/users/students/access', [UserManagementController::class, 'updateStudentAccess'])
        ->middleware('feature:users');

    Route::delete('/school-admin/users/bulk-delete', [UserManagementController::class, 'bulkDestroy'])
        ->middleware('feature:users');

    Route::get('/school-admin/users/{user}', [UserManagementController::class, 'show'])
        ->middleware('feature:users');

    Route::get('/school-admin/users/{user}/edit-data', [UserManagementController::class, 'editData'])
        ->middleware('feature:users');

    Route::post('/school-admin/users/{user}/update', [UserManagementController::class, 'update'])
        ->middleware('feature:users');

    Route::patch('/school-admin/users/{user}/toggle', [UserManagementController::class, 'toggle'])
        ->middleware('feature:users');
    Route::delete('/school-admin/users/{user}', [UserManagementController::class, 'destroy'])
        ->middleware('feature:users');
    Route::post('/school-admin/users/{user}/reset-password', [UserManagementController::class, 'resetPassword'])
        ->middleware('feature:users');

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Academic Sessions
    Route::get('/school-admin/academic-sessions', [AcademicSessionController::class, 'index'])
        ->middleware('feature:academic_session');

    Route::post('/school-admin/academic-sessions', [AcademicSessionController::class, 'store'])
        ->middleware('feature:academic_session');

    Route::put('/school-admin/academic-sessions/{session}', [AcademicSessionController::class, 'update'])
        ->middleware('feature:academic_session');
    Route::patch('/school-admin/academic-sessions/{session}/status', [AcademicSessionController::class, 'setStatus'])
        ->middleware('feature:academic_session');


    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Your controller uses setStatus() so keep this name

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Academic Structure (Details page + Departments per level)
    Route::get('/school-admin/academic-sessions/{session}/details', [AcademicStructureController::class, 'details'])
        ->middleware('feature:academic_session');

    Route::post('/school-admin/academic-sessions/{session}/level-departments', [AcademicStructureController::class, 'createLevelDepartment'])
        ->middleware('feature:academic_session');
    Route::patch('/school-admin/academic-sessions/{session}/level-departments/{department}', [AcademicStructureController::class, 'updateLevelDepartment'])
        ->middleware('feature:academic_session');
    Route::delete('/school-admin/academic-sessions/{session}/level-departments/{department}', [AcademicStructureController::class, 'deleteLevelDepartment'])
        ->middleware('feature:academic_session');

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Class Terms page
    Route::get('/school-admin/classes/{class}/terms', [AcademicStructureController::class, 'classTerms'])
        ->middleware('feature:academic_session');

    Route::put('/school-admin/terms/{term}', [AcademicStructureController::class, 'updateTerm'])
        ->middleware('feature:academic_session');

    Route::patch('/school-admin/terms/{term}/set-current', [AcademicStructureController::class, 'setCurrentTerm'])
        ->middleware('feature:academic_session');

    Route::delete('/school-admin/terms/{term}', [AcademicStructureController::class, 'deleteTerm'])
        ->middleware('feature:academic_session');

    Route::get('/school-admin/promotion/classes', [PromotionController::class, 'classes'])
        ->middleware('feature:academic_session');
    Route::get('/school-admin/promotion/graduated-students', [PromotionController::class, 'graduatedStudents'])
        ->middleware('feature:academic_session');
    Route::post('/school-admin/promotion/graduated-students/restore', [PromotionController::class, 'restoreGraduatedStudents'])
        ->middleware('feature:academic_session');
    Route::get('/school-admin/promotion/unassigned-students', [PromotionController::class, 'unassignedStudents'])
        ->middleware('feature:academic_session');
    Route::post('/school-admin/promotion/unassigned-students/restore', [PromotionController::class, 'restoreUnassignedStudents'])
        ->middleware('feature:academic_session');
    Route::get('/school-admin/promotion/class-correction-students', [PromotionController::class, 'classCorrectionStudents'])
        ->middleware('feature:academic_session');
    Route::post('/school-admin/promotion/class-correction-students/correct', [PromotionController::class, 'correctStudentClasses'])
        ->middleware('feature:academic_session');
    Route::get('/school-admin/promotion/classes/{class}/students', [PromotionController::class, 'classStudents'])
        ->middleware('feature:academic_session');
    Route::post('/school-admin/promotion/classes/{class}/students/{student}/demote', [PromotionController::class, 'demote'])
        ->middleware('feature:academic_session');

    Route::post('/school-admin/promotion/classes/{class}/restore', [PromotionController::class, 'restoreAccidentallyPromotedStudents'])
        ->middleware('feature:academic_session');

    Route::post('/school-admin/promotion/classes/{class}/students/{student}/promote', [PromotionController::class, 'promote'])
        ->middleware('feature:academic_session');

    Route::get('/school-admin/reports/teacher', [ReportsController::class, 'teacher'])
        ->middleware('feature:teacher_report');
    Route::get('/school-admin/reports/teacher/download', [ReportsController::class, 'teacherDownload'])
        ->middleware('feature:teacher_report');
    Route::post('/school-admin/reports/teacher/download-jobs', [ReportsController::class, 'requestTeacherReportDownloadJob'])
        ->middleware('feature:teacher_report');
    Route::get('/school-admin/reports/student', [ReportsController::class, 'student'])
        ->middleware('feature:student_report');
    Route::get('/school-admin/reports/student/download', [ReportsController::class, 'studentDownload'])
        ->middleware('feature:student_report');
    Route::post('/school-admin/reports/student/download-jobs', [ReportsController::class, 'requestStudentReportDownloadJob'])
        ->middleware('feature:student_report');
    Route::get('/school-admin/reports/student-result/options', [ReportsController::class, 'studentResultOptions'])
        ->middleware('feature:student_result');
    Route::get('/school-admin/reports/student-result', [ReportsController::class, 'studentResult'])
        ->middleware('feature:student_result');
    Route::get('/school-admin/reports/student-result/download', [ReportsController::class, 'studentResultDownload'])
        ->middleware('feature:student_result');
    Route::post('/school-admin/reports/student-result/download-jobs', [ReportsController::class, 'requestStudentResultDownloadJob'])
        ->middleware('feature:student_result');
    Route::get('/school-admin/reports/broadsheet/options', [ReportsController::class, 'broadsheetOptions'])
        ->middleware('feature:broadsheet');
    Route::get('/school-admin/reports/broadsheet', [ReportsController::class, 'broadsheet'])
        ->middleware('feature:broadsheet');
    Route::get('/school-admin/reports/broadsheet/download', [ReportsController::class, 'broadsheetDownload'])
        ->middleware('feature:broadsheet');
    Route::post('/school-admin/reports/broadsheet/download-jobs', [ReportsController::class, 'requestBroadsheetDownloadJob'])
        ->middleware('feature:broadsheet');
    Route::get('/school-admin/transcript/options', [TranscriptController::class, 'options'])
        ->middleware('feature:transcript');
    Route::get('/school-admin/transcript', [TranscriptController::class, 'show'])
        ->middleware('feature:transcript');
    Route::get('/school-admin/transcript/download', [TranscriptController::class, 'download'])
        ->middleware('feature:transcript');
    Route::post('/school-admin/transcript/download-jobs', [TranscriptController::class, 'requestDownloadJob'])
        ->middleware('feature:transcript');

       
    Route::get('/school-admin/classes/{class}/eligible-teachers', [ClassManagementController::class, 'eligibleTeachers']);
    Route::patch('/school-admin/classes/{class}/assign-teacher', [ClassManagementController::class, 'assignTeacher']);
    Route::patch('/school-admin/classes/{class}/unassign-teacher', [ClassManagementController::class, 'unassignTeacher']);

    Route::get('/school-admin/classes/{class}/students', [ClassManagementController::class, 'listStudents']);
    Route::post('/school-admin/classes/{class}/enroll', [ClassManagementController::class, 'enroll']);

    Route::get('/school-admin/classes/{class}/terms/{term}/courses', [ClassManagementController::class, 'termCourses']);

    // Enroll students in term (bulk or single)
    Route::post(
        '/school-admin/classes/{class}/terms/{term}/enroll/bulk',
        [EnrollmentController::class, 'bulkEnroll']
    )->middleware(['feature:academics']);

    // Legacy endpoint for bulk-enroll (backward compat)
    Route::post(
        '/school-admin/classes/{class}/terms/{term}/bulk-enroll',
        [EnrollmentController::class, 'bulkEnroll']
    )->middleware(['feature:academics']);

    // List enrolled students for a class+term
    Route::get('/school-admin/classes/{class}/terms/{term}/students', [EnrollmentController::class, 'listEnrolled'])
        ->middleware(['feature:academics']);

    // List departments available for class+term enrollment
    Route::get('/school-admin/classes/{class}/terms/{term}/departments', [EnrollmentController::class, 'classDepartments'])
        ->middleware(['feature:academics']);

    // Unenroll students from class+term
    Route::delete('/school-admin/classes/{class}/terms/{term}/enrollments/bulk', [EnrollmentController::class, 'bulkUnenroll'])
        ->middleware(['feature:academics']);
 

    Route::get('/school-admin/academics', [AcademicsController::class, 'index'])
        ->middleware('feature:academics');

    Route::get('/school-admin/classes/{class}/terms/{term}/subjects', [AcademicsController::class, 'termSubjects'])
        ->middleware('feature:academics');
    Route::get('/school-admin/classes/{class}/terms/{term}/subjects/{subject}/students', [AcademicsController::class, 'subjectStudents'])
        ->middleware('feature:academics');
    Route::patch('/school-admin/classes/{class}/terms/{term}/subjects/{subject}/students/{student}/offering', [AcademicsController::class, 'setStudentSubjectOffering'])
        ->middleware('feature:academics');
    Route::patch('/school-admin/classes/{class}/terms/{term}/subjects/{subject}/students/offering/bulk', [AcademicsController::class, 'setStudentsSubjectOfferingBulk'])
        ->middleware('feature:academics');

    Route::post('/school-admin/classes/{class}/subjects', [AcademicsController::class, 'createSubjects'])
        ->middleware('feature:academics');

    Route::patch('/school-admin/subjects/{subject}', [AcademicsController::class, 'updateSubject'])
        ->middleware('feature:academics');
    Route::patch('/school-admin/classes/{class}/subjects/{subject}/retirement', [AcademicsController::class, 'retireSubject'])
        ->middleware('feature:academics');
    Route::patch('/school-admin/classes/{class}/subjects/{subject}/restoration', [AcademicsController::class, 'restoreSubject'])
        ->middleware('feature:academics');
    Route::delete('/school-admin/classes/{class}/subjects/{subject}', [AcademicsController::class, 'deleteSubjectFromClassSession'])
        ->middleware('feature:academics');

    Route::get('/school-admin/classes/{class}/terms/{term}/subjects/{subject}/cbt-exams', [AcademicsController::class, 'cbtExamsForSubject'])
        ->middleware('feature:academics');

    Route::patch('/school-admin/cbt/exams/{exam}/publish', [AcademicsController::class, 'publishCbtExam'])
        ->middleware('feature:academics');

    // ÃƒÆ’Ã‚Â¢Ãƒâ€¦Ã¢â‚¬Å“ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â¦ Alias for termCourses (courses = subjects)
    Route::get('/school-admin/classes/{class}/terms/{term}/courses', [AcademicsController::class, 'termCourses'])
        ->middleware('feature:academics');

        Route::get('/school-admin/classes/{class}/terms/{term}/courses', [AcademicsController::class, 'termCourses']);

// Assign teacher to subject in a term
Route::patch(
    '/school-admin/classes/{class}/terms/{term}/subjects/{subject}/assign-teacher',
    [AcademicsController::class, 'assignTeacherToSubject']
)->middleware('feature:academics');

// Unassign teacher from subject in a term
Route::patch(
    '/school-admin/classes/{class}/terms/{term}/subjects/{subject}/unassign-teacher',
    [AcademicsController::class, 'unassignTeacherFromSubject']
)->middleware('feature:academics');




});

/*
|--------------------------------------------------------------------------
| STAFF + STUDENT ROUTES
|--------------------------------------------------------------------------
*/

// staff
Route::middleware(['auth:sanctum', 'role:staff'])->group(function () {
    Route::get('/staff/dashboard', fn () => response()->json(['message' => 'Staff Dashboard']));
    Route::get('/staff/announcements', [StaffAnnouncementController::class, 'index'])
        ->middleware('feature:announcements');
    Route::get('/staff/teaching', [StaffTeachingController::class, 'index'])
        ->middleware('feature:teaching');
    Route::post('/staff/teaching', [StaffTeachingController::class, 'store'])
        ->middleware('feature:teaching');
    Route::delete('/staff/teaching/materials/{material}', [StaffTeachingController::class, 'destroy'])
        ->middleware('feature:teaching');
    Route::get('/staff/teaching/materials/{material}/download', [StaffTeachingController::class, 'download'])
        ->middleware('feature:teaching');
    Route::get('/staff/teaching/ai-planner', [TeachingAiPlannerController::class, 'index'])
        ->middleware('feature:teaching');
    Route::post('/staff/teaching/ai-planner', [TeachingAiPlannerController::class, 'store'])
        ->middleware('feature:teaching');
    Route::get('/staff/teaching/ai-planner/{generationJob}', [TeachingAiPlannerController::class, 'show'])
        ->middleware('feature:teaching');
    Route::get('/staff/teaching/ai-planner/{generationJob}/{document}/download', [TeachingAiPlannerController::class, 'download'])
        ->middleware('feature:teaching');
    Route::delete('/staff/teaching/ai-planner/{generationJob}/{document}', [TeachingAiPlannerController::class, 'clear'])
        ->middleware('feature:teaching');
    Route::post('/staff/teaching/ai-planner/{generationJob}/{document}/save', [TeachingAiPlannerController::class, 'saveToTeaching'])
        ->middleware('feature:teaching');
    Route::get('/staff/attendant/today', [StaffAttendantController::class, 'today'])
        ->middleware('feature:attendant');
    Route::post('/staff/attendant/sign-in', [StaffAttendantController::class, 'signIn'])
        ->middleware('feature:attendant');
    Route::post('/staff/attendant/sign-out', [StaffAttendantController::class, 'signOut'])
        ->middleware('feature:attendant');
    Route::get('/staff/id-card', [UserManagementController::class, 'downloadOwnIdCard']);
    Route::get('/staff/profile', [StaffProfileController::class, 'show']);
    Route::put('/staff/profile', [StaffProfileController::class, 'update']);
    Route::get('/staff/profile/photo', [StaffProfileController::class, 'photo']);
    Route::post('/staff/profile/photo', [StaffProfileController::class, 'uploadPhoto']);
    Route::get('/staff/features', [FeatureAccessController::class, 'staffFeatures']);
    Route::get('/staff/results/subjects', [TeacherResultsController::class, 'mySubjects']);
    Route::get('/staff/results/comments-only/classes/{schoolClass}/students', [TeacherResultsController::class, 'commentOnlyClassStudents']);
    Route::post('/staff/results/comments-only/classes/{schoolClass}/observations', [TeacherResultsController::class, 'saveCommentOnlyClassObservations']);
    Route::get('/staff/results/subjects/{termSubject}/students', [TeacherResultsController::class, 'subjectStudents']);
    Route::post('/staff/results/subjects/{termSubject}/scores', [TeacherResultsController::class, 'saveScores']);
    Route::get('/staff/attendance/status', [StaffAttendanceController::class, 'status']);
    Route::get('/staff/attendance', [StaffAttendanceController::class, 'index']);
    Route::post('/staff/attendance', [StaffAttendanceController::class, 'save']);
    Route::get('/staff/behaviour-rating/status', [StaffBehaviourRatingController::class, 'status']);
    Route::get('/staff/behaviour-rating', [StaffBehaviourRatingController::class, 'index']);
    Route::post('/staff/behaviour-rating', [StaffBehaviourRatingController::class, 'save']);
    Route::get('/staff/class-progress/status', [StaffClassProgressController::class, 'status'])->middleware('feature:class progress');
    Route::get('/staff/class-progress', [StaffClassProgressController::class, 'index'])->middleware('feature:class progress');
    
    Route::get('/staff/topics/subjects', [TeacherTopicsController::class, 'myAssignedSubjects']);
    Route::get('/staff/topics/subjects/{termSubject}/materials', [TeacherTopicsController::class, 'materials']);
    Route::post('/staff/topics/subjects/{termSubject}/materials', [TeacherTopicsController::class, 'upload']);
    Route::delete('/staff/topics/subjects/{termSubject}/materials/{material}', [TeacherTopicsController::class, 'destroy']);
    Route::get('/staff/e-library/assigned-subjects', [StaffELibraryController::class, 'assignedSubjects']);
    Route::get('/staff/e-library', [StaffELibraryController::class, 'myUploads']);
    Route::post('/staff/e-library', [StaffELibraryController::class, 'upload']);
    Route::delete('/staff/e-library/{book}', [StaffELibraryController::class, 'destroy']);
    Route::get('/staff/virtual-classes/subjects', [StaffVirtualClassesController::class, 'myAssignedSubjects']);
    Route::get('/staff/virtual-classes/assigned-subjects', [StaffVirtualClassesController::class, 'assignedSubjects']);
    Route::get('/staff/virtual-classes', [StaffVirtualClassesController::class, 'index']);
    Route::post('/staff/virtual-classes', [StaffVirtualClassesController::class, 'store']);
    Route::get('/staff/virtual-classes/{virtualClass}/session', [StaffVirtualClassesController::class, 'session']);
    Route::post('/staff/virtual-classes/{virtualClass}/start', [StaffVirtualClassesController::class, 'start']);
    Route::post('/staff/virtual-classes/{virtualClass}/end', [StaffVirtualClassesController::class, 'end']);
    Route::delete('/staff/virtual-classes/{virtualClass}', [StaffVirtualClassesController::class, 'destroy']);
    Route::get('/staff/question-bank/subjects', [StaffQuestionBankController::class, 'subjects']);
    Route::get('/staff/question-bank', [StaffQuestionBankController::class, 'index']);
    Route::post('/staff/question-bank', [StaffQuestionBankController::class, 'store']);
    Route::post('/staff/question-bank/ai-generate', [StaffQuestionBankController::class, 'aiGenerate']);
    Route::get('/staff/question-bank/ai-generate/{generationJob}', [StaffQuestionBankController::class, 'generationStatus']);
    Route::post('/staff/question-bank/bulk-delete', [StaffQuestionBankController::class, 'bulkDestroy']);
    Route::delete('/staff/question-bank/bulk-delete', [StaffQuestionBankController::class, 'bulkDestroy']);
    Route::delete('/staff/question-bank/{question}', [StaffQuestionBankController::class, 'destroy']);
    Route::get('/staff/cbt/subjects', [StaffCbtController::class, 'subjects']);
    Route::get('/staff/cbt/exams', [StaffCbtController::class, 'index']);
    Route::post('/staff/cbt/exams', [StaffCbtController::class, 'store']);
    Route::patch('/staff/cbt/exams/{exam}/reset', [StaffCbtController::class, 'resetExam']);
    Route::patch('/staff/cbt/exams/{exam}', [StaffCbtController::class, 'update']);
    Route::get('/staff/cbt/exams/{exam}/questions', [StaffCbtController::class, 'examQuestions']);
    Route::get('/staff/cbt/exams/{exam}/results', [StaffCbtController::class, 'examResults']);
    Route::post('/staff/cbt/exams/{exam}/export-question-bank', [StaffCbtController::class, 'exportFromQuestionBank']);
    Route::delete('/staff/cbt/exams/{exam}', [StaffCbtController::class, 'destroy']);

    Route::get('/staff/class-activities/subjects', [StaffClassActivitiesController::class, 'myAssignedSubjects'])->middleware('feature:class activities');
    Route::get('/staff/class-activities/assigned-subjects', [StaffClassActivitiesController::class, 'assignedSubjects'])->middleware('feature:class activities');
    Route::get('/staff/class-activities', [StaffClassActivitiesController::class, 'index'])->middleware('feature:class activities');
    Route::post('/staff/class-activities', [StaffClassActivitiesController::class, 'upload'])->middleware('feature:class activities');
    Route::delete('/staff/class-activities/{activity}', [StaffClassActivitiesController::class, 'destroy'])->middleware('feature:class activities');
    Route::get('/staff/class-activities/{activity}/download', [StaffClassActivitiesController::class, 'download'])->middleware('feature:class activities');






    });




// student
Route::middleware(['auth:sanctum', 'role:student'])->get('/student/dashboard',
    fn () => response()->json(['message' => 'Student Dashboard'])
);


Route::middleware(['auth:sanctum', 'role:student'])->group(function () {
    Route::get('/student/announcements', [StudentAnnouncementController::class, 'index'])
        ->middleware('feature:announcements');
    Route::get('/student/features', [FeatureAccessController::class, 'studentFeatures']);
    Route::get('/student/id-card', [UserManagementController::class, 'downloadOwnIdCard']);
    Route::get('/student/profile', [\App\Http\Controllers\Api\Student\ProfileController::class, 'me']);
    Route::put('/student/profile', [\App\Http\Controllers\Api\Student\ProfileController::class, 'update']);
    Route::get('/student/school-fees', [StudentSchoolFeesController::class, 'index'])
        ->middleware('feature:school fees');
    Route::post('/student/school-fees/initialize', [StudentSchoolFeesController::class, 'initialize'])
        ->middleware('feature:school fees');
    Route::get('/student/school-fees/verify', [StudentSchoolFeesController::class, 'verify'])
        ->middleware('feature:school fees');
    Route::get('/student/school-fees/invoice', [StudentSchoolFeesController::class, 'invoice'])
        ->middleware('feature:school fees');
    Route::get('/student/school-fees/payments/{payment}/receipt', [StudentSchoolFeesController::class, 'receipt'])
        ->middleware('feature:school fees');
    Route::get('/student/results/classes', [StudentResultsController::class, 'classes']);
    Route::get('/student/results', [StudentResultsController::class, 'index']);
    Route::get('/student/results/download', [StudentResultsController::class, 'download']);
    Route::post('/student/results/download-jobs', [StudentResultsController::class, 'requestDownloadJob']);
    Route::get('/student/results/download-jobs/{generatedDocument}', [StudentResultsController::class, 'downloadJobStatus']);
    Route::get('/student/results/download-jobs/{generatedDocument}/file', [StudentResultsController::class, 'downloadGeneratedFile']);
    Route::get('/student/topics/subjects', [StudentTopicsController::class, 'mySubjects']);
    Route::get('/student/topics', [StudentTopicsController::class, 'index']);
    Route::get('/student/e-library/subjects', [StudentELibraryController::class, 'mySubjects']);
    Route::get('/student/virtual-classes/subjects', [StudentVirtualClassesController::class, 'mySubjects']);
    Route::get('/student/virtual-classes', [StudentVirtualClassesController::class, 'index']);
    Route::get('/student/virtual-classes/{virtualClass}/session', [StudentVirtualClassesController::class, 'session']);
    Route::get('/student/cbt/subjects', [StudentCbtController::class, 'subjects']);
    Route::get('/student/cbt/exams', [StudentCbtController::class, 'exams']);
    Route::get('/student/cbt/exams/{exam}/questions', [StudentCbtController::class, 'questions']);
    Route::get('/student/cbt/exams/{exam}/review', [StudentCbtController::class, 'review']);
    Route::post('/student/cbt/exams/{exam}/submit', [StudentCbtController::class, 'submit']);
    Route::get('/student/class-activities/subjects', [StudentClassActivitiesController::class, 'mySubjects'])->middleware('feature:class activities');
    Route::get('/student/class-activities', [StudentClassActivitiesController::class, 'index'])->middleware('feature:class activities');
    Route::get('/student/class-activities/{activity}/download', [StudentClassActivitiesController::class, 'download'])->middleware('feature:class activities');
    Route::get('/student/e-library', [StudentELibraryController::class, 'index']);
});
