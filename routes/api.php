<?php

use App\Http\Controllers\Mobile\AuthController;
use App\Http\Controllers\Mobile\LaboratoryController;
use App\Http\Controllers\Mobile\NotificationController;
use App\Http\Controllers\Mobile\OfficeController;
use App\Http\Controllers\Mobile\QrController;
use App\Http\Controllers\Mobile\ReportController;
use App\Http\Controllers\Mobile\SecurityController;
use App\Http\Controllers\Mobile\VisitorRequestController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\VisitorController;
use App\Http\Middleware\AuthenticateMobileToken;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile')->name('api.mobile.')->group(function (): void {
    Route::get('/workspaces', [AuthController::class, 'workspaces'])->middleware('throttle:60,1')->name('workspaces');
    Route::get('/visitor/offices', [VisitorRequestController::class, 'offices'])->middleware('throttle:60,1')->name('visitor.offices');
    Route::post('/visitor-requests', [VisitorRequestController::class, 'store'])->middleware('throttle:10,1')->name('visitor-requests.store');
    Route::get('/visitor-requests/{reference}', [VisitorRequestController::class, 'show'])
        ->whereUuid('reference')
        ->middleware('throttle:60,1')
        ->name('visitor-requests.show');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('login');
    Route::post('/password/forgot', [PasswordResetController::class, 'sendResetLink'])
        ->middleware('throttle:5,1')
        ->name('password.forgot');

    Route::middleware(AuthenticateMobileToken::class)->group(function (): void {
        Route::get('/user', [AuthController::class, 'user'])->name('user');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::put('/password', [AuthController::class, 'updatePassword'])->middleware('throttle:5,1')->name('password');
        Route::get('/qr-code', [QrController::class, 'show'])->middleware('throttle:30,1')->name('qr-code');
        Route::post('/qr-code/refresh', [QrController::class, 'show'])->middleware('throttle:30,1')->name('qr-code.refresh');
        Route::post('/qr/validate', [QrController::class, 'validateToken'])->middleware('throttle:60,1')->name('qr.validate');
        Route::middleware('role:administrator,security,laboratory,office')->get('/reports', [ReportController::class, 'index'])
            ->name('reports.index');
        Route::middleware('role:security')->prefix('security')->name('security.')->group(function (): void {
            Route::get('/gates', [SecurityController::class, 'gates'])->name('gates');
            Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');
            Route::post('/notifications/{gateAlert}/read', [NotificationController::class, 'markRead'])
                ->middleware('throttle:30,1')
                ->name('notifications.read');
            Route::get('/visitor-requests', [SecurityController::class, 'visitorRequests'])->name('visitor-requests');
            Route::post('/visitor-requests/{visitorRegistration}/decision', [VisitorController::class, 'decide'])
                ->middleware('throttle:10,1')
                ->name('visitor-requests.decision');
            Route::post('/scan', [ScanController::class, 'store'])
                ->middleware('throttle:scanner-operations')
                ->name('scan');
            Route::get('/scan-history', [SecurityController::class, 'scanHistory'])->name('scan-history');
        });
        Route::middleware('role:laboratory')->prefix('laboratory')->name('laboratory.')->group(function (): void {
            Route::get('/workspace', [LaboratoryController::class, 'workspace'])->name('workspace');
            Route::get('/active-attendance', [LaboratoryController::class, 'activeAttendance'])->name('active-attendance');
            Route::get('/scan-history', [LaboratoryController::class, 'scanHistory'])->name('scan-history');
            Route::post('/scan', [ScanController::class, 'store'])
                ->middleware('throttle:scanner-operations')
                ->name('scan');
        });
        Route::middleware('role:office')->prefix('office')->name('office.')->group(function (): void {
            Route::get('/workspace', [OfficeController::class, 'workspace'])->name('workspace');
            Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');
            Route::post('/notifications/{gateAlert}/read', [NotificationController::class, 'markRead'])
                ->middleware('throttle:30,1')
                ->name('notifications.read');
            Route::get('/incoming-visitors', [OfficeController::class, 'incomingVisitors'])->name('incoming-visitors');
            Route::get('/scan-history', [OfficeController::class, 'scanHistory'])->name('scan-history');
            Route::post('/scan', [ScanController::class, 'store'])
                ->middleware('throttle:scanner-operations')
                ->name('scan');
            Route::post('/visitors/{visitorRegistration}/complete', [OfficeController::class, 'completeVisitor'])
                ->middleware('throttle:30,1')
                ->name('visitors.complete');
        });
    });
});
