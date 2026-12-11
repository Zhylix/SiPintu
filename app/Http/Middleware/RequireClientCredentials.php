<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Membatasi endpoint server-to-server (data SIJUNA, WhatsApp gateway, status gateway)
 * hanya untuk aplikasi downstream yang terautentikasi via X-Client-ID/X-Client-Secret,
 * bukan Bearer token milik pengguna biasa.
 */
class RequireClientCredentials
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get('oauth_client_auth')) {
            return response()->json([
                'error' => 'forbidden',
                'message' => 'Endpoint ini hanya dapat diakses oleh aplikasi downstream terdaftar menggunakan X-Client-ID dan X-Client-Secret.',
            ], 403);
        }

        return $next($request);
    }
}
