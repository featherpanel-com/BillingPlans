# Changelog

## 2026-12-28

- Fixed plan upgrades and downgrades charging credits without changing the server or VDS resources.
- Plan changes that cannot be applied are rejected or rolled back, including the credits.
- Plan changes keep the renewal date and only charge or refund the time left in the current period.
- The change plan dialog shows the exact amount before confirming.
- Fixed category icons rejecting image URLs. URLs can now be up to 2048 characters, and icons that are not valid get a clear message.
- Slider extras of the old plan are credited when changing plans.

## 2026-10-05

- Added VDS / virtual machine billing plans alongside game server plans.
- Added admin controls for VM nodes, templates, CPU, memory, disk, storage, bridge, boot policy, backups, and cloud-init credentials.
- Added asynchronous VDS provisioning through FeatherPanel's VM task queue.
- Added subscription tracking for VM creation tasks and VM instance IDs.
- Added automatic VDS start, stop, and delete actions for renewals, suspension, cancellation, and termination.
- Added VDS provisioning reconciliation to the billing cron.
- Added VDS details to the client subscription view and checkout flow.
- Preserved the existing coupon and free-checkout improvements.
