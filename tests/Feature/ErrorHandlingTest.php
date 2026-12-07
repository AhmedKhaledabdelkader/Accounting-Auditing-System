<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ErrorHandlingTest extends TestCase
{
    private const URL = '/api/v1/classify/trial-balance';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_missing_file_returns_422_with_validation_errors(): void
    {
        $this->postJson(self::URL)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file' => 'The file field is required.']);
    }

    public function test_missing_file_returns_json_422_even_without_accept_header(): void
    {
        $this->post(self::URL)
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors('file');
    }

    public function test_non_file_value_returns_422(): void
    {
        $this->postJson(self::URL, ['file' => 'not-a-file'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_wrong_file_type_returns_422(): void
    {
        $this->postJson(self::URL, ['file' => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_file_over_10mb_returns_422(): void
    {
        $this->postJson(self::URL, ['file' => UploadedFile::fake()->create('big.xlsx', 10241)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_wrong_http_method_returns_405_not_500(): void
    {
        $this->getJson(self::URL)->assertStatus(405);
    }

    public function test_unknown_route_returns_json_404(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertStatus(404)
            ->assertExactJson(['status' => 'error', 'code' => 'route_not_found', 'message' => 'Route not found']);
    }

    public function test_unexpected_exception_shows_its_message_only_while_debugging(): void
    {
        Route::get('/api/_boom', fn () => throw new RuntimeException('boom'));
        config(['app.debug' => true]);

        $this->getJson('/api/_boom')
            ->assertStatus(500)
            ->assertExactJson(['status' => 'error', 'message' => 'boom']);
    }

    public function test_unexpected_exception_without_debugging_returns_a_reference_not_its_text(): void
    {
        Route::middleware('api')->get('/api/_boom', fn () => throw new RuntimeException('SQLSTATE secret path /var/www'));
        config(['app.debug' => false]);

        $response = $this->getJson('/api/_boom', ['Accept-Language' => 'ar'])->assertStatus(500)->assertJsonPath('status', 'error');
        $message = $response->json('message');
        $this->assertStringNotContainsString('SQLSTATE', $message);
        $this->assertStringContainsString('رقم المرجع', $message);
        $this->assertMatchesRegularExpression('/[0-9A-F]{10}$/', $message);
    }

    public function test_every_answer_carries_the_security_headers(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");

        $page = $this->get('/login');
        $page->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertFalse($page->headers->has('Strict-Transport-Security'));   // http here; set over https only
    }

    public function test_too_many_requests_return_429_in_the_callers_language(): void
    {
        config(['security.api_per_minute' => 2]);
        Route::middleware(['api', 'throttle:api'])->get('/api/v1/_ping', fn () => ['ok' => true]);

        $this->getJson('/api/v1/_ping')->assertOk();
        $this->getJson('/api/v1/_ping')->assertOk();
        $this->getJson('/api/v1/_ping', ['Accept-Language' => 'ar'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'تجاوزت عدد الطلبات'));
    }

    public function test_uploads_are_limited_per_office_and_other_calls_are_not(): void
    {
        config(['security.uploads_per_minute' => 1, 'security.api_per_minute' => 1000]);
        Route::middleware(['api', 'throttle:api', 'throttle:uploads'])->post('/api/v1/_upload', fn () => ['ok' => true]);

        $file = fn () => UploadedFile::fake()->create('report.pdf', 10, 'application/pdf');
        $this->postJson('/api/v1/_upload', ['file' => $file()])->assertOk();
        $this->postJson('/api/v1/_upload', ['file' => $file()])->assertStatus(429)->assertHeader('Retry-After');
        $this->postJson('/api/v1/_upload', ['note' => 'no file'])->assertOk();   // no file: not counted
    }

    public function test_the_same_request_on_the_same_thing_runs_once_at_a_time(): void
    {
        // BK-44: while one holds the lock (a request still running), the second is refused and nothing of it is done.
        Route::middleware(['api', 'once'])->post('/api/v1/_once/{id}', fn () => ['ok' => true])->name('test.once');
        $held = \Illuminate\Support\Facades\Cache::lock(sha1('one-at-a-time:test.once:7'), 60);
        $this->assertTrue($held->get());

        $this->postJson('/api/v1/_once/7', [], ['Accept-Language' => 'ar'])->assertStatus(409)->assertJsonPath('message', __('security.busy', [], 'ar'));
        $this->postJson('/api/v1/_once/8')->assertOk();   // another item: free
        $held->release();
        $this->postJson('/api/v1/_once/7')->assertOk();
        $this->postJson('/api/v1/_once/7')->assertOk();   // released after each request
    }
}
