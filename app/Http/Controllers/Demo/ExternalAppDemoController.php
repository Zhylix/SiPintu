<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Models\Application;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ExternalAppDemoController extends Controller
{
    /**
     * Simulate opening external application (e.g., Aplikasi PKL) directly
     */
    public function index(Request $request, string $appSlug = 'pkl')
    {
        $app = $this->getDemoApplication($appSlug);
        $localSession = session()->get("demo_session_{$appSlug}");

        return view('demo.external_app', [
            'appSlug' => $appSlug,
            'app' => $app,
            'localSession' => $localSession,
            'activeStep' => $request->query('step', 1),
        ]);
    }

    /**
     * External App initiates redirect to Gateway OAuth SSO (/oauth/authorize)
     */
    public function loginRedirect(Request $request, string $appSlug = 'pkl'): RedirectResponse
    {
        $app = $this->getDemoApplication($appSlug);
        $state = Str::random(16);
        session()->put("demo_state_{$appSlug}", $state);

        $callbackUrl = trim(explode(',', (string) $app->redirect_uri)[0]) ?: route('demo.callback', ['appSlug' => $appSlug]);

        $gatewayAuthorizeUrl = route('oauth.authorize', [
            'client_id' => $app->client_id,
            'redirect_uri' => $callbackUrl,
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => $state,
        ]);

        return redirect()->away($gatewayAuthorizeUrl);
    }

    /**
     * External App handles Callback from Gateway SSO (/demo/{appSlug}/callback?code=...&state=...)
     */
    public function callback(Request $request, string $appSlug = 'pkl')
    {
        $code = $request->query('code');
        $state = $request->query('state');
        $error = $request->query('error');

        $app = $this->getDemoApplication($appSlug);
        $localSession = session()->get("demo_session_{$appSlug}");

        if ($error) {
            return view('demo.external_app', [
                'appSlug' => $appSlug,
                'app' => $app,
                'localSession' => $localSession,
                'error' => "SSO Authentication Failed: {$error}",
            ]);
        }

        // Validasi parameter state (anti login-CSRF) terhadap state yang disimpan saat loginRedirect()
        $expectedState = session()->pull("demo_state_{$appSlug}");
        if (! $expectedState || ! is_string($state) || ! hash_equals((string) $expectedState, $state)) {
            return view('demo.external_app', [
                'appSlug' => $appSlug,
                'app' => $app,
                'localSession' => $localSession,
                'error' => 'SSO Authentication Failed: parameter state tidak valid atau sudah kedaluwarsa.',
            ]);
        }

        // 1. Exchange authorization code for tokens via POST /oauth/token
        try {
            $callbackUrl = trim(explode(',', (string) $app->redirect_uri)[0]) ?: route('demo.callback', ['appSlug' => $appSlug]);

            $tokenResponse = Http::post(route('oauth.token'), [
                'grant_type' => 'authorization_code',
                'client_id' => $app->client_id,
                'client_secret' => 'secret_'.$appSlug.'_12345', // Loaded from app client config
                'code' => $code,
                'redirect_uri' => $callbackUrl,
            ]);

            if (! $tokenResponse->successful()) {
                return view('demo.external_app', [
                    'appSlug' => $appSlug,
                    'app' => $app,
                    'localSession' => $localSession,
                    'error' => 'Token Exchange Failed: '.$tokenResponse->body(),
                ]);
            }

            $tokenData = $tokenResponse->json();
            $accessToken = $tokenData['access_token'];

            // 2. Fetch User Identity & Enriched SIJUNA Profile from Gateway API GET /api/v1/user/profile
            $userResponse = Http::withToken($accessToken)
                ->get(route('api.v1.user.profile'));

            if (! $userResponse->successful()) {
                return view('demo.external_app', [
                    'appSlug' => $appSlug,
                    'app' => $app,
                    'localSession' => $localSession,
                    'error' => 'User Profile Fetch Failed: '.$userResponse->body(),
                ]);
            }

            $userData = $userResponse->json();

            // 3. Demo Fetch SIJUNA Data via Gateway Proxy API (GET /api/v1/sijuna/students)
            $studentsResponse = Http::withToken($accessToken)
                ->get(route('api.v1.sijuna.students'));

            $sijunaStudentsData = $studentsResponse->successful() ? $studentsResponse->json() : null;

            // 4. Establish External App Local Session with Synced Password & Policy
            $newSession = [
                'user' => $userData,
                'synced_password' => $userData['password'] ?? ($userData['password_hash'] ?? null),
                'password_policy' => $userData['password_change_policy'] ?? 'MUST_CHANGE_IN_SIPINTU_ONLY',
                'can_change_password_externally' => $userData['can_change_password_externally'] ?? false,
                'sijuna_students' => $sijunaStudentsData,
                'tokens' => $tokenData,
                'logged_in_at' => now()->toDateTimeString(),
            ];
            session()->put("demo_session_{$appSlug}", $newSession);

            $primaryRole = is_array($userData['roles'] ?? null) ? implode(', ', $userData['roles']) : ($userData['role'] ?? $userData['user_type'] ?? 'user');

            return redirect()->route('demo.index', ['appSlug' => $appSlug])
                ->with('success', "Berhasil! Terhubung sebagai {$userData['name']} ({$primaryRole}) - Data SIJUNA terhubung via Gateway Proxy.");

        } catch (Exception $e) {
            return view('demo.external_app', [
                'appSlug' => $appSlug,
                'app' => $app,
                'localSession' => $localSession,
                'error' => 'Gateway SSO Error: '.$e->getMessage(),
            ]);
        }
    }

    /**
     * External App Logout (clears local session)
     */
    public function logout(Request $request, string $appSlug = 'pkl'): RedirectResponse
    {
        session()->forget("demo_session_{$appSlug}");

        return redirect()->route('demo.index', ['appSlug' => $appSlug])
            ->with('info', "Session lokal Aplikasi {$appSlug} telah ditutup.");
    }

    /**
     * Mock health check endpoint for monitoring
     */
    public function healthCheck()
    {
        return response()->json([
            'status' => 'UP',
            'timestamp' => now()->toIso8601String(),
            'service' => 'External App Service Simulator',
        ]);
    }

    /**
     * Webhook simulator: Handles real-time user data sync from SiPintu Gateway
     */
    public function syncUser(Request $request, string $appSlug = 'pkl')
    {
        $app = $this->getDemoApplication($appSlug);
        $userData = $request->input('user');
        $previous = $request->input('previous', []);
        $changedFields = $request->input('changed_fields', []);

        if (! $userData) {
            return response()->json([
                'status' => 'error',
                'message' => 'User payload missing in sync request',
            ], 400);
        }

        // Verify HMAC signature if present
        $signature = $request->header('X-SiPintu-Signature');
        if ($signature && $app->client_secret) {
            $expected = hash_hmac('sha256', $request->getContent(), $app->client_secret);
            if (! hash_equals($expected, $signature)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid webhook signature.',
                ], 401);
            }
        }

        // Update active demo session if the synced user is currently logged into the demo app
        $localSession = session()->get("demo_session_{$appSlug}");
        if ($localSession && isset($localSession['user'])) {
            $sessionEmail = $localSession['user']['email'] ?? null;
            $sessionId = $localSession['user']['id'] ?? null;

            $matches = false;
            if ($sessionId && (string) $sessionId === (string) ($userData['id'] ?? null)) {
                $matches = true;
            } elseif ($sessionEmail && ($sessionEmail === ($userData['email'] ?? null) || $sessionEmail === ($previous['email'] ?? null))) {
                $matches = true;
            }

            if ($matches) {
                foreach ($userData as $k => $v) {
                    $localSession['user'][$k] = $v;
                }
                if (isset($userData['password'])) {
                    $localSession['synced_password'] = $userData['password'];
                }
                $localSession['last_webhook_synced_at'] = now()->toDateTimeString();
                $localSession['last_synced_fields'] = $changedFields;
                session()->put("demo_session_{$appSlug}", $localSession);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Demo app ({$appSlug}) user successfully synchronized.",
            'user' => [
                'email' => $userData['email'] ?? null,
                'name' => $userData['name'] ?? null,
            ],
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Webhook simulator: Handles legacy sync-password webhook
     */
    public function syncPassword(Request $request, string $appSlug = 'pkl')
    {
        $app = $this->getDemoApplication($appSlug);
        $email = $request->input('email');
        $password = $request->input('password') ?? $request->input('password_hash');

        $localSession = session()->get("demo_session_{$appSlug}");
        if ($localSession && isset($localSession['user']) && $localSession['user']['email'] === $email) {
            $localSession['synced_password'] = $password;
            $localSession['last_webhook_synced_at'] = now()->toDateTimeString();
            session()->put("demo_session_{$appSlug}", $localSession);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Demo app ({$appSlug}) password successfully synchronized.",
            'email' => $email,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    protected function getDemoApplication(string $appSlug): Application
    {
        $app = Application::where('slug', "aplikasi-{$appSlug}")
            ->orWhere('slug', $appSlug)
            ->first();

        if (! $app) {
            $app = Application::first() ?? new Application([
                'name' => 'Aplikasi '.strtoupper($appSlug).' Eksternal',
                'client_id' => "app_{$appSlug}_client",
                'base_url' => url("/demo/{$appSlug}"),
                'status' => 'active',
            ]);
        }

        return $app;
    }
}
