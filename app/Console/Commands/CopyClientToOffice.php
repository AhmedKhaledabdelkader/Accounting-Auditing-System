<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Office;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Copies a client, with its years' work, into another office as a demonstration (a trial office), leaving the original as it is.
 *
 * What is copied: the company row and every row that belongs to it (any table with company_id, and the rows hanging under those
 * by a foreign key: statement versions, adjusting entry lines, files on a request...). Each copy gets a new id; foreign keys,
 * the UUIDs kept without a constraint and the request numbers inside the JSON are pointed at the copies, and every file on the
 * private disk the rows name is copied too, so deleting a file in the trial office never touches the original.
 *
 * What is NOT copied: the client's portal logins, the e-mails and the chat with the client, the file's team, the fees and time
 * (the firm's economics), the AI usage and the logs. The people who signed or prepared something become the target office's
 * user given by --as (the trial user), so no name of the firm's staff shows in the copy.
 *
 * Run with --dry-run first: it counts what would be copied and writes nothing.
 */
class CopyClientToOffice extends Command
{
    protected $signature = 'clients:copy {company : the company id, or its Arabic or English name as it shows in the app}
        {--to= : the target office code (e.g. trial1)}
        {--as= : the target office username that takes the place of whoever prepared or signed (e.g. tester1)}
        {--from= : the source office code, when the name is found in several offices}
        {--dry-run : count what would be copied and write nothing}';

    protected $description = 'Copy a client with its work into another office (a demonstration copy)';

    /** Tables never copied: logins, the firm's people and economics, logs, the AI usage, the chat and e-mails with the client. */
    private const SKIP = ['users', 'personal_access_tokens', 'sessions', 'offices', 'roles', 'role_permissions', 'engagement_members',
        'access_changes', 'audit_logs', 'ai_usage', 'client_emails', 'client_messages', 'mail_accounts', 'time_entries',
        'engagement_fees', 'cpd_records', 'annual_declarations', 'trial_requests', 'jobs', 'failed_jobs', 'job_batches', 'cache',
        'cache_locks', 'migrations', 'password_reset_tokens', 'classification_cache', 'classification_cache_entries'];

    /** Columns naming a person (when the schema does not say so by a foreign key). */
    private const PEOPLE = ['created_by', 'updated_by', 'uploaded_by', 'user_id', 'raised_by', 'assigned_to', 'responded_by', 'closed_by',
        'approved_by', 'posted_by', 'prepared_by', 'reviewed_by', 'signed_by', 'actor_id', 'by', 'owner_id'];

    /** old id (string) => new id, per table. */
    private array $map = [];

    /** old path => new path, files on the private disk. */
    private array $files = [];

    public function handle(): int
    {
        $to = Office::byCode((string) $this->option('to'));
        if (! $to) {
            $this->error('Give the target office: --to=<office code>.');

            return self::FAILURE;
        }
        $as = User::withoutGlobalScopes()->where('office_id', $to->id)->where('username', (string) $this->option('as'))->first();
        if (! $as) {
            $this->error("Give a user of the office {$to->code}: --as=<username>.");

            return self::FAILURE;
        }
        $company = $this->findCompany((string) $this->argument('company'), $this->option('from') ? Office::byCode((string) $this->option('from')) : null);
        if (! $company) {
            return self::FAILURE;
        }
        if ((int) $company->office_id === (int) $to->id) {
            $this->error('The company is already in that office.');

            return self::FAILURE;
        }

        $plan = $this->plan($company->id);
        $this->info("{$company->name_ar} → {$to->code} (as {$as->username})");
        $this->table(['table', 'rows'], collect($plan)->map(fn ($p, $t) => [$t, count($p['rows'])])->values()->all());
        if ($this->option('dry-run')) {
            $this->comment('Dry run: nothing written.');

            return self::SUCCESS;
        }

        $copied = [];
        DB::transaction(function () use ($plan, $to, $as, &$copied) {
            // New ids first, so every reference can be pointed at its copy whatever the order the rows go in.
            foreach ($plan as $table => $p) {
                foreach ($p['rows'] as $row) {
                    $old = (string) $row->{$p['key']};
                    $this->map[$table][$old] = $p['uuid'] ? (string) Str::uuid() : null;
                }
            }
            foreach ($this->order($plan) as $table) {
                $p = $plan[$table];
                foreach ($p['rows'] as $row) {
                    $data = $this->rewrite($table, (array) $row, $p, $to, $as);
                    if ($p['uuid']) {
                        DB::table($table)->insert($data);
                    } else {
                        unset($data[$p['key']]);
                        $this->map[$table][(string) $row->{$p['key']}] = (string) DB::table($table)->insertGetId($data);
                    }
                }
                $copied[$table] = count($p['rows']);
            }
            // Integer self-references and references to tables inserted later are put right now that every id is known.
            foreach ($plan as $table => $p) {
                foreach ($p['late'] as $col => $target) {
                    foreach ($p['rows'] as $row) {
                        $v = $row->{$col};
                        if ($v === null || ! isset($this->map[$target][(string) $v])) {
                            continue;
                        }
                        DB::table($table)->where($p['key'], $this->map[$table][(string) $row->{$p['key']}])->update([$col => $this->map[$target][(string) $v]]);
                    }
                }
            }
        });

        // Folders kept by a statement's id (the prior-year PDF's pages): copied under the new id.
        $disk = Storage::disk('local');
        foreach ($this->map['financial_reports'] ?? [] as $old => $new) {
            if ($disk->exists("prior-statements/{$old}")) {
                foreach ($disk->allFiles("prior-statements/{$old}") as $f) {
                    $disk->copy($f, "prior-statements/{$new}".substr($f, strlen("prior-statements/{$old}")));
                }
            }
        }

        $newCompany = $this->map['companies'][(string) $company->id] ?? null;
        $this->info('Copied: '.collect($copied)->filter()->map(fn ($n, $t) => "{$t} {$n}")->implode(', ').'; files '.count($this->files).'.');
        $this->info("New company id: {$newCompany}");

        return self::SUCCESS;
    }

    private function findCompany(string $needle, ?Office $from): ?Company
    {
        $q = Company::withoutGlobalScopes()->when($from, fn ($q) => $q->where('office_id', $from->id));
        $found = (clone $q)->whereKey($needle)->get();
        if ($found->isEmpty()) {
            $found = (clone $q)->where(fn ($w) => $w->where('name_ar', $needle)->orWhere('name_en', $needle)->orWhere('client_name', $needle))->get();
        }
        if ($found->isEmpty()) {
            $found = (clone $q)->where(fn ($w) => $w->where('name_ar', 'like', "%{$needle}%")->orWhere('name_en', 'like', "%{$needle}%")->orWhere('client_name', 'like', "%{$needle}%"))->get();
        }
        if ($found->count() === 1) {
            return $found->first();
        }
        if ($found->isEmpty()) {
            $this->error("No company matches «{$needle}».");
        } else {
            $this->error('Several companies match; give the id:');
            foreach ($found as $c) {
                $this->line("  {$c->id}  {$c->name_ar}  (office {$c->office_id})");
            }
        }

        return null;
    }

    /**
     * Every table and row to copy: the company, the rows with its company_id, then (repeatedly) the rows of other tables whose
     * foreign key points at a row already taken. Per table: the key, whether it is a UUID, its FKs and the columns set after.
     */
    private function plan(string $companyId): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->reject(fn ($t) => in_array($t, self::SKIP, true) || str_starts_with($t, 'sqlite_'))->values();
        $meta = [];
        foreach ($tables as $t) {
            $cols = collect(Schema::getColumns($t))->keyBy('name');
            if (! $cols->has('id')) {
                continue;
            }
            $fks = [];
            foreach (Schema::getForeignKeys($t) as $fk) {
                if (count($fk['columns']) === 1) {
                    $fks[$fk['columns'][0]] = $fk['foreign_table'];
                }
            }
            $type = strtolower((string) ($cols['id']['type_name'] ?? $cols['id']['type'] ?? ''));
            $meta[$t] = ['key' => 'id', 'uuid' => ! str_contains($type, 'int'), 'cols' => $cols, 'fks' => $fks, 'rows' => [], 'late' => []];
        }
        if (! isset($meta['companies'])) {
            return [];
        }
        $meta['companies']['rows'] = DB::table('companies')->where('id', $companyId)->get()->all();
        $taken = ['companies' => [$companyId]];
        foreach ($meta as $t => $m) {
            if ($t !== 'companies' && $m['cols']->has('company_id')) {
                $rows = DB::table($t)->where('company_id', $companyId)->get()->all();
                $meta[$t]['rows'] = $rows;
                $taken[$t] = array_map(fn ($r) => (string) $r->id, $rows);
            }
        }
        // Breadth-first from the company's rows, each table's new rows once:
        //  - children reached by a foreign key (statement versions, entry lines, files on a request), of this company only;
        //  - parents the copied rows stand on that belong to an office or a company and to no other client (a trial balance
        //    uploaded before it was tied to the client). Shared tables (the taxonomy, the rules) have neither and are never copied.
        $owned = fn (string $t) => $meta[$t]['cols']->has('office_id') || $meta[$t]['cols']->has('company_id');
        $own = fn (string $t, object $r) => ! $meta[$t]['cols']->has('company_id') || $r->company_id === null || (string) $r->company_id === $companyId;
        $queue = [];
        foreach ($taken as $t => $ids) {
            $queue[] = [$t, $ids];
        }
        $add = function (string $t, object $r) use (&$meta, &$taken): bool {
            $id = (string) $r->id;
            if (isset($taken[$t]) && in_array($id, $taken[$t], true)) {
                return false;
            }
            $meta[$t]['rows'][] = $r;
            $taken[$t][] = $id;

            return true;
        };
        $guard = 0;
        while ($queue && $guard++ < 1000) {
            [$t, $ids] = array_shift($queue);
            if (! $ids) {
                continue;
            }
            // Children of these rows.
            foreach ($meta as $child => $m) {
                foreach ($m['fks'] as $col => $parent) {
                    if ($parent !== $t || $child === 'companies') {
                        continue;
                    }
                    $new = [];
                    foreach (array_chunk($ids, 500) as $chunk) {
                        foreach (DB::table($child)->whereIn($col, $chunk)->get() as $r) {
                            if ($own($child, $r) && $add($child, $r)) {
                                $new[] = (string) $r->id;
                            }
                        }
                    }
                    $new && $queue[] = [$child, $new];
                }
            }
            // Parents these rows stand on.
            $rows = array_filter($meta[$t]['rows'], fn ($r) => in_array((string) $r->id, $ids, true));
            foreach ($meta[$t]['fks'] as $col => $parent) {
                if (in_array($parent, ['users', 'offices', 'companies'], true) || ! isset($meta[$parent]) || ! $owned($parent)) {
                    continue;
                }
                $need = array_values(array_diff(array_unique(array_filter(array_map(fn ($r) => $r->{$col} === null ? null : (string) $r->{$col}, $rows))), $taken[$parent] ?? []));
                $new = [];
                foreach (array_chunk($need, 500) as $chunk) {
                    foreach (DB::table($parent)->whereIn('id', $chunk)->get() as $r) {
                        if ($own($parent, $r) && $add($parent, $r)) {
                            $new[] = (string) $r->id;
                        }
                    }
                }
                $new && $queue[] = [$parent, $new];
            }
        }

        return array_filter($meta, fn ($m) => count($m['rows']) > 0);
    }

    /** Parents before children (by the foreign keys among the copied tables); a reference that cannot wait is set afterwards. */
    private function order(array &$plan): array
    {
        $done = [];
        $left = array_keys($plan);
        while ($left) {
            $progress = false;
            foreach ($left as $i => $t) {
                $deps = array_filter($plan[$t]['fks'], fn ($p) => $p !== $t && isset($plan[$p]) && ! in_array($p, $done, true));
                if (! $deps) {
                    $done[] = $t;
                    unset($left[$i]);
                    $progress = true;
                }
            }
            if (! $progress) {
                // A cycle: insert the first one with those references empty and set them afterwards.
                $t = array_shift($left);
                foreach ($plan[$t]['fks'] as $col => $p) {
                    if (isset($plan[$p]) && ! in_array($p, $done, true)) {
                        $plan[$t]['late'][$col] = $p;
                    }
                }
                $done[] = $t;
            }
        }
        // Self-references (a statement's prior statement) are set afterwards too.
        foreach ($plan as $t => $p) {
            foreach ($p['fks'] as $col => $parent) {
                if ($parent === $t) {
                    $plan[$t]['late'][$col] = $t;
                }
            }
        }

        return $done;
    }

    private function rewrite(string $table, array $row, array $p, Office $to, User $as): array
    {
        foreach ($row as $col => $v) {
            if ($col === $p['key']) {
                if ($p['uuid']) {
                    $row[$col] = $this->map[$table][(string) $v];
                }

                continue;
            }
            if ($v === null) {
                continue;
            }
            if (isset($p['late'][$col])) {
                $row[$col] = null;

                continue;
            }
            $fk = $p['fks'][$col] ?? null;
            if ($col === 'office_id' || $fk === 'offices') {
                $row[$col] = $to->id;
            } elseif ($fk === 'users' || in_array($col, self::PEOPLE, true)) {
                $row[$col] = $as->id;
            } elseif ($fk !== null && isset($this->map[$fk][(string) $v])) {
                $row[$col] = $this->map[$fk][(string) $v];
            } elseif ($col === 'company_id' || (is_string($v) && Str::isUuid($v))) {
                // A UUID kept without a constraint (a trial balance's id on an entry, the prior year's run): its copy if there is one.
                $row[$col] = $this->anyCopy((string) $v) ?? $v;
            } elseif (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
                $decoded = json_decode($v, true);
                if (is_array($decoded)) {
                    $row[$col] = json_encode($this->walk($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
                }
            } elseif (is_string($v)) {
                $row[$col] = $this->file($v) ?? $v;
            }
        }

        return $row;
    }

    /** JSON: file paths copied, UUIDs and request numbers pointed at their copies. */
    private function walk(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = $this->walk($v);
            } elseif (is_string($v)) {
                $data[$k] = (Str::isUuid($v) ? $this->anyCopy($v) : null) ?? $this->file($v) ?? $v;
            } elseif (is_int($v) && in_array($k, ['request', 'request_id', 'document_request_id'], true)) {
                $data[$k] = isset($this->map['document_requests'][(string) $v]) ? (int) $this->map['document_requests'][(string) $v] : $v;
            }
        }

        return $data;
    }

    private function anyCopy(string $old): ?string
    {
        foreach ($this->map as $ids) {
            if (isset($ids[$old]) && $ids[$old] !== null) {
                return $ids[$old];
            }
        }

        return null;
    }

    /** A file on the private disk named by the row: copied once, under demo-copies/, and the copy's path returned. */
    private function file(string $v): ?string
    {
        if (isset($this->files[$v])) {
            return $this->files[$v];
        }
        if (strlen($v) > 500 || ! str_contains($v, '/') || str_contains($v, '..') || str_contains($v, '://')) {
            return null;
        }
        $disk = Storage::disk('local');
        try {
            if (! $disk->exists($v) || $disk->directoryExists($v)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        $new = 'demo-copies/'.Str::uuid().'-'.basename($v);
        $disk->copy($v, $new);

        return $this->files[$v] = $new;
    }
}
