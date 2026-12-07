<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class WebhookController
{
    public function __invoke(Request $request): JsonResponse
    {
        $id = ['required', 'string', 'regex:/\A[A-Z0-9][A-Z0-9-]{0,63}\z/'];
        $payload = $request->validate([
            'event_id' => $id,
            'order_id' => $id,
            'sku' => $id,
            'quantity' => ['required', 'integer', 'between:1,10000'],
            'total_cents' => ['required', 'integer', 'between:0,99999999'],
        ]);

        $orderId = $payload['order_id'];
        $key = hash('sha256', 'warehouse-order:'.$orderId);
        DB::transaction(function () use ($payload, $orderId, $key): void {
            $now = now();
            $inserted = DB::table('orders')->insertOrIgnore($payload + [
                'delivery_key' => $key,
                'state' => 'queued',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 1) {
                // The database queue uses this same connection and inserts before commit.
                Queue::connection('database')->push(new DeliverOrder($orderId, 1), '', config('lab.queue'));

                return;
            }

            $existing = DB::table('orders')->where('order_id', $orderId)->lockForUpdate()->first();
            abort_if($existing === null || $existing->event_id !== $payload['event_id']
                || $existing->sku !== $payload['sku'] || (int) $existing->quantity !== (int) $payload['quantity']
                || (int) $existing->total_cents !== (int) $payload['total_cents'], 409, 'This event or order ID has different data.');
        });

        return response()->json(['order_id' => $orderId, 'delivery_key' => $key], 202);
    }
}
