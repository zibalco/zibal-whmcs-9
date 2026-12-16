<?php
/*
 - Zibal gateway: hide the gateway in the client area when the currency is not Rial/Toman
 - (or not the currency configured for the gateway), and warn admins when the sandbox
 - merchant "zibal" is configured.
 - Install path: <WHMCS root>/includes/hooks/zibal_currency_filter.php
 - Payment is also refused server-side by the gateway module itself; this file only hides it.
*/

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$zibalCurrencyRules = dirname(dirname(__DIR__)) . '/modules/gateways/zibal/currency.php';
if (!function_exists('add_hook') || !is_file($zibalCurrencyRules)) {
    return;
}
require_once $zibalCurrencyRules;

if (!function_exists('zibal_hook_gateway_visible')) {
    /**
     * Whether Zibal may be shown for this currency id (0 = system default). Hides on any error.
     */
    function zibal_hook_gateway_visible($currencyId)
    {
        try {
            $configured = Capsule::table('tblpaymentgateways')
                ->where('gateway', 'zibal')
                ->where('setting', 'invoiceCurrency')
                ->value('value');

            return zibal_currency_allowed((int) $currencyId, (string) $configured);
        } catch (\Exception $e) {
            return false;
        }
    }
}

if (!function_exists('zibal_hook_client_currency_id')) {
    function zibal_hook_client_currency_id($clientId)
    {
        return $clientId > 0 ? (int) Capsule::table('tblclients')->where('id', (int) $clientId)->value('currency') : 0;
    }
}

// Checkout: remove Zibal from the payment method list.
add_hook('ClientAreaPageCart', 1, function ($vars) {
    if (empty($vars['gateways']) || !is_array($vars['gateways'])) {
        return array();
    }

    if (!empty($_SESSION['uid'])) {
        $currencyId = zibal_hook_client_currency_id((int) $_SESSION['uid']);
    } elseif (isset($vars['currency']['id'])) {
        $currencyId = (int) $vars['currency']['id'];
    } elseif (!empty($_SESSION['currency'])) {
        $currencyId = (int) $_SESSION['currency'];
    } else {
        $currencyId = 0;
    }

    if (zibal_hook_gateway_visible($currencyId)) {
        return array();
    }

    $gateways = array();
    foreach ($vars['gateways'] as $key => $gateway) {
        $sysname = (is_array($gateway) && isset($gateway['sysname'])) ? $gateway['sysname'] : $key;
        if ((string) $sysname !== 'zibal') {
            $gateways[$key] = $gateway;
        }
    }

    return array('gateways' => $gateways);
});

// Invoice page: remove Zibal from the "change payment method" dropdown.
add_hook('ClientAreaPageViewInvoice', 1, function ($vars) {
    if (empty($vars['gatewaydropdown']) || !is_string($vars['gatewaydropdown'])) {
        return array();
    }

    $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
    $clientId = $invoiceId > 0
        ? (int) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('userid')
        : (int) (isset($_SESSION['uid']) ? $_SESSION['uid'] : 0);

    if (zibal_hook_gateway_visible(zibal_hook_client_currency_id($clientId))) {
        return array();
    }

    return array(
        'gatewaydropdown' => preg_replace(
            '#<option\b[^>]*\bvalue\s*=\s*["\']zibal["\'][^>]*>.*?</option>#is',
            '',
            $vars['gatewaydropdown']
        ),
    );
});

// Warn on every admin page while the gateway is set up with the sandbox merchant "zibal".
add_hook('AdminAreaHeaderOutput', 1, function ($vars) {
    if (!zibal_test_merchant_configured()) {
        return '';
    }

    return '<div class="alert alert-danger" dir="rtl" style="text-align:right;margin:10px">'
        . htmlspecialchars(zibal_test_merchant_warning(), ENT_QUOTES, 'UTF-8')
        . '</div>';
});
