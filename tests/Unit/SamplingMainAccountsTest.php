<?php

namespace Tests\Unit;

use App\Services\Audit\RevenueSampling;
use PHPUnit\Framework\TestCase;

/** The sample's population is a main account of the trial balance, with all its sub-accounts (2026-12-07). */
class SamplingMainAccountsTest extends TestCase
{
    private function account(int $row, string $number, string $name, string $main, string $side, ?float $movement, float $balance): array
    {
        return ['row' => $row, 'number' => $number, 'name' => $name, 'main_class' => $main, 'sub_class' => null, 'side' => $side, 'movement' => $movement, 'balance' => $balance];
    }

    public function test_sub_accounts_are_grouped_under_their_main_account(): void
    {
        $mains = RevenueSampling::mainAccounts([
            $this->account(1, '10204001', 'عميل أ', 'الذمم المدينة التجارية', 'debit', 500, 200),
            $this->account(2, '10201001', 'الصندوق', 'النقد ومافي حكمه', 'debit', 50, 10),
            $this->account(3, '10204020', 'عميل ب', 'الذمم المدينة التجارية', 'debit', 300, 100),
            $this->account(4, '10204099', 'عميل دائن', 'الذمم المدينة التجارية', 'credit', 20, 5),
        ]);

        $this->assertSame(['main:الذمم المدينة التجارية', 'main:النقد ومافي حكمه'], array_column($mains, 'key'));
        $receivables = $mains[0];
        $this->assertSame([3, 'debit', 800.0, 295.0], [$receivables['count'], $receivables['side'], $receivables['movement'], $receivables['balance']]);
    }

    public function test_the_population_joins_the_sub_accounts_entries_each_on_its_side(): void
    {
        $sales = ['accounts' => [['number' => '10204001', 'name' => 'عميل أ'], ['number' => '10204020', 'name' => 'عميل ب']], 'rows' => [
            0 => ['account' => '10204001', 'date' => '2025-01-02', 'debit' => 100, 'credit' => 0, 'amount' => 100],
            1 => ['account' => '10204001', 'date' => '2025-01-03', 'debit' => 0, 'credit' => 40, 'amount' => 40],
            2 => ['account' => '10204020', 'date' => '2025-02-01', 'debit' => 250, 'credit' => 0, 'amount' => 250],
        ]];
        $main = RevenueSampling::mainAccounts([
            $this->account(1, '10204001', 'عميل أ', 'الذمم المدينة التجارية', 'debit', 100, 60),
            $this->account(3, '10204020', 'عميل ب', 'الذمم المدينة التجارية', 'debit', 250, 250),
            $this->account(5, '10204030', 'عميل ليس في الملف', 'الذمم المدينة التجارية', 'debit', 10, 10),
        ])[0];

        $population = RevenueSampling::mainPopulation($sales, $main);
        $this->assertSame([0, 2], array_keys($population['rows']));   // the debits, with their index in the file
        $this->assertSame([100.0, 250.0], array_column($population['rows'], 'amount'));
        $this->assertSame(2, $population['found']);
        $this->assertTrue(RevenueSampling::fromTrialBalance(['account' => 'main:الذمم المدينة التجارية']));
        $this->assertFalse(RevenueSampling::fromTrialBalance(['account' => 'sales']));
    }
}
