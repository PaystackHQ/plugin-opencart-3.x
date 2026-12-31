<?php
class open_cart_paystack_plugin_tracker
{
    var $public_key;
    var $plugin_name;
    function __construct($plugin, $pk)
    {
        //configure plugin name
        //configure public key
        $this->plugin_name = $plugin;
        $this->public_key = $pk;
    }



    function log_transaction_success($trx_ref)
    {
        //send reference to logger along with plugin name and public key
        $url = "https://plugin-tracker.paystackintegrations.com/log/charge_success";

        $fields = [
            'plugin_name'  => $this->plugin_name,
            'transaction_reference' => $trx_ref,
            'public_key' => $this->public_key
        ];

        $fields_string = http_build_query($fields);

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $fields_string);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);

        //execute post
        $result = curl_exec($ch);
        //  echo $result;
    }
}


class ControllerExtensionPaymentPaystack extends Controller
{
    private function expected_amount($order_info)
    {
        return intval($this->currency->format($order_info['total'] * 100, $order_info['currency_code'], $order_info['currency_value'], false));
    }

    private function active_setting($suffix)
    {
        return trim((string) $this->config->get('payment_paystack_' . ($this->config->get('payment_paystack_live') ? 'live' : 'test') . '_' . $suffix));
    }

    public function index()
    {
        $this->load->model('checkout/order');

        $this->load->language('extension/payment/paystack');

        $data['button_confirm'] = $this->language->get('button_confirm');

        $data['text_testmode'] = $this->language->get('text_testmode');
        $data['livemode'] = $this->config->get('payment_paystack_live');

        $data['key'] = $this->active_setting('public');

        $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

        $data['currency'] = $order_info['currency_code'];
        $data['ref']      = uniqid('' . $this->session->data['order_id'] . '-');
        $data['amount']   = $this->expected_amount($order_info);
        $data['email']    = $order_info['email'];
        $data['callback'] = $this->url->link('extension/payment/paystack/callback', 'trxref=' . rawurlencode($data['ref']), 'SSL');

        return $this->load->view('extension/payment/paystack', $data);
    }

