SELECT source.order_id, source.state, source.last_error,
    (SELECT COUNT(*) FROM warehouse.orders delivered WHERE delivered.order_id = source.order_id) AS warehouse_rows,
    CASE
        WHEN target.order_id IS NULL THEN 'missing'
        WHEN target.delivery_key = source.delivery_key AND target.sku = source.sku
            AND target.quantity = source.quantity AND target.total_cents = source.total_cents THEN 'matched'
        ELSE 'mismatch'
    END AS reconciliation
FROM incident_lab.orders AS source
LEFT JOIN warehouse.orders AS target ON target.order_id = source.order_id
WHERE source.order_id = 'ORD-DEMO-1001';
