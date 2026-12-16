<?php

require __DIR__.'/wp-stubs.php';
require __DIR__.'/../includes/CreditOrder.php';
require __DIR__.'/../includes/PurchasePayload.php';
require __DIR__.'/../includes/PurchaseFulfillment.php';
require __DIR__.'/../includes/OrderReconciliation.php';
require __DIR__.'/../includes/OrderHandler.php';

function wc_get_price_decimals() { return 2; }
function get_post_meta($id, $key, $single = true) { return $GLOBALS['categories'][$id] ?? ''; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function wc_get_order($id) { return $GLOBALS['test_order']; }
function wp_date($format, $timestamp) { return date($format, $timestamp); }
function get_post_field($field, $id) { return 'test-product'; }
function metadata_exists($type, $id, $key) { return false; }
function wc_get_orders($args) {
    if ($args['type'] === 'shop_order_refund') {
        $GLOBALS['reconciliation_refund_query'] = $args;
        return $GLOBALS['reconciliation_refunds'] ?? [];
    }
    $GLOBALS['reconciliation_query'] = $args;
    return $GLOBALS['reconciliation_orders'] ?? [];
}

class PurchaseScanRequest {
    public function __construct(private $params) {}
    public function get_param($key) { return $this->params[$key] ?? null; }
}
class PurchaseScanRefund {
    public function __construct(private $id) {}
    public function has_status($statuses) { return in_array('refunded', (array) $statuses, true); }
    public function get_id() { return $this->id; }
    public function get_date_modified() { return new DateTimeImmutable('@'.($this->id + 1000)); }
}

class PurchaseTestLine {
    public function __construct(private $product, private $total, private $tax = 0, private $name = 'کالا', private $virtual = false) {}
    public function get_product_id() { return $this->product; }
    public function get_variation_id() { return 0; }
    public function get_total() { return $this->total; }
    public function get_total_tax() { return $this->tax; }
    public function get_product() { return $this; }
    public function is_virtual() { return $this->virtual; }
    public function get_name() { return $this->name; }
    public function get_method_id() { return 'flat_rate'; }
    public function get_instance_id() { return 3; }
}
class PurchaseTestOrder {
    public $items = [];
    public $fees = [];
    public $shipping = [];
    public function get_items($type = 'line_item') { return $type === 'fee' ? $this->fees : ($type === 'shipping' ? $this->shipping : $this->items); }
    public function get_id() { return 100; }
    public $meta = ['_arya_purchase_phone' => '09120000000', '_arya_purchase_register_id' => 17];
    public function get_customer_id() { return 7; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function __call($name, $args) { return ''; }
}
function check_purchase($condition, $message) { if (!$condition) throw new RuntimeException($message); echo "PASS: {$message}\n"; }

$GLOBALS['categories'] = [1 => 2, 2 => 1];
$order = new PurchaseTestOrder();
$order->items = [10 => new PurchaseTestLine(1, 900, 90)];
$order->fees = [20 => new PurchaseTestLine(0, 30, 3, 'بسته‌بندی'), 21 => new PurchaseTestLine(0, -50, 0, 'تخفیف معرف')];
$order->shipping = [30 => new PurchaseTestLine(0, 100, 10, 'پست')];
$base = ['name' => 'مشتری', 'price' => 973, 'pay_price' => 973, 'items' => [['purchase_key' => 'woo-item-10', 'quantity' => 1, 'course_id' => 1, 'course_code' => 'P1', 'price' => 900]]];
$payloads = \Arya\Portal\PurchasePayload::groups($order, $base);
check_purchase(count($payloads) === 1, 'one category produces one purchase');
check_purchase($payloads[0]['purchase_total'] === 1083.0, 'goods, tax, positive fees, discount and shipping agree');
check_purchase($payloads[0]['purchase_discount'] === 50.0, 'positive fees are never invoice discounts');
check_purchase($payloads[0]['discount_lines'] === [['name' => 'تخفیف معرف', 'amount' => 50.0]], 'each order discount keeps its name for the CRM');
check_purchase($payloads[0]['shipping_price'] === 100.0, 'shipping is preserved exactly once');
check_purchase($payloads[0]['shipping']['external_method'] === 'flat_rate:3', 'shipping method instance is carried to CRM');

$order->items[11] = new PurchaseTestLine(2, 100, 0, 'دوره', true);
$base['items'][] = ['purchase_key' => 'woo-item-11', 'quantity' => 1, 'course_id' => 2, 'course_code' => 'C1', 'price' => 100];
$payloads = \Arya\Portal\PurchasePayload::groups($order, $base);
check_purchase(count($payloads) === 2, 'mixed categories are imported independently');
check_purchase(abs(array_sum(array_column($payloads, 'purchase_total')) - 1183) < 0.0001, 'category allocation preserves the total charged');
check_purchase($payloads[1]['shipping_price'] === 0.0, 'virtual course is not charged product shipping');

$order->items[12] = new PurchaseTestLine(3, 300, 30, 'کالای متصل‌نشده');
$base['items'][] = ['purchase_key' => 'woo-item-12', 'quantity' => 1, 'course_id' => '', 'course_code' => '', 'price' => 300];
$original = \Arya\Portal\PurchasePayload::groups($order, $base);
$recovered = \Arya\Portal\PurchasePayload::groups($order, $base, [
    12 => ['category_id' => 2, 'course_id' => 'P-2', 'course_code' => 'P-2', 'is_online' => false],
]);
check_purchase(count($recovered) === 1 && count($recovered[0]['items']) === 1, 'recovery does not resend either already-imported category');
check_purchase($recovered[0]['items'][0]['course_id'] === 'P-2', 'only the current order uses the replacement mapping');
check_purchase(abs(array_sum(array_column(array_merge($original, $recovered), 'purchase_total')) - 1513) < 0.0001, 'legacy and recovered purchases together preserve the charged amount');
check_purchase(abs(array_sum(array_column(array_merge($original, $recovered), 'shipping_price')) - 100) < 0.0001, 'already-imported categories keep their original share of shipping');
check_purchase(!isset($GLOBALS['categories'][3]), 'manual recovery does not link the WooCommerce product');

$GLOBALS['arya_current_user'] = (object) ['ID' => 8];
$view = new \Arya\Portal\PurchaseFulfillment();
check_purchase($view->snapshot($order) === null, 'another customer cannot read purchase status');
$GLOBALS['arya_current_user'] = (object) ['ID' => 7];
$GLOBALS['test_order'] = $order;
$GLOBALS['arya_http_log'] = [];
$order->meta['_arya_shipments'] = json_encode(['version' => 1, 'shipments' => [
    ['number' => 'ATH-1', 'status' => 'shipped', 'label' => 'ارسال‌شده', 'color' => '#f6993f', 'method' => 'پست پیشتاز',
        'tracking_code' => '00123', 'tracking_url' => 'https://tracking.example/?id=00123&x="y"', 'note' => '<script>alert(1)</script>',
        'internal_note' => 'PRIVATE', 'items' => [['name' => 'کالا', 'quantity' => 2]],
        'history' => [['status' => 'pending', 'label' => 'در انتظار', 'at' => '2026-09-15T12:00:00Z'], ['status' => 'shipped', 'label' => 'ارسال‌شده', 'at' => '2026-09-16T12:00:00Z', 'tracking_code' => '00123']]],
    ['number' => 'ATH-2', 'status' => 'pending', 'label' => 'در انتظار', 'color' => 'red;background:url(x)', 'method' => 'پیک', 'items' => []],
]], JSON_UNESCAPED_UNICODE);
ob_start(); $view->render(100); $html = ob_get_clean();
check_purchase(strpos($html, '&lt;script&gt;') !== false && strpos($html, '<script>') === false, 'customer notes are escaped');
check_purchase(strpos($html, 'PRIVATE') === false, 'internal notes never render even if accidentally present');
check_purchase(strpos($html, '00123') !== false, 'tracking retains leading zeroes');
check_purchase(strpos($html, 'بستهٔ 2') !== false, 'every package of the order is shown');
check_purchase(strpos($html, 'url(x)') === false, 'an unexpected color value is not echoed into the style attribute');
check_purchase(empty($GLOBALS['arya_http_log']), 'order page makes no request to the CRM');
ob_start(); $view->column($order); $column = ob_get_clean();
check_purchase(strpos($column, 'ATH') === false && strpos($column, '00123') !== false, 'orders column lists the packages with tracking');

$legacy = new PurchaseTestOrder();
$legacy->meta['_arya_tracking_code'] = '0099';
$GLOBALS['test_order'] = $legacy;
ob_start(); $view->render(100); $html = ob_get_clean();
check_purchase(strpos($html, '0099') !== false, 'orders from before the shipping module still show their tracking code');

$noCrm = new PurchaseTestOrder();
$noCrm->meta = [];
check_purchase($view->snapshot($noCrm) === null, 'orders the CRM never registered show nothing');

$GLOBALS['reconciliation_orders'] = array_map(fn ($id) => new PurchaseScanRefund($id), range(100, 1));
$scan = \Arya\Portal\OrderReconciliation::index(new PurchaseScanRequest([
    'scan' => 'modified', 'from' => 1000, 'to' => 2000, 'page' => 2,
]));
$query = $GLOBALS['reconciliation_query'];
check_purchase($query['date_modified'] === '1000...2000' && $query['page'] === 2, 'the scan uses the changed-order range');
check_purchase($query['limit'] === 100 && $query['no_found_rows'] && !$query['paginate'], 'background reads are bounded and skip SQL totals');
check_purchase($scan['has_more'] && $scan['oldest_at'] === 1001, 'a full page provides its next date cursor');
check_purchase($scan['orders'] === [] && $scan['seen_ids'] === range(100, 1), 'refunds disappear from the report but remain visible to the index');

class PurchaseScanPaid extends PurchaseTestOrder {
    public function __construct(private $id) { $this->items = [10 => new PurchaseTestLine(1, 100)]; }
    public function has_status($statuses) { return in_array('processing', (array) $statuses, true); }
    public function get_id() { return $this->id; }
    public function get_date_created() { return new DateTimeImmutable('@1500'); }
    public function is_paid() { return true; }
    public function get_total() { return 100; }
    public function get_total_refunded() { throw new RuntimeException('Scan should use the refund batch'); }
}
$GLOBALS['reconciliation_orders'] = [new PurchaseScanPaid(2), new PurchaseScanPaid(1)];
$GLOBALS['reconciliation_refunds'] = [new class {
    public function get_parent_id() { return 2; }
    public function get_amount() { return 10; }
}];
$scan = \Arya\Portal\OrderReconciliation::index(new PurchaseScanRequest([
    'scan' => 'created', 'from' => 1000, 'to' => 2000,
]));
check_purchase($GLOBALS['reconciliation_refund_query']['post_parent__in'] === [2, 1], 'partial refunds are fetched once for the order batch');
check_purchase(array_column($scan['orders'], 'issue') === ['refunded_partially', 'missing_phone'], 'partial refund warnings survive the batch lookup');

if (!function_exists('absint')) {
    function absint($value) { return abs((int) $value); }
}

// Verify ID lookup uses post__in (CPT & HPOS compatible), NOT include, and filters stray IDs
class PurchaseScanSingle extends PurchaseScanPaid {
    public function get_total_refunded() { return 0; }
}
$GLOBALS['reconciliation_orders'] = [new PurchaseScanSingle(501), new PurchaseScanSingle(999)];
$GLOBALS['reconciliation_refunds'] = [];
$byIds = \Arya\Portal\OrderReconciliation::index(new PurchaseScanRequest(['ids' => [501]]));
check_purchase(($GLOBALS['reconciliation_query']['post__in'] ?? null) === [501], 'ID lookup passes post__in to wc_get_orders');
check_purchase(!isset($GLOBALS['reconciliation_query']['include']), 'ID lookup never uses unsupported include arg');
check_purchase(array_column($byIds['orders'], 'id') === [501], 'ID lookup filters out any stray orders outside requested IDs');

// Verify automatic gift orders (created_via, meta, legacy note, legacy programmatic $0) are excluded
class PurchaseGiftOrder extends PurchaseTestOrder {
    public function __construct(
        private $id,
        private $createdVia = '',
        private $giftMeta = '',
        private $total = 0,
        private $method = '',
        private $datePaid = null,
        private $coupons = [],
        private $dateCreated = true,
    ) {
        $this->items = [10 => new PurchaseTestLine(1, $total)];
    }
    public function get_id() { return $this->id; }
    public function has_status($statuses) { return in_array('completed', (array) $statuses, true); }
    public function is_paid() { return true; }
    public function get_total() { return $this->total; }
    public function get_payment_method() { return $this->method; }
    public function get_created_via() { return $this->createdVia; }
    public function get_date_paid() { return $this->datePaid; }
    public function get_date_created() { return $this->dateCreated ? new DateTimeImmutable('@1500') : null; }
    public function get_coupon_codes() { return $this->coupons; }
    public function get_meta($key, $single = true) { return $key === '_arya_auto_gift_order' ? $this->giftMeta : ''; }
}
$GLOBALS['reconciliation_orders'] = [
    new PurchaseGiftOrder(601, 'arya-portal'),
    new PurchaseGiftOrder(602, '', '1'),
    new PurchaseGiftOrder(603, '', '', 0, '', null, []), // legacy programmatic $0 gift
    new PurchaseGiftOrder(604, 'checkout', '', 0, '', null, ['FREE100']), // genuine 100% coupon checkout
    new PurchaseGiftOrder(605, 'checkout', '', 0, 'zarinpal', new DateTimeImmutable('@1500'), [], false), // null date_created safe
];
$giftScan = \Arya\Portal\OrderReconciliation::index(new PurchaseScanRequest([
    'scan' => 'created', 'from' => 1000, 'to' => 2000,
]));
check_purchase(array_column($giftScan['orders'], 'id') === [604, 605], 'automatic gift orders are excluded while genuine free coupon/checkout orders and null-date orders are handled safely');

// Verify legacy full-price gift order with CRM note and no payment method is still recognized as automatic gift
function wc_get_order_notes($args) {
    return ((int) ($args['order_id'] ?? 0) === 606 && ($args['search'] ?? '') === 'ثبت اتوماتیک توسط crm')
        ? [(object) ['content' => 'ثبت اتوماتیک توسط crm']]
        : [];
}
check_purchase(
    \Arya\Portal\OrderReconciliation::is_automatic_order(new PurchaseGiftOrder(606, '', '', 2500000, '')),
    'legacy full-price gift order with CRM note and empty payment method is excluded from reconciliation'
);

// Verify REST_API::add_order zeroes in-memory line items and clears date_paid even when get_item($id, true) returns a DB clone
if (!function_exists('wc_get_product')) {
    function wc_get_product($pid) {
        return $pid == 777 ? (object) ['id' => 777, 'price' => 3500000] : false;
    }
}
if (!function_exists('get_user_by')) {
    function get_user_by($field, $value) {
        return (object) ['ID' => 42, 'user_login' => (string) $value];
    }
}
if (!function_exists('wc_create_order')) {
    function wc_create_order($args = []) {
        $GLOBALS['last_created_gift_order'] = new class($args) {
            public $createdVia;
            public $meta = [];
            public $items = [];
            public $total = 0;
            public $discountTotal = 0;
            public $shippingTotal = 0;
            public $paymentMethod = 'unset';
            public $paymentMethodTitle = 'unset';
            public $customerId = 0;
            public $status = 'pending';
            public $datePaid = null;
            public $calculateTaxesArg = null;
            public function __construct($args) { $this->createdVia = $args['created_via'] ?? ''; }
            public function get_id() { return 9001; }
            public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
            public function get_meta($k, $single = true) { return $this->meta[$k] ?? ''; }
            public function get_created_via() { return $this->createdVia; }
            public function get_payment_method() { return $this->paymentMethod; }
            public function set_payment_method($m) { $this->paymentMethod = $m; }
            public function set_payment_method_title($t) { $this->paymentMethodTitle = $t; }
            public function set_customer_id($id) { $this->customerId = $id; }
            public function set_address($addr, $type) {}
            public function set_discount_total($v) { $this->discountTotal = $v; }
            public function set_shipping_total($v) { $this->shippingTotal = $v; }
            public function set_total($v) { $this->total = $v; }
            public function get_total() { return $this->total; }
            public function set_date_paid($v) { $this->datePaid = $v; }
            public function get_date_paid() { return $this->datePaid; }
            public function add_product($product, $qty = 1, $args = []) {
                $id = count($this->items) + 1;
                $subtotal = array_key_exists('subtotal', $args) ? $args['subtotal'] : $product->price * $qty;
                $total = array_key_exists('total', $args) ? $args['total'] : $product->price * $qty;
                $this->items[$id] = new class($subtotal, $total) {
                    public $subtotal;
                    public $total;
                    public $subtotalTax = 0;
                    public $totalTax = 0;
                    public $taxes = ['total' => [], 'subtotal' => []];
                    public function __construct($s, $t) { $this->subtotal = $s; $this->total = $t; }
                    public function set_subtotal($v) { $this->subtotal = $v; }
                    public function set_total($v) { $this->total = $v; }
                    public function set_subtotal_tax($v) { $this->subtotalTax = $v; }
                    public function set_total_tax($v) { $this->totalTax = $v; }
                    public function set_taxes($v) { $this->taxes = $v; }
                    public function get_subtotal() { return $this->subtotal; }
                    public function get_total() { return $this->total; }
                    public function save() {}
                };
                return $id;
            }
            // Mirrors WC_Abstract_Order::get_item($id, $load_from_db = true): returns a detached clone!
            public function get_item($id, $load_from_db = true) {
                return isset($this->items[$id]) ? ($load_from_db ? clone $this->items[$id] : $this->items[$id]) : false;
            }
            public function get_items() { return $this->items; }
            public function calculate_totals($and_taxes = true) {
                $this->calculateTaxesArg = $and_taxes;
                $sum = 0;
                foreach ($this->items as $it) {
                    $sum += (float) $it->get_total();
                }
                $this->total = $sum;
                return $sum;
            }
            public function update_status($status, $note = '', $manual = false) {
                $this->status = $status;
                if ($status === 'completed') {
                    // Mirrors WC_Order::maybe_set_date_paid()
                    $this->datePaid = time();
                }
            }
            public function save() {}
        };
        return $GLOBALS['last_created_gift_order'];
    }
}
if (!function_exists('wc_downloadable_product_permissions')) {
    function wc_downloadable_product_permissions($order_id, $force = false) {
        $GLOBALS['last_download_perm_order_id'] = $order_id;
    }
}
if (!function_exists('wp_send_json')) {
    function wp_send_json($response) { return $response; }
}
require_once __DIR__ . '/../includes/REST_API.php';
$restApi = (new ReflectionClass(\Arya\Portal\REST_API::class))->newInstanceWithoutConstructor();
$giftReq = new class {
    public function get_params() {
        return ['product_ids' => '777', 'phone' => '09121112233', 'name' => 'تست هدیه'];
    }
};
$giftRes = $restApi->add_order($giftReq);
$giftOrder = $GLOBALS['last_created_gift_order'];
check_purchase(($giftRes['status'] ?? false) === true, 'REST_API::add_order succeeds for gift product');
check_purchase((float) $giftOrder->get_total() === 0.0, 'gift order total is strictly 0');
check_purchase((float) $giftOrder->items[1]->get_subtotal() === 0.0 && (float) $giftOrder->items[1]->get_total() === 0.0, 'gift order line item subtotal and total are strictly 0');
check_purchase($giftOrder->get_date_paid() === null, 'gift order date_paid is cleared (no payment receipt timestamp)');
check_purchase($giftOrder->get_payment_method() === '', 'gift order payment_method is empty');
check_purchase($giftOrder->get_meta('_arya_auto_gift_order') === '1' && $giftOrder->get_created_via() === 'arya-portal', 'gift order has _arya_auto_gift_order and created_via=arya-portal');
check_purchase($GLOBALS['last_download_perm_order_id'] === 9001, 'downloadable permissions granted using order->get_id()');
check_purchase(\Arya\Portal\OrderReconciliation::is_automatic_order($giftOrder), 'created gift order is recognized as automatic gift order');


