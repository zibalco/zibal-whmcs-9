<?php
/*
 - Author : GoldenSource.iR
 - Module Designed For : zibal.ir
*/

use WHMCS\Database\Capsule;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../zibal.php';

$gatewayModuleName = 'zibal';
$gatewayParams = getGatewayVariables($gatewayModuleName);

if (empty($gatewayParams['type'])) {
    die('Module Not Activated');
}

// Frozen transaction (an inquiry was already made for it): whatever the request is - repeat,
// cancel, forged or after a manual status change - do nothing at all: no verify, inquiry,
// payment, log or write. Just send the user back to the invoice.
$frozenAttempt = zibal_find_frozen_attempt(isset($_REQUEST['trackId']) ? trim((string) $_REQUEST['trackId']) : '');
if ($frozenAttempt !== null) {
    header('Location: ' . rtrim($gatewayParams['systemurl'], '/') . '/viewinvoice.php?id=' . (int) $frozenAttempt->invoice_id);
    exit;
}

$signatureError = zibal_check_callback_hash($_REQUEST, $gatewayParams);
if ($signatureError !== '') {
    logTransaction($gatewayParams['name'], array(
        'error' => $signatureError,
        'invoiceId' => isset($_REQUEST['invoiceId']) ? substr((string) $_REQUEST['invoiceId'], 0, 20) : '',
        'trackId' => isset($_REQUEST['trackId']) ? substr((string) $_REQUEST['trackId'], 0, 30) : '',
    ), 'Invalid Signature');
    zibal_fail('اعتبار آدرس بازگشت از درگاه تایید نشد.');
}

$signedAmount = (int) $_REQUEST['amount'];
$invoiceId = (int) $_REQUEST['invoiceId'];
$invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);

$invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
if (!$invoice) {
    die('Invoice not found');
}

$trackId = isset($_REQUEST['trackId']) ? trim((string) $_REQUEST['trackId']) : '';
$status = isset($_REQUEST['status']) ? (int) $_REQUEST['status'] : 0;
$returnUrl = rtrim($gatewayParams['systemurl'], '/') . '/viewinvoice.php?id=' . $invoiceId;

if ($status !== 2 || $trackId === '') {
    logTransaction($gatewayParams['name'], $_REQUEST, 'Cancelled');
    // WHMCS shows its "payment failed" notice on the invoice page.
    header('Location: ' . $returnUrl . '&paymentfailed=true');
    exit;
}

if (!zibal_is_valid_track_id($trackId)) {
    logTransaction($gatewayParams['name'], array(
        'error' => 'Malformed trackId',
        'invoiceId' => $invoiceId,
        'trackId' => substr($trackId, 0, 30),
    ), 'Binding Mismatch');
    zibal_fail('شناسه پرداخت معتبر نیست.');
}

// Amounts are interpreted as IRR/IRT: never verify a payment for an invoice in another currency.
$invoiceClient = Capsule::table('tblclients')->where('id', (int) $invoice->userid)->first();
if (!$invoiceClient || !zibal_client_currency_allowed($invoiceClient, $gatewayParams)) {
    logTransaction($gatewayParams['name'], array(
        'error' => 'Invoice currency is not the currency configured for this gateway',
        'invoiceId' => $invoiceId,
        'trackId' => $trackId,
        'clientCurrency' => $invoiceClient ? (int) $invoiceClient->currency : null,
    ), 'Currency Mismatch');
    header('Location: ' . $returnUrl);
    exit;
}

// Check 1: trackId must have been issued for this exact invoice, amount and attempt time
// (the latter two are covered by the HMAC), and must still be pending.
list($attempt, $bindingError, $processedAttempt) = zibal_claim_attempt($trackId, $invoiceId, $signedAmount, (int) $_REQUEST['time']);

