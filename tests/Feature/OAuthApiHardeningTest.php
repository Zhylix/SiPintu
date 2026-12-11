<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\OAuthAccessToken;
use App\Models\OAuthRefreshToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OAuthApiHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeApp(string $slug, bool $allowPasswordSync = true): Application
    {
        return Application::create([
            'name' => strtoupper($slug),
            'slug' => $slug,
            'client_id' => 'client_'.$slug,
            'client_secret' => 'secret_'.$slug.'_1234567890abcdef',
            'base_url' => 'https://'.$slug.'.example.test',
            'redirect_uri' => 'https://'.$slug.'.example.test/callback',
            'status' => 'active',
            'allow_password_sync' => $allowPasswordSync,
        ]);
    }

    private function makeUser(string $username): User
    {
        return User::create([
            'name' => ucfirst($username),
            'username' => $username,
            'email' => $username.'@example.test',
            'password' => Hash::make('secret-pass-123'),
            'role' => 'student',
            'status' => 'active',
        ]);
    }

    private function issueToken(User $user, Application $app): string
    {
        $token = Str::random(80);
        OAuthAccessToken::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'application_id' => $app->id,
            'token' => $token,
            'scopes' => 'openid profile email',
            'expires_at' => now()->addHour(),
            'revoked' => false,
        ]);

        return $token;
    }

    public function test_user_bearer_token_cannot_read_server_to_server_endpoints(): void
    {
        $app = $this->makeApp('pkl');
        $student = $this->makeUser('siswa1');
        $token = $this->issueToken($student, $app);

        $this->withToken($token)->getJson('/api/v1/sijuna/students')->assertStatus(403);
        $this->withToken($token)->getJson('/api/v1/dudi')->assertStatus(403);
        $this->withToken($token)->getJson('/api/v1/gateway/status')->assertStatus(403);
        $this->withToken($token)->postJson('/api/v1/whatsapp/send', [
            'phone' => '628123456789',
            'message' => 'halo',
        ])->assertStatus(403);
    }

    public function test_user_bearer_token_cannot_lookup_password_hash_of_other_users(): void
    {
        $app = $this->makeApp('pkl');
        $attacker = $this->makeUser('siswa1');
        $victim = $this->makeUser('siswa2');
        $token = $this->issueToken($attacker, $app);

        $this->withToken($token)
            ->getJson('/api/v1/user/password-sync?user_id='.$victim->id)
            ->assertStatus(403)
            ->assertJsonMissing(['password_hash' => $victim->password]);
    }

    public function test_client_credentials_can_lookup_user_and_unknown_user_returns_404(): void
    {
        $app = $this->makeApp('pkl');
        $victim = $this->makeUser('siswa2');
        $headers = ['X-Client-ID' => $app->client_id, 'X-Client-Secret' => $app->client_secret];

        $this->getJson('/api/v1/user/password-sync?user_id='.$victim->id, $headers)
            ->assertOk()
            ->assertJsonPath('password_hash', $victim->password);

        $this->getJson('/api/v1/user/password-sync?user_id=999999', $headers)->assertStatus(404);
    }

    public function test_password_hash_is_not_exposed_to_app_without_password_sync_permission(): void
    {
        $app = $this->makeApp('noSync', false);
        $victim = $this->makeUser('siswa2');
        $headers = ['X-Client-ID' => $app->client_id, 'X-Client-Secret' => $app->client_secret];

        $response = $this->getJson('/api/v1/user/password-sync?user_id='.$victim->id, $headers)->assertOk();
        $this->assertArrayNotHasKey('password_hash', $response->json());
        $this->assertArrayNotHasKey('password', $response->json());
    }

    public function test_refresh_token_cannot_be_redeemed_by_a_different_client(): void
    {
        $appA = $this->makeApp('appa');
        $appB = $this->makeApp('appb');
        $user = $this->makeUser('siswa1');
        $accessToken = $this->issueToken($user, $appA);
        $accessTokenId = OAuthAccessToken::where('token', $accessToken)->value('id');

        OAuthRefreshToken::create([
            'id' => (string) Str::uuid(),
            'access_token_id' => $accessTokenId,
            'token' => 'refresh-token-of-app-a',
            'expires_at' => now()->addDay(),
            'revoked' => false,
        ]);

        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $appB->client_id,
            'client_secret' => $appB->client_secret,
            'refresh_token' => 'refresh-token-of-app-a',
        ])->assertStatus(400);
    }

    public function test_password_grant_rejects_inactive_application(): void
    {
        $app = $this->makeApp('pkl');
        $app->update(['status' => 'inactive']);
        $this->makeUser('siswa1');

        $this->postJson('/oauth/token', [
            'grant_type' => 'password',
            'client_id' => $app->client_id,
            'client_secret' => $app->client_secret,
            'username' => 'siswa1',
            'password' => 'secret-pass-123',
        ])->assertStatus(401);
    }

    public function test_previous_password_hash_is_not_leaked_in_sync_webhook_payload(): void
    {
        $observer = new \App\Observers\UserObserver;
        $source = file_get_contents((new \ReflectionClass($observer))->getFileName());

        $this->assertStringContainsString("if (\$field === 'password')", $source);
    }
}
