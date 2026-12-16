<?php
/*
 - Author : GoldenSource.iR
 - Module Designed For : zibal.ir
*/

use WHMCS\Database\Capsule;

require_once __DIR__ . '/zibal/currency.php';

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
        'invoiceCurrency' => array(
            'FriendlyName' => 'ارز فاکتورهای قابل پرداخت',
            'Type' => 'dropdown',
            'Options' => zibal_currency_options(),
            'Description' => 'ارز WHMCS که «نوع ارز» بالا به آن مربوط است. فقط ریال یا تومان قبول می‌شود (کد IRR، IRT، RIAL، TOMAN، TMN یا پیشوند/پسوند «ریال»/«تومان»). برای مشتریان با ارز دیگر درگاه نمایش داده نمی‌شود و پرداخت هم رد می‌شود. اگر انتخاب نشود، ارز پیش‌فرض سیستم در نظر گرفته می‌شود.',
        ),
        'MerchantID' => array(
            'FriendlyName' => 'کد درگاه (مرچنت)',
            'Type' => 'text',
            'Size' => '64',
            'Default' => '',
            'Description' => 'مرچنت کد دریافتی از سایت زیبال'
                . (zibal_test_merchant_configured()
                    ? '<br><strong style="color:#c00">' . htmlspecialchars(zibal_test_merchant_warning(), ENT_QUOTES, 'UTF-8') . '</strong>'
                    : ''),
        ),
        'checkMobileWithCard' => array(
            'FriendlyName' => 'تطابق شماره موبایل با کارت پرداخت کننده',
            'Type' => 'yesno',
            'Description' => 'برای فعال‌سازی تطبیق شماره موبایل و کارت پرداخت کننده، این گزینه را فعال کنید. ارسال شماره موبایل معتبر مشتری الزامی است.',
        ),
        'hmacSecret' => array(
            'FriendlyName' => 'کلید امضای callback (HMAC)',
            'Type' => 'text',
            'Size' => '64',
            'Default' => '',
            'Description' => 'کلید مخفی برای امضای آدرس بازگشت. اگر خالی باشد در اولین پرداخت به‌صورت خودکار ساخته می‌شود. با تغییر آن، پرداخت‌های در جریان رد می‌شوند.',
        ),
    );
}

function zibal_link($params)
{
    $invoiceId = (int) $params['invoiceid'];

    // Not a Rial/Toman invoice (or not the configured currency): show no Zibal button at all.
    $userId = (int) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('userid');
    $client = $userId > 0 ? Capsule::table('tblclients')->where('id', $userId)->first() : null;
    if (!$client || !zibal_client_currency_allowed($client, $params)) {
        return '';
    }

    $payNow = htmlspecialchars($params['langpaynow'], ENT_QUOTES, 'UTF-8');

    // Absolute URL, so the form works on any page path (Friendly URLs, <base> tags, ...).
    $action = 'modules/gateways/zibal.php';
    if (!empty($params['systemurl'])) {
        $action = rtrim((string) $params['systemurl'], '/') . '/' . $action;
    }
    $action = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');

    return '<form method="post" action="' . $action . '">'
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

    if (!zibal_client_currency_allowed($client, $gatewayParams)) {
        zibal_fail('ارز حساب کاربری شما با این درگاه پرداخت سازگار نیست. لطفاً روش پرداخت دیگری انتخاب کنید یا با پشتیبانی تماس بگیرید.');
    }

    $mobile = zibal_normalize_mobile($client->phonenumber);
    if (!empty($gatewayParams['checkMobileWithCard']) && $gatewayParams['checkMobileWithCard'] === 'on' && $mobile === '') {
        zibal_fail('شماره موبایل وارد شده صحیح نیست. لطفا شماره صحیح وارد فرمایید.');
    }

    $amount = zibal_invoice_amount($invoice->total, $gatewayParams);
    $createdAt = time();
    $hash = zibal_callback_hash($invoice->id, $amount, $createdAt, zibal_hmac_secret($gatewayParams));
    $callbackUrl = rtrim($gatewayParams['systemurl'], '/') . '/modules/gateways/callback/zibal.php?' . http_build_query(array(
        'invoiceId' => (int) $invoice->id,
        'amount' => $amount,
        'time' => $createdAt,
        'hash' => $hash,
    ));

    // Unique per attempt (Zibal requires orderId to be unique); returned by verify and compared there.
    $orderId = (int) $invoice->id . '-' . bin2hex(random_bytes(4));

    $data = array(
        'merchant' => trim($gatewayParams['MerchantID']),
        'amount' => $amount,
        'description' => sprintf('پرداخت فاکتور #%s', $invoice->id),
        'callbackUrl' => $callbackUrl,
        'orderId' => $orderId,
    );

    if ($mobile !== '') {
        $data['mobile'] = $mobile;
    }

    if (!empty($gatewayParams['checkMobileWithCard']) && $gatewayParams['checkMobileWithCard'] === 'on') {
        $data['checkMobileWithCard'] = true;
    }

    $result = zibal_api_request('request', $data);
    if ($result && isset($result->result) && (int) $result->result === 100 && !empty($result->trackId)) {
        $trackId = (string) $result->trackId;
        if (!zibal_is_valid_track_id($trackId)) {
            zibal_fail('شناسه پرداخت دریافتی از درگاه معتبر نیست.');
        }

        // Bind trackId to this invoice/attempt before sending the user to the gateway.
        zibal_store_attempt($invoice->id, $orderId, $trackId, $amount, $createdAt);

        header('Location: https://gateway.zibal.ir/start/' . rawurlencode($trackId));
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
    curl_setopt($ch, CURLOPT_USERAGENT, zibal_user_agent());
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

    // trackId/refNumber are int64: keep them exact even on 32-bit PHP.
    $decoded = json_decode($response, false, 512, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return (object) array(
            'result' => -2,
            'message' => 'Invalid JSON response from Zibal',
            'raw' => $response,
        );
    }

    return $decoded;
}

/**
 * User-Agent sent to Zibal so requests can be identified as coming from this WHMCS 9 plugin.
 */
function zibal_user_agent()
{
    return 'Zibal-WHMCS9-Gateway/1.0 (WHMCS 9; PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ')';
}

