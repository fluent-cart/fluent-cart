<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\Order;
use FluentCart\App\Services\PlanUpgradeService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\SignupFeeUpgradeFactory;

class SignupFeeUpgradeCreditTest extends WPTestCase
{
    /** @dataProvider creditCases */
    public function test_the_merchant_choice_controls_only_signup_fee_credit($plan, $fee, $discount, $days, $included, $excluded): void
    {
        $f = (new SignupFeeUpgradeFactory())->create($plan, $fee, $discount, $days);
        $this->assertSame($included, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item']));
        $this->assertSame($included, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item'], true));
        $this->assertSame($excluded, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item'], false));
    }

    public static function creditCases(): array
    {
        return [
            'immediate' => [20000, 75000, 0, 30, 95000, 20000],
            'mid-cycle' => [20000, 75000, 0, 15, 47500, 10000],
            'no fee' => [20000, 0, 0, 30, 20000, 20000],
            'discount below fee' => [51000, 75000, 30000, 30, 96000, 51000],
            'discount equals fee' => [51000, 75000, 75000, 30, 51000, 51000],
            'discount exceeds fee' => [51000, 75000, 100000, 30, 26000, 26000],
            'discount exceeds total' => [51000, 75000, 126000, 30, 0, 0],
        ];
    }

    /** @dataProvider adjustmentCases */
    public function test_refunds_taxes_and_coupons_are_respected($itemChanges, $feeChanges, $discount, $included, $excluded): void
    {
        $f = (new SignupFeeUpgradeFactory())->create(51000, 75000, $discount);
        if (isset($itemChanges['line_meta'])) {
            $itemChanges['line_meta'] = array_merge((array) $f['item']->line_meta, $itemChanges['line_meta']);
        }
        $f['item']->fill($itemChanges)->save();
        $f['feeItem']->fill($feeChanges)->save();
        $this->assertSame($included, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item']));
        $this->assertSame($excluded, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item'], false));
    }

    public static function adjustmentCases(): array
    {
        return [
            'partial fee refund' => [[], ['refund_total' => 50000], 30000, 46000, 46000],
            'full fee refund' => [[], ['refund_total' => 75000], 30000, 21000, 21000],
            'plan refund' => [['refund_total' => 10000], [], 0, 116000, 41000],
            'exclusive taxes' => [['tax_amount' => 5100], ['tax_amount' => 7500], 0, 138600, 56100],
            'inclusive taxes' => [
                ['tax_amount' => 5100, 'line_meta' => ['tax_config' => ['inclusive' => true]]],
                ['tax_amount' => 7500, 'other_info' => ['tax_inclusion' => 'included']],
                0, 126000, 51000,
            ],
            'coupon-discounted lines' => [
                ['discount_total' => 5100, 'line_total' => 45900],
                ['discount_total' => 7500, 'line_total' => 67500],
                0, 113400, 45900,
            ],
        ];
    }

    public function test_a_paid_renewal_replaces_the_original_fee_in_both_modes(): void
    {
        $f = (new SignupFeeUpgradeFactory())->create();
        $renewal = (new OrderFactory())->create([
            'customer_id' => $f['customer']->id, 'parent_id' => $f['order']->id,
            'type' => 'renewal', 'payment_status' => 'paid', 'currency' => 'USD',
            'total_amount' => 20000, 'total_paid' => 20000,
        ]);
        $item = (new OrderItemFactory())->create($renewal->id, [
            'payment_type' => 'subscription', 'object_id' => $f['item']->object_id,
            'subtotal' => 20000, 'line_total' => 20000,
        ]);
        $source = PlanUpgradeService::upgradeSourceOrder($f['order']);
        $this->assertSame((int) $renewal->id, (int) $source->id);
        $this->assertSame(20000, PlanUpgradeService::calculateUpgradeToDiscount($source, $item, true));
        $this->assertSame(20000, PlanUpgradeService::calculateUpgradeToDiscount($source, $item, false));
    }

    public function test_other_linked_items_and_one_time_purchases_keep_their_credit(): void
    {
        $f = (new SignupFeeUpgradeFactory())->create();
        $f['feeItem']->payment_type = 'onetime';
        $f['feeItem']->save();
        $this->assertSame(95000, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item'], false));
        $f['feeItem']->payment_type = 'signup_fee';
        $f['feeItem']->save();
        $f['item']->payment_type = 'onetime';
        $this->assertSame(95000, PlanUpgradeService::calculateUpgradeToDiscount($f['order'], $f['item'], false));
    }

    public function test_missing_settings_preserve_inclusion_and_exclusion_requires_compatible_pro(): void
    {
        $this->assertTrue(PlanUpgradeService::includesSignupFeeCredit([]));
        $this->assertTrue(PlanUpgradeService::includesSignupFeeCredit(['include_signup_fee' => '1']));
        $this->assertFalse(PlanUpgradeService::includesSignupFeeCredit(['include_signup_fee' => '0']));
        $this->assertFalse(PlanUpgradeService::supportsSignupFeeCreditChoice());
        $result = PlanUpgradeService::saveUpgradeSetting(['include_signup_fee' => '0']);
        $this->assertWPError($result);
        $this->assertSame('signup_fee_credit_requires_pro_update', $result->get_error_code());
    }
}
