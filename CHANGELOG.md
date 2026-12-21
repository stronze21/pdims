# Changelog

## 2026-12-21

### Errors and fixes

- Dispensing groups available stock before looking up prices and medicine descriptions to reduce repeated work.
- Dispensing narrows order checks and charge slip lookups to the selected records.

## 2026-12-19

### Errors and fixes

- Date filters refresh only date-dependent dashboard figures. Use Refresh for current inventory and queue counts.
- Charging multiple medicines shows one progress step for the group and skips duplicate order keys.
- Dashboard alerts count each stock lot once. Critical stock searches now filter by medicine and location correctly.

## 2026-12-14

### Errors and fixes

- Dispensing now locks the planned stock IDs in a consistent order and applies summary/card changes together before commit. Multi-batch returns credit only the quantity allocated to each batch.

- Pending orders now load in pages with location filters applied to every status; patient search in the pharmacy copy searches all matching pages.
- Removed medicine-wide issuance blocking: stock deductions use their stock IDs, and summaries/cards are protected by their own row IDs with coordinated creation of missing records. Order, rollback and duplicate-job safeguards remain.
- Combined prescription-item counts into one lookup.

- Fixed a prescription refill submission query that contained an invalid trailing comma.
- Reduced refill queue lock duration and repeated prescription-history work while preserving queue numbering and dispensing stock safeguards.
- Added an optional supporting prescription-issuance index migration; existing suitable indexes are preserved.
- Reduced stock-check data transfer and improved daily order date filtering. Morning prescription reordering and daily order generation now run five minutes apart with overlap protection.

## 2026-12-10

### Errors and fixes

- All authorized users can dispense for the same patient without exclusive patient ownership, access recovery or Finish dispensing. Patient/encounter validation, order checks and stock safeguards remain enforced.

- Fixed adding ordinary or prescribed items resetting dispensing ownership to blocked. All broad dispensing form resets now retain patient/encounter, ownership and linked-queue context while clearing form inputs. Ownership initialization stays quiet until access checks finish.

- Removed explicit order-row locks from ownership-protected dispensing issuance, returns and UDDDS processing. Stock safeguards remain. Unchanged ownership heartbeat and automatic recovery checks do not redraw the dispensing page.

- Improved mobile navigation with larger touch targets, keyboard closing/focus handling, safe-area spacing and a scrollable More sheet. The mobile Dispensing shortcut now opens in the current tab rather than a separate window. Satellite mobile menus now expose their real permission-controlled links.

- Dispensing now resolves same-login stale access quietly instead of immediately showing a blocking modal. Detached pages no longer count as live tabs; automatic recovery checks server-known ownership when browser IDs are stale. Unchanged heartbeats no longer redraw the dispensing page.

- Dispensing now automatically recovers an older same-login claim when no owning browser tab responds, including after a tab closes. Live owner tabs remain protected; unsupported browsers and other sessions use the existing expiry fallback.

- Added Recover my access for dispensing claims left by an older tab in the same login session. Recovery invalidates the old page, cannot override another user's claim, and refuses to interrupt a running request.

- Fixed refreshed dispensing tabs losing their prior ownership identity. Blocked tabs now automatically recover abandoned claims after expiry without repeating a charge or issuance.

- Charge-slip previews now wait for successful charging to finish and close the processing dialog before opening. Charging success counts all changed items. The satellite reserves its print window during confirmation to avoid asynchronous popup blocking.

- Fixed Leave dispensing opening a nonexistent dashboard URL by using the application's named dashboard route.

- Fixed the competing-tab dispensing warning disappearing on refresh. A single soft backdrop and compact dialog now render directly from the blocked state, without legacy modal styles or JavaScript opening logic.

- Dispensing now claims patient access per tab, blocks competing tabs/users with a retry dialog, and offers Finish dispensing with recovery after idle expiry. Normal charging no longer takes the global inventory lock; stock safeguards remain in place. UDDDS charge/issue batches honor active patient claims.

## 2026-12-09

### Errors and fixes

- Normal dispensing and standard UDDDS issuance now coordinate selected orders and medicines instead of excluding every other issuer. Stock deductions reject insufficient balances, and failed attempts roll back. Legacy inventory operations retain exclusive access for summary safety.

## 2026-12-04

### Improvements

- Satellite Pharmacy Consumption Summary now supports a validated From/To date and time range, shown in printed and exported reports. Main PDIMS has no corresponding summary surface; its handoff guide documents this workflow.

## 2026-12-03

### Errors and fixes

- ER encounters now support Take Home / MGH dispensing with billing status 02 or 03, recording medicines under Walk-In while retaining the original ER encounter link.

- IO Trans Updated At now shows the actual date and time, including seconds, instead of relative elapsed time.

## 2026-11-16

### Prescriptions

- Printed OPD prescriptions from CDOE now show the saved prescriber signature on the pages for the medicines that prescriber signed.

## 2026-11-04

### Improvements

- Added an in-page charge slip preview with print and PDF options for individual and batch slips in Dispensing.
- Opened dispensing dialogs immediately, with loading feedback for forms that need to fetch or prepare data.

### Errors and fixes

- Kept the Add Item dialog open when stock details finish loading in Dispensing.
- Fixed light and dark appearance resetting when navigating between pages.

- Fixed low-contrast pharmacy table headings in light mode by pairing the header background and text with the active theme.

## 2026-11-03

### Improvements

- Applied the EMR hospital theme throughout pharmacy, portal, dispensing, queue, and account pages, with consistent typography, navigation, forms, tables, and dialogs. Light and dark appearance now follows one remembered preference across pages and browser tabs; printed documents stay light.
- Redesigned pharmacy sign-in using the EMR hospital theme, with responsive layouts, remembered light and dark appearance, password visibility, Caps Lock guidance, and sign-in progress feedback.

## 2026-10-29

### Improvements

- Added pharmacy reports for medicine issuance, returns, stock reconciliation, deliveries, and expiry, with location and fund filters, complete printing, and Excel downloads.
- Stock reconciliation identifies missing historical balances and unexplained differences without changing inventory.
- Reports can optionally summarize equivalent medicines within each fund source, with the same grouping applied to print and Excel downloads.

## 2026-10-21

### Improvements

- Issued UDDDS orders can now be printed by ward and service date, showing patient names, medicines and issued quantities, with each ward starting on a separate page.

### Errors and fixes

- Replacement stock search now runs when leaving the search input instead of while typing.

- UDDDS replacement selection stays hidden until matching stock is found and displays "No record found" for searches without matches.

- Corrected replacement stock labels that caused a malformed UTF-8 error when updating the UDDDS queue.

- UDDDS shortages without an alternate fund now allow selecting replacement medicine stock, with explicit confirmation of original and replacement items, quantities and prices before charging and issuing.

## 2026-10-15

### Errors and fixes

- Satellite pharmacy encounter dispensing now opens when a drug description has no secondary details. Main PDIMS already displays complete descriptions without requiring a separator.

## 2026-10-12

### Improvements

- Delivery reversal opens in a warning modal with a required reason and explicit confirmation before inventory changes.

- Locked deliveries can be reverted when all original batches have sufficient balance, with a required reason and a visible audit trail. Reversal corrects purchase receipts without recording consumption.
