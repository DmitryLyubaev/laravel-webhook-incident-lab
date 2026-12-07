<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $order?->order_id ?? $requestedOrderId }} | Webhook incident</title>
    <link rel="stylesheet" href="{{ asset('incident.css') }}">
</head>
<body>
    <header class="masthead">
        <div class="page-width">Webhook incident</div>
    </header>

    <main class="page-width incident">
        @if (session('status'))
            <p class="flash" role="status">{{ session('status') }}</p>
        @endif

        @if ($order === null)
            <h1>{{ $requestedOrderId }}</h1>
            <section class="panel empty-incident" aria-labelledby="empty-title">
                <h2 id="empty-title">Order not found</h2>
                <p>No source order was found for this ID.</p>
            </section>
        @else
            @php
                $stateLabels = [
                    'queued' => 'Queued',
                    'retrying' => 'Retrying',
                    'delivered' => 'Delivered',
                    'needs_review' => 'Needs review',
                ];
                $reconciliationLabels = [
                    'missing' => 'Missing',
                    'matched' => 'Matched',
                    'mismatch' => 'Mismatch',
                ];
                $outcomeLabels = [
                    'in_progress' => 'In progress',
                    'failed' => 'Failed',
                    'delivered' => 'Delivered',
                ];
            @endphp

            <div class="incident-heading">
                <div>
                    <h1>{{ $order->order_id }}</h1>
                    <div class="delivery-summary">
                        <span>Delivery state</span>
                        <span class="badge" data-status="{{ $order->state }}">{{ $stateLabels[$order->state] }}</span>
                        <span class="run">Run {{ $order->run }}</span>
                    </div>
                </div>
                @if ($order->state === 'needs_review')
                    <form method="POST" action="{{ route('incidents.replay', ['orderId' => $order->order_id]) }}">
                        @csrf
                        <button class="replay" type="submit">Replay delivery</button>
                    </form>
                @endif
            </div>

            <div class="record-grid">
                <section class="panel record" aria-labelledby="source-title">
                    <h2 id="source-title">Source order</h2>
                    <dl class="fields">
                        <div><dt>SKU</dt><dd class="identifier">{{ $order->sku }}</dd></div>
                        <div><dt>Quantity</dt><dd>{{ $order->quantity }}</dd></div>
                        <div><dt>Total</dt><dd>{{ $order->total_cents }} cents</dd></div>
                        <div><dt>Delivery key</dt><dd class="identifier">{{ $order->delivery_key }}</dd></div>
                    </dl>
                </section>

                <section class="panel record" aria-labelledby="warehouse-title">
                    <div class="panel-heading">
                        <h2 id="warehouse-title">MariaDB reconciliation</h2>
                        <span class="badge" data-status="{{ $reconciliation }}">{{ $reconciliationLabels[$reconciliation] }}</span>
                    </div>
                    @if ($warehouse === null)
                        <p class="muted">The warehouse order is missing from MariaDB.</p>
                    @else
                        @if ($reconciliation === 'mismatch')
                            <p class="muted">The warehouse order differs from the source order.</p>
                        @endif
                        <dl class="fields">
                            <div><dt>Order ID</dt><dd class="identifier">{{ $warehouse->order_id }}</dd></div>
                            <div><dt>SKU</dt><dd class="identifier">{{ $warehouse->sku }}</dd></div>
                            <div><dt>Quantity</dt><dd>{{ $warehouse->quantity }}</dd></div>
                            <div><dt>Total</dt><dd>{{ $warehouse->total_cents }} cents</dd></div>
                            <div><dt>Delivery key</dt><dd class="identifier">{{ $warehouse->delivery_key }}</dd></div>
                        </dl>
                    @endif
                </section>

                <section class="panel record" aria-labelledby="receipt-title">
                    <h2 id="receipt-title">Webhook receipt</h2>
                    <dl class="fields">
                        <div><dt>Event ID</dt><dd class="identifier">{{ $order->event_id }}</dd></div>
                        <div><dt>Received at</dt><dd>{{ $order->created_at }}</dd></div>
                    </dl>
                </section>

                <section class="panel record last-error" aria-labelledby="error-title" @if ($order->last_error !== null) data-has-error @endif>
                    <h2 id="error-title">Last error</h2>
                    @if ($order->last_error === null)
                        <p class="muted">No error recorded.</p>
                    @else
                        <p class="error-message">{{ $order->last_error }}</p>
                    @endif
                </section>
            </div>

            <section class="panel history" aria-labelledby="attempts-title">
                <div class="history-heading">
                    <h2 id="attempts-title">Delivery attempts</h2>
                </div>
                <div class="table-scroll" role="region" aria-labelledby="attempts-title" tabindex="0">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">Run</th>
                                <th scope="col">Attempt</th>
                                <th scope="col">Time</th>
                                <th scope="col">HTTP status</th>
                                <th scope="col">Outcome</th>
                                <th scope="col">Error</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($attempts as $attempt)
                                <tr>
                                    <td>{{ $attempt->run }}</td>
                                    <td>{{ $attempt->number }}</td>
                                    <td>{{ $attempt->created_at }}</td>
                                    <td>{{ $attempt->http_status ?? 'None' }}</td>
                                    <td><span class="badge" data-status="{{ $attempt->outcome }}">{{ $outcomeLabels[$attempt->outcome] }}</span></td>
                                    <td class="attempt-error">{{ $attempt->error ?? 'None' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="muted">No delivery attempts recorded.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </main>
</body>
</html>
