# Webhook incident lab

A synthetic order is accepted by Laravel and delivered by a database queue worker over HTTP. A simulated warehouse writes to a separate schema on the Compose MariaDB instance. One Blade page compares the stored source order with the stored warehouse order and displays the queue attempts.

The baseline shows a delivery marked complete after a warehouse 503. The fixed worker retries transient failures up to three attempts per run. An operator can start a fresh run after exhaustion, and both runs use the same delivery key. The warehouse returns the existing record on repeated delivery of identical data.

Insert the source order and its queue job in the same MariaDB transaction. Record attempts before the HTTP call. Run the regression with real worker processes and the warehouse HTTP service. Use a tag to preserve the failing baseline and keep the fixed revision as the default demo.
