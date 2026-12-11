<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Models\OAuthAccessToken;
use App\Models\SyncLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class AdminDashboardController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        $stats = Cache::remember('admin_dashboard_stats', 30, function () {
            // Satu query GROUP BY menggantikan 6 query count terpisah ke tabel users
            $roleCounts = User::query()
                ->selectRaw('role, COUNT(*) as total')
                ->groupBy('role')
                ->pluck('total', 'role');

            $appCounts = Application::query()
                ->selectRaw('COUNT(*) as total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active_total', ['active'])
                ->first();

            return [
                'total_users' => (int) $roleCounts->sum(),
                'students_count' => (int) ($roleCounts['student'] ?? 0),
                'alumni_count' => (int) ($roleCounts['alumni'] ?? 0),
                'teachers_count' => (int) ($roleCounts['teacher'] ?? 0),
                'dudi_count' => (int) ($roleCounts['dudi'] ?? 0),
                'admin_count' => (int) ($roleCounts['admin'] ?? 0),
                'applications_count' => (int) ($appCounts->total ?? 0),
                'active_apps_count' => (int) ($appCounts->active_total ?? 0),
                'sso_tokens_count' => OAuthAccessToken::where('revoked', false)->count(),
            ];
        });

        $latestAuditLogs = AuditLog::with('user')->latest()->limit(10)->get();
        $latestSync = SyncLog::latest()->first();

        // Applications registered in Gateway for admin management view
        $registeredApps = Application::with(['roles', 'category'])->get();

        // Active applications for user catalog view
        $appQuery = Application::with(['roles', 'category'])->where('status', 'active');
        if (request()->filled('search')) {
            $search = trim(request('search'));
            $appQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }
        if (request()->filled('category') && request('category') !== 'all') {
            $appQuery->where('category_id', request('category'));
        }
        $applications = $appQuery->get();

        $favoriteAppIds = $user ? $user->favoriteApplications()->pluck('applications.id')->toArray() : [];
        $favoriteApps = $applications->whereIn('id', $favoriteAppIds);

        $unresolvedErrorsCount = ErrorLog::unresolvedCount();
        $recentErrorLogs = ErrorLog::with('user')->latest('last_seen_at')->take(5)->get();

        return view('admin.dashboard', compact(
            'user',
            'stats',
            'latestAuditLogs',
            'latestSync',
            'registeredApps',
            'applications',
            'favoriteAppIds',
            'favoriteApps',
            'unresolvedErrorsCount',
            'recentErrorLogs'
        ));
    }

    public function apps()
    {
        $user = Auth::user();

        $appQuery = Application::with(['roles', 'category'])->where('status', 'active');
        if (request()->filled('search')) {
            $search = trim(request('search'));
            $appQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }
        if (request()->filled('category') && request('category') !== 'all') {
            $appQuery->where('category_id', request('category'));
        }
        $applications = $appQuery->get();

        $favoriteAppIds = $user ? $user->favoriteApplications()->pluck('applications.id')->toArray() : [];

        return view('admin.apps', compact('user', 'applications', 'favoriteAppIds'));
    }
}
