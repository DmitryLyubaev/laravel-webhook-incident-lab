CREATE DATABASE IF NOT EXISTS warehouse CHARACTER SET ascii COLLATE ascii_bin;
GRANT ALL PRIVILEGES ON warehouse.* TO 'lab'@'%';

CREATE TABLE warehouse.orders (
    order_id VARCHAR(64) NOT NULL PRIMARY KEY,
    delivery_key CHAR(64) NOT NULL UNIQUE,
    sku VARCHAR(64) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    total_cents INT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE warehouse.faults (
    order_id VARCHAR(64) NOT NULL PRIMARY KEY,
    failures_remaining INT UNSIGNED NOT NULL DEFAULT 0,
    lost_acknowledgements_remaining INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;
