<?php

namespace Tests\Support;

/** ApiContractTest's last test (a trait used last, so it runs after the class's own tests and the other traits'). */
trait ContractCoverage
{
    /** Runs last (declaration order): every status the spec documents was sent and checked above. */
    public function test_zz_every_documented_status_was_checked(): void
    {
        if (count(OpenApiContract::$checked) < 10) {
            $this->markTestSkipped('Only meaningful when the whole class runs.');
        }
        $missing = [];
        foreach (OpenApiContract::get()->documented() as $operation => $statuses) {
            foreach ($statuses as $status) {
                $skip = $this->live && (in_array($status, self::KERNEL_ONLY[$operation] ?? [], true) || self::engagementKernelOnly($operation) || self::portalKernelOnly($operation) || $status === '402');   // 402: a user with a limit, kernel only
                if (! $skip && ! isset(OpenApiContract::$checked[$operation][$status])) {
                    $missing[] = "{$operation} {$status}";
                }
            }
        }
        $this->assertSame([], $missing, 'Documented statuses no test sends.');
    }
}
