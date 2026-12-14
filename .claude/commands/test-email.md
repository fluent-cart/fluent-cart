# Test Email: $ARGUMENTS

You are testing FluentCart email notifications by sending a test email via WP CLI and verifying the rendered output in the local mail client.

## Environment

- **WordPress root**: `/Volumes/Projects/wp`
- **Plugin root**: `/Volumes/Projects/wp/wp-content/plugins/fluent-cart`
- **Mail client**: `http://mail.test:8025/#` (Mailpit/MailHog — open in Playwright browser to view emails)
- **WP CLI command**: `wp fluent_cart test_email`

## Step 1: Parse Arguments

`$ARGUMENTS` may contain:
- A notification name (e.g., `order_paid_customer`, `order_paid_admin`)
- An order ID (e.g., `--order_id=27`)
- A recipient override (e.g., `--to=dev@example.com`)

If no notification name is provided, default to `order_paid_customer`.
If no order ID is provided, the CLI will auto-pick the latest order.

## Step 2: List Available Notifications (optional)

If `$ARGUMENTS` is `--list` or empty and you need to discover available notifications:

```bash
cd /Volumes/Projects/wp && wp fluent_cart test_email --list
```

This shows all notification names, titles, recipients, and active status.

## Step 3: Find an Order with Items

If no `--order_id` was specified, find an order that has line items (important for testing order-items block):

```bash
cd /Volumes/Projects/wp && wp eval '
global $wpdb;
$order = $wpdb->get_row("SELECT o.id, o.total_amount, o.status, COUNT(oi.id) as item_count FROM {$wpdb->prefix}fct_orders o LEFT JOIN {$wpdb->prefix}fct_order_items oi ON o.id = oi.order_id GROUP BY o.id HAVING item_count > 0 ORDER BY o.id DESC LIMIT 1");
if ($order) echo "order_id={$order->id} items={$order->item_count} status={$order->status} total={$order->total_amount}\n";
else echo "NO_ORDERS_FOUND\n";
'
```

Use the found order ID in the next step.

## Step 4: Send Test Email

```bash
cd /Volumes/Projects/wp && wp fluent_cart test_email <notification_name> --order_id=<id>
```

Examples:
```bash
# Customer order confirmation with specific order
wp fluent_cart test_email order_paid_customer --order_id=27

# Admin notification
wp fluent_cart test_email order_paid_admin --order_id=27

# All notifications at once
wp fluent_cart test_email --all --to=test@example.com --order_id=27
```

**Check the output** — it should say "Email sent successfully." If it fails, report the error.

## Step 5: View Email in Mailpit

Open the Mailpit web UI to view the rendered email:

1. Navigate to `http://mail.test:8025/#`
2. Take a snapshot to see the inbox
3. Click the most recent email (the one just sent)
4. Take a screenshot of the email body to verify the rendered output
5. Save screenshot to `.playwright-mcp/test-email-<notification_name>.png`

### What to Check

- **Order Items block**: Do items loop correctly? Are `{{item.*}}` shortcodes resolved?
- **Styling**: Do background colors, padding, borders, and text colors render?
- **Separators**: Are separators shown between items (if enabled)?
- **Header**: Is the "Order Items" header visible (if enabled)?
- **Other blocks**: Do greeting, addresses, order summary render correctly?
- **Layout**: Do columns align properly? Is spacing reasonable?

## Step 6: Report Results

Summarize:
- Which notification was sent
- Which order was used
- Whether the email rendered correctly
- Any issues found (missing styles, unresolved shortcodes, broken layout)
- Include the screenshot path

## Troubleshooting

- **"No orders found"**: Create a test order first, or use `--to=email` without `--order_id` (will use mock data)
- **"wp_mail returned false"**: Check mail configuration — Mailpit may not be running
- **Unresolved shortcodes** (e.g., `{{item.name}}` appears literally): The block parser loop isn't running — check `FluentBlockParser.php`
- **Missing block in email**: The email template may not have the block saved — check the notification's `email_body` in the `fct_meta` table
