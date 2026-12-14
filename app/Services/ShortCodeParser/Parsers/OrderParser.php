<?php

namespace FluentCart\App\Services\ShortCodeParser\Parsers;

use FluentCart\Api\CurrencySettings;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\DateTime\DateTime;
use FluentCart\App\Services\DateTime\DateFormatter;
use FluentCart\App\Services\Email\EmailDirection;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Payments\PaymentReceipt;
use FluentCart\App\Services\TemplateService;
use FluentCart\App\Services\Renderer\Receipt\StoreBusinessInfoHelper;
use FluentCart\App\Services\Renderer\Receipt\TaxSummaryHelper;
use FluentCart\App\Services\ShortCodeParser\ShortcodeTemplateBuilder;
use FluentCart\Framework\Database\Orm\Model;
use FluentCart\Framework\Support\Arr;
use FluentCart\Framework\Support\Str;
use FluentCartPro\App\Modules\Licensing\Models\License;

class OrderParser extends BaseParser
{
    private StoreSettings $storeSettings;
    private $order;
    private $orderTz;

    private $licenses;

    private bool $licenseLoaded = false;

    private $subscriptions;

    private bool $subscriptionLoaded = false;

    public function __construct($data)
    {
        $this->storeSettings = new StoreSettings();
        $this->order = Arr::get($data, 'order');
        $config = Arr::wrap(
            Arr::get($this->order, 'config')
        );
        $rawTz = Arr::get($config, 'user_tz', 'UTC');
        $this->orderTz = (@timezone_open($rawTz) !== false) ? $rawTz : 'UTC';
        $orderId = Arr::get($this->order, 'id');


        parent::__construct($data);
    }

//    protected array $methodMap = [
//        'customer_dashboard_link' => 'getCustomerDashboardLink',
//        'payment_summary' => 'getPaymentSummary',
//        'payment_receipt' => 'getPaymentReceipt',
//    ];

    protected array $methodMap = [
        'item_count'         => 'getItemCount',
        'review_url'         => 'getReviewUrl',
        'is_digital'         => 'getIsDigital',
        'store_vat_display'                => 'getStoreVatDisplay',
        'store_company_name'               => 'getStoreCompanyName',
        'store_company_display'            => 'getStoreCompanyDisplay',
        'store_seller_name'                => 'getStoreSellerName',
        'store_legal_registration_id'      => 'getStoreLegalRegistrationId',
        'store_legal_registration_display' => 'getStoreLegalRegistrationDisplay',
        'store_seller_vat_id'              => 'getStoreSellerVatId',
        'store_seller_vat_display'         => 'getStoreSellerVatDisplay',
        'store_seller_tax_id'              => 'getStoreSellerTaxId',
        'store_tax_display'                => 'getStoreTaxDisplay',
        'buyer_vat_display'                => 'getBuyerVatDisplay',
        'buyer_company_name'               => 'getBuyerCompanyName',
        'buyer_legal_registration_id'      => 'getBuyerLegalRegistrationId',
        'buyer_reverse_charge_declaration' => 'getBuyerReverseChargeDeclaration',
        'tax_breakdown'                    => 'getTaxBreakdown',
        'fee_lines'                        => 'getFeeLines',
        'payment_method_human'             => 'getPaymentMethodTitle',
        'payment_instructions'             => 'getPaymentInstructions',
    ];

    protected array $attributeMap = [
        'id'         => 'order.id',
        'status'     => 'order.status',
        'created_at' => 'order.created_at',
        'updated_at' => 'order.updated_at',
        'parent_id' => 'order.parent_id',
        'invoice_no' => 'order.invoice_no',
        'fulfillment_type' => 'order.fulfillment_type',
        'type' => 'order.type',
        'customer_id' => 'order.customer_id',
        'payment_method' => 'order.payment_method',
        'payment_status' => 'order.payment_status',
        'currency' => 'order.currency',
        'rate' => 'order.rate',
        'note' => 'order.note',
        'ip_address' => 'order.ip_address',
        'completed_at' => 'order.completed_at',
        'refunded_at' => 'order.refunded_at',
        'uuid' => 'order.uuid',
        'customer.email' => 'order.customer.email',
        'customer.first_name' => 'order.customer.first_name',
        'customer.last_name' => 'order.customer.last_name',
        'customer.full_name' => 'order.customer.full_name',
    ];

    protected array $centColumns = [
        'total_amount',
        'subtotal',
        'discount_tax',
        'manual_discount_total',
        'coupon_discount_total',
        'shipping_tax',
        'shipping_total',
        'fee_total',
        'tax_total',
        'total_paid',
        'total_refund'
    ];

