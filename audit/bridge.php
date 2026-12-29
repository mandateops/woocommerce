<?php
/**
 * Test-only entry points for exercising the installed WooCommerce Stripe gateway.
 */
// Never contact Stripe unless the isolated run supplied its certificate bundle.
add_filter('pre_http_request', function ($response, $args, $url) {
    $bundle = getenv('SSL_CERT_FILE');
    if (wp_parse_url($url, PHP_URL_HOST) === 'api.stripe.com' && (!$bundle || !is_readable($bundle))) {
        return new WP_Error('audit_provider_unavailable', 'The isolated provider is unavailable.');
    }
    return $response;
}, 10, 3);
// WordPress otherwise supplies its bundled CA file to Requests explicitly.
add_filter('http_request_args', function ($args, $url) {
    $bundle = getenv('SSL_CERT_FILE');
    if ($bundle && is_readable($bundle) && wp_parse_url($url, PHP_URL_HOST) === 'api.stripe.com') {
        $args['sslcertificates'] = $bundle;
    }
    return $args;
}, 10, 2);
// Stripe accepts both Basic and Bearer authentication. Use Bearer for the lab.
add_filter('wc_stripe_request_headers', function ($headers) {
    $authorization = $headers['Authorization'] ?? '';
    if (str_starts_with($authorization, 'Basic ')) {
        $credential = base64_decode(substr($authorization, 6), true);
        if (is_string($credential) && str_ends_with($credential, ':')) {
            $headers['Authorization'] = 'Bearer ' . substr($credential, 0, -1);
        }
    }
    return $headers;
});
add_action('rest_api_init', function () {
    $permission = function ($request) {
        return hash_equals('synthetic-audit', (string) $request->get_header('X-Audit-Key'));
    };
    register_rest_route('audit/v1', '/ready', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function () {
            return ['ready' => function_exists('WC') && wc_get_order_statuses() ? true : false];
        },
    ]);
    register_rest_route('audit/v1', '/orders', [
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => function ($request) {
            $reference = sanitize_text_field($request->get_param('reference'));
            $order = wc_create_order();
            if (is_wp_error($order)) {
                return $order;
            }
            $order->set_currency('USD');
            $order->set_billing_email('buyer@synthetic.test');
            $order->set_billing_first_name('Synthetic');
            $order->set_billing_last_name('Buyer');
            $order->set_billing_address_1('1 Synthetic Street');
            $order->set_billing_city('San Francisco');
            $order->set_billing_country('US');
            $order->set_billing_state('CA');
            $order->set_billing_postcode('94103');
            $order->set_payment_method('stripe');
            $order->update_meta_data('_audit_reference', $reference);
            $fee = new WC_Order_Item_Fee();
            $fee->set_name('Synthetic item');
            $fee->set_amount('25.00');
            $fee->set_total('25.00');
            $order->add_item($fee);
            $order->calculate_totals();
            $order->save();
            return ['id' => $order->get_id()];
        },
    ]);
    register_rest_route('audit/v1', '/orders/(?P<id>\d+)/seed', [
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => function ($request) {
            $order = wc_get_order((int) $request['id']);
            if (!$order) {
                return new WP_Error('not_found', 'Order not found', ['status' => 404]);
            }
            $order->payment_complete(sanitize_text_field($request->get_param('transaction')));
            return ['id' => $order->get_id()];
        },
    ]);
    register_rest_route('audit/v1', '/orders/(?P<id>\d+)/pay', [
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => function ($request) {
            $order = wc_get_order((int) $request['id']);
            if (!$order) {
                return new WP_Error('not_found', 'Order not found', ['status' => 404]);
            }
            $_POST['payment_method'] = 'stripe';
            $_POST['wc-stripe-payment-method'] = 'pm_card_visa';
            $gateways = WC()->payment_gateways()->payment_gateways();
            if (!isset($gateways['stripe'])) {
                return new WP_Error('gateway_missing', 'Stripe gateway unavailable', ['status' => 503]);
            }
            $keys = [];
            add_filter('wc_stripe_idempotency_key', function ($key, $request) use (&$keys) {
                if (is_string($key) && isset($request['amount'], $request['currency'])) {
                    $keys[] = $key;
                }
                return $key;
            }, 10, 2);
            $gateway_error = null;
            add_action('wc_gateway_stripe_process_payment_error', function ($error) use (&$gateway_error) {
                $gateway_error = $error->getMessage();
            });
            $result = $gateways['stripe']->process_payment($order->get_id());
            $order = wc_get_order($order->get_id());
            return [
                'result' => $result['result'] ?? 'failure',
                'error' => $gateway_error,
                'idempotency_key' => end($keys) ?: null,
                'transaction_id' => $order->get_transaction_id(),
            ];
        },
    ]);
    register_rest_route('audit/v1', '/orders/(?P<id>\d+)/refund', [
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => function ($request) {
            $refund = wc_create_refund([
                'order_id' => (int) $request['id'],
                'amount' => '10.00',
                'reason' => 'Synthetic audit refund',
                'refund_payment' => true,
                'restock_items' => false,
            ]);
            return is_wp_error($refund) ? $refund : ['id' => $refund->get_id()];
        },
    ]);
    register_rest_route('audit/v1', '/orders/(?P<id>\d+)', [
        'methods' => 'GET',
        'permission_callback' => $permission,
        'callback' => function ($request) {
            $order = wc_get_order((int) $request['id']);
            if (!$order) {
                return new WP_Error('not_found', 'Order not found', ['status' => 404]);
            }
            return [
                'id' => $order->get_id(),
                'reference' => $order->get_meta('_audit_reference'),
                'status' => $order->get_status(),
                'transaction_id' => $order->get_transaction_id(),
                'total' => $order->get_total(),
                'refunded' => $order->get_total_refunded(),
                'refund_ids' => array_map(function ($refund) { return $refund->get_id(); }, $order->get_refunds()),
            ];
        },
    ]);
});