function zibal_invoice_amount($invoiceTotal, array $gatewayParams)
{
    $currencyType = isset($gatewayParams['currencyType']) ? $gatewayParams['currencyType'] : 'IRR';
    $amount = (float) $invoiceTotal;

    if ($currencyType !== 'IRR') {
        $amount *= 10;
    }

    return (int) ceil($amount);
}

/**
 * 32-character HMAC-SHA256 (truncated, 128-bit) over invoice id, amount and creation time.
 */
function zibal_callback_hash($invoiceId, $amount, $createdAt, $secret)
{
    $message = implode('|', array('zibal-callback-v1', (int) $invoiceId, (int) $amount, (int) $createdAt));

    return substr(hash_hmac('sha256', $message, $secret), 0, 32);
}

/**
 * Returns the HMAC key; generates and stores one on first use.
 */
function zibal_hmac_secret(array $gatewayParams)
{
    $secret = isset($gatewayParams['hmacSecret']) ? trim((string) $gatewayParams['hmacSecret']) : '';
    if (strlen($secret) >= 32) {
        return $secret;
    }

    Capsule::table('tblpaymentgateways')->updateOrInsert(
        array('gateway' => 'zibal', 'setting' => 'hmacSecret'),
        array('value' => bin2hex(random_bytes(32)))
    );

    // Re-read so concurrent first payments end up using the same stored key.
    return (string) Capsule::table('tblpaymentgateways')
        ->where('gateway', 'zibal')
        ->where('setting', 'hmacSecret')
        ->value('value');
}

/**
 * Validates the signed callback parameters. Returns an error message, or '' when valid.
 */
function zibal_check_callback_hash(array $request, array $gatewayParams)
{
    $secret = isset($gatewayParams['hmacSecret']) ? trim((string) $gatewayParams['hmacSecret']) : '';
    if (strlen($secret) < 32) {
        return 'Callback signing key is not configured';
    }

    foreach (array('invoiceId', 'amount', 'time', 'hash') as $field) {
        if (!isset($request[$field]) || !is_string($request[$field])) {
            return 'Missing callback signature fields';
        }
    }

    if (!ctype_digit($request['invoiceId']) || !ctype_digit($request['amount']) || !ctype_digit($request['time'])
        || preg_match('/^[0-9a-f]{32}$/', $request['hash']) !== 1) {
        return 'Malformed callback signature fields';
    }

    $expected = zibal_callback_hash($request['invoiceId'], $request['amount'], $request['time'], $secret);
    if (!hash_equals($expected, $request['hash'])) {
        return 'Invalid callback signature';
    }

    // Signed URL stays valid for 24 hours (5 minutes of clock skew allowed).
    $maxAge = 86400;
    $age = time() - (int) $request['time'];
    if ($age < -300 || $age > $maxAge) {
        return 'Callback signature expired';
    }

    return '';
}

