# Case Template — Orders (Functional)

This is the worked example for `tests/codeception/Cases/Functional/orders.md`. Copy and adapt when drafting any new domain.

**Style rule:** every line is a single English sentence describing the behavior being verified. A non-developer must be able to skim the file and understand what the system is supposed to do. HTTP verbs, status codes, DB column names, event names, and route paths do **not** belong in the spec — they live in the Cest method body.

Numbering is global within the file so each line gets a stable id that maps to a Cest method.

```markdown
# Orders

## Listing and searching
- [ ] 1. Admin can list orders, with the most recent order first by default.
- [ ] 2. Store manager with the "view orders" permission can list orders.
- [ ] 3. Worker without the "view orders" permission cannot list orders.
- [ ] 4. A logged-out visitor cannot access the orders list.
- [ ] 5. Admin can request a specific page size when listing orders.
- [ ] 6. Asking for a page beyond the available results returns an empty list, not an error.
- [ ] 7. Searching orders by part of a customer's email returns only orders belonging to matching customers.
- [ ] 8. Admin can filter orders by status and only orders with that status are returned.
- [ ] 9. Admin can filter orders by payment status and only orders with that payment status are returned.
- [ ] 10. Admin can filter orders by date range and only orders inside the range are returned.
- [ ] 11. Search input that looks like an SQL injection attempt is treated as plain text and never causes a server error.

## Viewing a single order
- [ ] 12. Admin can open an order by id and see the order along with its items, customer, addresses, and transactions.
- [ ] 13. Opening an order that does not exist returns a clear "not found" error.
- [ ] 14. A customer can view their own order.
- [ ] 15. A customer cannot view another customer's order.
- [ ] 16. A soft-deleted order is hidden from the normal single-order view.

## Creating an order
- [ ] 17. Admin can create an order with valid items and customer, and the order receives a unique identifier automatically.
- [ ] 18. Creating an order that is already paid assigns it a receipt number and an invoice number immediately.
- [ ] 19. Creating an order without a customer is rejected with a clear validation error.
- [ ] 20. Creating an order with a negative item quantity is rejected.
- [ ] 21. Money amounts on a created order are stored consistently (e.g. $12.34 round-trips correctly).
- [ ] 22. The order's creation timestamp is recorded in UTC, regardless of the site's timezone.
- [ ] 23. Creating an order triggers an "order created" notification that internal listeners can react to.
- [ ] 24. Creating an order writes an entry in the activity log so admins can see when and by whom it was created.
- [ ] 25. A worker who has the "create orders" permission can create an order.
- [ ] 26. An accountant without the "create orders" permission cannot create an order.

## Updating an order
- [ ] 27. Admin can change an order's status from pending to completed, and the completion time is recorded automatically.
- [ ] 28. Trying to set an order to an unknown status is rejected with a clear error.
- [ ] 29. Marking an order as refunded records the refund time automatically.
- [ ] 30. When two admins update the same order at nearly the same time, the later change wins and neither request errors out.

## Deleting an order
- [ ] 31. Admin can delete an order; the order is removed (or soft-deleted) according to the system's policy.
- [ ] 32. A store manager without the "delete orders" permission cannot delete an order.
- [ ] 33. Deleting an order that does not exist returns a clear "not found" error.

## Refunding an order
- [ ] 34. Admin can refund the full amount of a paid order; the order is marked refunded and stock is restored.
- [ ] 35. Admin can refund part of an order; the order is marked partially refunded and the refund is shared across items in proportion to what each item contributed.
- [ ] 36. Refunding more than the amount paid is rejected with a clear error.
- [ ] 37. Refunding an order that is already fully refunded is rejected.
- [ ] 38. An accountant with the "refund orders" permission can refund an order.
- [ ] 39. A worker without the "refund orders" permission cannot refund an order.

## Webhooks (related to orders)
- [ ] 40. Receiving the same payment-provider webhook event twice does not create duplicate transactions on the order.

## Authentication and CSRF
- [ ] 41. A logged-in admin without a valid security token is still rejected from order-changing actions.
- [ ] 42. An expired security token is rejected with a clear error.
```

## Adapting for other domains

When drafting a new `<domain>.md`:

1. Open `app/Http/Routes/api.php` (or `frontend_routes.php`) and find every route under that domain. For each route, ask "what user-facing thing does this enable?" Use the answer as a section heading.
2. Walk the six scenario buckets (listing, viewing, creating, updating, deleting, domain-specific actions) and for each bucket, write the cases as English sentences describing observable behavior.
3. Skip a bucket only if it genuinely doesn't apply. If you skip, leave a one-line comment explaining why so reviewers know it was considered.
4. Keep one sentence per checkbox. If a sentence needs an "and also" or a comma list to describe two outcomes, it's actually two cases. Split them.
5. Number lines sequentially within the file. Do not renumber when adding lines later — append. Stable ids matter for Cest method docblock backreferences.
6. Re-read the file from top to bottom as if you were a PM. If any line forces you to ask "what does that mean technically?", rewrite it.

## Subject vocabulary

Use human roles, not slugs:

| Internal slug | Use in spec |
|---|---|
| `super_admin` | Admin |
| `manager` | Store manager |
| `worker` | Worker |
| `accountant` | Accountant |
| customer-role WP user | Customer |
| no auth | Logged-out visitor / Guest |

The slug ↔ role mapping happens in the Cest, via the `loginAsSuperAdmin()` / `loginAsManager()` etc. helpers. Spec readers never see slugs.

## Verb vocabulary

Prefer outcome verbs that describe what the user observes:

- *can / cannot*
- *receives / is assigned*
- *is rejected (with a clear error)*
- *is hidden / is shown*
- *is restocked / is deducted*
- *triggers a notification*
- *records the time*
- *is shared across items in proportion to ...*

Avoid HTTP verbs (`POST`, `PUT`, `DELETE`), status numbers (`200`, `403`, `422`), and DB column names. Those are implementation details and they live inside the test body.