    public function parse($accessor = '', $code = '', $transformer = null): ?string
    {
        // Unpaid orders have no invoice number yet: show the uuid, unless the
        // template sets its own fallback, even an empty one ({{order.invoice_no|}}).
        if ($accessor === 'invoice_no' && !array_key_exists('default_value', (array) $transformer)) {
            return $this->getOrderRef();
        }

        if ($this->shouldParseAddress($accessor)) {
            return $this->parseAddressFields($accessor);
        }

        if (in_array($accessor, ['updated_at', 'created_at'])) {
            $date = Arr::get($this->data, $this->attributeMap[$accessor]);
            $timestamp = DateTime::anyTimeToGmt($date)->getTimestamp();

            // Through DateFormatter so the store's format and timezone settings
            // reach this too; orderTz is only consulted on the Browser source.
            $date = DateFormatter::format($timestamp, false, $this->orderTz);

            return Helper::translateNumber($date);
        }

        // Handle _formatted suffix for cent columns (e.g. total_amount_formatted)
        $formattedSuffix = '_formatted';
        if (Str::endsWith($accessor, $formattedSuffix)) {
            $baseAccessor = substr($accessor, 0, -strlen($formattedSuffix));
            if (in_array($baseAccessor, $this->centColumns)) {
                $amount = Arr::get($this->order, $baseAccessor);
                if (!is_numeric($amount)) {
                    return (string) $amount;
                }
                return CurrencySettings::getPriceHtml($amount, $this->order['currency']);
            }
        }

        if (in_array($accessor, $this->centColumns)) {
            $amount = Arr::get($this->order, $accessor);
            if (!is_numeric($amount)) {
                return (string) $amount;
            }
            return (string) ($amount / 100);
        }

        if ($accessor === 'custom_fields' || Str::startsWith($accessor, 'custom_field.')) {
            return $this->getCustomFieldAnswers($accessor);
        }

        // $html parsers
        $htmlParsers = [
            'order.download_details',
            'order.items_table',
            'order.payment_summary',
            'order.payment_receipt',
            'order.subscription_details',
            'order.license_details',
            'order.address_details',
            'order.shipments',
        ];

        if (in_array($code, $htmlParsers)) {

            $order = $this->order;

            if ($code == 'order.items_table') {
                return \FluentCart\App\App::make('view')->make('emails.parts.items_table', [
                    'order'          => $order,
                    'formattedItems' => $order->order_items,
                    'heading'        => __('Order Summary', 'fluent-cart'),
                ]);
            }

            if ($code === 'order.subscription_details') {
                $subscriptions = $order->subscriptions;
                // A renewal order has neither the subscription nor the checkout timezone
                // for its dates; the order it renews has both. empty(): the email
                // preview's sample order has no parentOrder.
                if ((!$subscriptions || $subscriptions->isEmpty()) && !empty($order->parentOrder)) {
                    $order = $order->parentOrder;
                    $subscriptions = $order->subscriptions;
                }
                if ($subscriptions && $subscriptions->count() > 0) {
                    return \FluentCart\App\App::make('view')->make('invoice.parts.subscription_items', [
                        'subscriptions' => $subscriptions,
                        'order'         => $order
                    ]);
                }
                return '';
            }

            if ($code === 'order.license_details') {
                $licenses = $order->getLicenses();
                if ($licenses && $licenses->count() > 0) {
                    return \FluentCart\App\App::make('view')->make('emails.parts.licenses', [
                        'licenses'    => $licenses,
                        'heading'     => _n('License', 'Licenses', $licenses->count(), 'fluent-cart'),
                        'show_notice' => false
                    ]);
                }
                return '';
            }

            if ($code === 'order.shipments') {
                $shipments = $order->shipments()->orderBy('id', 'ASC')->get();
                if ($shipments->count() > 0) {
                    return \FluentCart\App\App::make('view')->make('emails.parts.shipments', [
                        'order'     => $order,
                        'shipments' => $shipments,
                    ]);
                }
                return '';
            }

            if ($code === 'order.download_details') {
                $downloads = $order->getDownloads();
                if ($downloads) {
                    return \FluentCart\App\App::make('view')->make('emails.parts.downloads', [
                        'order'         => $order,
                        'heading'       => _n('Download', 'Downloads', count($downloads), 'fluent-cart'),
                        'downloadItems' => $downloads,
                    ]);
                }
                return '';
            }

            if ($code === 'order.address_details') {
                return \FluentCart\App\App::make('view')->make('emails.parts.addresses', [
                    'order' => $order,
                ]);
            }

            if ($code == 'order.payment_summary') {
                return $this->getPaymentSummary();
            }
            if ($code == 'order.payment_receipt') {
                return $this->getPaymentReceipt();
            }
        }


        return $this->get($accessor, $code);
    }

    /**
     * custom_fields: the public answers as an email table. custom_field.<name>: one answer as escaped text,
     * hidden ones included because the admin placed that code on purpose; file answers never.
     */
    private function getCustomFieldAnswers(string $accessor): string
    {
        $answers = $this->order instanceof Order ? $this->order->getMeta('custom_fields_data') : [];
        $answers = is_array($answers) ? $answers : [];

        if ($accessor === 'custom_fields') {
            $public = CheckoutCustomFieldService::getCustomerAnswers($answers);

            return $public ? (string) \FluentCart\App\App::make('view')->make('emails.parts.custom_fields', [
                'answers' => $public,
            ]) : '';
        }

        $answer = $answers[substr($accessor, strlen('custom_field.'))] ?? null;

        // Templates render as HTML (body, PDF, Pro email blocks), so long text keeps its lines as <br>, like the table.
        // Uploaded files are for the store only.
        return is_array($answer) && ($answer['type'] ?? '') !== 'file' ? nl2br(esc_html(CheckoutCustomFieldService::getAnswerText($answer))) : '';
    }

