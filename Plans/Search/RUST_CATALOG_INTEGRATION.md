# Standalone Rust catalog search

Rust runs on Alnadha at `http://127.0.0.1:9530`. Use that URL from a Laravel process on the same host. For workstation access, forward the port over SSH.

```sh
ssh -N -L 127.0.0.1:9530:127.0.0.1:9530 alnadha
```

Set `DALLELNI_RUST_SEARCH_URL` and supply `DALLELNI_RUST_SEARCH_READ_TOKEN` from the deployment's `SEARCH_TOKEN`. Supply `DALLELNI_RUST_SEARCH_ADMIN_TOKEN` from `SEARCH_ADMIN_TOKEN` in the environment that runs catalog writes. Keep the credentials in server-side configuration and refresh cached Laravel configuration after changing it.

Run the following from the Laravel checkout configured for the authoritative catalog database. The first command previews all four catalogs and reports source, indexed, changed, and stale document counts.

```sh
php artisan search:rust-sync
php artisan search:rust-sync --apply
php artisan search:rust-sync --apply --prune
```

Use `restaurants`, `meals`, `stores`, or `products` as the first argument to select one catalog. `--apply` upserts changed documents. Add `--prune` to delete documents absent from the database after the upserts succeed. An empty source requires `--allow-empty` to prune a populated catalog. Rerun the same command after a failed batch. Each acknowledged upsert replaces a document by its stable ID. Run catalog writes from a single Laravel host and use a separate search deployment for local test writes.

After the initial sync and a search smoke test, set `DALLELNI_RUST_SEARCH_ENABLED=true` to route the existing semantic search services to Rust. Product batch search sends keyed, bounded parallel requests to Rust. The full sync command can run before enabling Rust reads. If `DALLELNI_MEAL_INDEX_ENABLED=true`, configure the admin token for the meal queue worker so the existing incremental job can refresh Rust documents. Use recurring runs of the full sync to refresh the other catalogs and reconcile bulk database changes.
