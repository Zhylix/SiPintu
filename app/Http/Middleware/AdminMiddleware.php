<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->route('login')->with('error', 'Silakan login terlebih dahulu.');
        }

        $user = Auth::user();

        // Pengguna yang dinonaktifkan/ditangguhkan tidak boleh melanjutkan sesi yang sudah berjalan
        if (in_array($user->status, ['inactive', 'suspended'], true)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Akun Anda sedang dinonaktifkan atau ditangguhkan. Hubungi administrator.');
        }
        if (! $user->isAdmin() && ! $user->hasPermission('access-admin')) {
            abort(403, 'Akses Ditolak: Anda tidak memiliki hak akses ke Admin Panel Gateway.');
        }

        return $next($request);
    }
}
