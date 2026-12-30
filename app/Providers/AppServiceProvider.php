<?php

namespace App\Providers;

use App\Repositories\Contracts\AccountClassifierRepositoryInterface;
use App\Repositories\Contracts\TaxonomyMapperRepositoryInterface;
use App\Repositories\Contracts\TaxonomyRepositoryInterface;
use App\Repositories\Eloquents\AccountClassifierRepository;
use App\Repositories\Eloquents\TaxonomyMapperRepository;
use App\Repositories\Eloquents\TaxonomyRepository;
use App\Jobs\ClassifyTrialBalance;
use App\Support\Heartbeat;
use App\Support\Taxonomy\TaxonomyRules;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Queue;
use App\Support\Llm\AnthropicDriver;
use App\Support\Llm\ClassifierDriver;
use App\Support\Llm\GeminiDriver;
use App\Support\Llm\OpenAiDriver;
use App\Support\Llm\LlmTransport;
use App\Support\Llm\UsageMeter;
use Illuminate\Queue\Events\WorkerStarting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
          // Dusk adds /_dusk/login/{id}: a sign-in as anyone, with no password. Not discovered (composer.json): its routes exist
          // only under the browser tests, elsewhere only its commands.
          if (class_exists(\Laravel\Dusk\DuskServiceProvider::class)) {
              $this->app->environment('testing') ? $this->app->register(\Laravel\Dusk\DuskServiceProvider::class)
                  : ($this->app->runningInConsole() && $this->commands([\Laravel\Dusk\Console\DuskCommand::class, \Laravel\Dusk\Console\ChromeDriverCommand::class]));
          }
       
          $this->app->bind(AccountClassifierRepositoryInterface::class, AccountClassifierRepository::class);
          // Read once per request or queued job (scoped: a worker reads the tables again for each job).
          $this->app->scoped(TaxonomyRepository::class);
          $this->app->alias(TaxonomyRepository::class, TaxonomyRepositoryInterface::class);
          $this->app->singleton(TaxonomyRules::class);
          $this->app->bind(TaxonomyMapperRepositoryInterface::class, TaxonomyMapperRepository::class);
          $this->app->singleton(Heartbeat::class);
          $this->app->singleton(UsageMeter::class);
          // The mailer of one accountant's mailbox (MailSender): built from the SMTP settings they entered; a test binds its own.
          $this->app->bind('portal.mailer', fn ($app, array $p) => \Illuminate\Support\Facades\Mail::build($p['config']));
          // The IMAP connection of one mailbox (ReplyFetcher): a test binds a fake that gives it messages.
          $this->app->bind('portal.imap', fn ($app, array $p) => new \App\Support\Mail\ImapMailbox(\App\Services\Portal\ReplyFetcher::hostOf($p['account']), $p['account']->imap_port ?: 993, $p['account']->username, $p['account']->password));
          $this->app->singleton(LlmTransport::class);
          // One per request or job: where it keeps the AI's answers on a PDF is shared by its classifier and extractor.
          $this->app->scoped(\App\Services\Statements\PriorPdf\Llm::class);
          // The only place that knows which AI provider runs (CLASSIFIER_PROVIDER): each driver gets its own config only.
          $this->app->bind(ClassifierDriver::class, function ($app) {
              // Provider::name()/model(): the classifier's, or the PDF reading's own while it runs (Provider::during).
              $provider = \App\Support\Llm\Provider::name();
              $config   = array_filter(['model' => \App\Support\Llm\Provider::model()]) + config("classification.providers.{$provider}", []);

              // Metered: every call checked against the user's monthly limit and recorded (MeteredDriver, AiBudget).
              return new \App\Support\Llm\MeteredDriver(match ($provider) {
                  'anthropic' => new AnthropicDriver($app->make(LlmTransport::class), $config),
                  'gemini'    => new GeminiDriver($app->make(LlmTransport::class), $config),
                  'openai'    => new OpenAiDriver($app->make(LlmTransport::class), $config),
                  default     => throw new RuntimeException("Unknown CLASSIFIER_PROVIDER [{$provider}]. Use one of: anthropic, gemini, openai."),
              });
          });
    }



    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Permissions (config/permissions.php) come from the user's role; an inactive user has none.
        \App\Http\Middleware\SetLocaleFromHeader::rememberDefault(config('app.locale'));

        // BK-16: debugging never runs in production (it shows exceptions, queries and paths): off, and said in the log.
        if ($this->app->environment('production') && config('app.debug')) {
            config(['app.debug' => false]);
            \Illuminate\Support\Facades\Log::warning(__('security.debug_in_production', [], 'en'));
        }
        Gate::before(fn (User $user, string $ability) => in_array($ability, Role::catalogue(), true) ? $user->hasPermission($ability) : null);

        // The API's limits (BK-37): requests a minute per user (else per address), uploads a minute per office; over them a
        // 429 in the caller's language with Retry-After (config/security.php).
        $tooMany = fn (string $key) => fn (\Illuminate\Http\Request $request, array $headers) => response()->json(
            ['message' => __("security.{$key}", ['seconds' => (int) ($headers['Retry-After'] ?? 60)], \App\Http\Middleware\SetLocaleFromHeader::localeOf($request))], 429, $headers);
        \Illuminate\Support\Facades\RateLimiter::for('api', fn (\Illuminate\Http\Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(max(1, (int) config('security.api_per_minute')))
            ->by($request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip())->response($tooMany('too_many_requests')));
        \Illuminate\Support\Facades\RateLimiter::for('uploads', fn (\Illuminate\Http\Request $request) => $request->allFiles() === [] ? \Illuminate\Cache\RateLimiting\Limit::none()
            : \Illuminate\Cache\RateLimiting\Limit::perMinute(max(1, (int) config('security.uploads_per_minute')))
                ->by('office:'.($request->user()?->office_id ?? 'ip:'.$request->ip()))->response($tooMany('too_many_uploads')));

        // The config rules follow the taxonomy's renames and added sub classes (TaxonomyRules): on every page and API call,
        // every command but the framework's own (migrations, caches: the tables may not exist yet), and every queued job.
        if (! $this->app->runningInConsole()) {
            $this->app->booted(fn () => $this->app->make(TaxonomyRules::class)->apply());
        }
        Event::listen(CommandStarting::class, function (CommandStarting $event) {
            if ($event->command !== null && ! preg_match('/^(migrate|db|schema|config|cache|optimize|package|key|vendor|queue|event|route|view|test|about|list|help|env|clear-compiled|storage|make|stub|lang|install|down|up|serve)(:|$)/', $event->command)) {
                $this->app->make(TaxonomyRules::class)->apply();
            }
        });
        Queue::before(fn () => $this->app->make(TaxonomyRules::class)->apply(reload: true));

        // A queue whose retry_after is not above the job timeout hands a long run to a second worker while the first
        // is still on it (the second then fails the run and deletes its file). Refuse to start such a worker.
        Event::listen(WorkerStarting::class, function (WorkerStarting $event) {
            $retryAfter = config("queue.connections.{$event->connectionName}.retry_after");
            if ($retryAfter !== null && (int) $retryAfter <= ClassifyTrialBalance::TIMEOUT) {
                throw new RuntimeException("Queue connection [{$event->connectionName}] has retry_after = {$retryAfter}s, not above the classification job timeout ("
                    .ClassifyTrialBalance::TIMEOUT.'s). Set DB_QUEUE_RETRY_AFTER=1900 (or higher) and restart the worker.');
            }
        });
    }
}
