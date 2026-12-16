<?php

namespace Arya\Portal;

final class OrderReconciliation {
    private const PAGE_SIZE = 100;

    public static function index($request) {
        $ids = $request->get_param('ids');
        $page = max(1, (int) $request->get_param('page'));
        $args = ['type' => 'shop_order', 'limit' => self::PAGE_SIZE, 'orderby' => 'date ID', 'order' => 'DESC'];

        if (is_array($ids)) {
            $ids = array_values(array_filter(array_map('absint', array_slice($ids, 0, self::PAGE_SIZE))));
            if (!$ids) {
                return ['orders' => [], 'pages' => 1];
            }
            // WooCommerce (both CPT WP_Query and HPOS OrdersTableQuery) uses post__in, NOT include.
            $orders = wc_get_orders($args + ['post__in' => $ids, 'no_found_rows' => true]);
            $allowed = array_flip($ids);
            $orders = array_values(array_filter($orders, static function ($order) use ($allowed) {
                return isset($allowed[(int) $order->get_id()]);
            }));
            return ['orders' => self::manifests($orders), 'pages' => 1];
        }

        $from = (int) $request->get_param('from');
        $to = (int) $request->get_param('to');
        if ($from <= 0 || $to < $from) {
            return new \WP_Error('invalid_period', 'Invalid order date range.', ['status' => 400]);
        }

        $scan = $request->get_param('scan');
        if (in_array($scan, ['created', 'modified'], true)) {
            return self::scan($args, $scan, $from, $to, $page);
        }

        $result = wc_get_orders($args + [
            'date_created' => $from . '...' . $to,
            'status' => array_values(array_diff(array_keys(wc_get_order_statuses()), [
                'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-wallet-receive',
            ])),
            'page' => $page,
            'paginate' => true,
        ]);
        return ['orders' => self::manifests($result->orders), 'pages' => (int) $result->max_num_pages];
    }

    private static function scan(array $args, string $clock, int $from, int $to, int $page): array {
        $args['orderby'] = $clock === 'modified' ? 'modified ID' : 'date ID';
        $orders = wc_get_orders($args + [
            'date_' . $clock => $from . '...' . $to,
            'page' => $page,
            'paginate' => false,
            'no_found_rows' => true,
        ]);

        // Unpaid/refunded/gift orders are still reported as seen, so an older pending
        // issue can be removed. No SQL total is needed for the date cursor.
        $oldestAt = null;
        for ($i = count($orders) - 1; $i >= 0; $i--) {
            $candidate = $orders[$i];
            $date = $clock === 'modified' ? $candidate->get_date_modified() : $candidate->get_date_created();
            if ($date) {
                $ts = $date->getTimestamp();
                if ($ts >= $from && $ts <= $to) {
                    $oldestAt = $ts;
                    break;
                }
                if ($oldestAt === null) {
                    $oldestAt = max($from, min($to, $ts));
                }
            }
        }
        return [
            'orders' => self::manifests($orders),
            'seen_ids' => array_map(static function ($order) { return $order->get_id(); }, array_values($orders)),
            'has_more' => count($orders) === self::PAGE_SIZE,
            'oldest_at' => $oldestAt,
        ];
    }

    private static function manifests(array $orders): array {
        if (count($orders) <= 1) {
            return array_values(array_filter(array_map([self::class, 'describe'], $orders)));
        }

        // WooCommerce's per-order total requires a query even when the order has no refund.
        $eligible = array_filter($orders, [self::class, 'eligible']);
        if (!$eligible) {
            return [];
        }

        $refunded = [];
        foreach (wc_get_orders([
            'type' => 'shop_order_refund',
            'post_parent__in' => array_map(static function ($order) { return $order->get_id(); }, $eligible),
            'limit' => -1,
            'no_found_rows' => true,
        ]) as $refund) {
            $id = $refund->get_parent_id();
            $refunded[$id] = ($refunded[$id] ?? 0) + (float) $refund->get_amount();
        }

        return array_values(array_filter(array_map(static function ($order) use ($refunded) {
            return self::describe($order, ($refunded[$order->get_id()] ?? 0) > 0);
        }, $eligible)));
    }

