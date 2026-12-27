# PGBT-009 — supervised recovery of beta.4.2.0

Incident: workflow run 52041273791, attempt 1, published release 499079892 but
failed on full draft/published metadata equality before advancing
deploy-requests/production. Do not rerun the original run or change the tag,
release or assets. The control ref was still bootstrap 24b533650a8336e29a88f6fd077b0662d9190ac5.

If the ref already contains the expired first request from run 52045586893,
follow the [expired request runbook](operations/pgbt-009-expired-first-request.md).

## Recovery

- Keep the publication flag absent during review and CI. Keep deploy polling off.
- If postponing, restore legacy application crons without overlapping scheduler
  processes. Before the next maintenance window, repeat the host preflight,
  backup/restore checks and pause/drain the legacy jobs.
- Merge this corrective PR normally; wait for all required checks on main.
- Verify that the original immutable artifact 17947768338 from run 52041273791
  is still available (expires 2026-12-28 02:00 UTC); no fallback to a rebuild or
  arbitrary existing release. If expired, stop for a separate recovery review.
- In the protected environment re-enable publication only within the reviewed
  window. Dispatch **Publish existing verified tag** on main with tag
  beta.4.2.0, sequence 1, recover_partial_release checked, backup_confirmed
  checked. This is a new dispatch, not a rerun of the failed job.
- Package uses only the original artifact, verifies both pinned SHA-256 digests
  and exact tagged runtime, and transfers it to the protected publish job.
- Review package success and approve production manually. The publish job
  verifies CI and original bytes again, requires the exact bootstrap ref and
  pinned public release identity, downloads and compares both assets, checks
  identity again, then signs and pushes the request without editing the release.
- Observe the request ref and validate the authenticated server state before
  any host execution; continue with the existing supervised runbook. If the
  request has been pushed, do not dispatch again. Remove the publication flag
  after the supervised window.

The normal path still creates a new draft and compares both asset bytes before
and after publication, while comparing only stable asset/release identity.
No changes to the tagged runtime, server control bundle, signing contract,
CI workflow definition or polling/apply procedures are required here.
