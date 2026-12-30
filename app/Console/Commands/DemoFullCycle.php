<?php

namespace App\Console\Commands;

use App\Demo\DemoBook;
use App\Demo\DemoFiles;
use App\Demo\DemoHttp;
use App\Models\Company;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The full-cycle example (2026-12-21): a made-up company (DemoBook) taken through the whole system, as an office would,
 * from the client's requests to the final statements: the office and its team, the client and its portal, the documents
 * uploaded, the trial balance classified, last year's statements read, the engagement's steps (acceptance, planning,
 * materiality, risks, procedures, samples, recalculations, findings, entries, zakat, completion, the partner's review,
 * the release) and the statements issued as final. Every call goes through the application's own routes (DemoHttp).
 *
 * Runs only on its own database (`--env=demo`: database/demo.sqlite), never on the office's. Each stage keeps what it made
 * in storage/app/demo/state.json, so `--from=` starts again at a stage.
 */
class DemoFullCycle extends Command
{
    protected $signature = 'demo:full-cycle {--from= : the stage to start at} {--only= : run this stage alone} {--fresh : a new database first} {--papers= : the papers stage: only these (kind.key, comma separated)}';

    protected $description = 'Local only: the made-up company «شركة الواحة الافتراضية للتجارة» through every step of the system, to the final statements';

    public const STAGES = ['files', 'office', 'client', 'uploads', 'review_uploads', 'acceptance', 'classify', 'report', 'prior_pdf', 'prior_save', 'statements', 'planning', 'memo', 'requirements', 'papers', 'sampling', 'journals', 'adjustments', 'zakat', 'procedures', 'findings', 'completion', 'partner', 'final'];

    private DemoHttp $http;

    private array $state = [];

    private string $dir;

    public function handle(): int
    {
        $db = (string) config('database.connections.'.config('database.default').'.database');
        if (config('database.default') !== 'sqlite' || ! str_ends_with(str_replace('\\', '/', $db), 'database/demo.sqlite')) {
            $this->error('Runs only on its own database: php artisan demo:full-cycle --env=demo (database/demo.sqlite).');

            return self::FAILURE;
        }
        $this->dir = storage_path('app/demo');
        is_dir($this->dir) || mkdir($this->dir, 0775, true);
        if ($this->option('fresh')) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            @unlink($this->dir.'/state.json');
            $this->line('fresh database');
        }
        $this->state = is_file($this->dir.'/state.json') ? json_decode(file_get_contents($this->dir.'/state.json'), true) : [];
        $this->http = new DemoHttp(app(), fn (string $line) => $this->say($line));

