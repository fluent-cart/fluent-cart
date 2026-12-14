# S3-compatible storage providers (Pro)

Admins add their own S3-API storage (DigitalOcean Spaces, Wasabi, Backblaze B2, MinIO, R2, ...) by typing an endpoint and keys. No code per provider.

## Decisions (user interview, 2026-11-30)

- **Many providers.** Storage Providers screen gets an **Add provider** button. Its modal asks for **name + endpoint**. Save, then redirect to that provider's own settings page, the same layout as the S3 / R2 inner pages.
- **Settings page:** endpoint, region (free text, default `auto`), access key, secret key, bucket, path-style toggle.
- **S3 and R2 are not touched.** All new files. Existing `s3` / `r2` slugs and their stored files stay as they are.
- **Endpoint:** `https://` only, public hosts only (block localhost / private / reserved IPs, also after DNS resolve).
- **Delete:** blocked while any downloadable file uses the provider ("Used by N files").
- **Test with free services only:** MinIO play server (`https://play.min.io`, path-style, public test keys) and Backblaze B2 free tier (virtual-host style).
- Lives in **Pro**. Core gets only a generic extension point (no Pro checks in free).

## How it fits core

Core storage is slug-driven: `BaseStorageDriver::init()` registers via `fluent_cart/storage/get_global_storage_drivers`, `..._settings_routes`, `get_global_storage_settings_{slug}`, `get_global_storage_driver_status_{slug}`, `verify_driver_connect_info_{slug}`. So each saved provider is one driver instance with its own slug (e.g. `s3c_<id>`). Downloads store the driver slug; `StorageBucketResolver::resolve()` resolves the bucket per slug.

Reference driver to copy from: Pro `app/Services/FileSystem/Drivers/R2/*` (SigV4, no AWS-only calls). Use one shared SigV4 signer for the new driver, not a copy per file.

## PR slices (vertical, free + Pro ship together per slice)

| # | Slice | What a store owner gets |
|---|-------|-------------------------|
| 1 | Basic | Add provider button + modal (name, endpoint), provider row in the list, its settings page (all fields saved, secret hidden), enable/disable, delete (blocked when in use). |
| 2 | Connection check | Verify button on the settings page: signed HEAD bucket against the endpoint; clear error for bad keys / bucket / endpoint. |
| 3 | Files | Upload from product editor, signed customer download, delete, file browser with search. |
| 4 | Bucket list | Bucket dropdown fetched from the provider instead of typing it. |
| later | Create bucket | Not in this round. |
