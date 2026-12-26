<?php

namespace Opencart\Catalog\Controller\Extension\Courier\Api;

use Opencart\System\Engine\Controller;

/** Answers the courier company: which orders there are, and notes for them. Every request is signed with the shared secret. */
class Courier extends Controller
{
    private const STEP = 50;

    public function index(): void
    {
        $body = (string) file_get_contents('php://input');
        $secret = (string) $this->config->get('module_courier_secret');
        $header = (string) ($_SERVER['HTTP_X_COURIER_SIGNATURE'] ?? '');

        if (! $this->config->get('module_courier_status') || $secret == '' || ! preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) || abs(time() - (int) $m[1]) > 300 || ! hash_equals(hash_hmac('sha256', $m[1].'.'.$body, $secret), $m[2])) {
            $this->answer(['message' => 'The signature is wrong, or the module is switched off.'], '403 Forbidden');

            return;
        }

        $ask = json_decode($body, true);
        $ask = is_array($ask) ? $ask : [];

        switch ($ask['action'] ?? '') {
            case 'ping':
                $this->answer(['name' => html_entity_decode((string) $this->config->get('config_name'), ENT_QUOTES, 'UTF-8'), 'version' => VERSION]);
                break;
            case 'orders':
                $this->answer(['orders' => $this->orders($ask)]);
                break;
            case 'note':
                $this->note($ask);
                break;
            default:
                $this->answer(['message' => 'Unknown action.'], '400 Bad Request');
        }
    }

    /**
     * @param  array<string, mixed>  $ask
     * @return array<int, array<string, mixed>>
     */
    private function orders(array $ask): array
    {
        $p = DB_PREFIX;
        $sql = "SELECT o.*, os.name AS status_name, c.iso_code_2 AS shipping_iso, c2.iso_code_2 AS payment_iso, UNIX_TIMESTAMP(o.date_added) AS added
			FROM `{$p}order` o LEFT JOIN `{$p}order_status` os ON (os.order_status_id = o.order_status_id AND os.language_id = '".(int) $this->config->get('config_language_id')."')
			LEFT JOIN `{$p}country` c ON (c.country_id = o.shipping_country_id) LEFT JOIN `{$p}country` c2 ON (c2.country_id = o.payment_country_id) WHERE o.order_status_id > 0";

        if (isset($ask['id'])) {
            $sql .= " AND o.order_id = '".(int) $ask['id']."'";
        } else {
            $sql .= ' AND o.date_modified >= FROM_UNIXTIME('.(int) ($ask['since'] ?? 0).") AND o.order_id > '".(int) ($ask['after'] ?? 0)."' ORDER BY o.order_id LIMIT ".self::STEP;
        }

        $found = [];

        foreach ($this->db->query($sql)->rows as $o) {
            $found[] = $this->shape($o);
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    private function shape(array $o): array
    {
        $p = DB_PREFIX;
        // OpenCart stores what people typed as HTML.
        $text = fn ($v) => html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8');
        $to = (string) $o['shipping_address_1'] != '' ? 'shipping' : 'payment';
        $items = $this->db->query("SELECT op.name, op.quantity, p.weight / wc.value AS weight FROM `{$p}order_product` op LEFT JOIN `{$p}product` p ON (p.product_id = op.product_id) LEFT JOIN `{$p}weight_class` wc ON (wc.weight_class_id = p.weight_class_id) WHERE op.order_id = '".(int) $o['order_id']."'")->rows;
        $kilo = $this->db->query("SELECT wc.value FROM `{$p}weight_class` wc JOIN `{$p}weight_class_description` wd ON (wd.weight_class_id = wc.weight_class_id) WHERE wd.unit = 'kg' LIMIT 1")->row['value'] ?? 1;
        $weight = 0.0;

        foreach ($items as $i) {
            // Half a weight is worse than none.
            if ((float) $i['weight'] <= 0) {
                $weight = 0.0;
                break;
            }

            $weight += (float) $i['weight'] * (float) $kilo * (int) $i['quantity'];
        }

        $method = json_decode((string) $o['payment_method'], true);
        $gone = [7, 8, 10, 11, 12, 13, 14, 16];

        return [
            'external_id' => (string) $o['order_id'],
            'number' => (string) $o['order_id'],
            'status' => (string) $o['status_name'],
            'ordered_at' => gmdate('c', (int) $o['added']),
            'currency' => (string) $o['currency_code'],
            'total' => round((float) $o['total'] * (float) $o['currency_value'], 4),
            'method' => (string) ($method['code'] ?? ''),
            'cancelled' => in_array((int) $o['order_status_id'], $gone, true),
            'weight' => round($weight, 3),
            'note' => $text($o['comment']) ?: null,
            'items' => array_map(fn ($i) => ['name' => $text($i['name']), 'quantity' => (int) $i['quantity']], $items),
            'receiver' => [
                'name' => trim($text($o[$to.'_firstname']).' '.$text($o[$to.'_lastname'])),
                'company' => $text($o[$to.'_company']) ?: null,
                'phone' => $text($o['telephone']) ?: null,
                'email' => $text($o['email']) ?: null,
                'line1' => $text($o[$to.'_address_1']),
                'line2' => $text($o[$to.'_address_2']) ?: null,
                'city' => $text($o[$to.'_city']),
                'state' => $text($o[$to.'_zone']) ?: null,
                'postal_code' => $text($o[$to.'_postcode']) ?: null,
                'country' => $o[$to.'_iso'] ?: null,
            ],
        ];
    }

    /** @param array<string, mixed> $ask */
    private function note(array $ask): void
    {
        $this->load->model('checkout/order');
        $order = $this->model_checkout_order->getOrder((int) ($ask['id'] ?? 0));

        if (! $order) {
            $this->answer(['message' => 'There is no such order.'], '404 Not Found');

            return;
        }

        $status = (int) $order['order_status_id'];
        $comment = mb_substr((string) ($ask['comment'] ?? ''), 0, 1000);

        if (! empty($ask['status'])) {
            $row = $this->db->query('SELECT order_status_id FROM `'.DB_PREFIX."order_status` WHERE name = '".$this->db->escape((string) $ask['status'])."' LIMIT 1")->row;

            if (! $row) {
                $this->answer(['message' => 'There is no order status with this name: '.$ask['status']], '422 Unprocessable Entity');

                return;
            }

            $status = (int) $row['order_status_id'];
        }

        // Sent again after a lost answer: it is there already.
        $last = $this->db->query('SELECT comment FROM `'.DB_PREFIX."order_history` WHERE order_id = '".(int) $order['order_id']."' AND comment = '".$this->db->escape($comment)."' LIMIT 1")->row;

        if (! $last) {
            $this->registry->set('courier_writes', new \stdClass);
            $this->model_checkout_order->addHistory((int) $order['order_id'], $status, $comment, ! empty($ask['notify']), true);
        }

        $this->answer(['done' => true]);
    }

    /** @param array<string, mixed> $data */
    private function answer(array $data, string $status = ''): void
    {
        if ($status != '') {
            $this->response->addHeader($_SERVER['SERVER_PROTOCOL'].' '.$status);
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput((string) json_encode($data));
    }
}
