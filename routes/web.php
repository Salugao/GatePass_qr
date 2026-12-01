<?php

use App\Http\Controllers\AccessLogController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardDataController;
use App\Http\Controllers\GateAlertController;
use App\Http\Controllers\GateTransactionController;
use App\Http\Controllers\InstitutionalMemberController;
use App\Http\Controllers\LabOfficeAccessController;
use App\Http\Controllers\LaboratoryAuthController;
use App\Http\Controllers\LaboratoryController;
use App\Http\Controllers\LaboratoryManagementController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\OccupancyController;
use App\Http\Controllers\OfficeWorkspaceController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\VisitorController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route('dashboard') : redirect()->route('login'));

Route::get('/local-assets/app.css', function () {
    abort_unless(app()->environment(['local', 'testing']), 404);

    return response()->file(resource_path('css/app.css'), ['Content-Type' => 'text/css; charset=UTF-8']);
})->name('local-assets.css');

Route::get('/local-assets/app.js', function () {
    abort_unless(app()->environment(['local', 'testing']), 404);

    return response()->file(resource_path('js/app.js'), ['Content-Type' => 'text/javascript; charset=UTF-8']);
})->name('local-assets.js');

Route::middleware('guest')->group(function () {
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:5,1')
        ->name('password.reset.store');
    Route::get('/security/login', [SecurityController::class, 'login'])->name('security.login');
    Route::post('/security/login/select', [SecurityController::class, 'selectGuard'])->middleware('throttle:10,1')->name('security.login.select');
    Route::get('/security/login/password', [SecurityController::class, 'password'])->name('security.login.password');
    Route::post('/security/login', [SecurityController::class, 'authenticate'])->middleware('throttle:5,1')->name('security.login.store');
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
    Route::post('/api/login', [AuthController::class, 'store'])->middleware('throttle:10,1')->name('api.login');
});