    private function query_api_transaction_verify($reference)
    {
        $ch = curl_init('https://api.paystack.co/transaction/verify/' . rawurlencode($reference));
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => array(
                'Authorization: Bearer ' . $this->active_setting('secret'),
                'Accept: application/json',
                'User-Agent: Paystack-OpenCart',
            ),
        ));
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $decoded = is_string($body) ? json_decode($body, true) : null;

        return array('status' => $status, 'body' => is_array($decoded) ? $decoded : null);
    }

    private function configured_status_ids($keys)
    {
        $ids = array();
        foreach ($keys as $key) {
            $value = $this->config->get($key);
            foreach (is_array($value) ? $value : array($value) as $id) {
                $id = \Paystack\Payment::statusId($id);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    private function note_is_latest_comment($order_id, $note)
    {
        $query = $this->db->query("SELECT `comment` FROM `" . DB_PREFIX . "order_history` WHERE order_id = '" . (int) $order_id . "' ORDER BY date_added DESC, order_history_id DESC LIMIT 1");
        return $query->num_rows > 0 && $query->row['comment'] === $note;
    }

    private function record_mismatch($order_info, $current, $reference, $verified)
    {
        $order_id = (int) $order_info['order_id'];
        $data = isset($verified['data']) && is_array($verified['data']) ? $verified['data'] : array();
        $amount = isset($data['amount']) && is_int($data['amount']) ? $data['amount'] : '-';
        $requested = isset($data['requested_amount']) && is_int($data['requested_amount']) ? $data['requested_amount'] : '-';
        $currency = isset($data['currency']) && is_string($data['currency']) ? preg_replace('/[^A-Za-z]/', '', substr($data['currency'], 0, 8)) : '-';
        $note = "Paystack payment " . $reference . " did not match this order's amount or currency; check it in your Paystack Dashboard.";
        if ($this->note_is_latest_comment($order_id, $note)) {
            return;
        }
        $this->log->write('PAYSTACK :: ORDER ' . $order_id . ' MISMATCH ' . $reference . ' expected ' . $this->expected_amount($order_info) . ' ' . $order_info['currency_code'] . ', got amount ' . $amount . ' requested_amount ' . $requested . ' ' . $currency);
        // Keep the status: any move out of 0 runs OpenCart's stock, coupon and confirmation-email side effects.
        // Status-0 orders still show under the admin's Missing Orders filter.
        $this->model_checkout_order->addOrderHistory($order_id, $current, $note, false, true);
    }

    // $trusted: the caller is the buyer's own session, so revealing that an order is already paid leaks nothing.
    private function apply_verified_payment($order_id, $reference, $trusted)
    {
        $this->load->model('checkout/order');
        $order_info = $this->model_checkout_order->getOrder($order_id);
        // Only orders placed with Paystack.
        if (!$order_info || $order_info['payment_code'] !== 'paystack') {
            return 'ignore';
        }

        $paid_status = \Paystack\Payment::paidStatusId($this->config->get('payment_paystack_order_status_id'), $this->config->get('payment_paystack_approved_status_id'));
        $paid_ids = $this->configured_status_ids(array('config_processing_status', 'config_complete_status'));
        if ($paid_status !== null) {
            $paid_ids[] = $paid_status;
        }
        $unpaid = \Paystack\Payment::unpaidStatusIds($this->config->get('config_order_status_id'), $paid_status);
        $current = (int) $order_info['order_status_id'];

        $gate = \Paystack\Payment::statusGate($current, $unpaid, $paid_ids);
        if ($gate === 'ignore' || ($gate === 'already_paid' && $trusted)) {
            return $gate;
        }
        if ($gate === 'proceed' && $paid_status === null) {
            // Untrusted callers could flood the log.
            if ($trusted || $this->config->get('payment_paystack_debug')) {
                $this->log->write('PAYSTACK :: ORDER ' . (int) $order_id . ' not updated: no paid order status is configured');
            }
            return 'unverified';
        }

        try {
            $verify = $this->query_api_transaction_verify($reference);
        } catch (\Throwable $e) {
            return 'unverified';
        }
        // Paystack doesn't know the reference: the buyer closed the popup before paying.
        if ($verify['status'] === 404 && isset($verify['body']['status']) && $verify['body']['status'] === false) {
            return 'not_paid';
        }
        if ($verify['status'] !== 200 || $verify['body'] === null) {
            return 'unverified';
        }
        if ($gate === 'already_paid') {
            return \Paystack\Payment::isVerifiedSuccess($verify['body'], $reference) ? 'already_paid' : 'ignore';
        }

        $lock = 'pstk_' . substr(sha1(DB_DATABASE . DB_PREFIX), 0, 16) . '_' . (int) $order_id;
        $row = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lock) . "', 10) AS l");
        if (!isset($row->row['l']) || (int) $row->row['l'] !== 1) {
            // The other request may have just marked it paid (a slow mail server holds the lock).
            $order_info = $this->model_checkout_order->getOrder($order_id);
            if ($order_info && \Paystack\Payment::statusGate((int) $order_info['order_status_id'], $unpaid, $paid_ids) === 'already_paid') {
                return 'already_paid';
            }
            return 'unverified';
        }

        try {
            $order_info = $this->model_checkout_order->getOrder($order_id);
            if (!$order_info) {
                $decision = 'ignore';
            } elseif (($gate = \Paystack\Payment::statusGate((int) $order_info['order_status_id'], $unpaid, $paid_ids)) !== 'proceed') {
                $decision = $gate;
            } else {
                $current = (int) $order_info['order_status_id'];
                $decision = \Paystack\Payment::paymentDecision(array(
                    'order_id' => (int) $order_id,
                    'order_status_id' => $current,
                    'unpaid_status_ids' => $unpaid,
                    'reference' => $reference,
                    'http_status' => $verify['status'],
                    'response' => $verify['body'],
                    'expected_amount' => $this->expected_amount($order_info),
                    'currency' => $order_info['currency_code'],
                ));

                if ($decision === 'paid') {
                    $this->model_checkout_order->addOrderHistory($order_id, $paid_status);
                } elseif ($decision === 'mismatch') {
                    $this->record_mismatch($order_info, $current, $reference, $verify['body']);
                }
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lock) . "')");
        }

        if ($decision === 'paid') {
            $pstk_logger = new open_cart_paystack_plugin_tracker('opencart-3.x', $this->active_setting('public'));
            $pstk_logger->log_transaction_success($reference);
        }

        return $decision;
    }

    private function redir_and_die($url, $onlymeta = false)
    {
        if (!headers_sent() && !$onlymeta) {
            header('Location: ' . $url);
        }
        echo "<meta http-equiv=\"refresh\" content=\"0;url=" . addslashes($url) . "\" />";
        die();
    }

    public function callback()
    {
        if (isset($this->request->get['trxref'])) {
            $trxref = $this->request->get['trxref'];
            $decision = 'ignore';

            if (is_string($trxref)) {
                $order_id = \Paystack\Payment::parseReference($trxref);
                if ($order_id !== null) {
                    $own = isset($this->session->data['order_id']) && (int) $this->session->data['order_id'] === $order_id;
                    $decision = $this->apply_verified_payment($order_id, $trxref, $own);
                    // The buyer may have been charged, so the merchant needs a trace even with debug off.
                    if ($this->config->get('payment_paystack_debug') || ($own && ($decision === 'unverified' || $decision === 'ignore'))) {
                        $this->log->write('PAYSTACK :: CALLBACK ORDER ' . $order_id . ' REFERENCE ' . $trxref . ' DECISION: ' . $decision);
                    }
                }
            }

            if ($decision === 'paid' || $decision === 'already_paid') {
                $redir_url = $this->url->link('checkout/success');
            } else {
                $redir_url = $this->url->link('checkout/checkout', '', 'SSL');
            }
            $this->redir_and_die($redir_url);
        }
    }
}