/**
 * WHMCS currencies for the "invoiceCurrency" setting: id => code.
 */
function zibal_currency_options()
{
    $options = array();
    try {
        foreach (Capsule::table('tblcurrencies')->orderBy('id')->get() as $currency) {
            $options[(string) $currency->id] = (string) $currency->code;
        }
    } catch (\Exception $e) {
        // Settings page still renders; payments then fall back to the default currency.
    }

    return $options;
}

/**
 * WHMCS invoices have no currency of their own: they use the client's currency
 * (0/empty means the system default). Only the configured currency may be paid, and only
 * if it is Rial or Toman, since amounts are sent to Zibal as IRR/IRT without conversion.
 */
function zibal_client_currency_allowed($client, array $gatewayParams)
{
    return zibal_currency_allowed(
        isset($client->currency) ? (int) $client->currency : 0,
        isset($gatewayParams['invoiceCurrency']) ? $gatewayParams['invoiceCurrency'] : ''
    );
}

/**
 * trackId is an int64: digits only, at most 20 characters.
 */
function zibal_is_valid_track_id($trackId)
{
    return is_string($trackId) && $trackId !== '' && strlen($trackId) <= 20 && ctype_digit($trackId);
}

/**
 * Creates the table binding each Zibal trackId to its invoice/payment attempt.
 */
function zibal_ensure_table()
{
    $schema = Capsule::schema();

    if (!$schema->hasTable('mod_zibal_transactions')) {
        try {
            $schema->create('mod_zibal_transactions', function ($table) {
                $table->increments('id');
                $table->unsignedInteger('invoice_id')->index();
                $table->string('order_id', 64)->unique();
                $table->string('track_id', 32)->unique();
                $table->unsignedBigInteger('amount');
                $table->unsignedInteger('created_at');
                $table->string('status', 16)->default('pending');
                $table->integer('last_result')->nullable();
                $table->string('ref_number', 64)->nullable();
                $table->unsignedInteger('updated_at')->nullable();
            });
        } catch (\Exception $e) {
            // Another request may have created it at the same moment.
            if (!$schema->hasTable('mod_zibal_transactions')) {
                throw $e;
            }
        }
    }

    // Lock/inquiry columns (added later; also upgrades tables created by the previous version).
    if (!$schema->hasColumn('mod_zibal_transactions', 'locked')) {
        try {
            $schema->table('mod_zibal_transactions', function ($table) {
                $table->tinyInteger('locked')->default(0);
                $table->integer('inquiry_result')->nullable();
                $table->integer('zibal_status')->nullable();
                $table->unsignedInteger('inquiry_at')->nullable();
            });
        } catch (\Exception $e) {
            if (!$schema->hasColumn('mod_zibal_transactions', 'locked')) {
                throw $e;
            }
        }
    }
}

/**
 * Stores the trackId returned by Zibal against the invoice, amount and creation time of this attempt.
 */
function zibal_store_attempt($invoiceId, $orderId, $trackId, $amount, $createdAt)
{
    zibal_ensure_table();

    Capsule::table('mod_zibal_transactions')->insert(array(
        'invoice_id' => (int) $invoiceId,
        'order_id' => (string) $orderId,
        'track_id' => (string) $trackId,
        'amount' => (int) $amount,
        'created_at' => (int) $createdAt,
        'status' => 'pending',
        'locked' => 0,
        'updated_at' => time(),
    ));
}

/**
 * Checks that trackId belongs to this exact invoice/amount/attempt and is still pending,
 * then atomically marks it "verifying" so concurrent callbacks cannot both process it.
 *
 * @return array [attempt row or null, error message, bound attempt that was already processed or null]
 */
