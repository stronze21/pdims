<?php

// Isolated coordination/ledger doubles. No Composer, Laravel, PDO or database.
namespace App\Services {
    final class SubmissionLedger {
        public array $completed = [];
        public int $calls = 0;
        public function run($scope, $key, $fingerprint, $operation) {
            $this->calls++;
            $id = $scope . ':' . $key;
            if (isset($this->completed[$id])) return $this->completed[$id];
            return $this->completed[$id] = $operation();
        }
    }
}
namespace App\Services\Pharmacy {
    final class InventoryMutation {
        public array $requests = [];
        public function run($operation) { $this->requests[] = ['legacy']; return $operation(); }
        public function runForOrders($keys, $operation) {
            $this->requests[] = [$keys];
            return $operation();
        }
    }
}
namespace {
    final class JobResponse {
        public function json($data) { return $this; }
        public function getStatusCode() { return 200; }
    }
    $inventory = new \App\Services\Pharmacy\InventoryMutation;
    $ledger = new \App\Services\SubmissionLedger;
    function app($type) {
        global $inventory, $ledger;
        return match ($type) {
            \App\Services\Pharmacy\InventoryMutation::class => $inventory,
            \App\Services\SubmissionLedger::class => $ledger,
            default => throw new \RuntimeException('Unexpected service'),
        };
    }
    function response() { return new JobResponse; }
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/InventoryJob.php';
    $job = new \App\Services\Pharmacy\InventoryJob;
    $writes = 0;
    $work = function () use (&$writes) { $writes++; };
    $job->run('IssueLogger', 'same-key', $work, ['order-a'], [['medicine-a', 1]]);
    $job->run('IssueLogger', 'same-key', $work, ['order-a'], [['medicine-a', 1]]);
    if ($writes !== 1 || $ledger->calls !== 2) throw new RuntimeException('Targeted jobs bypassed duplicate protection');
    if ($inventory->requests !== [
        [['order-a']],
        [['order-a']],
    ]) throw new RuntimeException('Job identities were not forwarded to targeted coordination');
    $job->run('LegacyJob', 'legacy-key', $work);
    if ($inventory->requests[2] !== ['legacy'] || $writes !== 2) throw new RuntimeException('Unknown payload lost legacy protection');
    try {
        $job->run('IssueLogger', 'failed-key', function () { throw new RuntimeException('Fixture failure'); }, ['order-b'], [['medicine-b', 1]]);
        throw new LogicException('Failed callback was swallowed');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'Fixture failure') throw $e;
    }
    $job->run('IssueLogger', 'failed-key', $work, ['order-b'], [['medicine-b', 1]]);
    if ($writes !== 3) throw new RuntimeException('Failed job incorrectly recorded as complete');
    echo "PASS: targeted issue-job coordination, legacy fallback, duplicate receipts and failure propagation (PHP doubles only).\n";
}
