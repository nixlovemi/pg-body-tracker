# Release label in the UI

The existing public-site footer, login card and administration footer share
`layout.partials.deploy-tag`. By default the label is rendered only from a
confirmed deployment receipt (the existing deployment-status reader).

## Manual installation

After verifying the installed release content and before reopening the application,
set these two values in the host's private .env:

```dotenv
PGBT_RELEASE_DISPLAY_SOURCE=manual
PGBT_MANUAL_RELEASE_TAG=beta.4.2.1
```

The tag above is an example; use the exact tag actually installed and verified.
Do not set a future version in production. Invalidate Laravel's configuration
cache with `php artisan config:clear` using the correct server PHP executable
if the configuration is cached, or rebuild it according to the deployment runbook.
Check the three UI locations. On rollback, restore the previous verified tag,
or disable the manual label if the installed version is uncertain.

The manual mode is for display only. It does not change the deployment ledger,
receipt, private state, authenticated status endpoint, or deployment admission.

## Receipt-based automation

Before activating a deployment mechanism that supplies confirmed receipts,
switch the UI source back:

```dotenv
PGBT_RELEASE_DISPLAY_SOURCE=confirmed
PGBT_MANUAL_RELEASE_TAG=
```

Refresh the Laravel configuration cache as appropriate. Confirmed mode never
falls back to a manual tag, even if an old manual value remains in .env.
An unknown source or invalid tag hides the label rather than inventing a version.
If a new automated mechanism uses different receipt semantics, adapt the
presentation reader as part of that implementation, with tests.
