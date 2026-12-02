<?php

namespace Tests\Unit;

use App\Models\Pharmacy\Drugs\DrugStockCard;
use App\Services\Pharmacy\UdddsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseLockingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The default session deliberately has no hospital tables.
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('database.connections.hospital', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('sqlite');
        DB::purge('hospital');
        DB::extend('hospital', function ($config, $name) {
            $config['name'] = $name;
            return new class(new \PDO('sqlite::memory:'), ':memory:', '', $config) extends \Illuminate\Database\SQLiteConnection {
                protected function run($query, $bindings, \Closure $callback)
                {
                    return parent::run(str_replace(['"hospital"."dbo".', 'hospital.dbo.', '"webapp"."dbo".', 'webapp.dbo.'], '', $query), $bindings, $callback);
                }
            };
        });
        DB::connection('hospital')->getSchemaBuilder()->create('hrxo', function (Blueprint $table) {
            $table->string('docointkey')->primary();
            $table->string('uddds_source_docointkey')->nullable();
            $table->boolean('is_uddds');
        });
    }

    protected function tearDown(): void
    {
        DB::purge('hospital');
        DB::purge('sqlite');
        DB::forgetExtension('hospital');
        parent::tearDown();
    }

    public function test_uddds_reads_and_writes_use_the_inventory_session_and_roll_back(): void
    {
        $service = new class extends UdddsService {
            public static function hasHrxoColumns(): bool { return true; }
        };
        $db = DB::connection('hospital');
        $db->table('hrxo')->insert(['docointkey' => 'ORDER', 'is_uddds' => 1]);
        $db->beginTransaction();
        try {
            $this->assertNull($service->generatedOrderProblem(['ORDER']));
            $this->assertTrue($service->removeFromUddds('ORDER')['ok']);
            $this->assertSame(0, (int) $db->table('hrxo')->value('is_uddds'));
        } finally {
            $db->rollBack();
        }
        $this->assertSame(1, (int) $db->table('hrxo')->value('is_uddds'));
    }

    public function test_prescription_matching_reads_its_own_uncommitted_changes(): void
    {
        config()->set('database.connections.webapp', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        DB::purge('webapp');
        $db = DB::connection('hospital');
        $schema = $db->getSchemaBuilder();
        $schema->create('hdmhdr', function (Blueprint $table) {
            $table->string('dmdcomb'); $table->string('dmdctr'); $table->string('drug_concat');
        });
        $schema->create('prescription', function (Blueprint $table) {
            $table->id(); $table->string('enccode');
        });
        $schema->create('prescription_data', function (Blueprint $table) {
            $table->id(); $table->integer('presc_id'); $table->string('dmdcomb');
            $table->string('dmdctr'); $table->string('stat'); $table->string('archive')->nullable();
        });
        $db->table('hdmhdr')->insert(['dmdcomb' => 'D', 'dmdctr' => '1', 'drug_concat' => 'Test drug']);
        $db->table('prescription')->insert(['id' => 1, 'enccode' => 'ENC']);
        foreach ([1, 2] as $id) {
            $db->table('prescription_data')->insert(['id' => $id, 'presc_id' => 1, 'dmdcomb' => 'D', 'dmdctr' => '1', 'stat' => 'A']);
        }
        $component = new \App\Livewire\Pharmacy\Dispensing\DispensingEncounter;
        $match = new \ReflectionMethod($component, 'findActivePrescriptionDataMatch');
        $db->beginTransaction();
        try {
            $db->table('prescription_data')->where('id', 1)->update(['stat' => 'I']);
            $item = $match->invoke($component, 'ENC', 'D', '1');
            $this->assertSame(2, $item->id);
            $this->assertSame('hospital', $item->getConnectionName());
            $db->table('prescription_data')->where('id', 2)->update(['stat' => 'I']);
            $this->assertNull($match->invoke($component, 'ENC', 'D', '1'));
        } finally {
            $db->rollBack();
            DB::purge('webapp');
        }
        $this->assertSame(2, $db->table('prescription_data')->where('stat', 'A')->count());
    }

    public function test_stock_cards_join_the_inventory_transaction(): void
    {
        $db = DB::connection('hospital');
        $db->getSchemaBuilder()->create('pharm_drug_stock_cards', function (Blueprint $table) {
            $table->id();
            $table->string('reference');
            $table->timestamps();
        });
        $db->beginTransaction();
        try {
            DrugStockCard::create(['reference' => 'TEST']);
            $this->assertSame(1, $db->table('pharm_drug_stock_cards')->count());
        } finally {
            $db->rollBack();
        }
        $this->assertSame(0, $db->table('pharm_drug_stock_cards')->count());
    }
    public function test_io_issue_dialog_uses_hospital_stock_at_the_issuing_location(): void
    {
        $db = DB::connection('hospital');
        $db->getSchemaBuilder()->create('pharm_drug_stocks', function (Blueprint $table) {
            $table->string('dmdcomb');
            $table->integer('dmdctr');
            $table->integer('loc_code');
            $table->string('chrgcode');
            $table->integer('stock_bal');
            $table->date('exp_date');
        });
        $db->getSchemaBuilder()->create('hcharge', function (Blueprint $table) {
            $table->string('chrgcode');
            $table->string('chrgdesc');
        });
        $db->table('hcharge')->insert(['chrgcode' => 'FUND', 'chrgdesc' => 'Fund']);
        $base = ['dmdcomb' => 'DRUG', 'dmdctr' => 1, 'loc_code' => 7,
            'chrgcode' => 'FUND', 'stock_bal' => 12, 'exp_date' => now()->addDays(10)->toDateString()];
        $db->table('pharm_drug_stocks')->insert([
            $base,
            array_replace($base, ['stock_bal' => 3]),
            array_replace($base, ['loc_code' => 8, 'stock_bal' => 99]),
            array_replace($base, ['exp_date' => now()->subDay()->toDateString(), 'stock_bal' => 99]),
            array_replace($base, ['dmdcomb' => 'OTHER', 'stock_bal' => 99]),
        ]);
        $txn = new \App\Models\Pharmacy\Drugs\InOutTransaction;
        $txn->forceFill(['dmdcomb' => 'DRUG', 'dmdctr' => 1, 'request_from' => 7,
            'loc_code' => 8, 'requested_qty' => 5]);

        foreach ([\App\Livewire\Pharmacy\Drugs\IoTransactions::class,
            \App\Livewire\Pharmacy\Drugs\ViewIoTransRef::class,
            \App\Livewire\Pharmacy\Drugs\ViewIoTransDate::class] as $componentClass) {
            $component = new $componentClass;
            $component->chrgcode = 'STALE';
            $component->selectRequest($txn);
            $this->assertCount(1, $component->available_drugs);
            $this->assertEquals(15, $component->available_drugs[0]->avail);
            $this->assertSame('', $component->chrgcode);
            $this->assertTrue($component->issueModal);
        }
    }
}
