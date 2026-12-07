<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\View\View;

final class IncidentController
{
    public function show(string $orderId): View
    {
        $order = DB::table('orders')->where('order_id', $orderId)->first();
        $attempts = DB::table('delivery_attempts')->where('order_id', $orderId)->orderBy('id')->get();
        $warehouse = $order ? DB::connection('warehouse')->table('orders')->where('order_id', $orderId)->first() : null;
        $reconciliation = match (true) {
            $warehouse === null => 'missing',
            $warehouse->delivery_key === $order->delivery_key && $warehouse->sku === $order->sku
                && (int) $warehouse->quantity === (int) $order->quantity
                && (int) $warehouse->total_cents === (int) $order->total_cents => 'matched',
            default => 'mismatch',
        };
        $requestedOrderId = $orderId;

        return view('incident', compact('order', 'attempts', 'warehouse', 'reconciliation', 'requestedOrderId'));
    }

    public function replay(string $orderId): RedirectResponse
    {
        $queued = DB::transaction(function () use ($orderId): bool {
            $order = DB::table('orders')->where('order_id', $orderId)->lockForUpdate()->first();
            abort_if($order === null, 404);
            if ($order->state !== 'needs_review') {
                return false;
            }

            $run = $order->run + 1;
            DB::table('orders')->where('order_id', $orderId)->update([
                'run' => $run,
                'state' => 'queued',
                'updated_at' => now(),
            ]);
            Queue::connection('database')->push(new DeliverOrder($orderId, $run), '', config('lab.queue'));

            return true;
        });

        return redirect()->route('incidents.show', ['orderId' => $orderId])
            ->with('status', $queued ? 'Replay queued.' : 'This delivery does not need replay.');
    }
}
