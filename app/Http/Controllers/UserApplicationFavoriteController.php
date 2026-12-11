<?php

namespace App\Http\Controllers;

use App\Models\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UserApplicationFavoriteController extends Controller
{
    public function toggleFavorite(Request $request, Application $application)
    {
        $user = Auth::user();

        // Hanya aplikasi aktif yang boleh diakses pengguna yang dapat difavoritkan
        if ($application->status !== 'active' || ! $user->canAccessApplication($application)) {
            abort(403, 'Anda tidak memiliki akses ke aplikasi ini.');
        }

        if ($user->hasFavorited($application)) {
            $user->favoriteApplications()->detach($application->id);
            $isFavorited = false;
            $message = "Aplikasi '{$application->name}' dihapus dari daftar favorit.";
        } else {
            $user->favoriteApplications()->attach($application->id);
            $isFavorited = true;
            $message = "Aplikasi '{$application->name}' ditambahkan ke daftar favorit.";
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'is_favorited' => $isFavorited,
                'message' => $message,
                'application' => [
                    'id' => $application->id,
                    'name' => $application->name,
                    'description' => $application->description ?? 'Aplikasi terintegrasi dengan Gateway SiPintu.',
                    'category_name' => $application->category?->name ?? 'Umum',
                    'favorite_toggle_url' => route('applications.favorite.toggle', $application),
                    'authorize_url' => route('oauth.authorize', [
                        'client_id' => $application->client_id,
                        'redirect_uri' => trim(explode(',', (string) $application->redirect_uri)[0]),
                        'response_type' => 'code',
                        'scope' => 'openid profile email',
                    ]),
                ],
            ]);
        }

        return back()->with('success', $message);
    }
}
