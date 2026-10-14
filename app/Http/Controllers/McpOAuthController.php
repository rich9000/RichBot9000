<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\McpConnection;
use App\Models\McpServer;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpConnectionService;
use App\Services\Tools\McpServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class McpOAuthController extends Controller
{
    public static function issuer(): string
    {
        return rtrim((string) url('/'), '/');
    }

    public static function resourceUrl(): string
    {
        return url('/mcp');
    }

    public static function cors(HttpResponse $response): HttpResponse
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, MCP-Protocol-Version, Last-Event-ID');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS, DELETE');
        $response->headers->set('Access-Control-Expose-Headers', 'WWW-Authenticate, MCP-Session-Id');

        return $response;
    }

    public static function challenge(string $error = 'invalid_token', string $description = 'Authentication required.'): HttpResponse
    {
        $metadata = url('/.well-known/oauth-protected-resource');
        $header = 'Bearer realm="RichBot MCP", resource_metadata="'.$metadata.'", error="'.$error.'", error_description="'.str_replace(['\\', '"'], ['\\\\', '\\"'], $description).'"';

        return self::cors(response()->json([
            'error' => $error,
            'error_description' => $description,
        ], 401))->header('WWW-Authenticate', $header);
    }

    public function preflight()
    {
        return self::cors(response('', 204));
    }

    public function protectedResource()
    {
        return self::cors(response()->json([
            'resource' => self::resourceUrl(),
            'authorization_servers' => [self::issuer()],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => ['mcp'],
            'resource_signing_alg_values_supported' => [],
        ]));
    }

    public function authorizationServer()
    {
        return self::cors(response()->json([
            'issuer' => self::issuer(),
            'authorization_endpoint' => url('/mcp/oauth/authorize'),
            'token_endpoint' => url('/mcp/oauth/token'),
            'registration_endpoint' => url('/mcp/oauth/register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token', 'password'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256', 'plain'],
            'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => ['mcp'],
        ]));
    }

    public function register(Request $request)
    {
        $redirectUris = $request->input('redirect_uris', []);
        if (! is_array($redirectUris)) {
            $redirectUris = [$redirectUris];
        }
        $redirectUris = array_values(array_filter(array_map('strval', $redirectUris)));
        foreach ($redirectUris as $uri) {
            $this->assertSafeRedirectUri($uri);
        }

        $clientId = (string) Str::uuid();
        Cache::put('mcp_oauth_client:'.$clientId, [
            'redirect_uris' => $redirectUris,
            'client_name' => $request->input('client_name', 'mcp-client'),
            'token_endpoint_auth_method' => 'none',
        ], now()->addYear());

        return self::cors(response()->json([
            'client_id' => $clientId,
            'client_id_issued_at' => time(),
            'client_secret_expires_at' => 0,
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ], 201));
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);
        $user = $this->findUserByLogin($validated['username']);
        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return self::cors(response()->json(['message' => 'Invalid username or password'], 401));
        }
        $user->load('roles');
        $token = $user->createToken('mcp-oauth-session')->plainTextToken;

        return self::cors(response()->json([
            'message' => 'Login successful',
            'token' => $token,
            'user' => $user,
        ]));
    }

    public function token(Request $request, McpServerService $servers)
    {
        $grant = $request->input('grant_type');
        if ($grant === 'password') {
            return $this->passwordGrant($request, $servers);
        }
        if ($grant === 'refresh_token') {
            return $this->refresh($request);
        }

        $validated = $request->validate([
            'grant_type' => 'required|in:authorization_code',
            'code' => 'required|string',
            'redirect_uri' => 'nullable|string',
            'code_verifier' => 'nullable|string',
            'resource' => 'nullable',
            'client_id' => 'nullable|string',
        ]);

        $payload = Cache::pull('mcp_oauth_code:'.$validated['code']);
        if (! $payload) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }
        if (! empty($payload['redirect_uri']) && ! empty($validated['redirect_uri']) && $payload['redirect_uri'] !== $validated['redirect_uri']) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }
        if (! $this->verifyPkce($payload, $validated['code_verifier'] ?? null)) {
            return self::cors(response()->json(['error' => 'invalid_grant', 'error_description' => 'PKCE verification failed'], 400));
        }

        $user = User::find($payload['user_id']);
        if (! $user) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }

        $server = null;
        if (! empty($payload['server_id'])) {
            $server = McpServer::find($payload['server_id']);
        } elseif (! empty($payload['assistant_id'])) {
            $assistant = Assistant::find($payload['assistant_id']);
            if ($assistant && CatalogAccess::mayUseAssistant($user, $assistant)) {
                $server = $servers->ensureForAssistant($user, $assistant);
            }
        }
        if (! $server || ! CatalogAccess::mayUseMcpServer($user, $server)) {
            return self::cors(response()->json(['error' => 'invalid_scope'], 400));
        }

        return $this->issueAccessToken($user, $server);
    }

    public function outboundCallback(Request $request, McpConnectionService $service)
    {
        $code = $request->query('code');
        $state = $request->query('state');
        $id = cache()->pull('mcp_oauth_outbound:'.$state);
        if (! $code || ! $id) {
            abort(400, 'Invalid OAuth state.');
        }

        $connection = McpConnection::findOrFail($id);
        $service->storeAuthorizationCode($connection, $code, url('/api/me/mcp-connections/oauth/callback'));
        try {
            $service->sync($connection);
        } catch (\Throwable $e) {
            // still connected
        }

        return redirect('/app/tools?mcp=connected');
    }

    public function adminOutboundCallback(Request $request, McpConnectionService $service)
    {
        $code = $request->query('code');
        $state = $request->query('state');
        $id = cache()->pull('mcp_oauth_outbound:'.$state);
        if (! $code || ! $id) {
            abort(400, 'Invalid OAuth state.');
        }
        $connection = McpConnection::findOrFail($id);
        $service->storeAuthorizationCode($connection, $code, url('/api/admin/mcp-connections/oauth/callback'));
        try {
            $service->sync($connection);
        } catch (\Throwable $e) {
        }

        return redirect('/app/admin/tool-groups?mcp=connected');
    }

    private function passwordGrant(Request $request, McpServerService $servers)
    {
        $validated = $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
            'scope' => 'nullable|string',
        ]);
        $user = $this->findUserByLogin($validated['username']);
        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return self::cors(response()->json(['error' => 'invalid_grant', 'error_description' => 'Invalid username or password'], 400));
        }

        $server = $this->serverFromScope($user, $validated['scope'] ?? '', $servers);
        if (! $server) {
            return self::cors(response()->json([
                'error' => 'invalid_scope',
                'error_description' => 'Pass scope=mcp:server:{id} for the MCP server you own.',
            ], 400));
        }

        return $this->issueAccessToken($user, $server);
    }

    private function issueAccessToken(User $user, McpServer $server)
    {
        $token = $user->createToken('mcp-oauth-server-'.$server->id, ['mcp:server:'.$server->id]);
        $refresh = bin2hex(random_bytes(32));
        Cache::put('mcp_oauth_refresh:'.$refresh, [
            'user_id' => $user->id,
            'server_id' => $server->id,
        ], now()->addDays(30));

        return self::cors(response()->json([
            'access_token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_in' => 60 * 60 * 24 * 30,
            'refresh_token' => $refresh,
            'scope' => 'mcp:server:'.$server->id,
        ]));
    }

    private function refresh(Request $request)
    {
        $refresh = $request->input('refresh_token');
        if ($refresh) {
            $payload = Cache::pull('mcp_oauth_refresh:'.$refresh);
            if ($payload) {
                $user = User::find($payload['user_id'] ?? 0);
                $server = McpServer::find($payload['server_id'] ?? 0);
                if ($user && $server) {
                    return $this->issueAccessToken($user, $server);
                }
            }
        }

        $tokenValue = $request->input('access_token');
        if (! $tokenValue) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }
        $pat = PersonalAccessToken::findToken($tokenValue);
        if (! $pat || ! $pat->tokenable instanceof User) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }
        $serverId = $this->idFromAbility($pat->abilities ?? [], 'mcp:server:');
        if (! $serverId) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }
        $server = McpServer::find($serverId);
        if (! $server) {
            return self::cors(response()->json(['error' => 'invalid_grant'], 400));
        }

        return $this->issueAccessToken($pat->tokenable, $server);
    }

    private function findUserByLogin(string $login): ?User
    {
        return User::query()
            ->where('email', $login)
            ->orWhere('username', $login)
            ->first();
    }

    private function serverFromScope(User $user, string $scope, McpServerService $servers): ?McpServer
    {
        $serverId = $this->idFromAbility(preg_split('/\s+/', $scope) ?: [], 'mcp:server:');
        if ($serverId) {
            $server = McpServer::find($serverId);

            return $server && CatalogAccess::mayUseMcpServer($user, $server) ? $server : null;
        }
        $assistantId = $this->idFromAbility(preg_split('/\s+/', $scope) ?: [], 'mcp:assistant:');
        if ($assistantId) {
            $assistant = Assistant::find($assistantId);
            if ($assistant && CatalogAccess::mayUseAssistant($user, $assistant)) {
                return $servers->ensureForAssistant($user, $assistant);
            }
        }
        $owned = McpServer::query()->where('user_id', $user->id)->where('status', 'active')->get();
        if ($owned->count() === 1) {
            return $owned->first();
        }

        return null;
    }

    /**
     * @param  array<int, string>  $abilities
     */
    private function idFromAbility(array $abilities, string $prefix): ?int
    {
        foreach ($abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, $prefix)) {
                $id = (int) substr($ability, strlen($prefix));

                return $id > 0 ? $id : null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function verifyPkce(array $payload, ?string $verifier): bool
    {
        $challenge = $payload['code_challenge'] ?? null;
        if (! $challenge) {
            return true;
        }
        if (! $verifier) {
            return false;
        }
        $method = strtolower((string) ($payload['code_challenge_method'] ?? 'plain'));
        if ($method === 's256') {
            $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            return hash_equals($challenge, $computed);
        }

        return hash_equals($challenge, $verifier);
    }

    public function assertSafeRedirectUri(string $uri): void
    {
        $parts = parse_url($uri);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($local && in_array($scheme, ['http', 'https'], true)) {
            return;
        }
        if ($scheme === 'https' && $host !== '') {
            return;
        }

        abort(400, 'redirect_uri must be HTTPS or localhost.');
    }
}
