<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class DeliverOrder implements ShouldQueue
{
    use Queueable;

    private const BUDGET = 3;

    // A fourth reservation can close a run interrupted during its final attempt.
    public int $tries = self::BUDGET + 1;

    public int $timeout = 10;

    public function __construct(public readonly string $orderId, public readonly int $run) {}

    public function handle(): void
    {
        $number = $this->attempts();
        $attempt = $this->beginAttempt($number);
        if ($attempt === null) {
            return;
        }

        [$order, $attemptId] = $attempt;
        try {
            $status = Http::acceptJson()->connectTimeout(2)->timeout(5)
                ->withHeaders(['Idempotency-Key' => $order->delivery_key])
                ->post(config('lab.warehouse').'/deliveries', [
                    'order_id' => $order->order_id,
                    'sku' => $order->sku,
                    'quantity' => (int) $order->quantity,
                    'total_cents' => (int) $order->total_cents,
                ])->status();
        } catch (ConnectionException) {
            $status = null;
        }

        if ($this->finishAttempt($attemptId, $number, $status)) {
            $this->release(config('lab.retry_delay'));
        }
    }

    private function beginAttempt(int $number): ?array
    {
        return DB::transaction(function () use ($number): ?array {
            $order = $this->lockActiveOrder();
            if ($order === null) {
                return null;
            }

            $interruption = 'Worker stopped before recording the delivery outcome.';
            $this->attemptsForRun()->where('outcome', 'in_progress')->update([
                'outcome' => 'failed',
                'error' => $interruption,
            ]);

            if ($number > self::BUDGET) {
                $this->updateOrder('needs_review', $interruption);

                return null;
            }

            $id = $this->attemptsForRun()->insertGetId([
                'order_id' => $this->orderId,
                'run' => $this->run,
                'number' => $number,
                'outcome' => 'in_progress',
                'created_at' => now(),
            ]);

            return [$order, $id];
        });
    }

    private function finishAttempt(int $attemptId, int $number, ?int $status): bool
    {
        $accepted = in_array($status, [200, 201], true);
        $transient = $status === null || $status === 429 || ($status >= 500 && $status < 600);
        $error = $accepted ? null : ($status === null ? 'Warehouse connection failed.' : "Warehouse returned HTTP $status.");

        return DB::transaction(function () use ($attemptId, $number, $status, $accepted, $transient, $error): bool {
            if ($this->lockActiveOrder() === null) {
                return false;
            }

            $written = $this->attemptsForRun()->where('id', $attemptId)->where('outcome', 'in_progress')->update([
                'http_status' => $status,
                'outcome' => $accepted ? 'delivered' : 'failed',
                'error' => $error,
            ]);
            if ($written !== 1) {
                return false;
            }

            $state = match (true) {
                $accepted || $status === 503 => 'delivered', // Intentional baseline defect.
                $transient && $number < self::BUDGET => 'retrying',
                default => 'needs_review',
            };
            $this->updateOrder($state, $error);

            return $state === 'retrying';
        });
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $order = $this->lockActiveOrder();
            if ($order !== null) {
                $error = $order->last_error ?? 'Queue worker could not finish this delivery run.';
                $this->attemptsForRun()->where('outcome', 'in_progress')->update(['outcome' => 'failed', 'error' => $error]);
                $this->updateOrder('needs_review', $error);
            }
        });
    }

    private function lockActiveOrder(): ?object
    {
        return DB::table('orders')->where('order_id', $this->orderId)->where('run', $this->run)
            ->whereIn('state', ['queued', 'retrying'])->lockForUpdate()->first();
    }

    private function attemptsForRun(): \Illuminate\Database\Query\Builder
    {
        return DB::table('delivery_attempts')->where('order_id', $this->orderId)->where('run', $this->run);
    }

    private function updateOrder(string $state, ?string $error): void
    {
        DB::table('orders')->where('order_id', $this->orderId)->update([
            'state' => $state,
            'last_error' => $error,
            'updated_at' => now(),
        ]);
    }
}
