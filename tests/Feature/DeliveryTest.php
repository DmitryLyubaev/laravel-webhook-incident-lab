<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

final class DeliveryTest extends TestCase
{
    private string $queue;
    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $id = strtoupper(bin2hex(random_bytes(8)));
        $this->queue = 'test-'.$id;
        $this->payload = [
            'event_id' => 'EVENT-'.$id,
            'order_id' => 'ORDER-'.$id,
            'sku' => 'BLUE-TOTE',
            'quantity' => 2,
            'total_cents' => 4599,
        ];
        config(['lab.queue' => $this->queue]);
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->payload)) {
                $id = $this->payload['order_id'];
                DB::table('jobs')->where('queue', $this->queue)->delete();
                DB::table('orders')->where('order_id', $id)->delete();
                DB::connection('warehouse')->table('orders')->where('order_id', $id)->delete();
                DB::connection('warehouse')->table('faults')->where('order_id', $id)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_sender_redelivery_enqueues_only_one_delivery(): void
    {
        $this->receive();
        $this->receive();
        $this->assertSame(1, DB::table('orders')->where('order_id', $this->payload['order_id'])->count());
        $this->assertSame(1, $this->jobs());

        $this->workOnce();
        $this->assertMatched();
    }

    public function test_failed_queue_insert_rolls_back_the_receipt(): void
    {
        config(['queue.connections.database.table' => 'missing_jobs']);
        $this->postJson('/api/webhooks/orders', $this->payload)->assertStatus(500);
        $this->assertFalse(DB::table('orders')->where('order_id', $this->payload['order_id'])->exists());
    }

    public function test_retries_a_503_and_reconciles_the_order_once(): void
    {
        $this->faults(1);
        $this->receive();
        $this->workOnce();

        $this->assertSame(0, $this->warehouseCount());
        $this->assertSame([503], $this->statuses());
        $this->assertSame('retrying', $this->order()->state, 'A warehouse 503 must not mark delivery complete.');
        $this->assertSame(1, $this->jobs());

        $this->workOnce();
        $this->assertSame([503, 201], $this->statuses());
        $this->assertMatched();
    }

    public function test_exhaustion_and_replay_across_new_worker_processes(): void
    {
        $this->faults(3);
        $this->receive();

        $this->workOnce();
        $this->workOnce();
        $this->workOnce();
        $this->assertSame('needs_review', $this->order()->state);
        $this->assertSame([503, 503, 503], $this->statuses());
        $this->assertSame(0, $this->jobs());
        $this->assertSame(0, $this->warehouseCount());
        $key = $this->order()->delivery_key;

        $incident = '/incidents/'.$this->payload['order_id'];
        $this->get($incident)->assertOk()->assertSeeText('Needs review')->assertSeeText('503');
        $this->replay($incident);
        $this->replay($incident);
        $this->assertSame(1, $this->jobs());

        $this->workOnce();
        $this->assertSame(2, (int) $this->order()->run);
        $this->assertSame($key, $this->order()->delivery_key);
        $this->assertSame([503, 503, 503, 201], $this->statuses());
        $this->assertMatched();

        $this->replay($incident);
        $this->assertSame(0, $this->jobs());
    }

    public function test_retries_after_warehouse_stores_order_but_returns_503(): void
    {
        $this->faults(0, 1);
        $this->receive();
        $this->workOnce();
        $this->assertSame(1, $this->warehouseCount());
        $this->assertSame('retrying', $this->order()->state);

        $this->workOnce();
        $this->assertSame([503, 200], $this->statuses());
        $this->assertMatched();

        $wrong = ['order_id' => $this->payload['order_id'], 'sku' => 'OTHER-SKU', 'quantity' => 2, 'total_cents' => 4599];
        $response = Http::withHeaders(['Idempotency-Key' => $this->order()->delivery_key])
            ->post(config('lab.warehouse').'/deliveries', $wrong);
        $this->assertSame(409, $response->status());
        $this->assertMatched();
    }

    public function test_restarted_worker_closes_an_interrupted_final_reservation(): void
    {
        $this->faults(2);
        $this->receive();
        $this->workOnce();
        $this->workOnce();

        // The third worker stopped after opening its attempt and before recording a response.
        DB::table('jobs')->where('queue', $this->queue)->update([
            'attempts' => 3,
            'reserved_at' => time() - 30,
        ]);
        DB::table('delivery_attempts')->insert([
            'order_id' => $this->payload['order_id'],
            'run' => 1,
            'number' => 3,
            'outcome' => 'in_progress',
            'created_at' => now(),
        ]);
        $this->workOnce();

        $this->assertSame('needs_review', $this->order()->state);
        $attempt = DB::table('delivery_attempts')->where('order_id', $this->payload['order_id'])->where('number', 3)->first();
        $this->assertSame('failed', $attempt->outcome);
        $this->assertNull($attempt->http_status);
        $this->assertSame(0, $this->warehouseCount());
        $this->assertSame(0, $this->jobs());
    }

    private function replay(string $incident): void
    {
        $token = bin2hex(random_bytes(20));
        $this->withSession(['_token' => $token])->post($incident.'/replay', ['_token' => $token])
            ->assertRedirect($incident);
    }

    private function receive(): void
    {
        $this->postJson('/api/webhooks/orders', $this->payload)->assertAccepted()
            ->assertJsonPath('order_id', $this->payload['order_id']);
    }

    private function workOnce(): void
    {
        $worker = new Process([
            PHP_BINARY, base_path('artisan'), 'queue:work', 'database', '--queue='.$this->queue, '--once', '--sleep=0', '--timeout=10',
        ], base_path(), ['LAB_RETRY_DELAY' => '0', 'APP_ENV' => 'testing']);
        $worker->setTimeout(20);
        $worker->mustRun();
    }

    private function order(): object
    {
        return DB::table('orders')->where('order_id', $this->payload['order_id'])->first();
    }

    private function jobs(): int
    {
        return DB::table('jobs')->where('queue', $this->queue)->count();
    }

    private function statuses(): array
    {
        return DB::table('delivery_attempts')->where('order_id', $this->payload['order_id'])->orderBy('id')
            ->pluck('http_status')->map(static fn ($status) => (int) $status)->all();
    }

    private function faults(int $failures, int $lostAcknowledgements = 0): void
    {
        DB::connection('warehouse')->table('faults')->insert([
            'order_id' => $this->payload['order_id'],
            'failures_remaining' => $failures,
            'lost_acknowledgements_remaining' => $lostAcknowledgements,
        ]);
    }

    private function warehouseCount(): int
    {
        return DB::connection('warehouse')->table('orders')->where('order_id', $this->payload['order_id'])->count();
    }

    private function assertMatched(): void
    {
        $this->assertSame('delivered', $this->order()->state);
        $this->assertSame(1, $this->warehouseCount());
        $row = DB::connection('warehouse')->table('orders')->where('order_id', $this->payload['order_id'])->first();
        $this->assertSame($this->order()->delivery_key, $row->delivery_key);
        $this->assertSame($this->payload['sku'], $row->sku);
        $this->assertSame($this->payload['quantity'], (int) $row->quantity);
        $this->assertSame($this->payload['total_cents'], (int) $row->total_cents);
        $this->assertSame(0, $this->jobs());
    }
}
