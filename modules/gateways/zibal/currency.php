<?php
/*
 - Zibal gateway: shared currency rules and test-merchant check.
 - Used by modules/gateways/zibal.php and includes/hooks/zibal_currency_filter.php.
 - Defines functions only; does nothing when requested directly.
*/

use WHMCS\Database\Capsule;

if (!function_exists('zibal_currency_is_rial_or_toman')) {
    /**
     * Zibal only takes Iranian Rial amounts. Accepts a WHMCS currency row whose code is a
     * known Rial/Toman code, or whose prefix/suffix says ریال or تومان.
     */
    function zibal_currency_is_rial_or_toman($currency)
    {
        if (!$currency || !isset($currency->code)) {
            return false;
        }

        $code = strtoupper(trim((string) $currency->code));
        if (in_array($code, array('IRR', 'IRT', 'RIAL', 'TOMAN', 'TMN'), true)) {
            return true;
        }

        $label = (isset($currency->prefix) ? (string) $currency->prefix : '')
            . ' ' . (isset($currency->suffix) ? (string) $currency->suffix : '');

        return strpos($label, 'ریال') !== false || strpos($label, 'تومان') !== false;
    }
}

if (!function_exists('zibal_default_currency_id')) {
    function zibal_default_currency_id()
    {
        return (int) Capsule::table('tblcurrencies')->where('default', 1)->value('id');
    }
}

if (!function_exists('zibal_currency_allowed')) {
    /**
     * True only when $currencyId (0 = system default) is the currency configured for the
     * gateway (empty setting = system default) AND that currency is Rial or Toman.
     */
    function zibal_currency_allowed($currencyId, $configuredCurrencyId)
    {
        $defaultId = zibal_default_currency_id();

        $currencyId = (int) $currencyId > 0 ? (int) $currencyId : $defaultId;
        $allowedId = (ctype_digit((string) $configuredCurrencyId) && (int) $configuredCurrencyId > 0)
            ? (int) $configuredCurrencyId
            : $defaultId;

        if ($allowedId < 1 || $currencyId !== $allowedId) {
            return false;
        }

        return zibal_currency_is_rial_or_toman(Capsule::table('tblcurrencies')->where('id', $allowedId)->first());
    }
}

if (!function_exists('zibal_is_test_merchant')) {
    /**
     * The public sandbox merchant "zibal": payments made with it are test payments, no money is received.
     */
    function zibal_is_test_merchant($merchant)
    {
        return strtolower(trim((string) $merchant)) === 'zibal';
    }
}

if (!function_exists('zibal_test_merchant_configured')) {
    /**
     * True when the saved gateway setting uses the sandbox merchant. False on any error or when the gateway is not set up.
     */
    function zibal_test_merchant_configured()
    {
        try {
            $merchant = Capsule::table('tblpaymentgateways')
                ->where('gateway', 'zibal')
                ->where('setting', 'MerchantID')
                ->value('value');
        } catch (\Exception $e) {
            return false;
        }

        return $merchant !== null && zibal_is_test_merchant($merchant);
    }
}

if (!function_exists('zibal_test_merchant_warning')) {
    function zibal_test_merchant_warning()
    {
        return 'هشدار: درگاه زیبال با مرچنت تست «zibal» تنظیم شده است. پرداخت‌ها آزمایشی‌اند و هیچ پولی دریافت نمی‌شود، '
            . 'ولی فاکتورها ممکن است «پرداخت‌شده» ثبت شوند. اگر این سایت واقعی است، مرچنت کد واقعی را در تنظیمات درگاه وارد کنید.';
    }
}