function zibal_claim_attempt($trackId, $invoiceId, $amount, $createdAt)
{
    zibal_ensure_table();

    $attempt = Capsule::table('mod_zibal_transactions')->where('track_id', (string) $trackId)->first();
    if (!$attempt) {
        return array(null, 'Unknown trackId', null);
    }

    if ((int) $attempt->invoice_id !== (int) $invoiceId
        || (int) $attempt->amount !== (int) $amount
        || (int) $attempt->created_at !== (int) $createdAt) {
        return array(null, 'trackId does not belong to this invoice/attempt', null);
    }

    if ($attempt->status !== 'pending' || zibal_is_frozen($attempt)) {
        return array(null, 'Attempt already processed: ' . $attempt->status, $attempt);
    }

    $claimed = Capsule::table('mod_zibal_transactions')
        ->where('id', $attempt->id)
        ->where('status', 'pending')
        ->where('locked', 0)
        ->whereNull('inquiry_at')
        ->update(array('status' => 'verifying', 'updated_at' => time()));

    if ((int) $claimed !== 1) {
        return array(null, 'Attempt is already being processed', null);
    }

    return array($attempt, '', null);
}

/**
 * A callback arrived again for an attempt that was already processed.
 * The first time only: lock the attempt, ask Zibal (inquiry) for its current state and
 * store exactly what Zibal returned. After that the plugin never touches it again;
 * only a manual change (locked = 0) re-enables it.
 *
 * @return array|null inquiry details when this call locked it, null when nothing was done
 */
function zibal_lock_and_inquire($attempt, array $gatewayParams)
{
    if (zibal_is_frozen($attempt)) {
        return null;
    }

    // A "verifying" attempt may still be handled by another request; treat it as stuck after 5 minutes.
    if ($attempt->status === 'verifying' && (int) $attempt->updated_at > time() - 300) {
        return null;
    }

    $locked = Capsule::table('mod_zibal_transactions')
        ->where('id', $attempt->id)
        ->where('status', $attempt->status)
        ->where('locked', 0)
        ->whereNull('inquiry_at')
        ->update(array('locked' => 1, 'status' => 'locked', 'updated_at' => time()));

    if ((int) $locked !== 1) {
        return null; // another request locked it first
    }

    $response = zibal_api_request('inquiry', array(
        'merchant' => trim($gatewayParams['MerchantID']),
        'trackId' => (string) $attempt->track_id,
    ));

    $inquiryResult = ($response && isset($response->result) && is_numeric($response->result)) ? (int) $response->result : null;
    $zibalStatus = ($inquiryResult === 100 && isset($response->status) && is_numeric($response->status))
        ? (int) $response->status
        : null;

    Capsule::table('mod_zibal_transactions')->where('id', $attempt->id)->update(array(
        'inquiry_result' => $inquiryResult,
        'zibal_status' => $zibalStatus,
        'inquiry_at' => time(),
        'updated_at' => time(),
    ));

    return array(
        'previousStatus' => $attempt->status,
        'inquiryResult' => $inquiryResult,
        'zibalStatus' => $zibalStatus,
        'response' => $response,
    );
}

/**
 * Records the outcome of an attempt: paid, failed, or review (needs manual check).
 */
function zibal_finish_attempt($attemptId, $status, $resultCode, $refNumber = null)
{
    // Never writes to a frozen attempt. Returns 1 when written, 0 when the attempt is frozen.
    return (int) Capsule::table('mod_zibal_transactions')
        ->where('id', (int) $attemptId)
        ->where('locked', 0)
        ->whereNull('inquiry_at')
        ->update(array(
            'status' => (string) $status,
            'last_result' => is_numeric($resultCode) ? (int) $resultCode : null,
            'ref_number' => $refNumber !== null ? substr((string) $refNumber, 0, 64) : null,
            'updated_at' => time(),
        ));
}

/**
 * Frozen = an inquiry was made (or is being made) for this attempt. From then on the plugin
 * never acts on it again: no verify, inquiry, payment, log or write, whatever the request
 * and whatever its status column is later changed to by hand. Only manual handling applies.
 */
function zibal_is_frozen($attempt)
{
    return !empty($attempt->locked) || (isset($attempt->inquiry_at) && $attempt->inquiry_at !== null);
}

/**
 * Returns the attempt for this trackId if it is frozen, else null. Read-only.
 */
function zibal_find_frozen_attempt($trackId)
{
    if (!zibal_is_valid_track_id($trackId)) {
        return null;
    }

    // Runs before the signature check: read only, never creates or alters the table.
    if (!Capsule::schema()->hasTable('mod_zibal_transactions')) {
        return null;
    }
    $attempt = Capsule::table('mod_zibal_transactions')->where('track_id', $trackId)->first();

    return ($attempt && zibal_is_frozen($attempt)) ? $attempt : null;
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
