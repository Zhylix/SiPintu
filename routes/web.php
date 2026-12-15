<?php

use App\Http\Controllers\Admin\AdminAnalyticsController;
use App\Http\Controllers\Admin\AdminAnnouncementController;
use App\Http\Controllers\Admin\AdminApplicationCategoryController;
use App\Http\Controllers\Admin\AdminApplicationController;
use App\Http\Controllers\Admin\AdminAuditLogController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminErrorLogController;
use App\Http\Controllers\Admin\AdminJurusanController;
use App\Http\Controllers\Admin\AdminMonitoringController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminSettingController;
use App\Http\Controllers\Admin\AdminSijunaController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminWhatsAppGatewayController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Dudi\DudiDashboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OAuthController;
use App\Http\Controllers\Student\StudentDashboardController;
use App\Http\Controllers\Teacher\TeacherDashboardController;
use App\Http\Controllers\UserApplicationFavoriteController;
use App\Models\Setting;
use App\Services\PwaIconService;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PWA Service Worker, Manifest, and Static Asset Dedicated Routes
|--------------------------------------------------------------------------
*/

Route::get('/manifest.webmanifest', function () {
    $manifestData = PwaIconService::getManifestData();

    return response()->json($manifestData, 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
});

Route::get('/manifest.json', function () {
    $manifestData = PwaIconService::getManifestData();

    return response()->json($manifestData, 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
});

Route::get('/sw.js', function () {
    $path = file_exists(public_path('sw.js'))
        ? public_path('sw.js')
        : base_path('public/sw.js');

    $content = file_exists($path) ? file_get_contents($path) : '';
    $version = Setting::getIconVersion();

    $content = preg_replace('/const CACHE_NAME = \'[^\']+\';/', "const CACHE_NAME = 'sipintu-pwa-v{$version}';", $content);

    return response($content, 200, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Cache-Control' => 'no-cache, no-store, must-revalidate',
        'Service-Worker-Allowed' => '/',
    ]);
});

Route::get('/icons/{filename}', function ($filename) {
    $clean = basename($filename);
    $path = file_exists(public_path('icons/'.$clean))
        ? public_path('icons/'.$clean)
        : base_path('public/icons/'.$clean);

    if (! file_exists($path)) {
        PwaIconService::generateFromCurrentLogo();
        $path = public_path('icons/'.$clean);
    }

    if (file_exists($path)) {
        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400, must-revalidate',
        ]);
    }
    abort(404);
})->where('filename', '[a-zA-Z0-9_\-\.]+');

Route::get('/apple-touch-icon.png', function () {
    $path = file_exists(public_path('apple-touch-icon.png'))
        ? public_path('apple-touch-icon.png')
        : base_path('public/apple-touch-icon.png');

    if (! file_exists($path)) {
        PwaIconService::generateFromCurrentLogo();
        $path = public_path('apple-touch-icon.png');
    }

    if (file_exists($path)) {
        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400, must-revalidate',
        ]);
    }
    abort(404);
});

