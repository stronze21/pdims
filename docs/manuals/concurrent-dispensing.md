# Concurrent dispensing

## Dispensing ownership

Adding ordinary stock items or prescription items clears only form inputs. It preserves dispensing ownership, the patient/encounter and any linked queue, so the owning tab can continue without recovering or refreshing access. All broad form resets share this preservation rule; quantity, remarks and search-only resets remain targeted. On page initialization, ownership checks run quietly before a conflict overlay can appear.

Ownership heartbeat and automatic recovery requests run in the background; they do not reload the browser page. Responses with unchanged access state skip Livewire rendering. Access changes update the interface. Explicit hrxo update/read lock hints have been removed from ownership-protected issuance, returns and UDDDS order reads. Patient ownership and order-status checks remain enforced; atomic stock deductions, stock-row/medicine coordination, transactions and legacy global inventory gates remain where applicable. SQL Server still takes automatic locks for writes to hrxo, hrxoissue and hrxoreturn.

An unresolved same-login claim now shows only **Checking dispensing access…**, without dimming or blocking the page with a modal. Recovery runs automatically. The conflict overlay appears when a separate responsive owner tab is detected or the server finds an active claim outside this login session. Order mutations still require verified ownership while checking. Detached/cached page instances do not count as live tabs. Heartbeats redraw the page only when the access state changes.

Automatic recovery now checks for an owning tab using browser tab messages. When only the current tab remains, or the owning tab closes, it attempts a fenced transfer of the old same-login claim within approximately 2-8 seconds, without clicking Recover my access. A responding owner prevents transfer. Each transfer checks the exact previous token; competing recovery attempts cannot replay it. An old or suspended page loses write permission if its claim is transferred.

This faster recovery works within the same browser origin and login session when BroadcastChannel is available. Other origins/sessions and unsupported browsers retain the two-minute expiry fallback. A running server request cannot be interrupted. Deliberately finished access stays released until explicitly resumed.

If only your current tab remains but access is blocked, choose **Recover my access**. It first retries normal access, then can replace a matching older tab's claim from this login session without waiting for expiry. The older tab loses permission to write. Recovery cannot override another user's/session's claim or interrupt a request that is still processing. No charging, issuance or return is automatically repeated.

After confirming charging, the satellite reserves a print window and loads the charge slip after charging succeeds. If popups are blocked or that window was closed, use **Open charge slip** in the success message. A failed attempt closes the waiting window. Verify order status before retrying an unconfirmed charge. Main PDIMS opens its in-page charge-slip preview after the processing dialog finishes.

Opening a patient's dispensing encounter claims dispensing access for that browser tab. Other tabs and users see **Dispensing unavailable** and cannot charge, issue, return, or edit that patient's orders. Ownership covers the patient across encounters, including Walk-In and MGH links.

Use **Finish dispensing** when done to release access immediately. In another tab, choose **Retry access** after the original tab finishes. Closing or disconnecting a tab releases idle ownership after two minutes without a successful heartbeat. An active server request retains its guard until processing ends, even if it runs longer than two minutes. A stale tab must explicitly retry before writing again.

Refreshing the owning tab hands access to its new page using a one-time token replacement. Refreshing a blocked tab does not take access from the owner. If the previous request is still running, choose **Retry access** after it finishes. Tabs opened before this fix have no saved refresh identity: stop refreshing, allow two minutes without the old owner renewing, then retry in one tab.

The page renews ownership every 30 seconds. Background tabs or a sleeping computer may stop renewing; refresh the order list after regaining access. Ownership rejection does not automatically retry a charge or issuance.

Blocked tabs now automatically recover released or expired access on their next heartbeat. An abandoned claim can take two minutes after its last renewal plus the next heartbeat to recover. Active owners remain protected. Finish dispensing stays released until Retry access is selected. Refresh handoff preserves the previous identity until the server confirms success, including across failed network requests.

Normal charging no longer takes the global inventory application lock. It validates selected orders against the claimed patient and uses a short billing transaction. Issuance, returns, and stock protection still retain their existing database safeguards. UDDDS charge/issue batches check every selected patient's ownership before starting their mutation transaction; a claimed patient blocks the batch.

## Shared claim storage

Both applications must use the **same physical directory**, accessible to their PHP processes. Configure `DISPENSING_CLAIM_PATH` to the same absolute path in both deployments. In this repository layout, both defaults resolve to main PDIMS `storage/framework/dispensing-claims`. Claims contain hashed patient/owner identities and expiry times, not patient names.

This implementation supports the shared-host deployment. Multiple servers require a shared filesystem with verified cross-host `flock` behavior; separate local directories are not safe. Storage failures block dispensing rather than bypass ownership. Do not delete claim files while requests may be using them. No database table or migration is required.

Other modules, older deployed versions, external HOMIS writers and background maintenance do not all enforce this ownership protocol. Existing database safeguards remain necessary. Ownership is not a promise of zero SQL Server deadlocks.

Use the usual Charge and Issue steps. Normal issuance and standard UDDDS batches can process different medicines at the same time. Requests for the same order or medicine wait for one another. The same medicine remains coordinated across locations because older summary records can lack a location.

If a selected order has already been issued or available stock changes, the attempt is rejected and its inventory changes are rolled back. Refresh the order list and confirm the current status before submitting again. For an unconfirmed result or connection failure, verify the order and stock movements with support before retrying.

Deliveries, transfers, adjustments, background inventory jobs, and UDDDS alternate-fund/replacement processing still use exclusive inventory access to protect legacy summaries. They can temporarily delay normal issuance.

## Deployment and operator verification

Deploy both applications together and restart their long-running PHP/queue processes through the normal deployment procedure. An older process remains safe because it uses the same exclusive gate, but it will still block concurrent issuance. No schema change or migration is required by this change.

The automated standalone check uses PHP doubles only; it does not establish SQL Server runtime behavior. A human operator must verify the following in a disposable staging database with synthetic records before production deployment:

1. Issue different medicines simultaneously from both applications. Confirm each order, balance, movement, summary and stock card agrees.
2. Submit the same order twice and issue the same medicine from two encounters simultaneously, including across locations. Confirm no duplicate issuance, lost summary increments or negative balances.
3. Exhaust stock during a multi-item attempt. Confirm the entire attempt rolls back, including earlier deductions and audit entries.
4. Exercise deliveries, returns, transfers, background jobs and alternate-fund/replacement batches alongside normal issuance. Confirm their exclusive gate excludes concurrent issuers.
5. Check FEFO batch allocation, RIS issuance, prescription links and post-commit queue updates. Check SQL Server lock waits and deadlocks under representative load; physical row/page/index locks may still cause contention.
6. Open the same patient in two tabs, two user sessions and both applications. Verify only one can mutate orders, including direct Livewire requests. Finish and retry access, simulate disconnect/expiry, and attempt a UDDDS batch containing a claimed patient. Confirm the shared directory is the same physical storage for every participating process.

Only deadlocks encountered before the issuance callback starts are retried automatically, up to three attempts. Work that has started is never replayed automatically because callbacks may have effects outside the database transaction.