    public function shouldParseAddress($accessor): bool
    {
        return Str::startsWith($accessor, 'billing.') || Str::startsWith($accessor, 'shipping.');
    }

    public function parseAddressFields($accessor)
    {
        list($addressType, $accessorsKey) = $this->resolveAddressFieldKeys($accessor);
        return $this->getAddressData($addressType, $accessorsKey);
    }

    public function resolveAddressFieldKeys($accessor): array
    {
        $exploded = explode('.', $accessor);
        $addressType = $exploded[0];
        $accessorsKey = implode('.', array_slice($exploded, 1));
        return [$addressType, $accessorsKey];
    }

    public function getAddressData($addressAccessor, $accessor = null)
    {
        $address = Arr::get($this->order, $addressAccessor . '_address');

        if (empty($address)) {
            return "";
        }

        $formattedFields = ['city', 'state', 'country'];
        if (in_array($accessor, $formattedFields) && method_exists($address, 'getFormattedAddress')) {
            $formatted = $address->getFormattedAddress();
            return Arr::get($formatted, $accessor) ?: '';
        }

        // Read the address only: its order() relation would let a code walk the
        // whole order graph, up to the customer's WP user and password hash.
        $field = strtok((string) $accessor, '.');
        if ($address instanceof Model && $address->isRelation($field)) {
            return '';
        }

        $value = Arr::get($address, $accessor);

        return is_scalar($value) && $value ? (string) $value : '';
    }

    public function getPaymentSummary()
    {
        $order = $this->order;

        return \FluentCart\App\App::make('view')->make('emails.parts.items_table', [
            'order'          => $order,
            'formattedItems' => $order->order_items,
            'heading'        => '',
        ]);
    }

    public function getPaymentReceipt()
    {
        $order = $this->order;

        ob_start();

        \FluentCart\App\App::make('view')->render('emails.parts.items_table', [
            'order'          => $order,
            'formattedItems' => $order->order_items,
            'heading'        => __('Order Summary', 'fluent-cart'),
        ]);


        if ($order->subscriptions && $order->subscriptions->count() > 0) {
            \FluentCart\App\App::make('view')->render('invoice.parts.subscription_items', [
                'subscriptions' => $order->subscriptions,
                'order'         => $order
            ]);
        }

        $licenses = $order->getLicenses();
        if ($licenses && $licenses->count() > 0) {
            \FluentCart\App\App::make('view')->render('emails.parts.licenses', [
                'licenses'    => $licenses,
                'heading'     => __('Licenses', 'fluent-cart'),
                'show_notice' => false
            ]);
        }

        // Documented in app/Views/emails/order/paid/customer.php; skips preview stub orders.
        if ($order instanceof \FluentCart\App\Models\Order) {
            do_action('fluent_cart/email/order_entitlements', [
                'order'   => $order,
                'context' => 'payment_receipt',
            ]);
        }

        $downloads = $order->getDownloads();
        if ($downloads) {
            \FluentCart\App\App::make('view')->render('emails.parts.downloads', [
                'order'         => $order,
                'heading'       => __('Downloads', 'fluent-cart'),
                'downloadItems' => $downloads,
            ]);
        }

        echo '<hr />';

        \FluentCart\App\App::make('view')->render('emails.parts.addresses', [
            'order' => $order,
        ]);

        return ob_get_clean();


    }

    public function getDiscountTotal(): string
    {
        return (string) ($this->getDiscountTotalInCents() / 100);
    }

    public function getDiscountTotalFormatted(): string
    {
        return CurrencySettings::getPriceHtml($this->getDiscountTotalInCents(), $this->order['currency']);
    }

    private function getDiscountTotalInCents(): int
    {
        return (int) Arr::get($this->order, 'coupon_discount_total', 0)
             + (int) Arr::get($this->order, 'manual_discount_total', 0);
    }

    public function getOrderRef(): string
    {
        $invoiceNo = Arr::get($this->order, 'invoice_no');

        if (!empty($invoiceNo)) {
            return (string) $invoiceNo;
        }

        return (string) Arr::get($this->order, 'uuid');
    }

    public function getCustomerDashboardAnchorLink($accessor, $code = null, $conditions = [])
    {
        $defaultValue = Arr::get($conditions, 'default_value') ?? Arr::get($this->order, 'invoice_no');
        if (empty($this->order)) {
            return $code;
        }

        $profilePage = $this->storeSettings->getCustomerProfilePage();


        if (!empty($profilePage)) {
            return "<a style='color: #017EF3; text-decoration: none;' href='" . "$profilePage#/order/" . Arr::get($this->order, 'uuid') . "'>" . $defaultValue . "</a>";
        } else {
            return Arr::get($this->order, 'invoice_no');
        }

    }

    public function getCustomerDashboardLink($accessor, $code = null)
    {
        if (empty($this->order)) {
            return $code;
        }

        $orderLink = TemplateService::getCustomerProfileUrl('order/' . Arr::get($this->order, 'uuid'));

        return is_user_logged_in() ? $orderLink : wp_login_url($orderLink);
    }

