<?php

namespace Opencart\Admin\Controller\Extension\Courier\Module;

use Opencart\System\Engine\Controller;

/** The settings of the connection to the courier company. */
class Courier extends Controller
{
    public function index(): void
    {
        $this->load->language('extension/courier/module/courier');
        $this->document->setTitle($this->language->get('heading_title'));
        $token = 'user_token='.$this->session->data['user_token'];

        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token.'&type=module')],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/courier/module/courier', $token)],
        ];

        $data['save'] = $this->url->link('extension/courier/module/courier.save', $token);
        $data['back'] = $this->url->link('marketplace/extension', $token.'&type=module');
        $data['module_courier_hook'] = $this->config->get('module_courier_hook');
        $data['module_courier_status'] = $this->config->get('module_courier_status');
        $data['has_secret'] = (bool) $this->config->get('module_courier_secret');
        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/courier/module/courier', $data));
    }

    public function save(): void
    {
        $this->load->language('extension/courier/module/courier');
        $json = [];
        $hook = trim((string) ($this->request->post['module_courier_hook'] ?? ''));
        $secret = trim((string) ($this->request->post['module_courier_secret'] ?? '')) ?: (string) $this->config->get('module_courier_secret');

        if (! $this->user->hasPermission('modify', 'extension/courier/module/courier')) {
            $json['error']['warning'] = $this->language->get('error_permission');
        }

        if (! preg_match('#^https?://[^\s]+/hooks/shops/[0-9A-Za-z]{26}$#', $hook)) {
            $json['error']['hook'] = $this->language->get('error_hook');
        }

        if ($secret == '') {
            $json['error']['secret'] = $this->language->get('error_secret');
        }

        if (! $json) {
            $this->load->model('setting/setting');
            $this->model_setting_setting->editSetting('module_courier', [
                'module_courier_hook' => $hook,
                'module_courier_secret' => $secret,
                'module_courier_status' => (int) ! empty($this->request->post['module_courier_status']),
            ]);
            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function install(): void
    {
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('courier');
        $this->model_setting_event->addEvent([
            'code' => 'courier',
            'description' => 'Tells the courier company that an order is new or changed',
            'trigger' => 'catalog/model/checkout/order.addHistory/after',
            'action' => 'extension/courier/event/courier',
            'status' => 1,
            'sort_order' => 1,
        ]);
    }

    public function uninstall(): void
    {
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('courier');
    }
}
