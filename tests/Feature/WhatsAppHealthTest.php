<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $this->freezeTime();
    config([
        'app.url' => 'https://helpdesk.example.test',
        'services.meta_whatsapp.api_url' => 'https://graph.facebook.com/v27.0',
        'services.meta_whatsapp.waba_id' => '456',
        'services.meta_whatsapp.token' => 'waba-token',
        'services.meta_whatsapp.health' => ['token' => 'monitor-token', 'app_id' => '123', 'app_token' => 'app-token', 'expected_url' => null],
    ]);
    Http::preventStrayRequests();
});

test('monitor token is required before querying Meta', function () {
    Http::fake();
    $this->getJson('/api/health/whatsapp')->assertUnauthorized();
    $this->getJson('/api/health/whatsapp', ['Authorization' => 'Bearer app-token'])->assertUnauthorized();
    config(['services.meta_whatsapp.health.token' => null]);
    $this->getJson('/api/health/whatsapp')->assertNotFound();
    Http::assertNothingSent();
});

test('health reports callback drift, missing subscriptions and failed checks', function ($appUrl, $fields, $override, $wabaStatus, $expectedStatus, $expectedCheck, $expectedResult) {
    $expectedUrl = 'https://helpdesk.example.test/api/webhook/whatsapp';
    Http::fake([
        'https://graph.facebook.com/v27.0/123/subscriptions' => Http::response(['data' => [[
            'object' => 'whatsapp_business_account', 'active' => true,
            'callback_url' => $appUrl ?: $expectedUrl, 'fields' => $fields,
        ]]]),
        'https://graph.facebook.com/v27.0/456/subscribed_apps' => Http::response($wabaStatus === 200 ? [
            'data' => $override === false ? [] : [[
                'whatsapp_business_api_data' => ['id' => '123'], 'override_callback_uri' => $override,
            ]],
        ] : ['error' => ['message' => 'private Meta error']], $wabaStatus),
    ]);

    $headers = ['Authorization' => 'Bearer monitor-token'];
    $response = $this->getJson('/api/health/whatsapp', $headers)->assertStatus($expectedStatus)
        ->assertJsonPath('status', $expectedStatus === 200 ? 'ok' : 'error')
        ->assertJsonPath('checks.application', 'ok')
        ->assertJsonPath('checks.database', 'ok')
        ->assertJsonPath('checks.cache', 'ok')
        ->assertJsonPath('checks.'.$expectedCheck, $expectedResult)
        ->assertJsonStructure(['checked_at'])
        ->assertDontSee('private Meta error');
    $this->getJson('/api/health/whatsapp', $headers)->assertExactJson($response->json());
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/subscriptions') && $request->hasHeader('Authorization', 'Bearer app-token'));
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/subscribed_apps') && $request->hasHeader('Authorization', 'Bearer waba-token'));
})->with([
    'healthy' => [null, [['name' => 'messages']], null, 200, 200, 'effective_webhook_url', 'ok'],
    'old app URL' => ['https://old.example.test/webhook', ['messages'], null, 200, 503, 'webhook_url', 'mismatch'],
    'old WABA override' => [null, ['messages'], 'https://old.example.test/webhook', 200, 503, 'effective_webhook_url', 'mismatch'],
    'no WABA subscription' => [null, ['messages'], false, 200, 503, 'waba_subscription', 'missing'],
    'no messages field' => [null, [], null, 200, 503, 'messages_subscription', 'missing'],
    'WABA API rejects token' => [null, ['messages'], null, 403, 503, 'waba_subscription', 'check_failed'],
]);

test('database failure still returns WhatsApp status in the same response', function () {
    Cache::put('health:whatsapp:meta', ['checked_at' => now()->toIso8601String(), 'checks' => ['webhook_url' => 'ok']], 60);
    DB::shouldReceive('select')->once()->with('select 1')->andThrow(new RuntimeException('private database error'));

    $this->getJson('/api/health/whatsapp', ['Authorization' => 'Bearer monitor-token'])->assertStatus(503)
        ->assertJsonPath('checks.database', 'check_failed')
        ->assertJsonPath('checks.webhook_url', 'ok')
        ->assertDontSee('private database error');
});

test('cache failure is reported without calling Meta', function () {
    Http::fake();
    RateLimiter::getFacadeRoot();
    Cache::shouldReceive('get')->once()->with('health:whatsapp:meta')->andThrow(new RuntimeException('private cache error'));

    $this->getJson('/api/health/whatsapp', ['Authorization' => 'Bearer monitor-token'])->assertStatus(503)
        ->assertJsonPath('checks.cache', 'check_failed')
        ->assertJsonPath('checks.database', 'ok')
        ->assertJsonPath('checks.webhook_url', 'check_failed')
        ->assertDontSee('private cache error');
    Http::assertNothingSent();
});