    /**
     * The public "review your order" page for this order.
     *
     * Carries the order uuid, which is what lets the link work for a
     * guest-checkout buyer with no account to sign into — so, unlike
     * getCustomerOrderLink(), it is never wrapped in wp_login_url().
     *
     * Drop {{order.review_url}} into any order email template to invite a
     * review. Best paired with a notification that fires after fulfilment;
     * the page only resolves once the order has actually completed.
     */
    public function getReviewUrl($accessor = null, $code = null)
    {
        $orderHash = (string) Arr::get($this->order, 'uuid', '');

        if ($orderHash !== '') {
            return Order::reviewUrlForHash($orderHash);
        }

        $orderId = Arr::get($this->order, 'id');

        if (empty($orderId)) {
            return $code;
        }

        $order = Order::query()->find($orderId);

        return $order instanceof Order ? $order->getOrderReviewUrl() : $code;
    }

    public function getPaymentLink($accessor = null, $code = null)
    {
        if (empty($this->order)) {
            return $code;
        }

        return PaymentHelper::getCustomPaymentLink(Arr::get($this->order, 'uuid'));
    }

    public function getAdminOrderLink($accessor, $code = null)
    {
        if (empty($this->order)) {
            return $code;
        }
        return admin_url('admin.php?page=fluent-cart#/orders/' . Arr::get($this->order, 'id') . '/view');
    }

    public function getAdminOrderAnchorLink($accessor, $code = null, $conditions = [])
    {
        $defaultValue = Arr::get($conditions, 'default_value');
        if (empty($this->order)) {
            return $code;
        }

        $url = admin_url('admin.php?page=fluent-cart#/orders/' . Arr::get($this->order, 'id') . '/view');

        if (!empty($defaultValue)) {
            return "<a style='color: #017EF3; text-decoration: none;' href='" . $url . "'>" . $defaultValue . "</a>";
        }

        return $url;
    }

    public function getCustomerOrderLink($accessor, $code = null)
    {
        if (empty($this->order)) {
            return $code;
        }

        $customerProfilePage = $this->storeSettings->getCustomerProfilePage();
        $orderLink = $customerProfilePage . '#/order/' . Arr::get($this->order, 'uuid');

        return is_user_logged_in() ? $orderLink : wp_login_url($orderLink);
    }

    public function getTotalAmount()
    {
        $total = ($this->order['total_amount'] / 100);
        $currency_sign = $this->order['currency'];
        return $total . $currency_sign;
    }

    public function getDownloads()
    {
        $order = $this->order;

        $downloads = $order->getDownloads();
        if ($downloads) {
            return (string)\FluentCart\App\App::make('view')->make('emails.parts.downloads', [
                'order'         => $order,
                'heading'       => '',
                'downloadItems' => $downloads
            ]);
        }

        return '';

    }

    public function getLicenses()
    {
        $order = $this->order;
        $licenses = $order->getLicenses();
        if ($licenses && $licenses->count() > 0) {
            return (string)\FluentCart\App\App::make('view')->make('emails.parts.licenses', [
                'licenses'    => $licenses,
                'heading'     => __('Licenses', 'fluent-cart'),
                'show_notice' => false
            ]);
        }

        return '';
    }

    public function getLicenseCount(): string
    {
        return (string)$this->licenses->count();
    }

    public function getIsDigital(): string
    {
        if (!$this->order) {
            return 'no';
        }

        $fulfillmentType = Arr::get($this->order, 'fulfillment_type');

        return $fulfillmentType === 'digital' ? 'yes' : 'no';
    }

    public function getItemCount(): string
    {
        $orderItems = $this->order ? $this->order->order_items : null;

        if ($orderItems) {
            return (string)$orderItems->count();
        }

        return '0';
    }

    public function getPaymentMethodTitle(): string
    {
        if (!$this->order) {
            return '';
        }

        return PaymentHelper::getMethodTitle(
            Arr::get($this->order, 'payment_method', ''),
            Arr::get($this->order, 'payment_method_title', '')
        );
    }

    public function getPaymentInstructions(): string
    {
        if (!$this->order) {
            return '';
        }

        $method = (string) Arr::get($this->order, 'payment_method', '');
        if (!$method || !GatewayManager::has($method)) {
            return '';
        }

        $gateway = GatewayManager::getInstance($method);
        if (!$gateway || !$gateway->has('offline') || !isset($gateway->settings)) {
            return '';
        }

        $instructions = (string) Arr::get((array) $gateway->settings->get(), 'thank_you_page_instructions', '');
        $plainText = str_replace("\xC2\xA0", '', wp_strip_all_tags(html_entity_decode($instructions, ENT_QUOTES)));
        if (trim($plainText) === '' && stripos($instructions, '<img') === false) {
            return '';
        }

        // The instructions may contain this smartcode in any spelling the parser accepts.
        static $rendering = false;
        if ($rendering) {
            return '';
        }

        $rendering = true;
        try {
            return wp_kses_post(ShortcodeTemplateBuilder::makeHtml($instructions, ['order' => $this->order]));
        } finally {
            $rendering = false;
        }
    }

