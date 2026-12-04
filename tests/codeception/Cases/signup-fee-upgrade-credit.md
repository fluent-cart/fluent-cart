# Signup fee upgrade credit

## Calculation (Integration)

- [x] Existing callers and paths include the signup fee by default.
- [x] A merchant can exclude the signup fee from immediate and mid-cycle credit.
- [x] Exclusion offsets a previous upgrade discount against the remaining signup fee first.
- [x] Both policies respect refunds, inclusive and exclusive tax, and discounted line totals.
- [x] A paid renewal replaces the original signup-fee order as the credit source.
- [x] Other linked item types and one-time purchases retain their credit.
- [x] Exclusion cannot be saved without compatible Pro checkout support.

## Settings (Functional)

- [x] Admin can save and edit a legacy path without changing its inclusion policy.
- [x] Invalid values and unsupported exclusion requests are rejected without creating a path.

## Portal and checkout (IntegrationPro)

- [x] Portal and checkout agree for legacy, included, and excluded signup fees.
- [x] Portal and checkout agree mid-cycle and after a paid renewal.
- [x] Editing the discount or disabling proration preserves a saved exclusion choice.

## Admin form (mounted Vue)

- [x] New paths include the fee by default and preserve the choice while toggling proration.
- [x] Editing a path loads and submits its saved choice, including legacy paths.
- [x] A failed save retains the edited choice.
- [x] Older Pro cannot enable exclusion, but a merchant can return a path to inclusion.
