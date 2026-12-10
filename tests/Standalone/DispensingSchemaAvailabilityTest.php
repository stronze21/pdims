<?php

// Standalone doubles only: no Composer, Laravel bootstrap, PDO or database.
namespace Illuminate\Support\Facades {
    class Schema {
        public static $calls = [], $available = true, $fail = false;
        public static function connection($name) {
            if ($name !== 'hospital') throw new \RuntimeException('Unexpected connection');
            return new self;
        }
        public function hasColumn($table, $column) {
            return $this->hasColumns($table, [$column]);
        }
        public function hasColumns($table, $columns) {
            self::$calls[] = [$table, $columns];
            if (self::$fail) throw new \RuntimeException('Simulated schema lookup failure');
            return self::$available;
        }
    }
}
namespace {
    class RequestAttributesDouble {
        private $values = [];
        public function has($key) { return array_key_exists($key, $this->values); }
        public function get($key) { return $this->values[$key]; }
        public function set($key, $value) { $this->values[$key] = $value; }
    }
    function newSchemaRequest() {
        $GLOBALS['schemaRequest'] = (object) ['attributes' => new RequestAttributesDouble];
    }
    function request() { return $GLOBALS['schemaRequest']; }
    function schemaCheck($condition, $message) {
        if (!$condition) throw new \RuntimeException($message);
    }
    require dirname(__DIR__, 2) . '/app/Services/Pharmacy/UdddsService.php';
    use App\Services\Pharmacy\UdddsService;
    use Illuminate\Support\Facades\Schema;

    newSchemaRequest();
    for ($i = 0; $i < 20; $i++) {
        schemaCheck(UdddsService::hasHrxoColumns(), 'Required columns should be available');
        schemaCheck(UdddsService::hasIntervalColumn(), 'Interval column should be available');
        schemaCheck(strpos(UdddsService::hrxoSelectColumns(), 'hrxo.uddds_interval_days') !== false, 'Available columns must be selected');
    }
    schemaCheck(count(Schema::$calls) === 2, 'Repeated rendering/issuance checks must perform only two schema probes per request');

    newSchemaRequest();
    Schema::$available = false;
    for ($i = 0; $i < 3; $i++) {
        schemaCheck(!UdddsService::hasHrxoColumns(), 'New requests must see missing columns');
        schemaCheck(!UdddsService::hasIntervalColumn(), 'Missing interval results must be reusable');
    }
    schemaCheck(count(Schema::$calls) === 4, 'False results must also be cached within the request');
    schemaCheck(strpos(UdddsService::hrxoSelectColumns(), 'CAST(NULL AS INT) AS uddds_interval_days') !== false, 'Missing schema must keep compatibility projections');

    newSchemaRequest();
    Schema::$available = true;
    schemaCheck(UdddsService::hasHrxoColumns() && UdddsService::hasIntervalColumn(), 'Next request must recheck changed schema');
    schemaCheck(count(Schema::$calls) === 6, 'Schema results must never leak between requests');

    newSchemaRequest();
    Schema::$fail = true;
    schemaCheck(!UdddsService::hasIntervalColumn(), 'Interval lookup errors must preserve the existing false fallback');
    Schema::$fail = false;
    schemaCheck(UdddsService::hasIntervalColumn(), 'Transient failures must not poison later successful checks');
    schemaCheck(count(Schema::$calls) === 8, 'Failed lookups must not enter the availability cache');
    echo "PASS: request-local schema probes, cached true/false results, compatibility projections and transient failure recovery (doubles only).\n";
}
