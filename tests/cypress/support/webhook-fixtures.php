<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$input                     = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$url                       = parse_url($input['baseUrl']);
$_SERVER['HTTP_HOST']      = $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
$_SERVER['REQUEST_METHOD'] = 'GET';
require '/var/www/html/wp-load.php';

if (wp_get_environment_type() !== 'local') {
    throw new RuntimeException('Webhook fixtures require WP_ENVIRONMENT_TYPE=local in a dedicated test container.');
}

switch ($input['action']) {
    case 'getOptions':
        $result = [];
        foreach ($input['names'] as $name) {
            $result[$name] = get_option($name, null);
        }
        break;

    case 'setOptions':
        foreach ($input['options'] as $name => $value) {
            if ($value === null) {
                delete_option($name);
            } else {
                update_option($name, $value);
            }
        }
        $result = true;
        break;

    case 'createOrder':
        $total = $input['total'] ?? 12;
        $order = wc_create_order();
        $order->set_status('pending');
        $order->set_currency($input['currency'] ?? 'USD');
        $order->set_payment_method($input['gateway']);
        $item = new WC_Order_Item_Product();
        $item->set_name('Webhook test item');
        $item->set_quantity(1);
        $item->set_subtotal($total);
        $item->set_total($total);
        $order->add_item($item);
        $order->set_total($total);
        $order->update_meta_data('komoju_session_id', $input['sessionId'] ?? 'session_webhook_test');
        $order->save();
        $order->add_order_note('Order prepared for webhook tests.');
        $result = $order->get_id();
        break;

    case 'getOrder':
        $order     = wc_get_order($input['orderId']);
        $date_paid = $order->get_date_paid();
        $result    = [
            'id'            => $order->get_id(),
            'status'        => $order->get_status(),
            'transactionId' => $order->get_transaction_id(),
            'datePaid'      => $date_paid ? $date_paid->date(DATE_ATOM) : null,
            'paymentMethod' => $order->get_payment_method(),
            'total'         => $order->get_total(),
            'currency'      => $order->get_currency(),
            'meta'          => array_map(static function ($meta) {
                return $meta->get_data();
            }, $order->get_meta_data()),
            'notes' => array_map(static function ($note) {
                return ['id' => $note->id, 'content' => $note->content];
            }, wc_get_order_notes(['order_id' => $order->get_id(), 'order' => 'ASC'])),
        ];
        break;

    case 'deleteOrders':
        foreach ($input['orderIds'] as $order_id) {
            wc_get_order($order_id)->delete(true);
        }
        $result = true;
        break;

    default:
        throw new InvalidArgumentException('Unknown WordPress fixture action.');
}

echo wp_json_encode($result);