    public function getFeeLines(): string
    {
        if (!$this->order) {
            return '';
        }

        $currency  = (string) Arr::get($this->order, 'currency', '');
        $feeItems  = $this->order->feeItems()->get();

        if ($feeItems->isEmpty()) {
            return '';
        }

        $rowStyle  = 'padding:3px 0;font-size:11px;font-weight:600;color:#525866;';
        $valueStyle = 'text-align:' . EmailDirection::end() . ';';
        $rows = '';

        foreach ($feeItems as $feeItem) {
            $rows .= '<tr>'
                   . '<td style="' . $rowStyle . '">' . esc_html((string) $feeItem->title) . '</td>'
                   . '<td style="' . $rowStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml((int) $feeItem->subtotal, $currency)) . '</td>'
                   . '</tr>';
        }

        return $rows;
    }

    public function getTaxBreakdown(): string
    {
        if (!$this->order) {
            return '';
        }

        $currency  = (string) Arr::get($this->order, 'currency', '');
        $summary   = TaxSummaryHelper::computeTaxSummary($this->order);

        if (!$summary['shouldRender']) {
            return '';
        }

        $headingStyle  = 'padding:8px 0 4px;font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#94a3b8;';
        $mutedStyle    = 'padding:3px 0;font-size:11px;color:#94a3b8;';
        $normalStyle   = 'padding:3px 0;font-size:11px;font-weight:600;color:#525866;';
        $totalStyle    = 'padding:6px 0 3px;font-size:11px;font-weight:700;color:#0E121B;border-top:1px solid #e2e8f0;';
        $endSide       = EmailDirection::end();
        $valueStyle    = 'text-align:' . $endSide . ';';

        $rows = '';

        $foldedRateLines  = Arr::get($summary, 'foldedRateLines', []);
        $isRcOrder        = !empty($summary['isReverseCharge']);
        $rcReversedTotal  = isset($summary['reversedTaxTotal']) ? (int) $summary['reversedTaxTotal'] : 0;
        $rcReversedValue  = $rcReversedTotal > 0
            ? EmailDirection::amount(Helper::toDecimal($rcReversedTotal))
            : esc_html__('Charge reversed', 'fluent-cart');
        $includedInPrices = (int) Arr::get($summary, 'includedInPrices', 0);
        $opFeeRows        = Arr::get($summary, 'feeTaxLineRows', []);
        $taxRateLines     = Arr::get($summary, 'taxRateLines', []);
        $productTaxRowCount = !empty($taxRateLines)
            ? count($taxRateLines)
            : (int) ($summary['inclusiveTax'] > 0) + (int) ($summary['exclusiveTax'] > 0);
        $rowCount = $productTaxRowCount + count($opFeeRows) + (int) ($summary['shippingTax'] > 0);
        $shippingTaxLines = Arr::get($summary, 'shippingTaxLines', []);
        $shouldShowBreakdown = !empty($taxRateLines)
            || !empty($shippingTaxLines)
            || $rowCount >= 2
            || ($rowCount === 1 && !($summary['payableTax'] > 0 || $summary['inclusiveTax'] > 0 || (int) Arr::get($summary, 'inclusiveFeeTax', 0) > 0));

        $isSimplifiedMode = ($summary['displayMode'] ?? '') === 'simplified';

        if ($isSimplifiedMode && !empty($summary['simpleLine'])) {
            $rows .= '<tr>'
                   . '<td style="' . $normalStyle . '">' . esc_html((string) $summary['simpleLine']['label']) . '</td>'
                   . '<td style="' . $normalStyle . $valueStyle . '">' . EmailDirection::amount((string) $summary['simpleLine']['value']) . '</td>'
                   . '</tr>';

            // Simplified mode: single tax line only, skip the detailed breakdown below.
            return $this->wrapTaxBreakdownBox($rows);
        }

        if (!empty($foldedRateLines)) {
            $colHeadStyle     = 'width:58%;padding:' . EmailDirection::sides('3px 8px 3px 0') . ';font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;vertical-align:top;';
            $colHeadBaseStyle = 'width:24%;padding:' . EmailDirection::sides('3px 8px 3px 0') . ';font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;text-align:' . $endSide . ';white-space:nowrap;vertical-align:top;';
            $colHeadTaxStyle  = 'width:18%;padding:3px 0;font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;text-align:' . $endSide . ';white-space:nowrap;vertical-align:top;';

            $rows .= '<tr><td colspan="2" style="padding:5px 0 2px;font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;">'
                   . esc_html__('Tax breakdown by rate', 'fluent-cart')
                   . '</td></tr>';

            $nestedTable  = '<table width="100%" cellpadding="0" cellspacing="0" style="border:none;border-collapse:collapse;table-layout:fixed;">';
            $nestedTable .= '<tr>'
                          . '<td style="' . $colHeadStyle . '">' . esc_html__('Rate', 'fluent-cart') . '</td>'
                          . '<td style="' . $colHeadBaseStyle . '">' . esc_html__('Taxable base', 'fluent-cart') . '</td>'
                          . '<td style="' . $colHeadTaxStyle . '">' . esc_html__('Tax', 'fluent-cart') . '</td>'
                          . '</tr>';

            foreach ($foldedRateLines as $foldedRow) {
                $foldedStyle  = !empty($foldedRow['inclusive']) ? $mutedStyle : $normalStyle;
                $foldedStyleR = $foldedStyle . $valueStyle;
                $nestedTable .= '<tr>'
                              . '<td style="width:58%;' . $foldedStyle . 'padding-' . $endSide . ':8px;white-space:normal;word-break:break-word;overflow-wrap:break-word;vertical-align:top;">' . esc_html((string) $foldedRow['label']) . '</td>'
                              . '<td style="width:24%;' . $foldedStyleR . 'padding-' . $endSide . ':8px;white-space:nowrap;vertical-align:top;">' . EmailDirection::amount(CurrencySettings::getPriceHtml((int) $foldedRow['base'], $currency)) . '</td>'
                              . '<td style="width:18%;' . $foldedStyleR . 'white-space:nowrap;vertical-align:top;">' . EmailDirection::amount(CurrencySettings::getPriceHtml((int) $foldedRow['tax'], $currency)) . '</td>'
                              . '</tr>';
            }
            $nestedTable .= '</table>';

            $rows .= '<tr><td colspan="2" style="padding:2px 0 0 0;">' . $nestedTable . '</td></tr>';

            if ($isRcOrder) {
                $rcReversedTotalValue = $rcReversedTotal > 0
                    ? EmailDirection::amount(CurrencySettings::getPriceHtml($rcReversedTotal, $currency))
                    : esc_html__('Charge reversed', 'fluent-cart');
                $rows .= '<tr>'
                       . '<td style="' . $totalStyle . '">' . esc_html__('VAT reversed', 'fluent-cart') . '</td>'
                       . '<td style="' . $totalStyle . $valueStyle . '">' . $rcReversedTotalValue . '</td>'
                       . '</tr>';
                return $this->wrapTaxBreakdownBox($rows);
            }

            $rows .= '<tr>'
                   . '<td style="' . $totalStyle . '">' . esc_html__('Total tax', 'fluent-cart') . '</td>'
                   . '<td style="' . $totalStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml((int) $summary['totalOrderTax'], $currency)) . '</td>'
                   . '</tr>';

            if ($includedInPrices > 0) {
                $rows .= '<tr>'
                       . '<td style="' . $mutedStyle . '">' . esc_html__('of which included in prices', 'fluent-cart') . '</td>'
                       . '<td style="' . $mutedStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($includedInPrices, $currency)) . '</td>'
                       . '</tr>';
            }

            if ($summary['payableTax'] > 0 && $includedInPrices > 0) {
                $payableStyle = $totalStyle;
                $rows .= '<tr>'
                       . '<td style="' . $payableStyle . '">' . esc_html__('Payable now (added)', 'fluent-cart') . '</td>'
                       . '<td style="' . $payableStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml((int) $summary['payableTax'], $currency)) . '</td>'
                       . '</tr>';
            }

            return $this->wrapTaxBreakdownBox($rows);
        }

        if ($isRcOrder) {
            $rows .= '<tr><td colspan="2" style="' . $headingStyle . '">'
                   . esc_html__('TAX SUMMARY', 'fluent-cart')
                   . '</td></tr>';
            $rows .= '<tr>'
                   . '<td style="' . $totalStyle . '">' . esc_html__('Tax reversed', 'fluent-cart') . '</td>'
                   . '<td style="' . $totalStyle . $valueStyle . '">' . $rcReversedValue . '</td>'
                   . '</tr>';
            return $this->wrapTaxBreakdownBox($rows);
        }

        $rows .= '<tr><td colspan="2" style="' . $headingStyle . '">'
              . esc_html__('TAX SUMMARY', 'fluent-cart')
              . '</td></tr>';

        if (!empty($taxRateLines) && $shouldShowBreakdown) {
            foreach ($taxRateLines as $taxLine) {
                $taxLineStyle = !empty($taxLine['inclusive']) ? $mutedStyle : $normalStyle;
                $rows .= '<tr>'
                       . '<td style="' . $taxLineStyle . '">' . esc_html($taxLine['label']) . '</td>'
                       . '<td style="' . $taxLineStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($taxLine['order_tax'], $currency)) . '</td>'
                       . '</tr>';
            }
        }

        if (empty($taxRateLines) && $summary['inclusiveTax'] > 0 && $shouldShowBreakdown) {
            $rows .= '<tr>'
                   . '<td style="' . $mutedStyle . '">' . esc_html__('Included in item prices', 'fluent-cart') . '</td>'
                   . '<td style="' . $mutedStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($summary['inclusiveTax'], $currency)) . '</td>'
                   . '</tr>';
        }

        if (empty($taxRateLines) && $summary['exclusiveTax'] > 0 && $shouldShowBreakdown) {
            $rows .= '<tr>'
                   . '<td style="' . $normalStyle . '">' . esc_html__('Added on products', 'fluent-cart') . '</td>'
                   . '<td style="' . $normalStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($summary['exclusiveTax'], $currency)) . '</td>'
                   . '</tr>';
        }

        if ($shouldShowBreakdown) {
            foreach ($opFeeRows as $feeRow) {
                $feeLineStyle = $feeRow['inclusive'] ? $mutedStyle : $normalStyle;
                $rows .= '<tr>'
                       . '<td style="' . $feeLineStyle . '">' . esc_html($feeRow['display_label']) . '</td>'
                       . '<td style="' . $feeLineStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($feeRow['tax_amount'], $currency)) . '</td>'
                       . '</tr>';
            }
        }

        if ($summary['shippingTax'] > 0 && $shouldShowBreakdown) {
            $isShippingInclusive = TaxSummaryHelper::isShippingTaxInclusive($this->order);
            $shippingRowStyle    = $isShippingInclusive ? $mutedStyle : $normalStyle;
            if (!empty($shippingTaxLines)) {
                foreach ($shippingTaxLines as $shippingTaxLine) {
                    $rows .= '<tr>'
                           . '<td style="' . $shippingRowStyle . '">' . esc_html($shippingTaxLine['label']) . '</td>'
                           . '<td style="' . $shippingRowStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($shippingTaxLine['shipping_tax'], $currency)) . '</td>'
                           . '</tr>';
                }
            } else {
                $shippingRowLabel = $isShippingInclusive
                    ? esc_html__('Included in shipping prices', 'fluent-cart')
                    : esc_html__('Added on shipping', 'fluent-cart');
                $rows .= '<tr>'
                       . '<td style="' . $shippingRowStyle . '">' . $shippingRowLabel . '</td>'
                       . '<td style="' . $shippingRowStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($summary['shippingTax'], $currency)) . '</td>'
                       . '</tr>';
            }
        }

        if ($summary['payableTax'] > 0) {
            $rows .= '<tr>'
                   . '<td style="' . $totalStyle . '">' . esc_html__('Total payable tax', 'fluent-cart') . '</td>'
                   . '<td style="' . $totalStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($summary['payableTax'], $currency)) . '</td>'
                   . '</tr>';
        }

        if ($summary['inclusiveTax'] > 0 || !empty($summary['inclusiveFeeTax'])) {
            $rows .= '<tr>'
                   . '<td style="' . $mutedStyle . '">' . esc_html__('Total tax in this order', 'fluent-cart') . '</td>'
                   . '<td style="' . $mutedStyle . $valueStyle . '">' . EmailDirection::amount(CurrencySettings::getPriceHtml($summary['totalOrderTax'], $currency)) . '</td>'
                   . '</tr>';
        }

        return $this->wrapTaxBreakdownBox($rows);
    }

    /**
     * Wrap the accumulated tax-breakdown rows in their own grey rounded box,
     * aligned to the end side in a fixed 400px column.
     *
     * The tax breakdown is the only thing that lives inside the grey box; the
     * surrounding Subtotal/Discount/Shipping/Fees rows (above) and Refund/Total/
     * Payment rows (below) are rendered as plain rows by the summary table and
     * stay outside this wrapper. A table-based 400px right-aligned wrapper is used
     * (not a div) so PDF renderers (mPDF/Dompdf) and email clients honour the
     * width/alignment, matching the boxed treatment on the thank-you/customer
     * surfaces. Consumed by the PDF receipt templates via {{order.tax_breakdown}}.
     *
     * @param string $rows Inner <tr> rows for the tax breakdown.
     * @return string A single <tr><td colspan="2"> cell carrying the grey box.
     */
    private function wrapTaxBreakdownBox(string $rows): string
    {
        if ($rows === '') {
            return '';
        }

        $boxStyle = 'background-color:rgb(249,250,251);padding:16px;border-radius:8px;';

        $nestedTable = '<table width="100%" cellpadding="0" cellspacing="0" style="width:100%;border:none;border-collapse:collapse;">'
                     . $rows
                     . '</table>';

        return '<tr><td colspan="2" style="padding:8px 0 0 0;">'
             . '<table align="' . EmailDirection::end() . '" width="400" cellpadding="0" cellspacing="0" style="width:400px;max-width:100%;border:none;border-collapse:collapse;margin:' . EmailDirection::sides('0 0 0 auto') . ';">'
             . '<tr><td style="' . $boxStyle . '">' . $nestedTable . '</td></tr>'
             . '</table>'
             . '</td></tr>';
    }

    private function resolveTaxRateLabel($orderTaxRate): string
    {
        $taxRate = $orderTaxRate->tax_rate ?? null;
        if ($taxRate) {
            $name = (string) Arr::get($taxRate, 'name', '');
            $rate = Arr::get($taxRate, 'rate');
            if ($name !== '' && is_numeric($rate)) {
                $rate = (string) $rate;

                if (strpos($rate, '.') !== false) {
                    $rate = rtrim(rtrim($rate, '0'), '.');
                }

                return $name . ' (' . $rate . '%)';
            }
            if ($name !== '') {
                return $name;
            }
        }

        return __('Tax', 'fluent-cart');
    }

    public function getSubscriptions()
    {
        return '';
    }

    /**
     * Returns formatted store VAT display string, e.g. "VAT: NL123456789B01".
     * Returns empty string if no store VAT is configured for this order.
     */
    public function getStoreVatDisplay(): string
    {
        if (!$this->order) {
            return '';
        }

        $orderTaxRate = $this->order->orderTaxRates ? $this->order->orderTaxRates->first() : null;

        if (!$orderTaxRate) {
            return '';
        }

        $storeVatNumber = Arr::get($orderTaxRate->meta ?? [], 'store_vat_number', '');

        if (empty($storeVatNumber)) {
            return '';
        }

        $taxCountry = Arr::get($orderTaxRate->meta ?? [], 'tax_country', '');
        $label = \FluentCart\App\Modules\Tax\TaxModule::getCountryTaxTitle($taxCountry);

        return esc_html($label) . ': ' . esc_html($storeVatNumber);
    }

    /**
     * Returns formatted buyer VAT display string, e.g. "VAT/Tax ID: XX123456".
     * Checks business_info first, then falls back to legacy VAT storage.
     */
    public function getBuyerVatDisplay(): string
    {
        if (!$this->order) {
            return '';
        }

        $vatNumber = $this->order->getCustomerTaxNumber();
        if (!empty($vatNumber)) {
            $label = __('VAT/Tax ID', 'fluent-cart');
            return esc_html($label) . ': ' . esc_html($vatNumber);
        }

        return '';
    }

    /**
     * Returns buyer company name from billing address meta or VAT reverse charge data.
     */
    public function getBuyerCompanyName(): string
    {
        if (!$this->order) {
            return '';
        }

        // Check billing address meta first
        if ($this->order->billing_address) {
            $companyName = Arr::get($this->order->billing_address->meta ?? [], 'other_data.company_name', '');
            if (!empty($companyName)) {
                return esc_html($companyName);
            }
        }

        return esc_html($this->order->getCustomerTaxName());
    }

    public function getBuyerLegalRegistrationId(): string
    {
        if (!$this->order) {
            return '';
        }

        if ($this->order->billing_address) {
            $regId = Arr::get($this->order->billing_address->meta ?? [], 'other_data.legal_registration_id', '');
            if (!empty($regId)) {
                return esc_html($regId);
            }
        }

        return esc_html(Arr::get($this->order->getBusinessInfo(), 'legal_registration_id', ''));
    }

    public function getBuyerReverseChargeDeclaration(): string
    {
        if (!$this->order) {
            return '';
        }

        return esc_html(Arr::get($this->order->getBusinessInfo(), 'reverse_charge_declaration', ''));
    }

    // -------------------------------------------------------------------------
    // Store business info — reads from snapshotted fct_order_meta[store_business_info]
    // with live StoreSettings fallback for orders placed before this feature.
    // -------------------------------------------------------------------------

    private function getStoreBusinessField(string $field): string
    {
        if (!$this->order) {
            return '';
        }
        return (string) Arr::get($this->order->getStoreBusinessInfo(), $field, '');
    }

    private function formatStoreIdLine(string $field, string $value): string
    {
        $labels = TaxModule::getBusinessIdLabels($this->getStoreBusinessField('store_country'));

        return sprintf($labels[$field], $value);
    }

    public function getStoreCompanyName(): string
    {
        return esc_html($this->getStoreBusinessField('company_name'));
    }

    public function getStoreSellerName(): string
    {
        $storeName = (string) $this->storeSettings->get('store_name', '');
        if (!$this->order) {
            return esc_html($storeName);
        }
        return esc_html(StoreBusinessInfoHelper::getCompanyName($this->order, $storeName));
    }

    public function getStoreCompanyDisplay(): string
    {
        $val = $this->getStoreBusinessField('company_name');
        if (empty($val)) {
            return '';
        }
        /* translators: %1$s: store company name */
        return esc_html(sprintf(__('Company: %1$s', 'fluent-cart'), $val));
    }

    public function getStoreLegalRegistrationId(): string
    {
        return esc_html($this->getStoreBusinessField('legal_registration_id'));
    }

    public function getStoreLegalRegistrationDisplay(): string
    {
        $val = $this->getStoreBusinessField('legal_registration_id');
        if (empty($val)) {
            return '';
        }
        return esc_html($this->formatStoreIdLine('legal_registration_id', $val));
    }

    public function getStoreSellerVatId(): string
    {
        return esc_html($this->getStoreBusinessField('seller_vat_id'));
    }

    public function getStoreSellerVatDisplay(): string
    {
        $val = $this->getStoreBusinessField('seller_vat_id');
        if (empty($val)) {
            return '';
        }
        return esc_html($this->formatStoreIdLine('seller_vat_id', $val));
    }

    public function getStoreSellerTaxId(): string
    {
        return esc_html($this->getStoreBusinessField('seller_tax_id'));
    }

    public function getStoreTaxDisplay(): string
    {
        $val = $this->getStoreBusinessField('seller_tax_id');
        if (empty($val)) {
            return '';
        }
        return esc_html($this->formatStoreIdLine('seller_tax_id', $val));
    }

}
