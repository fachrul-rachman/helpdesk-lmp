<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

class WhatsAppHealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.meta_whatsapp.health.token');
        abort_if($token === '', 404);
        if (! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['status' => 'unauthorized'], 401, [
                'WWW-Authenticate' => 'Bearer', 'Cache-Control' => 'no-store',
            ]);
        }

        $checks = ['application' => 'ok', 'database' => 'ok', 'cache' => 'ok'];
        try {
            DB::select('select 1');
        } catch (\Exception) {
            $checks['database'] = 'check_failed';
        }

        $whatsApp = null;
        try {
            if (! RateLimiter::attempt('health:whatsapp:requests', 10, fn () => true, 60)) {
                return response()->json(['status' => 'rate_limited'], 429, [
                    'Cache-Control' => 'no-store', 'Retry-After' => RateLimiter::availableIn('health:whatsapp:requests'),
                ]);
            }
            $whatsApp = Cache::get('health:whatsapp:meta');
            if ($whatsApp === null) {
                $whatsApp = $this->checkWhatsApp();
                if (! Cache::put('health:whatsapp:meta', $whatsApp, 60)) {
                    $checks['cache'] = 'check_failed';
                }
            }
        } catch (RuntimeException) {
            $checks['cache'] = 'check_failed';
        }

        $checks += $whatsApp['checks'] ?? [
            'webhook_url' => 'check_failed', 'messages_subscription' => 'check_failed',
            'waba_subscription' => 'check_failed', 'effective_webhook_url' => 'check_failed',
        ];
        $healthy = array_diff($checks, ['ok']) === [];

        return response()->json([
            'status' => $healthy ? 'ok' : 'error',
            'checked_at' => now()->toIso8601String(),
            'whatsapp_checked_at' => $whatsApp['checked_at'] ?? null,
            'checks' => $checks,
        ], $healthy ? 200 : 503, ['Cache-Control' => 'no-store']);
    }

    private function checkWhatsApp(): array
    {
        $config = config('services.meta_whatsapp');
        $appId = (string) $config['health']['app_id'];
        $wabaId = (string) $config['waba_id'];
        $expectedUrl = $config['health']['expected_url'] ?: rtrim((string) config('app.url'), '/').'/api/webhook/whatsapp';
        $base = rtrim((string) $config['api_url'], '/');

        $subscriptions = ctype_digit($appId) ? $this->fetch("$base/$appId/subscriptions", (string) $config['health']['app_token']) : null;
        $apps = ctype_digit($wabaId) ? $this->fetch("$base/$wabaId/subscribed_apps", (string) $config['token']) : null;
        $subscription = collect($subscriptions)->firstWhere('object', 'whatsapp_business_account');
        $app = collect($apps)->first(fn (array $row) => (string) data_get($row, 'whatsapp_business_api_data.id') === $appId);
        $appUrl = data_get($subscription, 'callback_url');
        $overrideUrl = data_get($app, 'override_callback_uri');

        $checks = [
            'webhook_url' => $this->urlStatus($appUrl, $expectedUrl, $subscriptions !== null),
            'messages_subscription' => match (true) {
                $subscriptions === null => 'check_failed',
                ($subscription['active'] ?? null) !== true => 'inactive',
                ! collect($subscription['fields'] ?? [])->contains(fn ($field) => data_get($field, 'name', $field) === 'messages') => 'missing',
                default => 'ok',
            },
            'waba_subscription' => match (true) {
                $apps === null || ! ctype_digit($appId) => 'check_failed',
                $app === null => 'missing',
                default => 'ok',
            },
            'effective_webhook_url' => $this->urlStatus($overrideUrl ?: $appUrl, $expectedUrl, $app !== null && ($overrideUrl || $subscriptions !== null)),
        ];

        return [
            'checked_at' => now()->toIso8601String(),
            'checks' => $checks,
        ];
    }

    private function urlStatus(mixed $url, string $expected, bool $checked): string
    {
        return match (true) {
            ! $checked => 'check_failed',
            ! is_string($url) || $url === '' => 'missing',
            $url !== $expected => 'mismatch',
            default => 'ok',
        };
    }

    private function fetch(string $url, string $token): ?array
    {
        if ($token === '' || ! str_starts_with($url, 'https://')) {
            return null;
        }

        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()
                ->connectTimeout(2)->timeout(4)->get($url);
        } catch (ConnectionException) {
            return null;
        }

        $data = $response->json('data');

        // A partial or malformed response cannot confirm the configuration.
        if (! $response->successful() || ! is_array($data) || ! array_is_list($data)
            || $response->json('paging.next') || count(array_filter($data, 'is_array')) !== count($data)) {
            return null;
        }

        return $data;
    }
}