// Repeated callback for an attempt already processed: lock it once, store Zibal's inquiry result,
// log once. Afterwards nothing is logged or changed for it (manual handling only).
if ($attempt === null && $processedAttempt !== null) {
    $inquiry = zibal_lock_and_inquire($processedAttempt, $gatewayParams);
    if ($inquiry !== null) {
        $response = $inquiry['response'];
        logTransaction($gatewayParams['name'], array(
            'message' => 'Repeated callback for an already processed transaction; locked for manual handling',
            'invoiceId' => $invoiceId,
            'trackId' => $trackId,
            'orderId' => $processedAttempt->order_id,
            'previousStatus' => $inquiry['previousStatus'],
            'inquiryResult' => $inquiry['inquiryResult'],
            'zibalStatus' => $inquiry['zibalStatus'],
            'inquiryAmount' => isset($response->amount) ? (string) $response->amount : null,
            'inquiryRefNumber' => isset($response->refNumber) ? (string) $response->refNumber : null,
            'inquiryOrderId' => isset($response->orderId) ? (string) $response->orderId : null,
            'inquiryVerifiedAt' => isset($response->verifiedAt) ? (string) $response->verifiedAt : null,
            'inquiryMessage' => isset($response->message) ? substr((string) $response->message, 0, 200) : null,
        ), 'Repeated Callback - Locked');
    }
    header('Location: ' . $returnUrl);
    exit;
}

if ($attempt === null) {
    logTransaction($gatewayParams['name'], array(
        'error' => $bindingError,
        'invoiceId' => $invoiceId,
        'trackId' => $trackId,
    ), 'Binding Mismatch');
    header('Location: ' . $returnUrl);
    exit;
}

$result = zibal_api_request('verify', array(
    'merchant' => trim($gatewayParams['MerchantID']),
    'trackId' => $trackId,
));

// Check 2: Zibal's verified transaction must match the stored attempt (amount and orderId)
// and the current invoice amount.
$expectedAmount = zibal_invoice_amount($invoice->total, $gatewayParams);
$verified = $result
    && isset($result->result, $result->amount, $result->refNumber, $result->orderId)
    && (int) $result->result === 100
    && (string) $result->amount === (string) $attempt->amount
    && (int) $result->amount === $expectedAmount
    && (string) $result->orderId === (string) $attempt->order_id;

if ($verified) {
    if (zibal_finish_attempt($attempt->id, 'paid', $result->result, $result->refNumber) !== 1) {
        // Frozen meanwhile (inquiry made by another request): manual handling only.
        header('Location: ' . $returnUrl);
        exit;
    }

    checkCbTransID((string) $result->refNumber);

    logTransaction($gatewayParams['name'], array(
        'request' => $_REQUEST,
        'response' => $result,
    ), 'Success');

    addInvoicePayment(
        $invoiceId,
        (string) $result->refNumber,
        (float) $invoice->total,
        0.00,
        $gatewayModuleName
    );
} else {
    // 202 = not paid / failed, 203 = invalid trackId: definitive. Anything else
    // (network error, 201 already verified, amount/orderId mismatch) needs a manual check.
    $resultCode = ($result && isset($result->result)) ? (int) $result->result : null;
    $finalStatus = in_array($resultCode, array(202, 203), true) ? 'failed' : 'review';
    if (zibal_finish_attempt($attempt->id, $finalStatus, $resultCode) !== 1) {
        header('Location: ' . $returnUrl);
        exit;
    }

    logTransaction($gatewayParams['name'], array(
        'request' => $_REQUEST,
        'response' => $result,
        'attemptStatus' => $finalStatus,
        'storedOrderId' => $attempt->order_id,
        'expectedAmount' => $expectedAmount,
        'signedAmount' => $signedAmount,
        'invoiceAmount' => $invoice->total,
    ), 'Failure');
}

// WHMCS shows its "payment successful" / "payment failed" notice on the invoice page.
header('Location: ' . $returnUrl . ($verified ? '&paymentsuccess=true' : '&paymentfailed=true'));
exit;