        $stages = self::STAGES;
        if ($only = $this->option('only')) {
            $stages = [$only];
        } elseif ($from = $this->option('from')) {
            $stages = array_slice($stages, (int) array_search($from, $stages, true));
        }
        foreach ($stages as $stage) {
            $this->say("\n## {$stage}");
            $this->{'stage'.str_replace('_', '', ucwords($stage, '_'))}();
            file_put_contents($this->dir.'/state.json', json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $failed = array_filter($this->http->calls, fn ($c) => ! $c['ok']);
        $this->say("\n".count($this->http->calls).' calls, '.count($failed).' failed');

        return self::SUCCESS;
    }

    private function say(string $line): void
    {
        $this->line($line);
        file_put_contents($this->dir.'/log.md', $line."\n", FILE_APPEND);
    }

    private function user(string $key): User
    {
        return User::withoutGlobalScopes()->findOrFail($this->state['users'][$key]);
    }

    private function company(): Company
    {
        return Company::withoutGlobalScopes()->findOrFail($this->state['company']);
    }

    // ---------------------------------------------------------------- stages

    private function stageFiles(): void
    {
        $this->state['files'] = (new DemoFiles($this->dir.'/files'))->all();
        foreach ($this->state['files'] as $k => $p) {
            $this->say("  {$k}: ".basename($p));
        }
        $this->state['planted'] = DemoBook::planted();
    }

    /** The office, its administrator, and the team signing up and approved (auditor, manager, partner, quality reviewer). */
    private function stageOffice(): void
    {
        if (! Office::byCode('waha-demo')) {
            Artisan::call('office:create', ['code' => 'waha-demo', 'name' => 'مكتب المراجع الافتراضي محاسبون ومراجعون قانونيون', '--name-en' => 'Virtual Auditor CPA']);
            Artisan::call('users:create-admin', ['username' => 'admin', '--name' => 'مدير النظام', '--password' => 'Demo-pass-2025', '--office' => 'waha-demo']);
        }
        $office = Office::byCode('waha-demo');
        $admin = User::withoutGlobalScopes()->where('office_id', $office->id)->where('username', 'admin')->firstOrFail();
        $this->state['office'] = $office->id;
        $this->state['users']['admin'] = $admin->id;

        $team = ['auditor' => ['سالم المراجع', 3], 'senior' => ['هند المراجعة الأولى', 3], 'manager' => ['مريم مديرة المراجعة', 4], 'partner' => ['عبدالرحمن الشريك', 5], 'eqr' => ['ليلى مراجعة الجودة', 5]];
        foreach ($team as $username => [$name, $role]) {
            if (! User::withoutGlobalScopes()->where('office_id', $office->id)->where('username', $username)->exists()) {
                $this->http->guest()->form('POST', '/register', ['office_code' => 'waha-demo', 'name' => $name, 'username' => $username, 'password' => 'Demo-pass-2025', 'password_confirmation' => 'Demo-pass-2025', 'role_id' => $role]);
            }
            $u = User::withoutGlobalScopes()->where('office_id', $office->id)->where('username', $username)->first();
            if ($u === null) {
                $this->say("  ✗ {$username} did not sign up");
                continue;
            }
            $this->state['users'][$username] = $u->id;
            if ($u->status !== User::ACTIVE) {
                $this->http->as($admin)->api('PATCH', "office/users/{$u->id}", ['role_id' => $role, 'status' => User::ACTIVE]);
            }
        }
        $this->http->as($admin)->api('GET', 'office/profile');
        $profile = $this->http->as($admin)->api('GET', 'office/profile')->json();
        $this->state['office_profile_keys'] = array_keys((array) ($profile['profile'] ?? $profile));
    }

    /** The client: the person, the company, its registration and articles read by the AI, its portal login; the checklist. */
    private function stageClient(): void
    {
        $admin = $this->user('admin');
        $f = $this->state['files'];
        if (! isset($this->state['company'])) {
            $this->http->as($admin)->form('POST', '/clients', [
                'client_name' => 'أحمد سالم العتيبي', 'client_email' => 'waha-demo@example.com', 'name_ar' => DemoBook::NAME_AR, 'name_en' => DemoBook::NAME_EN,
                'period_start' => '2025-01-01', 'period_end' => '2025-12-31', 'username' => 'waha', 'password' => 'Demo-pass-2025', 'checklist' => 1,
            ], ['registration_file' => $f['registration'], 'articles_file' => $f['articles']]);
            $company = Company::withoutGlobalScopes()->where('office_id', $this->state['office'])->where('name_ar', DemoBook::NAME_AR)->first();
            if ($company === null) {
                $this->say('  ✗ the client was not created');

                return;
            }
            $this->state['company'] = $company->id;
            $this->state['users']['client'] = User::withoutGlobalScopes()->where('company_id', $company->id)->value('id');
        }
        $c = $this->company()->fresh();
        $this->say('  company: cr='.($c->cr_number ?? '-').' period='.$c->period_start.'..'.$c->period_end.' partners='.json_encode($c->profile['articles']['partners'] ?? null, JSON_UNESCAPED_UNICODE));
        $shown = $this->http->as($admin)->api('GET', "clients/{$c->id}")->json();
        $this->state['client_keys'] = array_keys((array) $shown);
    }

    /** What the client uploads in the portal, by the request's number in the checklist (DemoBook's files). */
    private const UPLOADS = [
        1 => ['trial_balance'], 8 => ['customers'], 10 => ['ageing'], 11 => ['ecl_policy'], 14 => ['prepaid'], 29 => ['register'], 35 => ['register'], 45 => ['suppliers'],
        60 => ['sales'], 65 => ['payroll'], 67 => ['registration'], 68 => ['articles'], 81 => ['prior_statements'], 82 => ['employees'],
        85 => ['register'], 88 => ['prepaid'], 90 => ['ageing'], 92 => ['ecl_policy'], 93 => ['payroll'],
    ];

    /** What the company doesn't have: the client says so in the portal. */
    private const NOT_APPLICABLE = [13, 26, 27, 28, 37, 38, 39, 48, 49, 50];

    /** The client signs in to the portal: uploads each document to its request, says which ones don't apply. */
    private function stageUploads(): void
    {
        $client = $this->user('client');
        $admin = $this->user('admin');
        $c = $this->company();
        $requests = collect($this->http->as($admin)->api('GET', "clients/{$c->id}/requests?year=2025")->json('requests'))->keyBy('number');
        foreach (self::UPLOADS as $n => $keys) {
            $r = $requests[$n] ?? null;
            if ($r === null || in_array($r['status'], ['accepted', 'uploaded'], true)) {
                continue;
            }
            $this->http->as($client)->form('POST', "/portal/requests/{$r['id']}/files", [], ['files' => array_map(fn ($k) => $this->state['files'][$k], $keys)]);
        }
        foreach (self::NOT_APPLICABLE as $n) {
            if (($r = $requests[$n] ?? null) && $r['status'] === 'pending') {
                $this->http->as($client)->form('POST', "/portal/requests/{$r['id']}/declare", ['not_applicable' => 1]);
            }
        }
        $after = collect($this->http->as($admin)->api('GET', "clients/{$c->id}/requests?year=2025")->json('requests'))->keyBy('number');
        foreach (array_unique([...array_keys(self::UPLOADS), ...self::NOT_APPLICABLE]) as $n) {
            $r = $after[$n];
            $this->say("  #{$n} {$r['status']}".($r['note'] ? ' — '.mb_substr($r['note'], 0, 160) : '').' files='.count($r['files']));
        }
        $this->state['requests'] = $after->map(fn ($r) => ['id' => $r['id'], 'status' => $r['status']])->all();
    }

    /** The accountant goes over what the client sent: accepts what is right (and what the AI left uploaded). */
    private function stageReviewUploads(): void
    {
        $admin = $this->user('admin');
        $c = $this->company();
        $requests = collect($this->http->as($admin)->api('GET', "clients/{$c->id}/requests?year=2025")->json('requests'))->keyBy('number');
        foreach ($requests as $n => $r) {
            if ($r['status'] === 'uploaded') {
                $this->http->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted']);
            }
        }
        // The register the AI sent back from «الأصول المهلكة دفترياً»: it lists them (net book value nil); the accountant
        // accepts it with a note.
        if (($r = $requests[35] ?? null) && $r['status'] === 'returned') {
            $this->http->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted', 'note' => 'سجل الأصول يبين الأصول المهلكة بالكامل (صافي القيمة الدفترية صفر).']);
        }
        $by = collect($this->http->api('GET', "clients/{$c->id}/requests?year=2025")->json('requests'))->countBy('status');
        $this->say('  statuses: '.json_encode($by));
        $messages = $this->http->api('GET', "clients/{$c->id}/messages")->json();
        file_put_contents($this->dir.'/messages.json', json_encode($messages, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** The engagement file as the server says it: each step's status, and what stops it. */
    private function engagement(string $title = 'engagement'): array
    {
        $c = $this->company();
        $e = $this->http->as($this->user('admin'))->api('GET', "clients/{$c->id}/engagement?year=2025")->json();
        file_put_contents($this->dir.'/engagement.json', json_encode($e, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $steps = $e['steps'] ?? [];
        $line = [];
        foreach ($steps as $k => $st) {
            $key = is_array($st) ? ($st['step_key'] ?? $k) : $k;
            $line[] = $key.'='.(is_array($st) ? ($st['status'] ?? '?').(! empty($st['locked']) ? '🔒' : '') : $st);
        }
        $this->say("  [{$title}] ".implode(' ', $line));

        return $e;
    }

    private function sign(string $step, string $who, string $role): void
    {
        $c = $this->company();
        $this->http->as($this->user($who))->api('POST', "clients/{$c->id}/engagement/steps/{$step}/sign", ['year' => 2025, 'role' => $role]);
    }

    /**
     * Acceptance and continuance (ISA 210/220): the team, the fee, the partner's questions (the office prepares the
     * statements too: a self-review threat, accepted with safeguards; a quality reviewer), each member's independence.
     */
    private function stageAcceptance(): void
    {
        $c = $this->company();
        $u = fn ($k) => $this->user($k)->id;
        $this->http->as($this->user('admin'))->api('PUT', "clients/{$c->id}/team", ['year' => 2025, 'members' => [
            ['user_id' => $u('auditor'), 'team_role' => 'preparer'], ['user_id' => $u('senior'), 'team_role' => 'preparer'],
            ['user_id' => $u('manager'), 'team_role' => 'reviewer'], ['user_id' => $u('partner'), 'team_role' => 'partner'],
        ]]);
        $this->http->as($this->user('partner'))->api('PUT', "clients/{$c->id}/fee", ['year' => 2025, 'fee' => 45000, 'budget_hours' => 180,
            'rates' => ['preparer' => 150, 'reviewer' => 300, 'partner' => 600]]);
        $acceptance = $this->http->api('GET', "clients/{$c->id}/acceptance-review?year=2025")->json();
        file_put_contents($this->dir.'/acceptance.json', json_encode($acceptance, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $answers = ['Q1' => 'no', 'Q2' => 'yes', 'Q3' => 'no', 'Q4' => 'no', 'Q5' => 'no', 'Q6' => 'yes', 'Q7' => 'yes', 'Q8' => 'no', 'Q9' => 'no', 'Q10' => 'no', 'Q11' => 'yes'];
        $notes = ['Q7' => 'يعد المكتب القوائم المالية من ميزان المراجعة المعتمد من الإدارة: تهديد مراجعة ذاتية.'];
        $this->http->api('PUT', "clients/{$c->id}/acceptance-review", ['year' => 2025,
            'answers' => collect($answers)->map(fn ($a, $q) => ['answer' => $a] + (isset($notes[$q]) ? ['note' => $notes[$q]] : []))->all(),
            'decision' => 'accept_with_safeguards',
            'safeguards' => 'يعد القوائم فريق مستقل عن فريق المراجعة، وتعتمد الإدارة القوائم وتقر بمسؤوليتها عنها، ويراجع الملف مراجع جودة.',
            'predecessor' => ['name' => 'مكتب المراجع الافتراضي (نفس المكتب - استمرار)', 'date' => '2025-12-01', 'response' => 'ارتباط مستمر: راجعنا قوائم 2024 وأبدينا رأياً غير معدل.'],
            'eqr' => ['required' => true, 'reason' => 'سياسة المكتب: مراجعة جودة لكل ارتباط يعد فيه المكتب القوائم المالية.', 'user_id' => $u('eqr')]]);
        foreach (['auditor', 'senior', 'manager', 'partner', 'eqr'] as $who) {
            $this->http->as($this->user($who))->api('POST', "clients/{$c->id}/acceptance-review/declaration", ['year' => 2025, 'independent' => true]);
        }
        $after = $this->http->as($this->user('partner'))->api('GET', "clients/{$c->id}/acceptance-review?year=2025")->json();
        $this->say('  acceptance: risk='.json_encode($after['risk'] ?? $after['paper']['risk'] ?? null).' decision='.json_encode($after['paper']['decision'] ?? $after['decision'] ?? null));
        $this->sign('independence', 'auditor', 'prepared');
        $this->sign('independence', 'manager', 'reviewed');
        $this->sign('acceptance', 'senior', 'prepared');
        $this->sign('acceptance', 'manager', 'reviewed');
        $this->engagement('after acceptance');
    }

    /** The client's request by its number in the checklist. */
    private function request(int $number): array
    {
        $c = $this->company();

        return collect($this->http->as($this->user('admin'))->api('GET', "clients/{$c->id}/requests?year=2025")->json('requests'))->firstWhere('number', $number);
    }

    /** The trial balance the client uploaded, classified (the AI reads the columns and suggests each account's class). */
    private function stageClassify(): void
    {
        $c = $this->company();
        $tb = $this->request(1)['files'][0]['id'];
        $job = $this->http->as($this->user('auditor'))->api('POST', 'classify/jobs', ['client_file_id' => $tb, 'company_id' => $c->id])->json();
        $id = $job['id'];
        for ($i = 0; $i < 60; $i++) {
            $job = $this->http->api('GET', "classify/jobs/{$id}")->json();
            if (! in_array($job['status'], ['queued', 'running'], true)) {
                break;
            }
            sleep(5);
        }
        if ($job['status'] === 'needs_confirmation') {
            $this->say('  needs confirmation: '.json_encode($job['confirmation']['issues'] ?? [], JSON_UNESCAPED_UNICODE));
            $st = $job['confirmation']['structure'];
            $this->http->api('POST', "classify/jobs/{$id}/structure", ['header_rows' => $st['header_rows'], 'first_data_row' => $st['first_data_row'], 'columns' => $st['columns'], 'acknowledge_doubts' => true]);
            $job = $this->http->api('GET', "classify/jobs/{$id}")->json();
        }
        $this->state['run'] = $id;
        $this->say("  run {$id}: {$job['status']} provider={$job['provider']} model={$job['model']} cost=".json_encode($job['cost'] ?? null));
        $rows = $job['result']['data'] ?? [];
        file_put_contents($this->dir.'/classification.json', json_encode($job['result'] ?? $job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ($rows as $r) {
            $this->say(sprintf('  %s %s | %s / %s%s', $r['account_number'] ?? '', $r['account_name'] ?? '', $r['main_class'] ?? '-', $r['sub_class'] ?? '-', ! empty($r['needs_review']) ? ' ⚠ review' : ''));
        }
        $this->say('  meta: '.json_encode(array_intersect_key($job['result']['meta'] ?? [], ['total' => 1, 'needs_review' => 1, 'balance' => 1, 'warnings' => 1]), JSON_UNESCAPED_UNICODE));

        // The accountant's corrections: the sales staff's pay and the delivery costs are selling and distribution expenses
        // (as last year's statements show them); then the run's answers are remembered for the next files.
        $fix = ['6201' => 'رواتب ومزايا موظفي المبيعات', '6203' => 'مصروفات نقل وتوزيع'];
        $corrections = [];
        foreach ($rows as $r) {
            if (isset($fix[$r['account_number'] ?? '']) && ($r['sub_class'] ?? null) !== $fix[$r['account_number']]) {
                $corrections[] = ['row' => $r['row'], 'sub_class' => $fix[$r['account_number']]];
            }
        }
        if ($corrections !== []) {
            $done = $this->http->api('POST', "classify/jobs/{$id}/corrections", ['corrections' => $corrections])->json();
            $this->say('  corrected: '.json_encode(array_intersect_key((array) $done, ['corrected' => 1, 'remembered' => 1, 'not_remembered' => 1]), JSON_UNESCAPED_UNICODE));
        }
        $this->http->as($this->user('manager'))->api('POST', "classify/jobs/{$id}/memory", []);
    }

    private function report(): array
    {
        return $this->http->as($this->user('auditor'))->api('GET', "financial-reports/{$this->state['report']}")->json();
    }

    /** The financial statements of the year, made from the classified trial balance. */
    private function stageReport(): void
    {
        $c = $this->company();
        $r = $this->http->as($this->user('auditor'))->api('POST', 'financial-reports', ['classification_run_id' => $this->state['run'], 'company_id' => $c->id,
            'period_start' => '2025-01-01', 'period_end' => '2025-12-31'])->json();
        $this->state['report'] = $r['id'] ?? $r['report']['id'] ?? null;
        $this->say('  report '.$this->state['report'].' keys='.implode(',', array_slice(array_keys($r), 0, 30)));
    }

    /** Last year's issued statements (the PDF the client uploaded): the AI finds the pages and copies them, PHP reads them. */
    private function stagePriorPdf(): void
    {
        $id = $this->state['report'];
        // A newer copy of the PDF (the example's file made again): the office uploads it to the request itself.
        $local = $this->state['files']['prior_statements'];
        if (($this->state['prior_md5'] ?? null) !== md5_file($local)) {
            if (isset($this->state['prior_md5'])) {
                $r = $this->request(81);
                $this->http->as($this->user('admin'))->form('POST', "/clients/{$this->state['company']}/requests/{$r['id']}/files", [], ['files' => [$local]]);
            }
            $this->state['prior_md5'] = md5_file($local);
        }
        $file = collect($this->request(81)['files'])->last(fn ($f) => ($f['review']['status'] ?? $f['ai']['status'] ?? null) !== 'superseded') ?? collect($this->request(81)['files'])->last();
        $this->http->as($this->user('auditor'))->api('POST', "financial-reports/{$id}/prior-year/statements-file", ['client_file_id' => $file['id']]);
        $upload = null;
        for ($i = 0; $i < 120; $i++) {
            $upload = $this->report()['comparative']['upload'] ?? null;
            if (! in_array($upload['status'] ?? null, ['locating', 'reading'], true)) {
                break;
            }
            sleep(5);
        }
        $this->say('  upload: status='.($upload['status'] ?? '-').' pages_total='.($upload['pages_total'] ?? '-').' found='.json_encode($upload['found'] ?? null).' cost='.json_encode($upload['cost_usd'] ?? null));
        if (($upload['status'] ?? null) === 'pages') {
            $kinds = array_map(fn ($p) => array_intersect_key($p, array_flip(['page', 'kind', 'rotation', 'printed_page', 'notes'])), $upload['page_kinds'] ?? []);
            $this->say('  pages: '.implode(' ', array_map(fn ($p) => $p['page'].':'.$p['kind'], $kinds)));
            $this->http->api('PUT', "financial-reports/{$id}/prior-year/statements-file/pages", ['page_kinds' => $kinds]);
            for ($i = 0; $i < 180; $i++) {
                $upload = $this->report()['comparative']['upload'] ?? null;
                if (! in_array($upload['status'] ?? null, ['locating', 'reading'], true)) {
                    break;
                }
                sleep(5);
            }
        }
        file_put_contents($this->dir.'/prior-upload.json', json_encode($upload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->say('  read: status='.($upload['status'] ?? '-').' issues='.count($upload['issues'] ?? []).' cost='.json_encode($upload['cost_usd'] ?? null));
        foreach (array_slice($upload['issues'] ?? [], 0, 30) as $issue) {
            $this->say('   - '.json_encode($issue, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * The accountant goes over the rows read: a row the file couldn't place exactly is given the line proposed when it is
     * right, a heading is ignored; then the comparatives are saved and checked against the book (DemoBook).
     */
    private function stagePriorSave(): void
    {
        $id = $this->state['report'];
        $upload = $this->report()['comparative']['upload'] ?? [];
        // Rows whose proposed line is not right (label → line): none expected now; kept for a wrong proposal to show.
        $override = [];
        $rows = [];
        foreach ($upload['blocks'] ?? [] as $b => $block) {
            foreach ($block['rows'] as $r) {
                if (in_array($r['certainty'], ['exact', 'synonym'], true)) {
                    continue;
                }
                $choice = $override[$r['label']] ?? (($r['kind'] ?? null) === 'heading' ? 'ignore' : ($r['match'] ?? 'ignore'));
                $rows["{$b}:{$r['id']}"] = $choice;
                $this->say("  choose {$block['statement']} «{$r['label']}» → {$choice} (proposed ".($r['match'] ?? '-')." {$r['certainty']})");
            }
        }
        // The changes in equity as read from the file (step 2's grid, as the page fills it from `upload.equity`).
        $equity = array_filter((array) ($upload['equity']['rows'] ?? []));
        $this->say('  changes in equity read: '.json_encode($equity, JSON_UNESCAPED_UNICODE));
        $saved = $this->http->as($this->user('auditor'))->api('PUT', "financial-reports/{$id}/prior-year", ['source' => 'statements', 'rows' => $rows]
            + ($equity === [] ? [] : ['changes_in_equity' => $equity]));
        if (! $saved->isSuccessful()) {
            $this->say('  not saved: '.json_encode($saved->json('errors') ?? $saved->json(), JSON_UNESCAPED_UNICODE));

            return;
        }
        $this->compareComparatives();
    }

    /** The report's comparatives (2024) beside the book's: every line that differs is said. */
    private function compareComparatives(): void
    {
        $report = $this->report();
        file_put_contents($this->dir.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $book = DemoBook::sofp(2024) + array_combine(array_map(fn ($k) => "is_{$k}", array_keys(DemoBook::income(2024))), DemoBook::income(2024));
        $expect = ['sofp.ppe' => 'ppe', 'sofp.inventory' => 'inventory', 'sofp.trade_receivables' => 'receivables', 'sofp.prepayments_other_receivables' => 'prepayments',
            'sofp.due_from_related_parties' => 'due_from_rp', 'sofp.cash' => 'cash', 'sofp.share_capital' => 'capital', 'sofp.statutory_reserve' => 'reserve',
            'sofp.retained_earnings' => 'retained', 'sofp.employee_benefits' => 'eosb', 'sofp.trade_payables' => 'payables', 'sofp.accruals_other_payables' => 'accruals',
            'sofp.contract_liabilities' => 'contract_liabilities', 'sofp.due_to_related_parties' => 'due_to_rp', 'sofp.zakat_provision' => 'zakat', 'sofp.income_tax_provision' => 'tax',
            'is.revenue' => 'is_revenue', 'is.cost_of_revenue' => 'is_cost', 'is.selling_marketing' => 'is_selling', 'is.general_admin' => 'is_admin',
            'is.impairment_losses' => 'is_impairment', 'is.other_income' => 'is_other', 'is.zakat' => 'is_zakat', 'is.income_tax' => 'is_tax', 'is.net_profit' => 'is_net'];
        $prior = [];
        foreach (['financial_position', 'comprehensive_income'] as $st) {
            foreach ($report['statements'][$st]['lines'] ?? $report['statements'][$st] ?? [] as $line) {
                if (is_array($line) && isset($line['key'])) {
                    $prior[$line['key']] = $line['prior'] ?? $line['comparative'] ?? $line['amounts']['prior'] ?? null;
                }
            }
        }
        if ($prior === []) {
            $this->say('  statements keys: '.implode(',', array_keys($report['statements'] ?? $report)));

            return;
        }
        $bad = 0;
        foreach ($expect as $key => $b) {
            $got = is_array($prior[$key] ?? null) ? ($prior[$key]['amount'] ?? null) : ($prior[$key] ?? null);
            $want = abs((float) $book[$b]);
            if ($got === null || abs(abs((float) $got) - $want) > 0.5) {
                $bad++;
                $this->say("  ✗ {$key}: report ".json_encode($got)." book {$want}");
            }
        }
        $this->say('  comparatives: '.(count($expect) - $bad).'/'.count($expect).' agree with the book');
    }

    /** The trial balance row of an account, by its number (the classification run's rows). */
    private function row(string $account): int
    {
        $data = json_decode((string) file_get_contents($this->dir.'/classification.json'), true)['data'] ?? [];

        return (int) collect($data)->firstWhere('account_number', $account)['row'];
    }

    /**
     * The statements' own steps, as the accountant takes them: the company's details from last year's note, the partner's
     * current account on the related parties' line (as last year's statements show it), the customers' and suppliers'
     * reclassifications from their analyses, the movements checked against the book and confirmed, the questions answered.
     */
    private function stageStatements(): void
    {
        $id = $this->state['report'];
        $c = $this->company();
        $auditor = $this->user('auditor');
        $report = $this->report();

        // 1. The company: what last year's note states and the profile lacks (the head office), and its branch.
        $facts = (array) ($report['comparative']['company'] ?? []);
        $profile = $this->http->as($auditor)->api('GET', "companies/{$c->id}")->json();
        $profile = $profile['company'] ?? $profile;
        $patch = [];
        foreach ($facts as $field => $fact) {
            if (in_array($field, ['head_office', 'activity', 'city', 'unified_number'], true) && empty($profile[$field]) && isset($fact['value'])) {
                $patch[$field] = $fact['value'];
            }
        }
        if (empty($profile['branches'])) {
            $patch['branches'] = ['جدة'];
        }
        if ($patch !== []) {
            $this->http->as($this->user('admin'))->api('PATCH', "companies/{$c->id}", $patch);
            $this->http->as($auditor);
            $this->say('  company: '.json_encode($patch, JSON_UNESCAPED_UNICODE));
        }

        // 1b. The accounts the classification left to review, decided: the bank in credit is an overdraft (shown so),
        // the customers' advances are the contract liabilities they were classified as.
        $data = json_decode((string) file_get_contents($this->dir.'/classification.json'), true)['data'] ?? [];
        $confirm = array_values(array_map(fn ($r) => ['row' => $r['row'], 'sub_class' => $r['sub_class']], array_filter($data, fn ($r) => ! empty($r['needs_review']))));
        if ($confirm !== []) {
            $done = $this->http->as($this->user('senior'))->api('POST', "classify/jobs/{$this->state['run']}/corrections", ['corrections' => $confirm])->json();
            $this->say('  reviewed: '.json_encode(array_column($confirm, 'row')).' '.json_encode(array_intersect_key((array) $done, ['corrected' => 1, 'remembered' => 1]), JSON_UNESCAPED_UNICODE));
            $this->http->as($auditor);
        }

        // 2. The partner's current account: last year's statements show it in «مستحق إلى أطراف ذات علاقة».
        // 2b. The depreciation: last year's statements showed it within the general and administrative expenses (their cash
        // flow adds 62,000 back, no line of its own): presented as last year (check charge_presented_apart).
        // 2c. The comparability proposals (accounts on another line than last year's statements): each accepted, as the
        // accountant would after reading it (2104 «دفعات مقدمة من العملاء» back on «التزامات العقود»).
        $overrides = [
            $this->row('2401') => 'sofp.due_to_related_parties',
            $this->row('6104') => 'is.general_admin',
        ];
        foreach ((array) ($this->report()['comparative']['upload']['comparable']['proposals'] ?? []) as $p) {
            foreach ($p['accounts'] as $a) {
                $overrides[$a['row']] ??= $p['line'];
                $this->line("  comparability: {$a['name']} → {$p['label']} ({$a['amount']})");
            }
        }
        $this->http->api('PUT', "financial-reports/{$id}/account-overrides", ['overrides' => array_map(fn ($row, $line) => ['row' => $row, 'line_key' => $line], array_keys($overrides), $overrides)]);

        // 3. The customers' and suppliers' analyses: their reclassifications accepted.
        foreach ((array) ($this->report()['party_analysis']['kinds'] ?? []) as $kind => $a) {
            $this->say("  party analysis {$kind}: ".($a['status'] ?? '-').' entries='.count($a['entries'] ?? []));
            if (($a['status'] ?? null) === 'reconciled' && ($a['entries'] ?? []) !== []) {
                $this->http->as($this->user('senior'))->api('PUT', "financial-reports/{$id}/party-analysis", ['kind' => $kind, 'decision' => 'accept']);
            }
        }

        // 4. The movements: each suggestion beside the book's figure, confirmed when they agree.
        $ppe = DemoBook::ppe(2025);
        $book = ['employee_benefits.charge' => DemoBook::eosbBooked() - DemoBook::eosbAt(2024) + 8000, 'employee_benefits.paid' => 8000.0];
        foreach ($ppe as $cat => $p) {
            $book["ppe.additions.{$cat}"] = $p['additions'];
            $book["ppe.depreciation.{$cat}"] = $p['depreciation'];
            $book["ppe.disposals.{$cat}"] = $p['disposal_cost'];
            $book["ppe.acc_disposals.{$cat}"] = $p['disposal_acc'];
        }
        $decisions = [];
        foreach ($this->report()['suggestions'] ?? [] as $s) {
            if (($s['status'] ?? null) !== 'pending') {
                continue;
            }
            $want = $book[$s['key']] ?? null;
            $ok = $want === null || abs((float) $s['amount'] - $want) < 0.5;
            $this->say(sprintf('  %s %s: %s%s', $ok ? '✓' : '✗', $s['key'], number_format((float) $s['amount'], 2), $want === null ? '' : ' (book '.number_format($want, 2).')'));
            $decisions[] = $ok ? ['key' => $s['key'], 'action' => 'confirm'] : ['key' => $s['key'], 'action' => 'edit', 'amount' => $want];
        }
        if ($decisions !== []) {
            $this->http->api('POST', "financial-reports/{$id}/suggestions", ['decisions' => $decisions]);
        }

        // 5. The questions: the ones only the accountant answers, and every suggestion reviewed and accepted.
        $own = ['approval.date' => '2026-03-15', 'first_application.this_period' => false, 'soce.retained_movement' => 'dividends',
            'events.subsequent' => null, 'cash_flow.overdraft_in_cash' => false];
        $intake = $this->http->api('GET', "financial-reports/{$id}/intake")->json('fields') ?? [];
        $inputs = [];
        foreach ($intake as $f) {
            if (array_key_exists($f['key'], $own)) {
                $own[$f['key']] !== null && $inputs[$f['key']] = $own[$f['key']];
            } elseif (($f['value'] ?? null) === null && ($f['default'] ?? null) !== null) {
                $inputs[$f['key']] = $f['default'];
            }
        }
        $saved = $this->http->api('PATCH', "financial-reports/{$id}/inputs", ['inputs' => $inputs]);
        if (! $saved->isSuccessful()) {
            $this->say('  inputs refused: '.json_encode($saved->json('errors'), JSON_UNESCAPED_UNICODE));
        }
        $this->say('  inputs: '.implode(', ', array_keys($inputs)));
        $this->acknowledge();
        $this->reportStatus();
    }

    /** The warnings left, each acknowledged with the reason the accountant gives (a changed run is taken as it is). */
    private function acknowledge(): void
    {
        $notes = ['run_changed' => 'التصنيف عُدّل بعد مراجعة الحسابات المعلّمة؛ القوائم مبنية على التصنيف المعتمد.',
            'rows_need_review' => 'روجعت الحسابات المعلّمة واعتُمد تصنيفها.'];
        $acks = [];
        foreach ($this->report()['checks'] ?? [] as $ch) {
            if ($ch['severity'] === 'warning' && $ch['code'] !== 'input_to_confirm') {
                $acks[] = ['key' => $ch['key'], 'note' => $notes[$ch['code']] ?? 'روجع واعتُمد.'];
            }
        }
        if ($acks !== []) {
            $this->http->as($this->user('senior'))->api('PUT', "financial-reports/{$this->state['report']}/acknowledgements", ['acknowledgements' => $acks]);
            $this->http->as($this->user('auditor'));
        }
    }

    /** Management's explanations of the year's significant changes (the analytical review, ISA 520), by line. */
    private const EXPLANATIONS = [
        'sofp.ppe' => 'إهلاك السنة 61,900 وبيع سيارة صافي قيمتها 12,000، مقابل إضافات 27,000 (أثاث وأجهزة حاسب).',
        'sofp.inventory' => 'زيادة المخزون مع نمو المبيعات 51% وتوسع الفرع في جدة.',
        'sofp.trade_receivables' => 'نمو المبيعات 51%؛ لم تكوّن الإدارة مخصصًا إضافيًا للانخفاض هذه السنة (خطر تقدير يُفحص).',
        'sofp.prepayments_other_receivables' => 'تأمين طبي مدفوع مقدمًا لسنتين (24,000) ودفعة مقدمة لمورد بعكس الطبيعة أعيد تبويبها (18,000).',
        'sofp.due_from_related_parties' => 'رصيد الشركة الشقيقة 55,000 ورصيد عميل هو الشركة الشقيقة نفسها 50,000 أعيد تبويبه إلى الأطراف ذات العلاقة.',
        'sofp.cash' => 'تحصيلات المبيعات مقابل توزيعات أرباح 80,000 وسحب على المكشوف 35,000.',
        'sofp.retained_earnings' => 'ربح السنة ناقصًا توزيعات أرباح 80,000 قررها الشركاء.',
        'sofp.trade_payables' => 'زيادة المشتريات مع نمو النشاط.',
        'sofp.bank_overdraft' => 'تسهيل سحب على المكشوف من بنك الرياض استُخدم في ديسمبر لتمويل المخزون.',
        'sofp.contract_liabilities' => 'دفعات مقدمة من العملاء، منها رصيد عميل دائن 45,000 أعيد تبويبه.',
        'is.revenue' => 'نمو المبيعات 51% بإضافة عملاء جملة جدد وافتتاح فرع جدة.',
        'is.cost_of_revenue' => 'تتبع الإيرادات؛ هامش مجمل الربح 29.5% مقابل 30% في السنة السابقة.',
        'is.selling_marketing' => 'رواتب وعمولات مندوبي المبيعات ومصروفات التوزيع زادت مع حجم المبيعات.',
        'is.general_admin' => 'زيادة رواتب الإدارة والإيجار مع فرع جدة، والإهلاك ضمنها كما في السنة السابقة.',
        'is.impairment_losses' => 'لم يُحمّل مصروف انخفاض هذه السنة؛ الإدارة ترى المخصص القائم كافيًا (يُفحص مقابل أعمار الديون).',
    ];

    /**
     * The recalculations and the prepared papers: every one the catalogue has, prepared by the system from the client's
     * documents (the AI reads them), then each result set against what the book says it must find.
     */
    private function stagePapers(): void
    {
        $c = $this->company();
        $this->http->as($this->user('senior'));
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('papers'))));
        foreach ($only === [] ? ['recalc.all', 'paper.all'] : $only as $pair) {
            [$kind, $key] = explode('.', $pair, 2);
            $this->http->api('POST', "clients/{$c->id}/prepared-papers", ['year' => 2025, 'kind' => $kind, 'key' => $key], [200, 201, 202]);
        }
        $papers = $this->http->api('GET', "clients/{$c->id}/prepared-papers?year=2025")->json('papers');
        $only !== [] && $papers = array_values(array_filter($papers, fn ($p) => in_array("{$p['kind']}.{$p['key']}", $only, true)));
        file_put_contents($this->dir.'/papers.json', json_encode($papers, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ($papers as $p) {
            $this->say("  {$p['kind']}.{$p['key']}: {$p['status']}".($p['error'] ? ' — '.mb_substr((string) $p['error'], 0, 200) : '')
                .($p['summary'] ? ' — '.mb_substr(json_encode($p['summary'], JSON_UNESCAPED_UNICODE), 0, 400) : ''));
            foreach (array_slice((array) $p['notes'], 0, 4) as $n) {
                $this->say('      · '.mb_substr(is_string($n) ? $n : json_encode($n, JSON_UNESCAPED_UNICODE), 0, 220));
            }
        }
        $recalcs = $this->http->api('GET', "clients/{$c->id}/recalculations?year=2025")->json();
        file_put_contents($this->dir.'/recalculations.json', json_encode($recalcs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->say('  expected: eosb short '.DemoBook::EOSB_UNDERSTATED.', ecl '.DemoBook::ecl().' vs 60,000 booked, prepaid insurance 12,000 vs 24,000, depreciation '.DemoBook::depreciation(2025));
    }

    /**
     * Sampling: the sales list uploaded, a sample of the revenue drawn (targeted testing: every invoice over half the
     * performance materiality, the rest by monetary-unit sampling) and one of the customers' balances (the main account,
     * by monetary units); each invoice vouched (the audited amount equals the book's) and each balance confirmed.
     */
    private function stageSampling(): void
    {
        $c = $this->company();
        $this->http->as($this->user('senior'));
        $this->http->upload("clients/{$c->id}/sampling/sales", ['year' => 2025], ['file' => $this->state['files']['sales']]);
        $view = $this->http->api('GET', "clients/{$c->id}/sampling?year=2025")->json();
        file_put_contents($this->dir.'/sampling-before.json', json_encode($view, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ((array) ($view['samples'] ?? []) as $old) {   // a run again starts over
            $this->http->api('DELETE', "clients/{$c->id}/sampling/samples/{$old['id']}?year=2025", [], [200, 204]);
        }
        $this->http->api('POST', "clients/{$c->id}/sampling/samples", ['year' => 2025, 'assurance' => 'high', 'method' => 'targeted', 'account' => 'all',
            'threshold_type' => 'pm_percent', 'threshold_value' => 50, 'remainder' => 'mus',
            'basis' => 'كل فاتورة تزيد على نصف أهمية الأداء، والباقي بالوحدة النقدية.',
            // the size asked is above the office's cap (a quarter of the invoices left): they are few, so all of them
            'cap_decision' => 'full']);
        // The customers' balances: their main account (all its sub-accounts), its entries read from the company's journal.
        $mains = (array) ($view['trial_balance_main_accounts'] ?? []);
        $receivables = collect($mains)->first(fn ($a) => preg_match('/عملاء|مدينة|مدينون/u', (string) $a['name']) === 1);
        if ($receivables !== null) {
            $this->http->upload("clients/{$c->id}/sampling/samples", ['year' => 2025, 'assurance' => 'moderate', 'method' => 'mus',
                'account' => $receivables['key'], 'basis' => 'مصادقات أرصدة العملاء.', 'cap_decision' => 'capped_with_approval',
                'cap_justification' => 'أرصدة العملاء الكبيرة مصادق عليها مباشرة وأعمارها مفحوصة في ورقة الخسائر الائتمانية؛ يكفي السقف للحركة المتبقية.'], ['statement' => (new DemoFiles($this->dir.'/files'))->journal()]);
        } else {
            $this->say('  ✗ no main account of the customers offered to sample: '.json_encode(array_column($mains, 'name'), JSON_UNESCAPED_UNICODE));
        }
        $view = $this->http->api('GET', "clients/{$c->id}/sampling?year=2025")->json();
        foreach ((array) ($view['samples'] ?? []) as $s) {
            $audited = $note = [];
            foreach ((array) ($s['items'] ?? []) as $item) {
                $i = (string) $item['index'];
                $audited[$i] = $item['amount'] ?? 0;
                $note[$i] = 'مطابق للمستندات المؤيدة.';
            }
            $this->http->api('PUT', "clients/{$c->id}/sampling/samples/{$s['id']}/results", ['year' => 2025, 'audited' => $audited, 'note' => $note]);
        }
        $view = $this->http->api('GET', "clients/{$c->id}/sampling?year=2025")->json();
        file_put_contents($this->dir.'/sampling.json', json_encode($view, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ((array) ($view['samples'] ?? []) as $s) {
            $this->say("  sample {$s['id']} {$s['account']} {$s['method']}: n=".count((array) ($s['items'] ?? []))
                .' '.mb_substr(json_encode(array_intersect_key($s, ['total' => 1, 'coverage' => 1, 'found' => 1, 'projected' => 1, 'conclusion' => 1, 'size' => 1]), JSON_UNESCAPED_UNICODE), 0, 500));
        }
    }

    /**
     * What the work found, corrected: the senior proposes the entries (end-of-service shortfall, the insurance's half not
     * yet prepaid); the client accepts them and they are posted into the adjusted trial balance; the allowance is re-measured
     * on the report (input receivables.allowance: the trial balance has no impairment account to post to); a small cut-off
     * entry the client refuses stays an uncorrected misstatement, under the materiality.
     */
    private function stageAdjustments(): void
    {
        $c = $this->company();
        $senior = $this->user('senior');
        $manager = $this->user('manager');
        $before = $this->http->as($senior)->api('GET', "clients/{$c->id}/adjustments?year=2025")->json();
        if (collect((array) ($before['entries'] ?? []))->isNotEmpty()) {
            $this->say('  entries already there: '.count($before['entries']).' (kept)');
        } else {
            // The shortfall as the recalculation found it (the office's method: the wage with all allowances), not as planted.
            $eosb = $this->recalcDifference('eosb') ?? DemoBook::EOSB_UNDERSTATED;
            $this->say('  eosb shortfall from the recalculation: '.number_format($eosb, 2).' (planted '.number_format(DemoBook::EOSB_UNDERSTATED).' + the other allowances left out of the wage)');
            $entries = [
                ['تسوية نقص مخصص مكافأة نهاية الخدمة وفق ورقة إعادة الاحتساب (نظام العمل، الأجر شاملاً البدلات)', [['6102', $eosb, 0], ['2301', 0, $eosb]], 'post'],
                ['تسوية التأمين الطبي المدفوع مقدماً: ثمانية أشهر من القسط تخص 2025', [['6106', 12000, 0], ['1404', 0, 12000]], 'post'],
                ['فاتورة مبيعات رقم 2026-0003 لبضاعة سلمت في 2 يناير 2026 قيدت في ديسمبر 2025 (قطع المبيعات)', [['4101', 3000, 0], ['1201', 0, 3000]], 'reject'],
            ];
            foreach ($entries as [$description, $lines, $then]) {
                $e = $this->http->as($senior)->api('POST', "clients/{$c->id}/adjustments/entries", ['year' => 2025, 'type' => 'adjusting', 'description' => $description,
                    'lines' => array_map(fn ($l) => ['row' => $this->row($l[0]), 'debit' => $l[1], 'credit' => $l[2]], $lines)])->json();
                if (! isset($e['id'])) {
                    continue;
                }
                if ($then === 'post') {
                    $this->http->as($manager)->api('POST', "clients/{$c->id}/adjustments/entries/{$e['id']}/move", ['action' => 'accept']);
                    $this->http->api('POST', "clients/{$c->id}/adjustments/entries/{$e['id']}/move", ['action' => 'post']);
                } else {
                    $this->http->as($manager)->api('POST', "clients/{$c->id}/adjustments/entries/{$e['id']}/move", ['action' => 'reject']);
                }
            }
        }
        // The allowance as re-measured (the ECL recalculation, the company's own rates on the ageing).
        $this->http->as($senior)->api('PATCH', "financial-reports/{$this->state['report']}/inputs", ['inputs' => ['receivables.allowance' => DemoBook::ecl()]]);
        $after = $this->http->api('GET', "clients/{$c->id}/adjustments?year=2025")->json();
        file_put_contents($this->dir.'/adjustments.json', json_encode($after, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ((array) ($after['entries'] ?? []) as $e) {
            $this->say("  entry {$e['number']} {$e['status']} {$e['total']} — ".mb_substr($e['description'], 0, 80));
        }
        foreach ((array) ($after['misstatements'] ?? $after['summary']['rows'] ?? []) as $m) {
            $this->say('  misstatement: '.mb_substr(json_encode(array_intersect_key((array) $m, ['description' => 1, 'amount' => 1, 'corrected' => 1, 'effect_pl' => 1]), JSON_UNESCAPED_UNICODE), 0, 260));
        }
        // The entries posted move the notes' movements (the year's end-of-service charge with the shortfall): the senior checks
        // each against the book and the entry, confirms it, and acknowledges the statements built anew.
        $eosbCharge = round((float) DemoBook::pl2025()['6102'] + (float) ($this->recalcDifference('eosb') ?? DemoBook::EOSB_UNDERSTATED), 2);
        $decisions = [];
        foreach ($this->report()['suggestions'] ?? [] as $s) {
            if (($s['status'] ?? null) === 'pending') {
                $want = $s['key'] === 'employee_benefits.charge' ? $eosbCharge : null;
                $ok = $want === null || abs((float) $s['amount'] - $want) < 0.5;
                $this->say(sprintf('  %s %s: %s%s', $ok ? '✓' : '✗', $s['key'], number_format((float) $s['amount'], 2), $want === null ? '' : ' (book and entry '.number_format($want, 2).')'));
                $decisions[] = $ok ? ['key' => $s['key'], 'action' => 'confirm'] : ['key' => $s['key'], 'action' => 'edit', 'amount' => $want];
            }
        }
        $decisions !== [] && $this->http->as($this->user('senior'))->api('POST', "financial-reports/{$this->state['report']}/suggestions", ['decisions' => $decisions]);
        $this->acknowledge();
        $this->reportStatus();
    }

    /**
     * Journal entries testing (ISA 240.32): the company's journal uploaded, the entries with the characteristics of fraud
     * chosen by the system, each one vouched (as expected: the documents named), and the conclusion.
     */
    private function stageJournals(): void
    {
        $c = $this->company();
        $this->http->as($this->user('senior'));
        $path = (new DemoFiles($this->dir.'/files'))->journal();
        $this->http->upload("clients/{$c->id}/journals", ['year' => 2025, 'source' => 'file'], ['file' => $path]);
        $state = $this->http->api('GET', "clients/{$c->id}/journals?year=2025")->json();
        file_put_contents($this->dir.'/journals-read.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->say('  source: '.json_encode($state['source'] ?? null, JSON_UNESCAPED_UNICODE));
        $this->say('  completeness: '.mb_substr(json_encode($state['completeness'] ?? null, JSON_UNESCAPED_UNICODE), 0, 400));
        $this->say('  criteria: '.json_encode(array_column((array) ($state['criteria'] ?? []), 'count', 'key')));
        $evidence = [
            'توزيع' => 'قرار الشركاء بتوزيع الأرباح وكشف البنك',
            'تسوية مخزون' => 'محضر جرد المخزون في 31/12/2025 (الفرق بين الدفتري والفعلي قبل التسوية)',
            'إهلاك' => 'ورقة إعادة احتساب الإهلاك',
            'نهاية الخدمة' => 'ورقة إعادة احتساب مكافأة نهاية الخدمة',
            'بيع' => 'عقد البيع وإيصال الإيداع ونقل الملكية',
            'الزكاة' => 'إيصال السداد وشهادة الزكاة',
            'شراء' => 'فواتير الموردين وسندات الاستلام',
        ];
        $results = [];
        foreach ((array) ($state['selected'] ?? []) as $e) {
            $text = (string) ($e['description'] ?? implode(' ', array_column((array) ($e['lines'] ?? []), 'description')));
            $doc = collect($evidence)->first(fn ($v, $k) => str_contains($text, $k)) ?? ($text === '' ? 'فاتورة مكتب الاستشارات عن أتعاب نوفمبر (القيد بلا بيان: ملاحظة للإدارة)' : 'كشف القيود الشهري المرحل من النظام');
            $results[(string) $e['key']] = ['result' => 'ok', 'note' => 'تم الاطلاع على المستندات المؤيدة والاعتماد.', 'evidence' => $doc];
        }
        $this->http->api('PUT', "clients/{$c->id}/journals", ['year' => 2025, 'results' => $results,
            'conclusion' => 'تم اختبار القيود المختارة بخصائص الغش (نهاية الفترة، العطلات، المبالغ المقربة، المستخدمون النادرون، القيود اليدوية) ولم تظهر قيود غير مؤيدة أو غير معتمدة. لوحظ قيد بلا بيان (أتعاب نوفمبر) وأدرج في خطاب الإدارة.']);
        $after = $this->http->api('GET', "clients/{$c->id}/journals?year=2025")->json();
        file_put_contents($this->dir.'/journals.json', json_encode($after, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ((array) ($after['selected'] ?? []) as $e) {
            $this->say("  {$e['number']} {$e['date']} {$e['total']} score={$e['score']} ".json_encode($e['why'] ?? $e['criteria'] ?? null, JSON_UNESCAPED_UNICODE).' → '.($e['result']['result'] ?? '-'));
        }
    }

    /** The planning memo (ISA 300): the work's dates and strategy; prepared by the senior, reviewed by the manager. */
    private function stageMemo(): void
    {
        $c = $this->company();
        $this->http->as($this->user('senior'))->api('PUT', "clients/{$c->id}/planning-memo", ['year' => 2025,
            'dates' => ['planning_meeting' => '2026-01-05', 'interim_visit' => '2026-01-12', 'fieldwork_start' => '2026-01-20', 'fieldwork_end' => '2026-02-20',
                'manager_review' => '2026-02-25', 'partner_review' => '2026-03-05', 'report_deadline' => '2026-03-15', 'filing_deadline' => '2026-06-30'],
            'strategy' => 'منهج أساسي (لا اعتماد على الرقابة لضعف فصل المهام): مصادقات للعملاء والموردين والبنوك والأطراف ذات العلاقة، حضور الجرد، إعادة احتساب مكافأة نهاية الخدمة والإهلاك والمدفوع مقدماً ومخصص الديون، عينات الإيرادات بالاختبار المستهدف، واختبار القيود اليدوية ونهاية السنة.',
            'experts' => 'لا حاجة لخبير؛ احتساب المكافأة وفق نظام العمل يتم داخل الفريق.',
            'communications' => 'اجتماع افتتاحي مع المدير في 5 يناير، وتقرير أسبوعي بالمستندات المطلوبة عبر بوابة العميل، واجتماع ختامي لعرض التسويات وخطاب الإدارة.',
            'other' => 'الفريق: مراجع أول، مدير، شريك التكليف، ومراجع رقابة الجودة.']);
        $this->sign('planning_memo', 'senior', 'prepared');
        $this->sign('planning_memo', 'manager', 'reviewed');
    }

    /**
     * Zakat and income tax (after the adjustments: they change the base and the profit): the calculated amounts adopted by
     * the accountant (80% Saudi share from the articles, 20% income tax), the step prepared and reviewed.
     */
    private function stageZakat(): void
    {
        $id = $this->state['report'];
        // The provisions formed in the year (end of service, the receivables' impairment) are added to the profit, what was paid of
        // them taken off: allowed when paid, not when formed. The figures as the step shows them, from the notes.
        $p = ($this->report()['zakat_tax'] ?? [])['provisions'] ?? ['formed' => 0, 'used' => 0, 'by' => []];
        $this->say('  provisions: '.json_encode($p, JSON_UNESCAPED_UNICODE));
        $this->http->as($this->user('senior'))->api('PUT', "financial-reports/{$id}/zakat-tax", ['inputs' => ['profit_deductions' => $p['used']]]);
        $this->http->api('PUT', "financial-reports/{$id}/zakat-tax", ['adopt' => ['zakat' => 'calculated', 'income_tax' => 'calculated'],
            'apply' => ['zakat' => true, 'income_tax' => true]]);
        $z = $this->report()['zakat_tax'] ?? [];
        $this->say('  adjusted profit '.json_encode($z['profit'] ?? null));
        $this->say('  zakat: base '.json_encode($z['final_base'] ?? null).' zakat '.json_encode($z['zakat']['amount'] ?? null).' income tax '.json_encode($z['income_tax']['amount'] ?? null)
            .' in statements '.json_encode($z['in_statements'] ?? null).' warnings '.json_encode($z['warnings'] ?? [], JSON_UNESCAPED_UNICODE));
        // The note's base, line by line as last year printed it, on the calculation's figures: the opening retained earnings net of
        // the year's dividends, and the provisions only as far as the calculation takes them (the deducted assets).
        $equity = array_column($z['equity']['rows'] ?? [], 'amount', 'line');
        $base = [];
        foreach ($this->report()['zakat_base']['rows'] ?? [] as $row) {
            $value = match (true) {
                str_contains($row['label'], 'المبقاة') => $equity['sofp.retained_earnings'] - $z['profit']['before_charges'],
                str_contains($row['label'], 'المخصصات') => $z['base']['non_current_liabilities'],
                str_contains($row['label'], 'أطراف') => $equity['sofp.due_to_related_parties'],
                default => null,
            };
            $value === null || $base["zakat.base.{$row['n']}"] = round($value, 2);
        }
        $base !== [] && $this->http->as($this->user('senior'))->api('PATCH', "financial-reports/{$id}/inputs", ['inputs' => $base]);
        $r = $this->report();
        $this->say('  base lines: '.implode(' | ', array_map(fn ($x) => $x['label'].' '.json_encode($x['current']['amount']), $r['zakat_base']['rows'] ?? [])));
        $this->say('  missing '.json_encode($r['missing'] ?? null, JSON_UNESCAPED_UNICODE).' zakat checks '
            .json_encode(array_values(array_filter(array_column($r['checks'] ?? [], 'code'), fn ($k) => str_starts_with($k, 'zakat')))));
        $this->sign('zakat', 'senior', 'prepared');
        $this->sign('zakat', 'manager', 'reviewed');
    }

    /** Signs every step whose work is done and that waits on a signature: prepared by the senior, reviewed by the manager. */
    private function signReady(array $only = []): void
    {
        $c = $this->company();
        $steps = $this->http->as($this->user('admin'))->api('GET', "clients/{$c->id}/engagement?year=2025")->json('steps');
        foreach ($steps as $s) {
            if (($only !== [] && ! in_array($s['step_key'], $only, true)) || $s['locked'] || ! in_array($s['status'], ['ready_for_review', 'prepared', 'in_progress'], true)
                || in_array($s['step_key'], ['partner_review', 'release', 'archive', 'independence'], true)) {
                continue;
            }
            (empty($s['prepared_by']) || ($s['reassess'] ?? false)) && $this->http->as($this->user('senior'))->api('POST', "clients/{$c->id}/engagement/steps/{$s['step_key']}/sign", ['year' => 2025, 'role' => 'prepared'], [200, 201, 422]);
            (empty($s['reviewed_by']) || ($s['reassess'] ?? false)) && $this->http->as($this->user('manager'))->api('POST', "clients/{$c->id}/engagement/steps/{$s['step_key']}/sign", ['year' => 2025, 'role' => 'reviewed'], [200, 201, 422]);
        }
    }

    /**
     * The findings the papers raised (the AI's reading of the client's documents): each decided by the senior — adjusted
     * (an entry was made), accepted (explained) or dismissed (not a finding), with why.
     */
    private function stageFindings(): void
    {
        $c = $this->company();
        $this->http->as($this->user('senior'));
        $all = $this->http->api('GET', "clients/{$c->id}/findings?year=2025")->json();
        file_put_contents($this->dir.'/findings.json', json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $list = (array) ($all['findings'] ?? $all);
        foreach ($list as $f) {
            if (! is_array($f) || ! isset($f['key'])) {
                continue;
            }
            $text = json_encode($f, JSON_UNESCAPED_UNICODE);
            [$status, $comment] = match (true) {
                (bool) preg_match('/نهاية الخدمة|eosb/u', $text) => ['adjusted', 'سُوّي بالقيد المقترح وفق ورقة إعادة الاحتساب.'],
                (bool) preg_match('/التأمين|مدفوع(ة)? مقدم|prepaid/u', $text) => ['adjusted', 'سُوّي بقيد التأمين المدفوع مقدماً.'],
                (bool) preg_match('/مخصص (ال)?ديون|الخسائر الائتمانية|ecl/u', $text) => ['adjusted', 'أعيد قياس المخصص في القوائم (107,560).'],
                default => ['accepted', 'تمت دراسته ولا يستدعي تسوية.'],
            };
            $this->http->api('PUT', "clients/{$c->id}/findings/{$f['key']}", ['year' => 2025, 'status' => $status, 'comment' => $comment]);
            $this->say("  finding {$status}: ".mb_substr((string) ($f['title'] ?? $f['text'] ?? $f['message'] ?? $f['key']), 0, 160));
        }
        $this->signReady(['papers', 'recalc', 'sampling', 'findings', 'journals', 'adjustments', 'zakat', 'requirements', 'acceptance', 'trial_balance', 'prior', 'classification']);
        $this->engagement();
    }

    /**
     * Completion (ISA 560/570/580): the program's completion area, the questions (subsequent events, going concern, the
     * management's representations), the AI's review of the statements, every step signed.
     */
    private function stageCompletion(): void
    {
        $c = $this->company();
        $senior = $this->user('senior');
        $manager = $this->user('manager');
        $area = collect($this->http->as($senior)->api('GET', "clients/{$c->id}/procedures?year=2025")->json('areas'))->firstWhere('key', 'completion');
        $status = $ref = [];
        foreach ($area['items'] as $item) {
            $status[$item['code']] = 'done';
            $ref[$item['code']] = 'WP-COM-'.$item['code'];
        }
        $this->http->api('PUT', "clients/{$c->id}/procedures/completion", ['year' => 2025, 'status' => $status, 'ref' => $ref,
            'conclusion' => 'لا أحداث لاحقة تستدعي التعديل، وأساس الاستمرارية ملائم، والتحريفات غير المصححة دون الأهمية النسبية، وخطاب الإقرارات مستلم.']);
        $r = $this->http->api('POST', "clients/{$c->id}/procedures/completion/sign", ['year' => 2025, 'role' => 'prepared'], [200, 201, 422]);
        $r->status() === 422 && $this->say('  refused completion area (prepared): '.json_encode($r->json('errors'), JSON_UNESCAPED_UNICODE));
        $r = $this->http->as($manager)->api('POST', "clients/{$c->id}/procedures/completion/sign", ['year' => 2025, 'role' => 'reviewed'], [200, 201, 422]);
        $r->status() === 422 && $this->say('  refused completion area (reviewed): '.json_encode($r->json('errors'), JSON_UNESCAPED_UNICODE));

        $this->http->as($senior)->api('PUT', "clients/{$c->id}/completion", ['year' => 2025,
            'subsequent_events' => 'none', 'subsequent_note' => 'فحص قيود يناير وفبراير 2026 ومحاضر الشركاء: لا أحداث تستدعي التعديل أو الإفصاح.', 'subsequent_to' => '2026-03-15',
            'going_concern' => 'no_doubt', 'going_concern_note' => 'أرباح السنة ورأس مال عامل موجب وتدفقات تشغيلية موجبة.',
            'representations' => 'received', 'representations_date' => '2026-03-15', 'representations_note' => 'خطاب الإقرارات موقع من المدير بتاريخ التقرير.']);

        $review = $this->http->api('POST', "financial-reports/{$this->state['report']}/ai-review", [], [200, 201, 502])->json();
        file_put_contents($this->dir.'/ai-review.json', json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach (array_slice((array) ($review['ai_review']['items'] ?? $review['ai_review']['findings'] ?? []), 0, 15) as $i) {
            $this->say('  ai review: '.mb_substr(is_string($i) ? $i : json_encode($i, JSON_UNESCAPED_UNICODE), 0, 260));
        }
        $this->reportStatus();
        $this->signReady();
        $this->signReady();   // a step unlocked by another's signature
        $this->engagement();
    }

    /**
     * The partner's review (matters seen, the EQR reviewer's clearance, the conclusion), the opinion chosen and signed, the
     * report issued.
     */
    private function stagePartner(): void
    {
        $c = $this->company();
        $partner = $this->user('partner');
        $state = $this->http->as($partner)->api('GET', "clients/{$c->id}/partner-review?year=2025")->json();
        file_put_contents($this->dir.'/partner-review.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $matters = [];
        foreach ((array) ($state['matters'] ?? []) as $m) {
            $matters[$m['key']] = ['seen' => true, 'comment' => 'اطلعت عليه وأوافق على المعالجة.'];
        }
        $matters !== [] && $this->http->api('PUT', "clients/{$c->id}/partner-review", ['year' => 2025, 'matters' => $matters]);
        $this->http->as($this->user('eqr'))->api('POST', "clients/{$c->id}/partner-review/eqr", ['year' => 2025, 'cleared' => true,
            'comment' => 'راجعت الأحكام الهامة (مخصص الديون، مكافأة نهاية الخدمة، الزكاة) والرأي، ولا ملاحظات.'], [200, 201, 403, 422]);
        $r = $this->http->as($partner)->api('POST', "clients/{$c->id}/partner-review/conclude", ['year' => 2025, 'comment' => 'الملف مكتمل والرأي غير معدل.'], [200, 201, 422, 423]);
        $r->status() >= 400 && $this->say('  refused conclude: '.mb_substr((string) $r->getContent(), 0, 600));
        // The file reviewed before the report: the findings by the manager, the partner's review prepared by the manager and
        // reviewed by the partner (the engagement quality reviewer, not of the file's team, clears it above).
        $this->signReady(['findings']);
        $this->sign('partner_review', 'manager', 'prepared');
        $this->sign('partner_review', 'partner', 'reviewed');   // the partner's approval is the release's only

        $r = $this->http->as($this->user('senior'))->api('PUT', "clients/{$c->id}/release", ['year' => 2025, 'opinion' => 'unmodified', 'framework' => 'smes',
            'governance' => 'auto', 'partner' => 0, 'report_date' => '2026-03-15'], [200, 201, 422, 423]);
        $r->status() >= 400 && $this->say('  refused release: '.mb_substr((string) $r->getContent(), 0, 600));
        $this->sign('release', 'senior', 'prepared');
        $this->sign('release', 'manager', 'reviewed');
        $this->sign('release', 'partner', 'approved');
        $r = $this->http->as($partner)->api('POST', "clients/{$c->id}/release/issue", ['year' => 2025], [200, 201, 422, 423]);
        $r->status() >= 400 && $this->say('  refused issue: '.mb_substr((string) $r->getContent(), 0, 800));
        $this->engagement();
    }

    /** The final version of the statements and its files, the letters, the auditor's report, the file closed. */
    private function stageFinal(): void
    {
        $c = $this->company();
        $id = $this->state['report'];
        $this->signReady(['statements']);
        $this->http->as($this->user('partner'));
        $v = $this->http->api('POST', "financial-reports/{$id}/versions", ['kind' => 'final'], [200, 201, 422]);
        if ($v->status() === 422) {
            $this->say('  final refused: '.mb_substr((string) $v->getContent(), 0, 1200));

            return;
        }
        $version = $v->json('version');
        is_dir($this->dir.'/issued') || mkdir($this->dir.'/issued', 0775, true);
        foreach (['pdf', 'docx', 'xlsx'] as $ext) {
            $res = $this->http->api('GET', "financial-reports/{$id}/versions/{$version}/export.{$ext}");
            file_put_contents($this->dir."/issued/statements-2025.{$ext}", (string) $res->getContent());
        }
        $res = $this->http->api('GET', "clients/{$c->id}/release/report?year=2025");
        file_put_contents($this->dir.'/issued/auditors-report-2025.docx', (string) $res->getContent());
        $res = $this->http->api('GET', "clients/{$c->id}/letters/download?year=2025");
        file_put_contents($this->dir.'/issued/letters-2025.zip', (string) $res->getContent());
        $r = $this->http->api('POST', "clients/{$c->id}/closure", ['year' => 2025], [200, 201, 422]);
        $r->status() === 422 && $this->say('  closure refused: '.mb_substr((string) $r->getContent(), 0, 800));
        // The file closed: the archive prepared by the senior, reviewed by the manager.
        $this->sign('archive', 'senior', 'prepared');
        $this->sign('archive', 'manager', 'reviewed');
        $this->engagement();
        $this->say('  issued files: '.implode(', ', array_map(fn ($f) => basename($f).' '.filesize($f), glob($this->dir.'/issued/*'))));
    }

    /**
     * The audit program's answers, by area: [code => [status, note]]; every other procedure done. What was found is an
     * exception (it goes on to the misstatements); what doesn't apply says why (a manager approves it).
     */
    private const PROCEDURES = [
        'acceptance' => ['04' => ['na', 'ليس تكليفاً أول: المكتب راجع قوائم 2024م، فلا يلزم التواصل مع مراجع سابق.']],
        'cash' => ['05' => ['done', 'لا توجد بنود معلقة في التسوية البنكية في 31/12/2025.'], '08' => ['done', 'السحب على المكشوف لدى بنك الرياض 35,000 مبوب ضمن المطلوبات المتداولة.']],
        'receivables' => [
            '06' => ['exception', 'المخصص الدفتري 60,000 بينما الخسائر المتوقعة بتطبيق نسب سياسة الشركة على أعمار الديون 107,560: نقص 47,560 (ورقة إعادة احتساب الديون المشكوك فيها).'],
            '07' => ['done', 'لا توجد ديون معدومة خلال السنة.'],
            '08' => ['done', 'رصيد مؤسسة الفجر الدائن 45,000 أعيد تبويبه إلى التزامات العقود (تحليل العملاء).'],
        ],
        'prepayments' => [
            '02' => ['exception', 'وثيقة التأمين الطبي من 1/5/2025 إلى 30/4/2026 بقسط 36,000: الجزء المقدم 12,000 (4 أشهر) والمسجل 24,000 (زيادة 12,000).'],
            '05' => ['na', 'لا توجد تأمينات مستردة أو خطابات ضمان (رد البنك على المصادقة).'],
        ],
        'inventory' => ['06' => ['na', 'لا توجد بضاعة في الطريق أو لدى الغير في 31/12/2025 حسب محضر الجرد وإقرار الإدارة.']],
        'ppe' => ['06' => ['na', 'لا توجد مشروعات تحت التنفيذ.']],
        'loans' => [
            '01' => ['na', 'لا توجد قروض أو عقود تمويل؛ التسهيل الوحيد سحب على المكشوف مصادق عليه من البنك.'],
            '03' => ['na', 'لا توجد عقود تمويل جديدة أو أقساط مسددة خلال السنة.'],
            '04' => ['na', 'لا توجد تكاليف تمويل غير العمولات البنكية.'],
            '05' => ['na', 'لا توجد قروض ذات تعهدات مالية.'],
            '06' => ['done', 'عقد إيجار المعرض سنوي يحمل على المصروفات (إيجار قصير الأجل)، ولا أصول حق استخدام.'],
        ],
        'employee_benefits' => ['02' => ['exception', 'إعادة احتساب مكافأة نهاية الخدمة وفق نظام العمل تزيد عن الرصيد الدفتري: دراسة الشركة لم تحتسب ما زاد على خمس سنوات بأجر شهر كامل، واستبعدت البدلات الأخرى من الأجر (ورقة إعادة الاحتساب).']],
        'equity' => ['05' => ['na', 'لا توجد خسائر متراكمة؛ الأرباح المبقاة دائنة.']],
    ];

    /** Whole areas that don't apply, with why. */
    private const AREAS_NA = ['investments' => 'لا توجد لدى الشركة استثمارات أو ودائع لأجل في 31/12/2025 ولا خلال السنة (رد البنك على المصادقة وميزان المراجعة).'];

    /**
     * The audit program: each area answered by the senior (as PROCEDURES says) and signed as prepared, its exceptions (a
     * procedure or an area not applicable) approved by the manager, who then signs it as reviewed. The completion area waits
     * for the end of the work (stage completion).
     */
    private function stageProcedures(): void
    {
        $c = $this->company();
        $senior = $this->user('senior');
        $manager = $this->user('manager');
        $plan = $this->http->as($senior)->api('GET', "clients/{$c->id}/procedures?year=2025")->json();
        foreach ($plan['areas'] as $area) {
            $key = $area['key'];
            if ($key === 'completion') {
                continue;
            }
            if (isset(self::AREAS_NA[$key])) {
                $this->http->api('PUT', "clients/{$c->id}/procedures/{$key}", ['year' => 2025, 'na' => true, 'na_reason' => self::AREAS_NA[$key]]);
                continue;
            }
            $status = $ref = $note = [];
            foreach ($area['items'] as $item) {
                [$st, $why] = self::PROCEDURES[$key][$item['code']] ?? ['done', null];
                $status[$item['code']] = $st;
                $ref[$item['code']] = 'WP-'.strtoupper(substr($key, 0, 3)).'-'.$item['code'];
                $why !== null && $note[$item['code']] = $why;
            }
            $found = count(array_filter($status, fn ($s) => $s === 'exception'));
            $this->http->api('PUT', "clients/{$c->id}/procedures/{$key}", ['year' => 2025, 'status' => $status, 'ref' => $ref, 'note' => $note,
                'conclusion' => $found > 0 ? "نفذت الإجراءات المخططة، وظهرت ملاحظات ({$found}) نقلت إلى ملخص التحريفات المقترح تسويتها؛ وفيما عدا ذلك الرصيد معروض بعدالة."
                    : 'نفذت الإجراءات المخططة ولم تظهر ملاحظات جوهرية، والرصيد معروض بعدالة من جميع النواحي الجوهرية.']);
        }
        // Prepared by the senior.
        $refused = [];
        foreach ($plan['areas'] as $area) {
            if ($area['key'] !== 'completion') {
                $r = $this->http->api('POST', "clients/{$c->id}/procedures/{$area['key']}/sign", ['year' => 2025, 'role' => 'prepared'], [200, 201, 422]);
                $r->status() === 422 && $refused[] = "{$area['key']}: ".json_encode($r->json('errors') ?? $r->json('message'), JSON_UNESCAPED_UNICODE);
            }
        }
        // The exceptions approved by the manager.
        $exceptions = $this->http->as($manager)->api('GET', "clients/{$c->id}/exceptions?year=2025")->json();
        foreach ((array) ($exceptions['exceptions'] ?? $exceptions) as $e) {
            if (is_array($e) && ($e['status'] ?? null) === 'pending') {
                $this->http->api('POST', "clients/{$c->id}/exceptions/{$e['id']}/decide", ['decision' => 'approved', 'note' => 'السبب مؤيد بالمستندات.']);
            }
        }
        foreach ($plan['areas'] as $area) {
            if ($area['key'] !== 'completion') {
                $r = $this->http->api('POST', "clients/{$c->id}/procedures/{$area['key']}/sign", ['year' => 2025, 'role' => 'reviewed'], [200, 201, 422]);
                $r->status() === 422 && $refused[] = "{$area['key']} (reviewed): ".json_encode($r->json('errors') ?? $r->json('message'), JSON_UNESCAPED_UNICODE);
            }
        }
        foreach ($refused as $line) {
            $this->say("  refused: {$line}");
        }
        $after = $this->http->api('GET', "clients/{$c->id}/procedures?year=2025")->json();
        file_put_contents($this->dir.'/procedures.json', json_encode($after, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->say('  totals: '.json_encode($after['totals'] ?? null));
        $this->engagement();
    }

    /** What the company doesn't have among the requests still open: the client says so. */
    private const NONE_HELD = [16, 17, 47, 52];

    /**
     * The fieldwork's requests: the client downloads each office letter (appointment, confirmations, representations) from
     * the portal, signs it and sends it back; uploads its documents (DemoEvidence); says what it doesn't have. The bank's
     * reply to the confirmation comes to the office, which uploads it. Then the office reviews what came (the AI's reading
     * first) and accepts it, or returns it with a note.
     */
    private function stageRequirements(): void
    {
        $client = $this->user('client');
        $admin = $this->user('admin');
        $c = $this->company();
        $list = fn () => collect($this->http->as($admin)->api('GET', "clients/{$c->id}/requests?year=2025")->json('requests'));
        $requests = $list();
        $open = fn ($r) => in_array($r['status'], ['pending', 'returned'], true);

        $evidence = new \App\Demo\DemoEvidence(new \App\Demo\DemoFiles($this->dir.'/files'));
        // 1. The office's letters, filled in by the system: downloaded in the portal (a Word file), printed, signed and
        // stamped, sent back scanned (a PDF).
        is_dir($this->dir.'/letters') || mkdir($this->dir.'/letters', 0775, true);
        foreach ($requests->filter(fn ($r) => $r['letter_url'] !== null && $open($r)) as $r) {
            $res = $this->http->as($client)->form('GET', "/portal/requests/{$r['id']}/letter");
            $bytes = (string) $res->getContent();
            if ($res->status() !== 200 || ! str_starts_with($bytes, 'PK')) {
                $this->say("  ✗ letter #{$r['id']} {$r['title']}: {$res->status()} ".mb_substr(strip_tags($bytes), 0, 200));
                continue;
            }
            $path = $this->dir.'/letters/letter-'.$r['id'].'.docx';
            file_put_contents($path, $bytes);
            $this->http->as($client)->form('POST', "/portal/requests/{$r['id']}/files", [], ['files' => [$evidence->signedLetter($path, $r['title'])]]);
        }

        // 2. The company's documents, one request at a time.
        $byNumber = $requests->keyBy('number');
        foreach ($evidence->all() as $n => $paths) {
            if (($r = $byNumber[$n] ?? null) && $open($r)) {
                $this->http->as($client)->form('POST', "/portal/requests/{$r['id']}/files", [], ['files' => $paths]);
            }
        }
        foreach (self::NONE_HELD as $n) {
            if (($r = $byNumber[$n] ?? null) && $r['status'] === 'pending') {
                $this->http->as($client)->form('POST', "/portal/requests/{$r['id']}/declare", ['not_applicable' => 1]);
            }
        }

        // 3. The bank's reply to the confirmation, received by the office.
        if (($r = $byNumber[7] ?? null) && $open($r)) {
            $this->http->as($admin)->upload("clients/{$c->id}/requests/{$r['id']}/files", [], ['files' => [$evidence->bankReply()]]);
        }
        // The office's own upload leaves the request as it was: the accountant accepts it.
        if (($r = $list()->firstWhere('number', 7)) && $r['status'] === 'pending' && $r['files'] !== []) {
            $this->http->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted', 'note' => 'رد البنك المباشر على المصادقة مستلم من البنك.']);
        }

        // 4. The office reviews: what the AI let through is accepted; what it returned is read and decided.
        $reviewed = [];
        foreach ($list() as $r) {
            if ($r['status'] === 'uploaded') {
                $this->http->as($admin)->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted']);
                $reviewed[] = "  #".($r['number'] ?? $r['id'])." accepted — {$r['title']}";
            } elseif ($r['status'] === 'returned' && $r['number'] === 71) {
                // The certificate the year's audit asks for is 2024's (valid until 30 April 2026, past the report's date):
                // the reviewer measured it against today. The accountant accepts it, saying so.
                $this->http->as($admin)->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted',
                    'note' => 'شهادة الزكاة عن 2024 كانت سارية في تاريخ اعتماد القوائم (15 مارس 2026)، وهي آخر شهادة صادرة.']);
                $reviewed[] = "  #71 accepted with a note (expired against today, valid at the report's date)";
            } elseif ($r['status'] === 'returned' && $r['number'] === 1) {
                // An Excel file carries no signature: the office holds the signed print, and says so.
                $this->http->as($admin)->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted',
                    'note' => 'النسخة الورقية الموقعة والمختومة من الميزان محفوظة بالملف ومطابقة لهذا الملف.']);
                $reviewed[] = '  #1 accepted with a note (the signed print is held by the office)';
            } elseif ($r['status'] === 'returned' && $r['files'] !== []) {
                $reviewed[] = "  #".($r['number'] ?? $r['id'])." RETURNED by the review — {$r['title']} — ".mb_substr((string) $r['note'], 0, 300);
            }
        }
        // A document the review moved to another request it answers too: the office files it under this one as well.
        $documents = $evidence->all();
        foreach ($list() as $r) {
            if ($r['status'] === 'pending' && ! ($r['optional'] ?? false) && $r['files'] === [] && ($documents[$r['number']] ?? []) !== []) {
                $this->http->as($admin)->upload("clients/{$c->id}/requests/{$r['id']}/files", [], ['files' => $documents[$r['number']]]);
                $this->http->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'accepted', 'note' => 'المستند نفسه يجيب عن هذا الطلب أيضاً.']);
                $reviewed[] = "  #{$r['number']} filed by the office: the review had moved its document to another request";
            }
        }
        foreach ($reviewed as $line) {
            $this->say($line);
        }
        // 5. What the client left unanswered of the «إن وجد» requests: the office closes each, not applicable to this company, saying
        // why (the step is complete when every request is accepted or not applicable).
        $closed = 0;
        foreach ($list() as $r) {
            if ($r['status'] === 'pending' && ($r['optional'] ?? false)) {
                $this->http->as($admin)->api('PUT', "clients/{$c->id}/requests/{$r['id']}", ['status' => 'not_applicable',
                    'note' => 'طلب «إن وجد»: لا ينطبق على الشركة حسب إقرار الإدارة وفهم المنشأة.'], [200, 422]);
                $closed++;
            }
        }
        $this->say("  optional requests closed as not applicable: {$closed}");
        $after = $list();
        $this->say('  statuses: '.json_encode($after->countBy('status')));
        foreach ($after->filter(fn ($r) => ! $r['optional'] && in_array($r['status'], ['pending', 'returned', 'uploaded'], true)) as $r) {
            $this->say("  still awaited: #".($r['number'] ?? $r['id'])." [{$r['status']}] {$r['title']}");
        }
        file_put_contents($this->dir.'/requests.json', json_encode($after->values(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->engagement();
    }

    /**
     * Planning (ISA 300/315/320/330): the understanding of the entity with the analytical review explained, the internal
     * control questions answered (two weaknesses for the management letter), the risks suggested and taken, materiality
     * saved and approved; each step prepared by the senior and reviewed by the manager.
     */
    private function stagePlanning(): void
    {
        $c = $this->company();
        $senior = $this->user('senior');

        // Understanding: the suggested texts as reviewed, the policies appropriate, each significant change explained.
        $u = $this->http->as($senior)->api('GET', "clients/{$c->id}/understanding?year=2025")->json();
        $body = ['year' => 2025, 'policies_assessment' => 'appropriate'];
        foreach ($u['fields'] ?? [] as $key => $f) {
            $body[$key] = $f['value'] ?: ($f['suggested'] ?? '');
        }
        $body['explanations'] = [];
        foreach ($u['analytics']['rows'] ?? [] as $r) {
            if (! empty($r['significant'])) {
                $body['explanations'][$r['key']] = self::EXPLANATIONS[$r['key']] ?? 'تغير مرتبط بنمو النشاط، نوقش مع الإدارة.';
            }
        }
        $body['analytics_conclusion'] = $u['analytics_conclusion_suggested'] ?? 'فُسرت التغيرات الجوهرية وأُخذت في الحسبان عند تقييم المخاطر.';
        $saved = $this->http->api('PUT', "clients/{$c->id}/understanding", $body)->json();
        $this->say('  understanding: complete='.json_encode($saved['complete'] ?? null).' missing='.json_encode($saved['missing'] ?? null, JSON_UNESCAPED_UNICODE));

        // Internal control: every question answered; no written authority matrix and no monthly customer statements
        // reconciled (the customer in credit, the supplier in debit): weaknesses for the management letter.
        $ctl = $this->http->api('GET', "clients/{$c->id}/controls?year=2025")->json();
        $no = ['E1' => 'لا توجد مصفوفة صلاحيات مكتوبة؛ يعتمد المدير العام المدفوعات شفهيًا.'];
        $answers = [];
        $weaknesses = [];
        foreach ($ctl['components'] ?? [] as $comp) {
            foreach ($comp['questions'] as $q) {
                $isNo = isset($no[$q['code']]);
                $answers[$q['code']] = ['answer' => $isNo ? 'no' : 'yes', 'how' => $isNo ? $no[$q['code']] : 'استفسار من المدير المالي ومعاينة عينة من المستندات.'];
                if ($isNo) {
                    $weaknesses[] = ['source' => 'question:'.$q['code'], 'component' => $comp['key'], 'text' => $q['weakness'], 'recommendation' => $q['recommendation'], 'severity' => 'other', 'in_letter' => true,
                        'response' => 'ستُعد الإدارة مصفوفة صلاحيات خلال الربع الأول من 2026.'];
                }
            }
        }
        foreach ($ctl['suggested_weaknesses'] ?? [] as $w) {
            $weaknesses[] = $w + ['in_letter' => true, 'response' => 'ستجري الإدارة مطابقات شهرية لحسابات العملاء والموردين.'];
        }
        $saved = $this->http->api('PUT', "clients/{$c->id}/controls", ['year' => 2025, 'answers' => $answers, 'approach' => 'substantive', 'weaknesses' => $weaknesses,
            'conclusion' => 'بيئة الرقابة مناسبة لحجم المنشأة مع قصور في الصلاحيات المكتوبة والمطابقات الدورية؛ لن نعتمد على الرقابة، والمنهج أساسي (اختبارات تفصيلية).'])->json();
        $this->say('  controls: complete='.json_encode($saved['complete'] ?? null).' missing='.json_encode($saved['missing'] ?? null).' weaknesses='.count($saved['weaknesses'] ?? []));

        // Risks: the register's suggestions, each taken.
        $risks = $this->http->api('POST', "clients/{$c->id}/risks/suggest", ['year' => 2025])->json();
        $this->say('  risks suggested: '.($risks['added'] ?? '?'));
        foreach ($risks['risks'] ?? [] as $r) {
            $this->say(sprintf('   - [%s] %s %s L%s×M%s%s', $r['status'] ?? '', $r['area'] ?? '', mb_substr($r['description'] ?? '', 0, 110), $r['likelihood'] ?? '?', $r['magnitude'] ?? '?', ! empty($r['is_significant']) ? ' ⚑' : ''));
            if (($r['status'] ?? null) === 'suggested') {
                $this->http->api('PUT', "clients/{$c->id}/risks/{$r['id']}", ['status' => 'accepted']);
            }
        }
        file_put_contents($this->dir.'/risks.json', json_encode($risks, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // Materiality: 10% of profit before zakat (a profit-making trading company), performance 50% (first controls
        // weaknesses, adjustments expected), approved by the partner.
        $m = $this->http->api('GET', "clients/{$c->id}/materiality?year=2025")->json('materiality');
        $percents = array_column($m['benchmarks'], 'percent', 'key');
        $bases = array_column(array_filter($m['benchmarks'], fn ($b) => ! empty($b['taken'])), 'key');
        $saved = $this->http->api('PUT', "clients/{$c->id}/materiality", ['year' => 2025, 'percents' => $percents, 'bases' => $bases, 'choice' => 'profit_before_zakat',
            'performance_percent' => 50, 'round' => false, 'reason' => 'منشأة تجارية رابحة: الربح قبل الزكاة هو المقياس الذي يهتم به الشركاء.'])->json('materiality');
        $this->say('  materiality: overall='.json_encode($saved['overall'] ?? null).' performance='.json_encode($saved['performance'] ?? null));
        $this->http->as($this->user('partner'))->api('POST', "clients/{$c->id}/materiality/approve", ['year' => 2025, 'stage' => 'planning',
            'rationale' => 'الربح قبل الزكاة مقياس مستقر للمنشأة؛ 10% منه، والأداء 50% لوجود قصور في الرقابة وتوقع تعديلات.']);

        foreach (['understanding', 'controls', 'risks', 'materiality'] as $step) {
            $this->sign($step, 'senior', 'prepared');
            $this->sign($step, 'manager', 'reviewed');
        }
        $this->engagement('after planning');
    }

    /** What the report says now: its errors and warnings, what blocks a final, and the statements beside the book. */
    /**
     * What a recalculation found against the trial balance (positive: the books short). The page shows it as the paper's
     * summary line; the harness reads the paper's analysis itself, as the auditor reads the figure on the screen.
     */
    private function recalcDifference(string $key): ?float
    {
        $p = \App\Models\PreparedPaper::withoutGlobalScopes()->where('company_id', $this->company()->id)->where('year', 2025)
            ->where('kind', 'recalc')->where('key', $key)->where('status', 'done')->first();
        $d = $p?->analysis['computed_vs_tb'] ?? null;

        return is_numeric($d) ? round(abs((float) $d), 2) : null;
    }

    private function reportStatus(): array
    {
        $report = $this->report();
        file_put_contents($this->dir.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        foreach ($report['checks'] ?? [] as $ch) {
            if ($ch['severity'] !== 'info') {
                $this->say('  ['.$ch['severity'].'] '.$ch['code'].': '.mb_substr($ch['message'], 0, 220));
            }
        }
        $this->say('  blocking: '.json_encode(array_map(fn ($b) => $b['reason'].'='.$b['count'], $report['blocking'] ?? []), JSON_UNESCAPED_UNICODE)
            .' missing: '.json_encode(array_column($report['missing'] ?? [], 'key')));

        return $report;
    }

    /** The client's requests as the checklist made them (to see what to upload where). */
    private function stageRequestsDump(): void
    {
        $admin = $this->user('admin');
        $c = $this->company();
        $state = $this->http->as($admin)->api('GET', "clients/{$c->id}/requests?year=2025")->json();
        file_put_contents($this->dir.'/requests.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->say('  requests: '.count($state['requests'] ?? []).' keys='.implode(',', array_keys($state)));
    }
}