Route::get('/offline.html', function () {
    $path = file_exists(public_path('offline.html'))
        ? public_path('offline.html')
        : base_path('public/offline.html');

    if (file_exists($path)) {
        return response()->file($path, [
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    return response('Anda sedang offline.', 200, ['Content-Type' => 'text/plain']);
});

/*
|--------------------------------------------------------------------------
| Root & Authentication Routes
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    if (Auth::check()) {
        $user = Auth::user();
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }
        if ($user->isTeacher()) {
            return redirect()->route('teacher.dashboard');
        }
        if ($user->isDudi()) {
            return redirect()->route('dudi.dashboard');
        }
        if ($user->isAlumni()) {
            return redirect()->route('alumni.dashboard');
        }
        if ($user->isStudent()) {
            return redirect()->route('student.dashboard');
        }

        return redirect()->route('profile');
    }

    return redirect()->route('login');
})->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:120,1')->name('login.store');
    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware('throttle:15,1')->name('password.email');
    Route::post('/forgot-password/whatsapp-otp', [AuthController::class, 'sendResetOtpWhatsapp'])->middleware('throttle:20,1')->name('password.whatsapp.otp');
    Route::get('/forgot-password/verify-otp', [AuthController::class, 'showVerifyOtp'])->name('password.whatsapp.verify_form');
    Route::post('/forgot-password/verify-otp', [AuthController::class, 'verifyResetOtp'])->middleware('throttle:30,1')->name('password.whatsapp.verify');
});

// Explicit 404 response for any registration attempt
Route::any('/register', fn () => abort(404));
Route::any('/register/{any}', fn () => abort(404))->where('any', '.*');
Route::any('/user/register', fn () => abort(404));

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/dashboard', function () {
        $user = Auth::user();
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }
        if ($user->isTeacher()) {
            return redirect()->route('teacher.dashboard');
        }
        if ($user->isDudi()) {
            return redirect()->route('dudi.dashboard');
        }
        if ($user->isAlumni()) {
            return redirect()->route('alumni.dashboard');
        }
        if ($user->isStudent()) {
            return redirect()->route('student.dashboard');
        }

        return redirect()->route('profile');
    })->name('dashboard');

    Route::get('/profile', [AuthController::class, 'showProfile'])->name('profile');
    Route::get('/profile/edit', [AuthController::class, 'showProfile'])->name('profile.edit');
    Route::put('/profile', [AuthController::class, 'updateProfile'])->name('profile.update');
    Route::put('/profile/password', [AuthController::class, 'updatePassword'])->name('profile.password');
    Route::post('/profile/avatar', [AuthController::class, 'updateAvatar'])->name('profile.avatar.update');
    Route::delete('/profile/avatar', [AuthController::class, 'deleteAvatar'])->name('profile.avatar.destroy');
    Route::post('/profile/sync-sijuna', [AuthController::class, 'syncSijunaProfile'])->name('profile.sijuna-sync');
    Route::put('/profile/notifications', [AuthController::class, 'updateNotificationSettings'])->name('profile.notifications.update');
    Route::post('/profile/test-whatsapp', [AuthController::class, 'sendTestWhatsapp'])->name('profile.test-whatsapp');
    Route::post('/profile/logout-other-devices', [AuthController::class, 'logoutOtherDevices'])->name('profile.logout-other-devices');

    // Toggle favorite application for user
    Route::post('/applications/{application}/favorite', [UserApplicationFavoriteController::class, 'toggleFavorite'])->name('applications.favorite.toggle');

    // Mobile UI Design Preview
    Route::view('/mobile-preview', 'mobile-preview')->name('mobile-preview');

    // In-App Notifications
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
});

/*
|--------------------------------------------------------------------------
| OAuth 2.0 & OpenID Connect Server Routes
|--------------------------------------------------------------------------
*/

Route::get('/oauth/authorize', [OAuthController::class, 'authorize'])->name('oauth.authorize');
Route::post('/oauth/token', [OAuthController::class, 'token'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:60,1')
    ->name('oauth.token');
Route::post('/oauth/logout', [OAuthController::class, 'logout'])->withoutMiddleware([PreventRequestForgery::class])->name('oauth.logout');
Route::get('/.well-known/openid-configuration', [OAuthController::class, 'openidConfiguration'])->name('oauth.well-known');
Route::get('/oauth/openid-configuration', [OAuthController::class, 'openidConfiguration']);
Route::get('/oauth/jwks.json', [OAuthController::class, 'jwks'])->name('oauth.jwks');

/*
|--------------------------------------------------------------------------
| Portal Siswa Routes (Protected by auth and role:student middleware)
|--------------------------------------------------------------------------
*/
Route::prefix('siswa')->name('student.')->middleware(['auth', 'role:student,alumni'])->group(function () {
    Route::get('/dashboard', [StudentDashboardController::class, 'index'])->name('dashboard');
    Route::get('/apps', [StudentDashboardController::class, 'apps'])->name('apps');
});

/*
|--------------------------------------------------------------------------
| Portal Alumni Routes (Protected by auth and role:alumni middleware)
|--------------------------------------------------------------------------
*/
Route::prefix('alumni')->name('alumni.')->middleware(['auth', 'role:alumni'])->group(function () {
    Route::get('/dashboard', [StudentDashboardController::class, 'index'])->name('dashboard');
    Route::get('/apps', [StudentDashboardController::class, 'apps'])->name('apps');
});

/*
|--------------------------------------------------------------------------
| Portal Guru Routes (Protected by auth and role:teacher middleware)
|--------------------------------------------------------------------------
*/
Route::prefix('guru')->name('teacher.')->middleware(['auth', 'role:teacher'])->group(function () {
    Route::get('/dashboard', [TeacherDashboardController::class, 'index'])->name('dashboard');
    Route::get('/apps', [TeacherDashboardController::class, 'apps'])->name('apps');
});

/*
|--------------------------------------------------------------------------
| Portal DUDI Routes (Protected by auth and role:dudi middleware)
|--------------------------------------------------------------------------
*/
Route::prefix('dudi')->name('dudi.')->middleware(['auth', 'role:dudi'])->group(function () {
    Route::get('/dashboard', [DudiDashboardController::class, 'index'])->name('dashboard');
    Route::get('/apps', [DudiDashboardController::class, 'apps'])->name('apps');
});

/*
|--------------------------------------------------------------------------
| Admin Panel Routes (Protected by auth and role:admin middleware)
|--------------------------------------------------------------------------
*/
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');
    Route::get('/apps', [AdminDashboardController::class, 'apps'])->name('apps');

    // User Management (Teachers, DUDI, Students, Admins)
    Route::get('/users/template', [AdminUserController::class, 'downloadTemplate'])->name('users.template');
    Route::post('/users/import', [AdminUserController::class, 'import'])->name('users.import');
    Route::get('/users/birthdate-password-template', [AdminUserController::class, 'downloadBirthdatePasswordTemplate'])->name('users.birthdate-password-template');
    Route::post('/users/sync-birthdate-passwords', [AdminUserController::class, 'syncBirthdatePasswords'])->name('users.sync-birthdate-passwords');
    Route::patch('/users/{user}/update-phone', [AdminUserController::class, 'updatePhone'])->name('users.update-phone');
    Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword'])->name('users.reset-password');
    Route::resource('users', AdminUserController::class);

    // Pengelompokan Alumni per Jurusan (PPL, TO, AKL, PM, MPLB)
    Route::get('/jurusan', [AdminJurusanController::class, 'index'])->name('jurusan.index');
    Route::post('/jurusan/resync', [AdminJurusanController::class, 'resync'])->name('jurusan.resync');

    // External Application Registry & OAuth Clients
    Route::resource('applications', AdminApplicationController::class);
    Route::post('/applications/{application}/regenerate-secret', [AdminApplicationController::class, 'regenerateSecret'])->name('applications.regenerate-secret');
    Route::post('/applications/{application}/test-health', [AdminApplicationController::class, 'testHealth'])->name('applications.test-health');
    Route::delete('/applications/{application}/logo', [AdminApplicationController::class, 'destroyLogo'])->name('applications.destroy-logo');

    // Application Categories Management (CRUD)
    Route::resource('categories', AdminApplicationCategoryController::class)->except(['create', 'show', 'edit']);

    // Role & Permission Management
    Route::get('/roles', [AdminRoleController::class, 'index'])->name('roles.index');
    Route::put('/roles/{role}/permissions', [AdminRoleController::class, 'updatePermissions'])->name('roles.update-permissions');

    // SIJUNA API Integration & Student Sync
    Route::get('/sijuna', [AdminSijunaController::class, 'index'])->name('sijuna.index');
    Route::post('/sijuna/sync', [AdminSijunaController::class, 'triggerSync'])->name('sijuna.sync');

    // Audit Logs
    Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->name('audit-logs.index');

    // System Monitoring & Gateway Validation
    Route::get('/monitoring', [AdminMonitoringController::class, 'index'])->name('monitoring.index');
    Route::post('/monitoring/health-checks', [AdminMonitoringController::class, 'runHealthChecks'])->name('monitoring.run-health-checks');
    Route::post('/monitoring/validate-gateway', [AdminMonitoringController::class, 'validateGateway'])->name('monitoring.validate-gateway');
    Route::post('/monitoring/validate-client', [AdminMonitoringController::class, 'validateClientApp'])->name('monitoring.validate-client');
    Route::post('/monitoring/diagnose-sso', [AdminMonitoringController::class, 'diagnoseSso'])->name('monitoring.diagnose-sso');
    Route::post('/monitoring/diagnose-all-sso', [AdminMonitoringController::class, 'diagnoseAllSso'])->name('monitoring.diagnose-all-sso');
    Route::post('/monitoring/backup/create', [AdminMonitoringController::class, 'createBackup'])->name('monitoring.backup.create');
    Route::get('/monitoring/backup/download/{filename}', [AdminMonitoringController::class, 'downloadBackup'])->name('monitoring.backup.download');
    Route::post('/monitoring/backup/restore/{filename}', [AdminMonitoringController::class, 'restoreBackup'])->name('monitoring.backup.restore');
    Route::delete('/monitoring/backup/{filename}', [AdminMonitoringController::class, 'deleteBackup'])->name('monitoring.backup.delete');
    Route::post('/monitoring/blocked-ips', [AdminMonitoringController::class, 'storeBlockedIp'])->name('monitoring.blocked-ips.store');
    Route::delete('/monitoring/blocked-ips/{blockedIp}', [AdminMonitoringController::class, 'unblockIp'])->name('monitoring.blocked-ips.destroy');
    Route::post('/monitoring/toggle-account-suspension', [AdminMonitoringController::class, 'toggleAccountSuspension'])->name('monitoring.toggle-account-suspension');

    // Analytics & Usage Reports
    Route::get('/analytics', [AdminAnalyticsController::class, 'index'])->name('analytics.index');

    // Announcement Management
    Route::get('/announcements/bot-status', [AdminAnnouncementController::class, 'botStatus'])->name('announcements.bot-status');
    Route::post('/announcements/logout-bot', [AdminAnnouncementController::class, 'logoutBot'])->name('announcements.logout-bot');
    Route::post('/announcements/toggle-bot-power', [AdminAnnouncementController::class, 'toggleBotPower'])->name('announcements.toggle-bot-power');
    Route::resource('announcements', AdminAnnouncementController::class);
    Route::patch('/announcements/{announcement}/toggle', [AdminAnnouncementController::class, 'toggleStatus'])->name('announcements.toggle');
    Route::post('/announcements/{announcement}/send-whatsapp', [AdminAnnouncementController::class, 'sendWhatsApp'])->name('announcements.send-whatsapp');
    Route::get('/announcements/{announcement}/whatsapp-logs', [AdminAnnouncementController::class, 'whatsAppLogs'])->name('announcements.whatsapp-logs');

    // Website Settings & Logo / Icon / Background Login CRUD
    Route::get('/settings', [AdminSettingController::class, 'index'])->name('settings.index');
    Route::post('/settings/logo', [AdminSettingController::class, 'updateLogo'])->name('settings.logo.update');
    Route::delete('/settings/logo', [AdminSettingController::class, 'destroyLogo'])->name('settings.logo.destroy');
    Route::post('/settings/icon', [AdminSettingController::class, 'updateIcon'])->name('settings.icon.update');
    Route::delete('/settings/icon', [AdminSettingController::class, 'destroyIcon'])->name('settings.icon.destroy');
    Route::post('/settings/login-bg', [AdminSettingController::class, 'updateLoginBg'])->name('settings.login-bg.update');
    Route::delete('/settings/login-bg', [AdminSettingController::class, 'destroyLoginBg'])->name('settings.login-bg.destroy');

    // WhatsApp Gateway Multi-Session Management
    Route::get('/whatsapp-gateway', [AdminWhatsAppGatewayController::class, 'index'])->name('whatsapp-gateway.index');
    Route::get('/whatsapp-gateway/logs', [AdminWhatsAppGatewayController::class, 'logs'])->name('whatsapp-gateway.logs');
    Route::get('/whatsapp-gateway/session/{sessionId}/status', [AdminWhatsAppGatewayController::class, 'sessionStatus'])->name('whatsapp-gateway.session.status');
    Route::post('/whatsapp-gateway/session/{sessionId}/start', [AdminWhatsAppGatewayController::class, 'startSession'])->name('whatsapp-gateway.session.start');
    Route::post('/whatsapp-gateway/session/{sessionId}/disconnect', [AdminWhatsAppGatewayController::class, 'disconnectSession'])->name('whatsapp-gateway.session.disconnect');
    Route::post('/whatsapp-gateway/session/{sessionId}/logout', [AdminWhatsAppGatewayController::class, 'logoutSession'])->name('whatsapp-gateway.session.logout');
    Route::post('/whatsapp-gateway/session/{sessionId}/toggle-power', [AdminWhatsAppGatewayController::class, 'togglePower'])->name('whatsapp-gateway.session.toggle-power');
    Route::post('/whatsapp-gateway/app-config/{application}', [AdminWhatsAppGatewayController::class, 'updateAppConfig'])->name('whatsapp-gateway.app-config');
    Route::post('/whatsapp-gateway/test-message', [AdminWhatsAppGatewayController::class, 'sendTestMessage'])->name('whatsapp-gateway.test-message');

    // System Error Logs (HTTP 500 & Uncaught Exceptions)
    Route::get('/error-logs', [AdminErrorLogController::class, 'index'])->name('error-logs.index');
    Route::get('/error-logs/{errorLog}', [AdminErrorLogController::class, 'show'])->name('error-logs.show');
    Route::patch('/error-logs/{errorLog}/resolve', [AdminErrorLogController::class, 'resolve'])->name('error-logs.resolve');
    Route::patch('/error-logs/{errorLog}/ignore', [AdminErrorLogController::class, 'ignore'])->name('error-logs.ignore');
    Route::patch('/error-logs/{errorLog}/unresolve', [AdminErrorLogController::class, 'unresolve'])->name('error-logs.unresolve');
    Route::post('/error-logs/batch-resolve', [AdminErrorLogController::class, 'batchResolve'])->name('error-logs.batch-resolve');
    Route::delete('/error-logs/{errorLog}', [AdminErrorLogController::class, 'destroy'])->name('error-logs.destroy');
    Route::delete('/error-logs-clear/resolved', [AdminErrorLogController::class, 'clearResolved'])->name('error-logs.clear-resolved');
    Route::post('/error-logs/trigger-test', [AdminErrorLogController::class, 'triggerTestError'])->name('error-logs.trigger-test');
});

/*
|--------------------------------------------------------------------------
| External Application SSO Simulator & Demo Routes
|--------------------------------------------------------------------------
*/
use App\Http\Controllers\Demo\ExternalAppDemoController;

Route::prefix('demo')->name('demo.')->group(function () {
    Route::get('/{appSlug?}', [ExternalAppDemoController::class, 'index'])->name('index');
    Route::get('/{appSlug}/login', [ExternalAppDemoController::class, 'loginRedirect'])->name('login');
    Route::get('/{appSlug}/callback', [ExternalAppDemoController::class, 'callback'])->name('callback');
    Route::get('/{appSlug}/logout', [ExternalAppDemoController::class, 'logout'])->name('logout');
    Route::get('/{appSlug}/health', [ExternalAppDemoController::class, 'healthCheck'])->name('health');
    Route::post('/{appSlug}/sync-user', [ExternalAppDemoController::class, 'syncUser'])->withoutMiddleware([PreventRequestForgery::class])->name('sync-user');
    Route::post('/{appSlug}/sync-password', [ExternalAppDemoController::class, 'syncPassword'])->withoutMiddleware([PreventRequestForgery::class])->name('sync-password');
});
