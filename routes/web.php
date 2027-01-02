<?php

use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceVerificationController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BroadcastMessageController;
use App\Http\Controllers\CompanyBackupController;
use App\Http\Controllers\CompanySettingsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\RosterController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\StaffProvisioningController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

Route::post('/locale', LocaleController::class)->name('locale.update');

Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
Route::get('/offline', [PwaController::class, 'offline'])->name('pwa.offline');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware('auth')
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard/qr', [DashboardController::class, 'showQr'])->name('dashboard.qr.show');
    Route::put('/dashboard/qr/custom', [DashboardController::class, 'updateCustomQr'])->name('dashboard.qr.custom.update');
    Route::patch('/dashboard/qr/custom', [DashboardController::class, 'updateCustomQr']);
    Route::get('/pwa/offline-snapshot', [PwaController::class, 'offlineSnapshot'])->name('pwa.snapshot');

    Route::get('/notifications', [PushSubscriptionController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/preferences', [PushSubscriptionController::class, 'preferences'])->name('notifications.preferences.index');
    Route::put('/notifications/preferences', [PushSubscriptionController::class, 'updatePreferences'])->name('notifications.preferences.update');
    Route::patch('/notifications/preferences', [PushSubscriptionController::class, 'updatePreferences']);
    Route::get('/notifications/broadcasts/recipients', [BroadcastMessageController::class, 'searchRecipients'])->name('notifications.broadcasts.recipients');
    Route::post('/notifications/broadcasts', [BroadcastMessageController::class, 'store'])->name('notifications.broadcasts.store');
    Route::get('/notifications/broadcasts/{broadcastMessage}', [BroadcastMessageController::class, 'show'])->name('notifications.broadcasts.show');
    Route::post('/notifications/push-subscriptions', [PushSubscriptionController::class, 'store'])->name('notifications.subscriptions.store');
    Route::delete('/notifications/push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('notifications.subscriptions.destroy');
    Route::post('/notifications/test-push', [PushSubscriptionController::class, 'testPush'])->name('notifications.testPush');
    Route::post('/notifications/read-all', [PushSubscriptionController::class, 'markAllRead'])->name('notifications.markAllRead');
    Route::post('/notifications/{userNotification}/read', [PushSubscriptionController::class, 'markRead'])->name('notifications.markRead');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('/staff', [StaffProvisioningController::class, 'index'])->name('staff.index');
    Route::get('/staff/create', [StaffProvisioningController::class, 'create'])->name('staff.create');
    Route::post('/staff', [StaffProvisioningController::class, 'store'])->name('staff.store');
    Route::get('/staff/{employee}', [StaffProvisioningController::class, 'show'])->name('staff.show');
    Route::get('/staff/{employee}/edit', [StaffProvisioningController::class, 'edit'])->name('staff.edit');
    Route::put('/staff/{employee}', [StaffProvisioningController::class, 'update'])->name('staff.update');
    Route::patch('/staff/{employee}', [StaffProvisioningController::class, 'update']);
    Route::delete('/staff/{employee}', [StaffProvisioningController::class, 'destroy'])->name('staff.destroy');

    Route::get('/roster', [RosterController::class, 'index'])->name('roster.index');
    Route::post('/roster/assign', [RosterController::class, 'assign'])->name('roster.assign');
    Route::post('/roster/{workSchedule}/split', [RosterController::class, 'split'])->name('roster.split');
    Route::patch('/roster/{workSchedule}/resize', [RosterController::class, 'resize'])->name('roster.resize');
    Route::patch('/roster/{workSchedule}/restore', [RosterController::class, 'restore'])->name('roster.restore');
    Route::delete('/roster/{workSchedule}', [RosterController::class, 'destroy'])->name('roster.destroy');
    Route::post('/roster/publish', [RosterController::class, 'publish'])->name('roster.publish');
    Route::post('/roster/unpublish', [RosterController::class, 'unpublish'])->name('roster.unpublish');
    Route::post('/roster/discard', [RosterController::class, 'discardDrafts'])->name('roster.discard');
    Route::post('/roster/shifts', [ShiftController::class, 'store'])->name('roster.shifts.store');
    Route::put('/roster/shifts/{shift}', [ShiftController::class, 'update'])->name('roster.shifts.update');
    Route::delete('/roster/shifts/{shift}', [ShiftController::class, 'destroy'])->name('roster.shifts.destroy');

    Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
    Route::get('/attendance/export', [AttendanceController::class, 'export'])->name('attendance.export');
    Route::post('/attendance/clock-in', [AttendanceController::class, 'clockIn'])->name('attendance.clockIn');
    Route::post('/attendance/outside-clock-in', [AttendanceController::class, 'clockInOutside'])->name('attendance.clockInOutside');
    Route::post('/attendance/clock-out', [AttendanceController::class, 'clockOut'])->name('attendance.clockOut');
    Route::post('/attendance/clock-out-outside', [AttendanceController::class, 'clockOutOutside'])->name('attendance.clock-out-outside');
    Route::get('/attendance/verifications', [AttendanceVerificationController::class, 'index'])->name('attendance.verifications.index');
    Route::post('/attendance/verifications/{attendance}/approve', [AttendanceVerificationController::class, 'approve'])->name('attendance.verifications.approve');
    Route::post('/attendance/verifications/{attendance}/reject', [AttendanceVerificationController::class, 'reject'])->name('attendance.verifications.reject');
    Route::put('/attendance/{attendance}', [AttendanceController::class, 'update'])->name('attendance.update');
    Route::delete('/attendance/{attendance}', [AttendanceController::class, 'destroy'])->name('attendance.destroy');
    Route::get('/attendance/{attendance}/proof', [AttendanceVerificationController::class, 'streamProofPhoto'])->name('attendance.proof');

    Route::get('/leave', [LeaveRequestController::class, 'index'])->name('leave.index');
    Route::get('/leaves/balance-breakdown/{leaveType}', [LeaveRequestController::class, 'balanceBreakdown'])
        ->name('leaves.balance-breakdown');
    Route::get('/leave/calculate-days', [LeaveRequestController::class, 'calculateDays'])->name('leave.calculateDays');
    Route::put('/leave/smart-weights', [LeaveRequestController::class, 'updateSmartWeights'])->name('leave.smartWeights.update');
    Route::post('/leave/smart-debug', [LeaveRequestController::class, 'smartDebug'])->name('leave.smartDebug');
    Route::put('/leave/types/{leaveType}/settings', [LeaveRequestController::class, 'updateLeaveTypeSettings'])->name('leave.types.updateSettings');
    Route::post('/leave/ledger/adjust', [LeaveRequestController::class, 'adjustLedger'])->name('leave.ledger.adjust');
    Route::get('/leave/ledger/{employee}', [LeaveRequestController::class, 'ledgerHistory'])->name('leave.ledger.history');
    Route::post('/leave', [LeaveRequestController::class, 'store'])->name('leave.store');
    Route::put('/leave/{leaveRequest}', [LeaveRequestController::class, 'update'])->name('leave.update');
    Route::post('/leave/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel'])->name('leave.cancel');
    Route::post('/leave/{leaveRequest}/approve-tier1', [LeaveRequestController::class, 'approveTier1'])->name('leave.approveTier1');
    Route::post('/leave/{leaveRequest}/approve-tier2', [LeaveRequestController::class, 'approveTier2'])->name('leave.approveTier2');
    Route::post('/leave/{leaveRequest}/reject', [LeaveRequestController::class, 'reject'])->name('leave.reject');
    Route::post('/leave/{leaveRequest}/rollback-approval', [LeaveRequestController::class, 'rollbackApproval'])->name('leave.rollbackApproval');
    Route::get('/leave/{leaveRequest}/smart-analysis', [LeaveRequestController::class, 'smartAnalysis'])->name('leave.smartAnalysis');
    Route::get('/leave/{leaveRequest}/attachment', [LeaveRequestController::class, 'streamAttachment'])->name('leave.attachment');
    Route::get('/leave/{leaveRequest}/print', [LeaveRequestController::class, 'print'])->name('leave.print');

    Route::get('/departments', [DepartmentController::class, 'index'])->name('departments.index');
    Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
    Route::put('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
    Route::patch('/departments/{department}', [DepartmentController::class, 'update']);
    Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->name('departments.destroy');

    Route::get('/settings/company', [CompanySettingsController::class, 'edit'])->name('settings.company');
    Route::put('/settings/company', [CompanySettingsController::class, 'update'])->name('settings.company.update');
    Route::put('/settings/company/qr', [CompanySettingsController::class, 'updateQr'])->name('settings.company.qr.update');

    Route::prefix('/settings/company/backups')->name('settings.company.backups.')->group(function () {
        Route::get('/', [CompanyBackupController::class, 'index'])->name('index');
        Route::post('/', [CompanyBackupController::class, 'store'])->name('store');
        Route::post('/restore', [CompanyBackupController::class, 'restore'])->name('restore');
        Route::get('/{filename}/download', [CompanyBackupController::class, 'download'])
            ->where('filename', '[A-Za-z0-9._-]+\.zip')
            ->name('download');
        Route::delete('/{filename}', [CompanyBackupController::class, 'destroy'])
            ->where('filename', '[A-Za-z0-9._-]+\.zip')
            ->name('destroy');
    });

    Route::post('/settings/company/holidays/sync', [CompanySettingsController::class, 'syncHolidays'])
        ->name('settings.company.holidays.sync');

    Route::post('/settings/holidays', [CompanySettingsController::class, 'storeHoliday'])->name('settings.holidays.store');
    Route::put('/settings/holidays/{publicHoliday}', [CompanySettingsController::class, 'updateHoliday'])->name('settings.holidays.update');
    Route::delete('/settings/holidays/{publicHoliday}', [CompanySettingsController::class, 'destroyHoliday'])->name('settings.holidays.destroy');

    Route::post('/settings/tags', [CompanySettingsController::class, 'storeTag'])->name('settings.tags.store');
    Route::post('/settings/tags/seed-defaults', [CompanySettingsController::class, 'seedDefaultTags'])->name('settings.tags.seedDefaults');
    Route::put('/settings/tags/{tag}', [CompanySettingsController::class, 'updateTag'])->name('settings.tags.update');
    Route::delete('/settings/tags/{tag}', [CompanySettingsController::class, 'destroyTag'])->name('settings.tags.destroy');

    Route::post('/admin/companies', [CompanySettingsController::class, 'store'])->name('admin.companies.store');
    Route::post('/company/switch', [DashboardController::class, 'switchCompany'])->name('company.switch');

    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
    Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show'])->name('audit-logs.show');
});

require __DIR__.'/auth.php';