Route::get('/visit', [VisitorController::class, 'create'])->name('visitor.create');
Route::post('/visit', [VisitorController::class, 'store'])->middleware('throttle:10,1')->name('visitor.store');
Route::post('/visit/lookup', [VisitorController::class, 'lookup'])->middleware('throttle:10,1')->name('visitor.lookup');
Route::get('/visit/status', [VisitorController::class, 'status'])->name('visitor.status');
Route::get('/visit/pass-token', [VisitorController::class, 'passToken'])->middleware('throttle:60,1')->name('visitor.pass-token');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
    Route::post('/api/logout', [AuthController::class, 'destroy'])->name('api.logout');
    Route::get('/password/change', [AuthController::class, 'editPassword'])->name('password.edit');
    Route::put('/password/change', [AuthController::class, 'updatePassword'])->name('password.update');
    Route::put('/api/password/change', [AuthController::class, 'updatePassword'])->name('api.password.update');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/security/dashboard', [SecurityController::class, 'dashboard'])->middleware('role:security')->name('security.dashboard');
    Route::middleware('role:security')->prefix('security')->name('security.')->group(function () {
        Route::get('/notifications', [SecurityController::class, 'notifications'])->name('notifications');
        Route::post('/notifications/{gateAlert}/read', [SecurityController::class, 'markNotificationRead'])->name('notifications.read');
    });
    Route::middleware('role:administrator')->prefix('admin/security')->name('admin.security.')->group(function () {
        Route::get('/', [SecurityController::class, 'personnel'])->name('index');
        Route::post('/personnel', [SecurityController::class, 'storePersonnel'])->name('personnel.store');
        Route::put('/personnel/{user}', [SecurityController::class, 'updatePersonnel'])->name('personnel.update');
        Route::put('/personnel/{user}/password', [SecurityController::class, 'resetPassword'])->name('personnel.password');
        Route::get('/export', [SecurityController::class, 'export'])->name('export');
    });
    Route::middleware('role:laboratory')->group(function () {
        Route::get('/laboratory/login', [LaboratoryAuthController::class, 'create'])->name('laboratory.login');
        Route::post('/laboratory/login', [LaboratoryAuthController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('laboratory.login.store');
    });
    Route::middleware('role:office')->group(function () {
        Route::get('/office/select', [OfficeWorkspaceController::class, 'create'])->name('office.select');
        Route::post('/office/select', [OfficeWorkspaceController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('office.select.store');
        Route::post('/office/switch', [OfficeWorkspaceController::class, 'switch'])->name('office.switch');
        Route::get('/office/{officeCode}/dashboard', [DashboardController::class, 'officeDashboard'])
            ->whereIn('officeCode', ['alumni', 'dean', 'guidance', 'osas', 'director', 'research'])
            ->middleware('office.workspace')
            ->name('office.dashboard');
        Route::get('/office/password', [OfficeWorkspaceController::class, 'editPassword'])
            ->middleware('office.workspace')
            ->name('office.password.edit');
        Route::put('/office/password', [OfficeWorkspaceController::class, 'updatePassword'])
            ->middleware('office.workspace')
            ->name('office.password.update');
    });
    Route::get('/institutional-members/{member}/photo', [InstitutionalMemberController::class, 'photo'])
        ->name('institutional-members.photo');

    Route::prefix('laboratory')->name('laboratory.')->middleware('role:laboratory')->group(function () {
        Route::middleware('laboratory.workspace')->group(function () {
            Route::get('/dashboard', [LaboratoryController::class, 'currentDashboard'])->name('dashboard.current');
            Route::get('/{laboratoryCode}/dashboard', [LaboratoryController::class, 'dashboard'])->name('dashboard');
            Route::get('/{laboratoryCode}/entry', [LaboratoryController::class, 'createEntry'])->name('entry.create');
            Route::post('/{laboratoryCode}/entry', [LaboratoryController::class, 'storeEntry'])->middleware('throttle:60,1')->name('entry.store');
            Route::get('/{laboratoryCode}/exits', [LaboratoryController::class, 'exits'])->name('exits.index');
            Route::post('/{laboratoryCode}/exits/{attendance}', [LaboratoryController::class, 'confirmExit'])->middleware('throttle:60,1')->name('exits.confirm');
        });
    });

    Route::middleware('role:administrator,security,office')->group(function () {
        Route::get('/visitors', [VisitorController::class, 'index'])
            ->middleware('office.workspace')
            ->name('visitors.index');
    });

    Route::middleware('role:administrator,security')->group(function () {
        Route::post('/visitors/{visitorRegistration}/decision', [VisitorController::class, 'decide'])->name('visitors.decision');
        Route::post('/visitors/{visitorRegistration}/escalate', [VisitorController::class, 'escalate'])->name('visitors.escalate');
        Route::post('/visitors/passes/{gatePass}/cancel', [VisitorController::class, 'cancelPass'])->name('visitors.passes.cancel');
    });

    Route::middleware('role:office')->group(function () {
        Route::post('/visitors/{visitorRegistration}/host-decision', [VisitorController::class, 'hostDecision'])
            ->middleware('office.workspace')
            ->name('visitors.host-decision');
    });

    Route::middleware('role:administrator,security,office,laboratory')->group(function () {
        Route::get('/logs', [AccessLogController::class, 'index'])->middleware(['office.workspace', 'laboratory.workspace'])->name('logs.index');
        Route::get('/reports', [ReportController::class, 'index'])->middleware(['office.workspace', 'laboratory.workspace'])->name('reports.index');
        Route::post('/reports/export', [ReportController::class, 'export'])->middleware(['office.workspace', 'laboratory.workspace'])->name('reports.export');
        Route::get('/reports/exports/{reportExport}', [ReportController::class, 'showExport'])->middleware(['office.workspace', 'laboratory.workspace'])->name('reports.exports.show');
        Route::get('/reports/exports/{reportExport}/download', [ReportController::class, 'download'])
            ->middleware(['signed', 'office.workspace', 'laboratory.workspace'])
            ->name('reports.exports.download');
        Route::post('/reports/exports/{reportExport}/retry', [ReportController::class, 'retry'])->middleware(['office.workspace', 'laboratory.workspace'])->name('reports.exports.retry');
    });

    Route::middleware('role:administrator,laboratory')->group(function () {
        Route::get('/laboratory/visitors', [LabOfficeAccessController::class, 'laboratoryVisitors'])->middleware('laboratory.workspace')->name('laboratory.visitors');
        Route::get('/api/laboratory/access-logs', [LabOfficeAccessController::class, 'laboratoryLogs'])
            ->middleware('laboratory.workspace')
            ->name('api.laboratory.access-logs');
    });

    Route::middleware('role:administrator,office')->group(function () {
        Route::get('/api/office/access-logs', [LabOfficeAccessController::class, 'officeLogs'])
            ->middleware('office.workspace')
            ->name('api.office.access-logs');
        Route::post('/api/office/walk-ins', [LabOfficeAccessController::class, 'walkIn'])
            ->middleware('office.workspace')
            ->name('api.office.walk-ins');
    });

    Route::middleware('role:administrator,security')->group(function () {
        Route::get('/api/dashboard', [DashboardDataController::class, 'show'])->name('api.dashboard');
        Route::put('/api/dashboard/preferences', [DashboardDataController::class, 'updatePreferences'])
            ->name('api.dashboard.preferences');
    });

    Route::middleware('role:administrator,security')->group(function () {
        Route::get('/api/gate-alerts', [GateAlertController::class, 'index'])->name('api.gate-alerts.index');
        Route::post('/api/gate-transactions/manual', [GateTransactionController::class, 'manual'])
            ->middleware('throttle:verify-device')
            ->name('api.gate-transactions.manual');
    });

    Route::middleware('role:administrator,security,laboratory,office')->group(function () {
        Route::get('/scanner', [ScanController::class, 'create'])->middleware(['laboratory.workspace', 'office.workspace'])->name('scanner');
        Route::post('/scanner/verify', [ScanController::class, 'store'])
            ->middleware(['throttle:scanner-operations', 'laboratory.workspace', 'office.workspace'])
            ->name('scanner.verify');
    });

    Route::middleware('role:administrator')->group(function () {
        Route::get('/admin/laboratories', [LaboratoryManagementController::class, 'index'])->name('admin.laboratories.index');
        Route::post('/admin/laboratories', [LaboratoryManagementController::class, 'store'])->name('admin.laboratories.store');
        Route::put('/admin/laboratories/{laboratory}', [LaboratoryManagementController::class, 'update'])->name('admin.laboratories.update');
        Route::post('/admin/laboratories/{laboratory}/reset-password', [LaboratoryManagementController::class, 'resetPassword'])->name('admin.laboratories.reset-password');
        Route::get('/admin/laboratory-reports', [LaboratoryManagementController::class, 'reports'])->name('admin.laboratories.reports');
        Route::get('/admin/laboratory-reports/export', [LaboratoryManagementController::class, 'export'])->name('admin.laboratories.reports.export');
        Route::get('/occupancy', [OccupancyController::class, 'index'])->name('occupancy.index');
        Route::get('/api/occupancy', [OccupancyController::class, 'data'])->name('api.occupancy');
        Route::post('/occupancy/reset', [OccupancyController::class, 'reset'])->name('occupancy.reset');
        Route::post('/api/gate-alerts/{gateAlert}/resolve', [GateAlertController::class, 'resolve'])->name('api.gate-alerts.resolve');
        Route::get('/institutional-members', [InstitutionalMemberController::class, 'index'])->name('institutional-members.index');
        Route::post('/institutional-members', [InstitutionalMemberController::class, 'store'])->name('institutional-members.store');
        Route::get('/institutional-members/{member}', [InstitutionalMemberController::class, 'show'])->name('institutional-members.show');
        Route::put('/institutional-members/{member}', [InstitutionalMemberController::class, 'update'])->name('institutional-members.update');
        Route::get('/members', [MemberController::class, 'index'])->name('members.index');
        Route::post('/members', [MemberController::class, 'store'])->name('members.store');
        Route::put('/members/{user}', [MemberController::class, 'update'])->name('members.update');
        Route::put('/members/{user}/password', [MemberController::class, 'resetPassword'])->name('members.password');
        Route::patch('/members/{user}/deactivate', [MemberController::class, 'deactivate'])->name('members.deactivate');
        Route::get('/audit', [AuditController::class, 'index'])->name('audit.index');
        Route::post('/backup', [BackupController::class, 'store'])->name('backup.store');
        Route::post('/backups/{backupRecord}/restore', [BackupController::class, 'restore'])->name('backup.restore');
    });

    Route::prefix('api')->name('api.')->middleware('role:administrator')->group(function () {
        Route::get('/users', [MemberController::class, 'index'])->name('users.index');
        Route::post('/users', [MemberController::class, 'store'])->name('users.store');
        Route::get('/users/{user}', [MemberController::class, 'show'])->name('users.show');
        Route::put('/users/{user}', [MemberController::class, 'update'])->name('users.update');
        Route::put('/users/{user}/password', [MemberController::class, 'resetPassword'])->name('users.password');
        Route::patch('/users/{user}/deactivate', [MemberController::class, 'deactivate'])->name('users.deactivate');
    });
});
