<?php
/*
 - Author : GoldenSource.iR
 - Module Designed For : zibal.ir
*/

use WHMCS\Database\Capsule;

if (!defined('WHMCS') && isset($_REQUEST['invoiceId'])) {
    require_once __DIR__ . '/../../init.php';
    require_once __DIR__ . '/../../includes/gatewayfunctions.php';
    require_once __DIR__ . '/../../includes/invoicefunctions.php';

    if (isset($_REQUEST['status']) || isset($_REQUEST['trackId'])) {
        require_once __DIR__ . '/callback/zibal.php';
        exit;
    }

    zibal_start_payment();
    exit;
}

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function zibal_MetaData()
{
    return array(
        'DisplayName' => 'Zibal Payment Gateway',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    );
}

function zibal_config()
{
    return array(
        'FriendlyName' => array(
            'Type' => 'System',
            'Value' => 'Zibal',
        ),
        'currencyType' => array(
            'FriendlyName' => 'نوع ارز',
            'Type' => 'dropdown',
            'Options' => array(
                'IRR' => 'ریال',
                'IRT' => 'تومان',
            ),
            'Default' => 'IRR',
        ),
        'MerchantID' => array(
            'FriendlyName' => 'کد درگاه (مرچنت)',
            'Type' => 'text',
            'Size' => '64',
            'Default' => '',
            'Description' => 'مرچنت کد دریافتی از سایت زیبال',
        ),
        'feeFromClient' => array(
            'FriendlyName' => 'دریافت کارمزد از مشتری',
            'Type' => 'yesno',
            'Description' => 'در صورت فعال بودن، یک درصد به مبلغ ارسالی به زیبال اضافه می‌شود.',
        ),
        'checkMobileWithCard' => array(
            'FriendlyName' => 'تطابق شماره موبایل با کارت پرداخت کننده',
            'Type' => 'yesno',
            'Description' => 'برای فعال‌سازی تطبیق شماره موبایل و کارت پرداخت کننده، این گزینه را فعال کنید. ارسال شماره موبایل معتبر مشتری الزامی است.',
        ),
    );
}

function zibal_link($params)
{
    $invoiceId = (int) $params['invoiceid'];
    $payNow = htmlspecialchars($params['langpaynow'], ENT_QUOTES, 'UTF-8');

    return '<form method="post" action="modules/gateways/zibal.php">'
        . '<input type="hidden" name="invoiceId" value="' . $invoiceId . '">'
        . '<input type="submit" value="' . $payNow . '" />'
        . '</form>';
}

function zibal_start_payment()
{
    $gatewayParams = getGatewayVariables('zibal');
    if (empty($gatewayParams['type'])) {
        zibal_fail('درگاه زیبال فعال نیست.');
    }

    $invoiceId = isset($_REQUEST['invoiceId']) ? (int) $_REQUEST['invoiceId'] : 0;
    if ($invoiceId < 1) {
        zibal_fail('شماره فاکتور معتبر نیست.');
    }

    if (empty($_SESSION['uid'])) {
        zibal_fail('برای پرداخت فاکتور ابتدا وارد حساب کاربری خود شوید.');
    }

    $invoice = Capsule::table('tblinvoices')
        ->where('id', $invoiceId)
        ->where('status', 'Unpaid')
        ->where('userid', (int) $_SESSION['uid'])
        ->first();

    if (!$invoice) {
        zibal_fail('فاکتور پرداخت نشده‌ای برای این کاربر پیدا نشد.');
    }

    $client = Capsule::table('tblclients')->where('id', (int) $_SESSION['uid'])->first();
    if (!$client) {
        zibal_fail('اطلاعات مشتری پیدا نشد.');
    }

    $mobile = zibal_normalize_mobile($client->phonenumber);
    if (!empty($gatewayParams['checkMobileWithCard']) && $gatewayParams['checkMobileWithCard'] === 'on' && $mobile === '') {
        zibal_fail('شماره موبایل وارد شده صحیح نیست. لطفا شماره صحیح وارد فرمایید.');
    }

    $amount = zibal_invoice_amount($invoice->total, $gatewayParams);
    $callbackUrl = rtrim($gatewayParams['systemurl'], '/') . '/modules/gateways/callback/zibal.php?invoiceId=' . $invoice->id;

    $data = array(
        'merchant' => trim($gatewayParams['MerchantID']),
        'amount' => $amount,
        'description' => sprintf('پرداخت فاکتور #%s', $invoice->id),
        'callbackUrl' => $callbackUrl,
    );

    if ($mobile !== '') {
        $data['mobile'] = $mobile;
    }

    if (!empty($gatewayParams['checkMobileWithCard']) && $gatewayParams['checkMobileWithCard'] === 'on') {
        $data['checkMobileWithCard'] = true;
    }

    $result = zibal_api_request('request', $data);
    if ($result && isset($result->result) && (int) $result->result === 100 && !empty($result->trackId)) {
        header('Location: https://gateway.zibal.ir/start/' . rawurlencode((string) $result->trackId));
        exit;
    }

    logTransaction($gatewayParams['name'], array(
        'request' => $data,
        'response' => $result,
        'invoiceId' => $invoice->id,
    ), 'Request Failed');

    $errorCode = $result && isset($result->result) ? (string) $result->result : 'unknown';
    zibal_fail('اتصال به درگاه امکان پذیر نیست: ' . $errorCode);
}

function zibal_api_request($endpoint, array $data)
{
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, 'https://gateway.zibal.ir/v1/' . ltrim($endpoint, '/'));
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json; charset=utf-8'));
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $response === '') {
        return (object) array(
            'result' => -1,
            'message' => $curlError ?: 'Empty response from Zibal',
        );
    }

    $decoded = json_decode($response);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return (object) array(
            'result' => -2,
            'message' => 'Invalid JSON response from Zibal',
            'raw' => $response,
        );
    }

    return $decoded;
}

function zibal_invoice_amount($invoiceTotal, array $gatewayParams)
{
    $currencyType = isset($gatewayParams['currencyType']) ? $gatewayParams['currencyType'] : 'IRR';
    $amount = (float) $invoiceTotal;

    if ($currencyType !== 'IRR') {
        $amount *= 10;
    }

    if (!empty($gatewayParams['feeFromClient']) && $gatewayParams['feeFromClient'] === 'on') {
        $amount *= 1.01;
    }

    return (int) ceil($amount);
}

function zibal_normalize_mobile($phoneNumber)
{
    $phoneNumber = trim((string) $phoneNumber);
    if ($phoneNumber === '') {
        return '';
    }

    $phoneNumber = preg_replace('/[^0-9+]/', '', $phoneNumber);

    if (strpos($phoneNumber, '+98') === 0) {
        $phoneNumber = '0' . substr($phoneNumber, 3);
    } elseif (strpos($phoneNumber, '0098') === 0) {
        $phoneNumber = '0' . substr($phoneNumber, 4);
    } elseif (strpos($phoneNumber, '98') === 0 && strlen($phoneNumber) === 12) {
        $phoneNumber = '0' . substr($phoneNumber, 2);
    }

    if (preg_match('/^09[0-9]{9}$/', $phoneNumber) !== 1) {
        return '';
    }

    return $phoneNumber;
}

function zibal_fail($message)
{
    header('Content-Type: text/html; charset=utf-8');
    echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    exit;
}
