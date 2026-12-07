INSERT INTO warehouse.faults (order_id, failures_remaining)
VALUES ('ORD-DEMO-1001', 3)
ON DUPLICATE KEY UPDATE failures_remaining = VALUES(failures_remaining);
