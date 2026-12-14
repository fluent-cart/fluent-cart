# Payment developer documentation

Start with the lifecycle guide for billing ownership, confirmation, reactivation, and side effects; then use the gateway maps for the concrete adapter paths.

| Guide | Scope |
|---|---|
| [Renewal and confirmation paths](./RENEWAL-CONFIRMATION-PATHS.md) | Manual invoice pay links, reactivation checkout/local paths, browser versus IPN confirmation, vendor renewal events, and other webhook outcomes. |
| [Subscription lifecycle](./SUBSCRIPTION-LIFECYCLE.md) | Checkout versus settlement; manual/system/automatic collection; renewal invoices and events; reactivation; switching versus card update; email, license, access, and refund effects. |
| [Gateway API reference](./APP_GATEWAY_QUICK_REFERENCE.md) | Manager/facade access, capability checks, supported lifecycle entry points, payment/refund error contracts, registration. |
| [Free gateway map](./FREE-GATEWAY-MAP.md) | Stripe, PayPal, COD, and the core Airwallex placeholder. |
| [Pro gateway map](./PRO-GATEWAY-MAP.md) | Mollie, Authorize.Net, and Paddle Billing. |

Updated by source review on 2026-09-10 using core `e96fb86b7` plus the local Stripe renewal-key change, Pro `f803c78c`, and the sibling addon source directories. Source symbols take precedence over line-number hints. Plugin presence and declared capability do not establish activation, valid credentials, or successful live payment behavior. No payment implementation was changed or live transactions executed for this update.
