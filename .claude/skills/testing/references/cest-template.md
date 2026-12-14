# Cest Template

Skeleton for a functional Cest with all conventions applied. Copy when starting a new file.

The case file (`Cases/Functional/orders.md`) reads like product requirements written for a human. The Cest reads like a programmer's restatement of those requirements: the method name says the same thing in PHP-friendly form, the docblock quotes the original sentence, and the body contains the technical assertions (HTTP verbs, status codes, DB checks) that prove the requirement holds.

## File: `tests/codeception/Functional/Rest/Orders/CreateOrderCest.php`

```php
<?php

namespace Tests\Functional\Rest\Orders;

use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\FunctionalTester;

/**
 * Spec: tests/codeception/Cases/Functional/orders.md → "Creating an order" section, items 17–26.
 *
 * One Cest per user-facing action. Each public method maps 1:1 to a checkbox in
 * the spec. The first line of every method's docblock quotes the spec sentence
 * verbatim so reviewers can jump back to the requirement without translating
 * code into English.
 */
class CreateOrderCest
{
    // No _before needed for isolation: since TC-048 the Functional module's
    // own _before hook restores the full DB + cache + runtime baseline ahead
    // of every test. Add a _before only for real per-test fixtures.

    /**
     * Spec: Cases/Functional/orders.md [17]
     *   "Admin can create an order with valid items and customer,
     *    and the order receives a unique identifier automatically."
     */
    public function adminCanCreateOrderWithValidItems(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $customer = CustomerFactory::create();
        $product  = ProductFactory::createSimple(['price' => 1234]); // cents

        [$status, $body] = $I->post('/fluent-cart/v2/orders', [
            'customer_id'    => $customer->id,
            'items'          => [['product_id' => $product->id, 'qty' => 1, 'price' => 1234]],
            'payment_status' => 'pending',
        ]);

        $I->seeResponseCodeIs(201);
        $I->seeResponseJsonMatchesSubset(['order' => ['status' => 'pending']]);

        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$wpdb->prefix}fct_orders WHERE id = %d", $body['order']['id']),
            ARRAY_A
        );

        Assert::assertNotEmpty($row['uuid'], 'created order must receive a uuid automatically');
        Assert::assertNull($row['receipt_number'], 'pending order must not yet have a receipt number');
        Assert::assertSame(1234, (int) $row['subtotal'], 'subtotal stored in cents'); // cents
    }

    /**
     * Spec: Cases/Functional/orders.md [18]
     *   "Creating an order that is already paid assigns it a receipt number
     *    and an invoice number immediately."
     */
    public function paidOrderReceivesReceiptAndInvoiceNumber(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $customer = CustomerFactory::create();
        $product  = ProductFactory::createSimple(['price' => 5000]);

        [$status, $body] = $I->post('/fluent-cart/v2/orders', [
            'customer_id'    => $customer->id,
            'items'          => [['product_id' => $product->id, 'qty' => 1, 'price' => 5000]],
            'payment_status' => 'paid',
        ]);

        $I->seeResponseCodeIs(201);
        Assert::assertNotEmpty($body['order']['receipt_number'], 'paid order must get a receipt number');
        Assert::assertNotEmpty($body['order']['invoice_no'], 'paid order must get an invoice number');
    }

    /**
     * Spec: Cases/Functional/orders.md [19]
     *   "Creating an order without a customer is rejected with a clear validation error."
     */
    public function creatingOrderWithoutCustomerIsRejected(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();

        [$status, $body] = $I->post('/fluent-cart/v2/orders', [
            'items' => [],
        ]);

        $I->seeResponseCodeIs(422);
        $I->seeResponseJsonMatchesSubset(['errors' => ['customer_id' => null]]);
    }

    /**
     * Spec: Cases/Functional/orders.md [26]
     *   "An accountant without the 'create orders' permission cannot create an order."
     */
    public function accountantWithoutCreatePermissionCannotCreateOrder(FunctionalTester $I): void
    {
        $I->loginAsAccountant();

        [$status] = $I->post('/fluent-cart/v2/orders', [
            'customer_id' => 1,
            'items'       => [],
        ]);

        $I->seeResponseCodeIs(403);
    }
}
```

## Conventions enforced by this template

