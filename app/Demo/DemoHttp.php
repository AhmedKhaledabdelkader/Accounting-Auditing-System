<?php

namespace App\Demo;

use App\Models\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Foundation\Testing\Concerns\InteractsWithSession;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * The full-cycle example's hands: requests through the application's own HTTP kernel, as the front end sends them (the
 * API with the signed-in user; the web forms for what has no API: the new client, the portal's uploads), each one written
 * to the run's log. CSRF is the only middleware left out (a browser sends the token; here there is no page).
 */
final class DemoHttp
{
    use InteractsWithAuthentication, InteractsWithSession, MakesHttpRequests;

    /** @var list<array{when: string, who: string, method: string, uri: string, status: int, ok: bool, note: string}> */
    public array $calls = [];

    private ?User $user = null;

    public function __construct(protected Application $app, private readonly \Closure $log)
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->withHeader('Accept-Language', 'ar');
    }

    public function as(User $user): self
    {
        $this->user = $user;
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');

        return $this;
    }

    /** Signed out (the sign-up page is for guests). */
    public function guest(): self
    {
        $this->user = null;
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();

        return $this;
    }

    public function who(): string
    {
        return $this->user ? $this->user->username : 'guest';
    }

    /** An API call (JSON). Expected statuses: anything else is logged as a failure (and returned all the same). */
    public function api(string $method, string $uri, array $data = [], array $expect = [200, 201, 202]): TestResponse
    {
        $uri = '/api/v1/'.ltrim($uri, '/');
        @set_time_limit(0);
        $response = $this->json($method, $uri, $data);
        if ($response->status() === 429) {
            sleep(5);
            $response = $this->json($method, $uri, $data);
        }

        return $this->record($method, $uri, $response, $expect);
    }

    /** An API call with files (multipart): files as field => path or field => [paths]. */
    public function upload(string $uri, array $data, array $files, array $expect = [200, 201, 202], string $method = 'POST'): TestResponse
    {
        $uri = str_starts_with($uri, '/') ? $uri : '/api/v1/'.$uri;
        $payload = $data;
        foreach ($files as $field => $paths) {
            $payload[$field] = is_array($paths) ? array_map([$this, 'file'], $paths) : $this->file($paths);
        }
        @set_time_limit(0);
        $response = $this->call($method, $uri, $payload, [], [], $this->transformHeadersToServerVars(['Accept' => str_starts_with($uri, '/api/') ? 'application/json' : 'text/html']));

        return $this->record($method, $uri, $response, $expect);
    }

    /** A web form (redirect expected): the session's errors, if any, are the failure. */
    public function form(string $method, string $uri, array $data = [], array $files = []): TestResponse
    {
        $payload = $data;
        foreach ($files as $field => $paths) {
            $payload[$field] = is_array($paths) ? array_map([$this, 'file'], $paths) : $this->file($paths);
        }
        @set_time_limit(0);
        $response = $this->call($method, $uri, $payload);
        @set_time_limit(0);
        $errors = $response->baseResponse->isRedirect() ? session('errors') : null;
        $note = $errors ? implode(' | ', $errors->all()) : '';
        $ok = $response->status() < 400 && ! $errors;
        $this->calls[] = ['when' => now()->format('H:i:s'), 'who' => $this->who(), 'method' => $method, 'uri' => $uri, 'status' => $response->status(), 'ok' => $ok, 'note' => $note];
        ($this->log)(($ok ? '  ✓ ' : '  ✗ ')."{$method} {$uri} → {$response->status()}".($note ? " ({$note})" : ''));
        session()->forget('errors');

        return $response;
    }

    private function record(string $method, string $uri, TestResponse $response, array $expect): TestResponse
    {
        // A controller's set_time_limit(300) (the readers, 2026-12-21) outlives its request in this one long process, and on
        // Windows it counts the wall clock: the example's next AI reading was cut at 300 seconds. The command has no limit.
        @set_time_limit(0);
        $ok = in_array($response->status(), $expect, true);
        $note = '';
        if (! $ok) {
            $json = json_decode((string) $response->getContent(), true);
            $note = is_array($json) ? mb_substr(json_encode(array_intersect_key($json, ['message' => 1, 'errors' => 1, 'code' => 1, 'blockers' => 1, 'exception' => 1, 'file' => 1, 'line' => 1]), JSON_UNESCAPED_UNICODE), 0, 700)
                : mb_substr(strip_tags((string) $response->getContent()), 0, 300);
        }
        $this->calls[] = ['when' => now()->format('H:i:s'), 'who' => $this->who(), 'method' => $method, 'uri' => $uri, 'status' => $response->status(), 'ok' => $ok, 'note' => $note];
        ($this->log)(($ok ? '  ✓ ' : '  ✗ ')."{$method} {$uri} → {$response->status()}".($note ? " {$note}" : ''));

        return $response;
    }

    /** An uploaded file from a copy (the application may move what it is given). */
    private function file(string $path): UploadedFile
    {
        $copy = sys_get_temp_dir().'/demo-'.uniqid().'-'.basename($path);
        copy($path, $copy);
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'csv' => 'text/csv',
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', default => 'application/octet-stream',
        };

        return new UploadedFile($copy, basename($path), $mime, null, true);
    }
}
