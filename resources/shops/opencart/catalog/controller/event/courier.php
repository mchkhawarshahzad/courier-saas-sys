<?php

namespace Opencart\Catalog\Controller\Extension\Courier\Event;

use Opencart\System\Engine\Controller;

/** Tells the courier company that an order changed. It then asks for the order; a failure here never disturbs the shop. */
class Courier extends Controller
{
    /**
     * @param  array<mixed>  $args
     * @param  mixed  $output
     */
    public function index(string &$route, array &$args, &$output): void
    {
        $hook = (string) $this->config->get('module_courier_hook');
        $secret = (string) $this->config->get('module_courier_secret');

        // What the courier company wrote itself is no news to it.
        if (! $this->config->get('module_courier_status') || $hook == '' || $secret == '' || $this->registry->has('courier_writes')) {
            return;
        }

        $body = json_encode(['order_id' => (int) $args[0]]);
        $time = time();
        $curl = curl_init($hook);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Courier-Signature: t='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $secret)],
        ]);
        curl_exec($curl);
    }
}
