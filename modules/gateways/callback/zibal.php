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

$invoiceId = isset($_REQUEST['invoiceId']) ? (int) $_REQUEST['invoiceId'] : 0;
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
    header('Location: ' . $returnUrl);
    exit;
}

$result = zibal_api_request('verify', array(
    'merchant' => trim($gatewayParams['MerchantID']),
    'trackId' => $trackId,
));

$expectedAmount = zibal_invoice_amount($invoice->total, $gatewayParams);
$verified = $result
    && isset($result->result, $result->amount, $result->refNumber)
    && (int) $result->result === 100
    && (int) $result->amount === $expectedAmount;

if ($verified) {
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
    logTransaction($gatewayParams['name'], array(
        'request' => $_REQUEST,
        'response' => $result,
        'expectedAmount' => $expectedAmount,
        'invoiceAmount' => $invoice->total,
    ), 'Failure');
}

header('Location: ' . $returnUrl);
exit;
