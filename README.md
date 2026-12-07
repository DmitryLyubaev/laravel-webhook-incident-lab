# Laravel webhook incident lab

A storefront gets HTTP 202 for a synthetic order, but the warehouse returns HTTP 503. This lab shows how the database queue can hide that failure and how to verify that recovery actually delivered the order.

PHP 8.4, Laravel 13, MariaDB and the warehouse HTTP simulator run in Docker Compose. The app binds to loopback. The app and warehouse use separate schemas in the same MariaDB service.

## Run the fixed tests

Use Docker Compose from the checkout root. On Windows, run the commands in WSL.

```sh
export COMPOSE_PROJECT_NAME=webhook-fixed LAB_PORT=8091 LAB_RETRY_DELAY=0
docker compose build app
docker compose up -d --wait db warehouse
docker compose run --rm app vendor/bin/phpunit
```

The suite uses real MariaDB tables and warehouse HTTP requests. Each work step launches a new Artisan worker process. Checks cover sender redelivery, rollback when queue insertion fails, recovery after a 503, exhaustion and replay, retry after the warehouse saved an order but returned 503, and recovery from an interrupted final worker reservation.

## Run the same regression on the buggy revision

From the main checkout, make a separate checkout of the tag. Use a separate shell so the two Compose projects keep separate database volumes and ports.

```sh
git clone --branch buggy-baseline . ../laravel-webhook-incident-baseline
cd ../laravel-webhook-incident-baseline
export COMPOSE_PROJECT_NAME=webhook-buggy LAB_PORT=8092 LAB_RETRY_DELAY=0
docker compose build app
docker compose up -d --wait db warehouse
docker compose run --rm app vendor/bin/phpunit --filter test_retries_a_503_and_reconciles_the_order_once
```

The tagged test exits with one failure. It expects `retrying` after HTTP 503 and receives `delivered`. The same test passes on `main`.

## Walk through the incident

Run these steps once in each Compose project. The fault fixture makes the warehouse return 503 three times for the demo order.

```sh
docker compose run --rm app php artisan migrate --force
docker compose up -d app
curl --retry 10 --retry-all-errors --retry-delay 1 -fsS http://127.0.0.1:$LAB_PORT/up >/dev/null
docker compose exec -T -e MYSQL_PWD=lab-password db mariadb -u lab < fixtures/warehouse-offline.sql
curl -i http://127.0.0.1:$LAB_PORT/api/webhooks/orders \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data-binary @fixtures/order.json
docker compose run --rm worker php artisan queue:work database --once --sleep=0 --timeout=10
docker compose exec -T -e MYSQL_PWD=lab-password db mariadb -u lab --batch < fixtures/reconcile.sql
```

Open the incident page for [the buggy checkout](http://127.0.0.1:8092/incidents/ORD-DEMO-1001) or [the fixed checkout](http://127.0.0.1:8091/incidents/ORD-DEMO-1001).

| Point in the walkthrough | Delivery state | Last attempt | Warehouse rows | Reconciliation |
| --- | --- | --- | ---: | --- |
| Buggy, after its first attempt | Delivered | HTTP 503 | 0 | Missing |
| Fixed, after its first attempt | Retrying | HTTP 503 | 0 | Missing |
| Fixed, after three attempts | Needs review | HTTP 503 | 0 | Missing |
| Fixed, after replay | Delivered | HTTP 201 | 1 | Matched |

On the fixed checkout, run two more work steps to exhaust the initial budget. Then start and restart the worker.

```sh
docker compose run --rm worker php artisan queue:work database --once --sleep=0 --timeout=10
docker compose run --rm worker php artisan queue:work database --once --sleep=0 --timeout=10
docker compose up -d worker
docker compose restart worker
```

Refresh the incident page, select **Replay delivery**, then refresh again to see the new attempt. Run the reconciliation command again. It compares the delivery key, SKU, quantity and total in both schemas and reports one matching warehouse row.

The receipt and queue row commit together before Laravel returns HTTP 202. Only a warehouse acknowledgement marks the fixed delivery complete. An operator replay starts another three-attempt run with the original delivery key, and a unique key in the warehouse keeps repeated requests from creating another order.

Use `docker compose down` when finished. To repeat the walkthrough with fresh data, use a new Compose project name.