    public static function prepare($request) {
        $order = wc_get_order((int) $request['id']);
        $manifest = $order ? self::describe($order) : null;
        if (!$manifest || $manifest['issue']) {
            return new \WP_Error('order_unavailable', 'Order cannot be imported.', ['status' => 409]);
        }

        $plan = $request->get_param('plan');
        $items = array_column($manifest['items'], null, 'id');
        if (!is_array($plan) || !$plan || array_diff_key($plan, $items)) {
            return new \WP_Error('invalid_items', 'Order items changed.', ['status' => 409]);
        }

        $data = OrderHandler::instance()->insert_on_portal($order->get_id(), true, $plan);

        return ['order' => $manifest, 'payloads' => $data['site_payloads'] ?? []];
    }

    public static function record($request) {
        $order = wc_get_order((int) $request['id']);
        $register = (int) $request->get_param('purchase_register_id');
        if (!$order || !$register) {
            return new \WP_Error('invalid_order', 'Invalid order or purchase.', ['status' => 400]);
        }

        if (!$order->get_meta('_arya_purchase_register_id')) {
            $order->update_meta_data('_arya_purchase_register_id', $register);
            $order->update_meta_data('_arya_purchase_phone', sanitize_text_field((string) $request->get_param('phone')));
            $order->save();
        }

        return ['recorded' => true];
    }

    public static function is_automatic_order($order): bool {
        $createdVia = method_exists($order, 'get_created_via') ? (string) $order->get_created_via() : '';
        if ($createdVia === 'arya-portal') {
            return true;
        }
        if (method_exists($order, 'get_meta') && (string) $order->get_meta('_arya_auto_gift_order') === '1') {
            return true;
        }

        // Older gift orders created by CRM (services / product grants) had no payment method
        // and carry the automatic CRM note (some also saved with full product price before the
        // line-item zeroing fix, so check the note before requiring total == 0).
        if (trim((string) $order->get_payment_method()) === '') {
            if (function_exists('wc_get_order_notes')
                && wc_get_order_notes(['order_id' => $order->get_id(), 'search' => 'ثبت اتوماتیک توسط crm', 'limit' => 1])) {
                return true;
            }
            if ((float) $order->get_total() === 0.0) {
                $datePaid = method_exists($order, 'get_date_paid') ? $order->get_date_paid() : null;
                $coupons = method_exists($order, 'get_coupon_codes') ? (array) $order->get_coupon_codes() : [];
                $credit = method_exists($order, 'get_fees') ? CreditOrder::fromOrder($order) : null;
                if (!$datePaid && !in_array($createdVia, ['checkout', 'store-api'], true) && !$coupons && !$credit) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function eligible($order): bool {
        return !$order->has_status(['cancelled', 'failed', 'refunded', 'wallet-receive', 'trash'])
            && ($order->is_paid() || $order->get_date_paid())
            && ($order->get_payment_method() !== 'cod' || $order->has_status('completed'))
            && !self::is_automatic_order($order);
    }

    private static function describe($order, ?bool $partial_refund = null): ?array {
        if (!self::eligible($order)) {
            return null;
        }

        $items = [];
        foreach ($order->get_items() as $id => $item) {
            $slug = (string) get_post_field('post_name', $item->get_product_id());
            if (in_array($slug, ['pay-payment', 'exam', 'wallet'], true)) {
                continue;
            }
            $items[] = [
                'id' => (int) $id,
                'name' => $item->get_name(),
                'product_id' => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
            ] + OrderHandler::item_mapping($item);
        }
        if (!$items) {
            return null;
        }
        $buyer = OrderHandler::instance()->resolve_buyer_from_order($order);
        $partial_refund = $partial_refund ?? ((float) $order->get_total_refunded() > 0);
        $created = $order->get_date_created() ?: (method_exists($order, 'get_date_modified') ? $order->get_date_modified() : null);
        return [
            'id' => $order->get_id(),
            'number' => $order->get_order_number(),
            'created_at' => $created ? $created->format(DATE_ATOM) : gmdate(DATE_ATOM),
            'status' => $order->get_status(),
            'issue' => $partial_refund ? 'refunded_partially' : (!$buyer ? 'missing_phone' : null),
            'phone' => $buyer['phone'] ?? null,
            'billing_phone' => $order->get_billing_phone(),
            'items' => $items,
        ];
    }
}
