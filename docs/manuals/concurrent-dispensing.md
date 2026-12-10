# Concurrent dispensing

All authorized users can open and dispense for the same patient at the same time. There is no exclusive patient owner, access-check button, ownership warning or **Finish dispensing** button. No user needs to release access before another user can continue. This also applies to batch dispensing. Existing claim files are ignored; no claim storage setup or cleanup is required.

Existing permissions still apply. The server validates the signed patient/encounter context and checks that selected orders and prescriptions belong to the patient. Stock deductions, order-status checks, order/medicine coordination and transactions remain in place. Concurrent changes to the same order or stock can still cause an operation to wait or be rejected. Refresh the order list and confirm the result before retrying an unconfirmed operation.

Adding ordinary stock items or prescription items preserves the patient/encounter and linked queue while clearing form inputs. Background access compatibility calls do not repeat charging, issuance or returns.

After charging, use the charge slip that opens on success. If the satellite print window is blocked or closed, use **Open charge slip** in the success message. Main PDIMS opens its in-page charge-slip preview.

Deploy both applications together so neither application enforces the previous exclusive ownership policy. No database migration is required.

## Verification

The standalone regression test uses PHP doubles without booting Laravel or connecting to a database. It covers shared patient access, overlapping batch callbacks, compatibility with old Finish actions and released sessions, and rejection of mismatched patient/order/prescription context.

A human operator must verify two authorized users dispensing for the same patient in staging, including simultaneous updates to the same order or stock. Confirm order status, balances, movements and charge slips, and verify insufficient-stock rejection and rollback. Live database behavior and browser workflows have not been verified by the agent.
