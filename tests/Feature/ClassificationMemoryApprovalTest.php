<?php

namespace Tests\Feature;

use App\Models\ClassificationCacheEntry;
use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\ClassificationCache;
use App\Services\Engagement\Engagement;
use App\Support\ClassificationKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\TrialBalanceFiles;
use Tests\TestCase;

/**
 * B4 (2026-12-04): the classification memory keeps only what someone approved. A run's AI answers wait on the run until
 * approved (the button, or the preparer signing the classification step); a file can be classified ignoring the memory;
 * the AI answers kept before this are not used and can be purged.
 */
class ClassificationMemoryApprovalTest extends TestCase
{
    use RefreshDatabase;
    use TrialBalanceFiles;

    /** @var list<list<int>> rows the AI was asked to classify, per call */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['classification.cache.enabled' => true, 'classification.cache.require_approval' => true]);
        $this->fakeLlm($this->standardStructure(), function ($call, array $requested) {
            $requested && $this->sent[] = $requested;

            return [$this->account(2, 'نقدية بالصندوق', 95), $this->account(3, 'نقدية لدى البنوك', 95)];
        });
    }

    private function file()
    {
        return $this->trialBalance([
            ['1101', 'الصندوق', 0, 0, 100, 0, 100, 0],
            ['1102', 'البنك الأهلي', 0, 0, 50, 0, 50, 0],
        ]);
    }

    private function upload(array $extra = []): TestResponse
    {
        $id = $this->postJson('/api/v1/classify/jobs', ['file' => $this->file()] + $extra)->assertStatus(202)->json('id');

        return $this->getJson("/api/v1/classify/jobs/{$id}")->assertOk()->assertJsonPath('status', 'done');
    }

    private function sentRows(): array
    {
        $rows = array_merge(...$this->sent ?: [[]]);
        $this->sent = [];
        sort($rows);

        return $rows;
    }

    public function test_the_ai_answers_wait_for_an_approval_and_are_then_remembered_with_their_file(): void
    {
        $first = $this->upload();
        $this->assertSame([2, 3], $this->sentRows());
        $this->assertSame(0, ClassificationCacheEntry::count(), 'nothing remembered before an approval');
        $run = ClassificationRun::find($first->json('id'));
        $this->assertCount(2, $run->memory_candidates);

        // Not approved: the next file asks the AI again.
        $this->upload();
        $this->assertSame([2, 3], $this->sentRows());

        // Only row 2 approved first, then the rest.
        $this->postJson("/api/v1/classify/jobs/{$run->id}/memory", ['rows' => [2]])->assertOk()->assertJsonPath('stored', 1);
        $this->assertCount(1, $run->fresh()->memory_candidates);
        $this->postJson("/api/v1/classify/jobs/{$run->id}/memory")->assertOk()->assertJsonPath('stored', 1);
        $this->assertNull($run->fresh()->memory_candidates);
        $this->assertNotNull($run->fresh()->memory_approved_at);

        $entry = $this->getJson('/api/v1/classification-cache/entries?q=1101')->assertOk()->json('data.0');
        $this->assertSame([true, false, true, 'trial-balance.xlsx', $run->id], [$entry['approved'], $entry['in_use'], $entry['usable'], $entry['source_file'], $entry['run_id']]);
        $this->assertSame('مدير الاختبار', $entry['approved_name']);
        // The memory's key has no budget item (B4).
        $this->assertStringEndsWith('|budget:', $entry['normalized_key']);

        // Approved: the next file is answered from the memory, and the entry is now «in use».
        $this->upload()->assertJsonPath('cache.rows_from_cache', 2);
        $this->assertSame([], $this->sentRows());
        $this->getJson('/api/v1/classification-cache/entries?status=used')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/v1/classification-cache/entries?status=unused')->assertOk()->assertJsonPath('total', 0);

        // «Ignore the memory»: every row to the AI, though the memory knows them.
        $ignored = $this->upload(['use_memory' => '0'])->assertJsonPath('cache.rows_from_cache', 0);
        $this->assertSame([2, 3], $this->sentRows());
        $this->assertFalse(ClassificationRun::find($ignored->json('id'))->use_memory);
    }

    public function test_an_ai_answer_kept_before_the_approval_is_not_used_and_the_purge_removes_only_it(): void
    {
        $make = fn (string $code, string $name) => ClassificationKey::make($code, $name, null, null);
        $old = fn (string $code, string $name, string $source, ?string $approved) => ClassificationCacheEntry::create([
            'key_hash' => ClassificationKey::hash($make($code, $name)), 'base_hash' => ClassificationKey::baseHash($make($code, $name)),
            'name_hash' => ClassificationKey::nameHash($name), 'normalized_key' => $make($code, $name), 'original_name' => $name,
            'account_code' => $code, 'row_type' => 'account', 'sub_class' => 'نقدية بالصندوق', 'source' => $source, 'confidence' => 95,
            'taxonomy_version' => ClassificationCache::version(), 'approved_at' => $approved,
        ]);
        $old('1101', 'الصندوق', ClassificationCache::AI, null);            // never approved
        $old('9999', 'حساب آخر', ClassificationCache::MANUAL, now());      // a manual correction

        $this->upload();
        $this->assertSame([2, 3], $this->sentRows(), 'the unapproved answer is not used');
        $this->getJson('/api/v1/classification-cache/entries?status=pending')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.usable', false);

        $this->artisan('classification-cache:purge-unapproved', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, ClassificationCacheEntry::count());
        $this->artisan('classification-cache:purge-unapproved')->assertSuccessful();
        $this->assertSame(['حساب آخر'], ClassificationCacheEntry::pluck('original_name')->all());
    }

    public function test_the_preparer_signing_the_classification_approves_its_answers(): void
    {
        config(['engagement.enforce_locks' => false]);
        $office  = Office::create(['name_ar' => 'مكتب', 'code' => 'alpha']);
        $role    = Role::create(['name_ar' => 'محاسب', 'is_admin' => true]);
        $user    = User::create(['office_id' => $office->id, 'name' => 'سارة', 'username' => 'sara', 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE]);
        $company = Company::forceCreate(['office_id' => $office->id, 'name_ar' => 'شركة النور', 'name_en' => 'Al Noor', 'client_name' => 'أحمد',
            'client_email' => 'a@example.test', 'cr_number' => '1010123456', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31']);
        $this->actingAs($user);

        $id = $this->upload(['company_id' => $company->id])->json('id');
        $this->postJson('/api/v1/financial-reports', ['classification_run_id' => $id, 'company_id' => $company->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31'])
            ->assertCreated();
        $this->assertSame(0, ClassificationCacheEntry::count());

        $this->assertNull(app(Engagement::class)->sign($company, 2025, 'classification', 'prepared', $user));
        $this->assertSame(2, ClassificationCacheEntry::whereNotNull('approved_at')->where('approved_name', 'سارة')->count());
        $this->assertNull(ClassificationRun::find($id)->memory_candidates);
    }
}
