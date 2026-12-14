<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<?php
/**
 * @var \FluentCart\Framework\Database\Orm\Collection $subscriptions
 * @var \FluentCart\App\Models\Order $order
 */
?>
<?php if ($subscriptions->count() > 0): ?>

<div style="font-size:16px;font-weight:600;color:rgb(44,62,80);margin: 16px 0 0 0;line-height:24px;">
    <?php echo esc_html__('Subscription Details', 'fluent-cart'); ?>
</div>

<div style="padding: 6px 0 0 10px; display: flex; flex-direction: column;gap:12px;font-size: 14px;color:#4b5563;">
    <table role="presentation"
           style="width: 100%;vertical-align: bottom;border-spacing: 0;padding: 0;margin-bottom: 10px;border:none;">
        <tbody>


        <?php foreach ($subscriptions as $subs): ?>
            <tr>
                <td style="width: 50%;border:none;padding: 1px 0;vertical-align: middle;">
                    <p style="margin: 0;">
                        <?php echo esc_html($subs->display_item_name); ?>
                    </p>


                </td>

                <td style="width: 50%;text-align:right;vertical-align: top;border:none;padding: 1px 0;">
                    <div>
                        <?php if (!empty($subs->payment_info)) : ?>
                                <span>
                                    <?php echo $subs->payment_info; // @phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                </span>
                        <?php endif; ?>

                        <?php if (!empty($subs->next_billing_date) && $subs->willRenew()) : ?>
                            <p style="font-size:12px;color:rgb(75,85,99);line-height:20px;margin: 3px 0 0 0;">
                                <?php
                                // A manual subscription renews only when the customer pays the invoice.
                                if ($subs->isManual()) :
                                    printf(
                                        /* translators: %1$s is the due date and time of the next manual payment */
                                        esc_html__('- Next payment due on %1$s', 'fluent-cart'),
                                        esc_html(
                                            \FluentCart\App\Services\DateTime\DateFormatter::format($subs->next_billing_date, true, $order)
                                        )
                                    );
                                else :
                                printf(
                                    /* translators: %s is the auto-renewal date and time */
                                    esc_html__('- Auto renews on %s', 'fluent-cart'),
                                    esc_html(
                                        \FluentCart\App\Services\DateTime\DateFormatter::format($subs->next_billing_date, true, $order)
                                    )
                                );
                                endif;
                                ?>
                            </p>
                        <?php elseif ($subs->accessValidUntil()) : ?>
                            <p style="font-size:12px;color:rgb(75,85,99);line-height:20px;margin: 3px 0 0 0;">
                                <?php
                                printf(
                                    /* translators: %1$s is the date the customer's access ends */
                                    esc_html__('- Access valid until %1$s', 'fluent-cart'),
                                    esc_html(
                                        \FluentCart\App\Services\DateTime\DateFormatter::format($subs->accessValidUntil(), false, $order)
                                    )
                                );
                                ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
