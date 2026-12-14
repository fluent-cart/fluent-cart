<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<?php
/**
 * @var array $answers CheckoutCustomFieldService::getCustomerAnswers() rows.
 */
?>
<table align="center" width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"
       style="margin-bottom:24px">
    <tbody>
    <tr>
        <td colspan="2">
            <p style="font-size:11px;font-weight:700;color:#64748b;margin:0 0 8px;text-transform:uppercase;letter-spacing:0.1em;line-height:16px;">
                <?php echo esc_html__('Additional Details', 'fluent-cart'); ?>
            </p>
        </td>
    </tr>
    <?php foreach ($answers as $answer) : ?>
        <tr style="vertical-align:top;">
            <td style="width:40%;padding:4px 0;font-size:14px;line-height:22px;color:#64748b;">
                <?php echo esc_html($answer['label']); ?>
            </td>
            <td style="padding:4px 0;font-size:14px;line-height:22px;color:rgb(55,65,81);overflow-wrap:anywhere;">
                <?php echo nl2br(esc_html($answer['value'])); ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