- **Method name = sentence in code.** Read the spec line, then turn the same words into a camelCase method name. *"Admin can create an order with valid items"* → `adminCanCreateOrderWithValidItems`. *"Creating an order without a customer is rejected"* → `creatingOrderWithoutCustomerIsRejected`. The reader should be able to translate either direction without thinking.
- **Docblock quotes the spec sentence.** Verbatim. Including the checkbox number. This is the only acceptable form of comment in the file — no narration, no "what this test does", no TODOs.
- **Implementation details stay inside the body.** HTTP verb, route path, status code, DB column names — none of these appear in the spec or the method name. They appear only in the assertions.
- **PHPUnit asserts: import `Assert`, drop the leading backslash.** Codeception's auto-generated actor (`Tests\Support\FunctionalTester`) only proxies public methods from helper modules — none of `Codeception\Module`'s protected `assertX(...)` wrappers are forwarded. `$I->assertContains(...)`, `$I->assertSame(...)`, etc. all fail with `Call to undefined method Tests\Support\FunctionalTester::assertX`. Use the PHPUnit static API instead, imported once at the top of the file: `use PHPUnit\Framework\Assert;` then `Assert::assertContains(...)`. Don't write the fully-qualified `\PHPUnit\Framework\Assert::assertX(...)` on every line — the leading backslash and namespace path are visual noise that obscure intent. The exception is `\PHPUnit\Framework\Assert::markTestSkipped(...)` inside skip stubs (`SUSPECTED-BUG:` / `CODEX-REVIEW-NEEDED:`): keep the fully-qualified form there so the tag line is self-contained and greppable.
- **Every assertion takes a message argument.** `Assert::assertNotEmpty($v)` without a message produces a silent failure that's painful to triage in CI. Always pass the trailing message arg explaining what the assertion proves: `Assert::assertNotEmpty($body['order']['uuid'], 'create response must echo back the auto-generated uuid')`. Same for `assertSame`, `assertContains`, `assertNotContains`, `assertLessThan`, etc. The exception is `$I->seeResponseCodeIs(...)` — the helper actor already includes the response body in the failure message.
- **Don't reinvent existing asserts.** `array_search($id, $ids) !== false` followed by `assertNotFalse` reinvents `assertContains($id, $ids)`. `count($a) === 2 && in_array($x, $a)` reinvents `assertCount(2, ...)` + `assertContains(...)`. Use the dedicated assertion. Same for `assertEmpty`, `assertNotEmpty`, `assertCount`, `assertArrayHasKey`, `assertStringContainsString`, `assertStringNotContainsString`, `assertGreaterThan`, `assertLessThan`, `assertSame`, `assertEquals`. Manual array_keys/array_column followed by `assertContains` on the extracted ids is fine; manual `=== false` checks aren't.
- **No isolation boilerplate.** The module `_before` (TC-048) restores DB, object cache, and runtime state before every test — write a `_before`/`_after` only for genuine per-test fixtures or listener arming (`armStockListeners`/`disarmStockListeners`).
- **Factories own object creation.** Never `Order::create([...])` inline.
- **Test independence — never call another Cest's method as setup.** A test that needs a product calls `ProductFactory::create()`, not `(new ProductCreateCest())->adminCanCreateProduct($I)`. Test methods are not fixtures; they have their own assertions and can be skipped or fail for environmental reasons. Shared setup logic lives in factories (single object) or traits under `tests/codeception/Support/Traits/` (multi-step flows). See the decision table in `.claude/skills/testing/SKILL.md`.
- **A red test that is right stays red.** When a method fails after `vendor/bin/codecept run`, first rule out test bugs (route, role, cents, GMT, factory state, mock, response shape). If the test is verified correct, production is wrong: do not skip, tag or loosen it; report the production `file:line` and mechanism to the owner. Full triage checklist: `.claude/skills/testing/SKILL.md` "Failure triage".
- **Batch review after the domain is done.** Once every spec line is green or reported as a production bug, run one review pass per `.claude/skills/testing/SKILL.md` "Review gate" (false positives, missing side-effect asserts, wrong auth, any markTestSkipped, loosened assertions). Apply blocker findings once, re-run, done.
- **Both response and DB asserted on writes.** Either alone misses bugs.
- **Money asserted in cents at the DB boundary.** Pretty-format conversions belong in service tests.
- **Permission denial is its own method, not a side branch.** The spec already has separate sentences for "Worker can do X" and "Worker cannot do Y" — the Cest mirrors that.

## Translating spec sentences into method names — examples

| Spec sentence | Method name |
|---|---|
| Admin can create an order with valid items and customer. | `adminCanCreateOrderWithValidItems` |
| Creating an order without a customer is rejected with a clear validation error. | `creatingOrderWithoutCustomerIsRejected` |
| Worker without the "view orders" permission cannot list orders. | `workerWithoutViewPermissionCannotListOrders` |
| Refunding more than the amount paid is rejected with a clear error. | `refundExceedingPaidAmountIsRejected` |
| Receiving the same payment-provider webhook event twice does not create duplicate transactions. | `duplicateWebhookEventDoesNotCreateDuplicateTransaction` |
| The order's creation timestamp is recorded in UTC, regardless of the site's timezone. | `orderCreationTimestampIsRecordedInUtc` |

The pattern: drop articles, keep the subject and the verb, fold the condition into the name. If the result exceeds ~6 words, prefer a shorter restatement that still tracks back to the sentence. Reviewers will check that the method name and the docblock quote agree in meaning.
