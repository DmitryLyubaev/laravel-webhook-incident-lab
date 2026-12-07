# Laravel webhook incident lab

One synthetic order goes through Laravel, its database queue, and a simulated warehouse over HTTP. A Blade incident page follows the order from its webhook receipt to delivery attempts and reconciliation against the warehouse's MariaDB record.

## Run the baseline

Run the commands in a Docker Compose shell from the checkout root. On Windows, the commands can be run inside WSL.

```sh
docker compose build app
docker compose up -d --wait db warehouse
docker compose run --rm app vendor/bin/phpunit --filter test_retries_a_503_and_reconciles_the_order_once
```

The regression is expected to fail on this baseline with `A warehouse 503 must not mark delivery complete.` The warehouse returned 503 and stored zero orders, while the source shows the delivery as complete. The fixed revision uses the same test.
