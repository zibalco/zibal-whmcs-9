<?php
/*
 - Zibal transactions report (read-only admin page for the Zibal gateway).
 - It never changes a transaction: frozen/review rows are handled manually only.
*/

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function zibalreport_config()
{
    return array(
        'name' => 'Zibal Transactions',
        'description' => 'گزارش فقط‌خواندنی تراکنش‌های درگاه زیبال (review، locked، failed و ...).',
        'version' => '1.0',
        'author' => 'GoldenSource.iR',
        'fields' => array(),
    );
}

function zibalreport_activate()
{
    // The table belongs to the gateway module and is created by it; nothing to create here.
    return array('status' => 'success', 'description' => 'Zibal Transactions report activated.');
}

function zibalreport_deactivate()
{
    // Never drop mod_zibal_transactions: it is the gateway's payment record.
    return array('status' => 'success', 'description' => 'Zibal Transactions report deactivated. No data was removed.');
}

function zibalreport_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function zibalreport_date($timestamp)
{
    return $timestamp ? date('Y-m-d H:i:s', (int) $timestamp) : '—';
}

function zibalreport_statuses()
{
    return array(
        'pending' => 'در انتظار بازگشت مشتری',
        'verifying' => 'در حال تأیید',
        'paid' => 'پرداخت‌شده',
        'failed' => 'ناموفق',
        'review' => 'نیاز به بررسی دستی',
        'locked' => 'منجمد (inquiry انجام شده)',
    );
}

/**
 * Zibal inquiry "status" table. Source: https://help.zibal.ir/ipg/ (استعلام پرداخت، جدول وضعیت‌ها).
 */
function zibalreport_zibal_statuses()
{
    return array(
        -1 => 'در انتظار پرداخت',
        -2 => 'خطای داخلی',
        1 => 'پرداخت شده - تاییدشده',
        2 => 'پرداخت شده - تاییدنشده',
        3 => 'لغوشده توسط کاربر',
        4 => 'شماره کارت نامعتبر',
        5 => 'موجودی کافی نیست',
        6 => 'رمز اشتباه',
        7 => 'تعداد درخواست بیش از حد',
        8 => 'تعداد پرداخت روزانه بیش از حد',
        9 => 'مبلغ پرداخت روزانه بیش از حد',
        10 => 'صادرکننده کارت نامعتبر',
        11 => 'خطای سوییچ',
        12 => 'کارت قابل دسترسی نیست',
        15 => 'استرداد شده',
        16 => 'در حال استرداد',
        18 => 'ریورس شده',
        21 => 'پذیرنده نامعتبر',
    );
}

function zibalreport_output($vars)
{
    $table = 'mod_zibal_transactions';
    $link = isset($vars['modulelink']) ? (string) $vars['modulelink'] : 'addonmodules.php?module=zibalreport';

    if (!Capsule::schema()->hasTable($table)) {
        echo '<div class="alert alert-info">هنوز هیچ تراکنشی با درگاه زیبال ساخته نشده است.</div>';
        return;
    }

    $statuses = zibalreport_statuses();
    $attention = array('review', 'locked', 'failed', 'verifying');

    $filter = isset($_GET['status']) ? (string) $_GET['status'] : 'attention';
    if ($filter !== 'attention' && $filter !== 'all' && !isset($statuses[$filter])) {
        $filter = 'attention';
    }
    $invoiceFilter = isset($_GET['invoice']) && ctype_digit((string) $_GET['invoice']) ? (int) $_GET['invoice'] : 0;
    $trackFilter = isset($_GET['track']) && ctype_digit((string) $_GET['track']) && strlen((string) $_GET['track']) <= 20
        ? (string) $_GET['track'] : '';
    $page = isset($_GET['page']) && ctype_digit((string) $_GET['page']) && (int) $_GET['page'] > 0 ? (int) $_GET['page'] : 1;
    $perPage = 50;

    $build = function () use ($table, $filter, $attention, $invoiceFilter, $trackFilter) {
        $query = Capsule::table($table);
        if ($filter === 'attention') {
            $query->whereIn('status', $attention);
        } elseif ($filter !== 'all') {
            $query->where('status', $filter);
        }
        if ($invoiceFilter > 0) {
            $query->where('invoice_id', $invoiceFilter);
        }
        if ($trackFilter !== '') {
            $query->where('track_id', $trackFilter);
        }
        return $query;
    };

    $total = (int) $build()->count();
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $rows = $build()->orderBy('id', 'desc')->offset(($page - 1) * $perPage)->limit($perPage)->get();

    $url = function (array $params) use ($link, $filter, $invoiceFilter, $trackFilter) {
        $base = array('status' => $filter);
        if ($invoiceFilter > 0) {
            $base['invoice'] = $invoiceFilter;
        }
        if ($trackFilter !== '') {
            $base['track'] = $trackFilter;
        }
        return $link . '&' . http_build_query(array_merge($base, $params));
    };

    // Status tabs with counts.
    $tabs = array('attention' => 'نیاز به توجه') + $statuses + array('all' => 'همه');
    echo '<div dir="rtl" style="text-align:right">';
    echo '<p>این صفحه فقط نمایش است و هیچ تغییری روی تراکنش‌ها نمی‌دهد. تراکنش‌های منجمد و «نیاز به بررسی» را باید دستی (در پنل زیبال و فاکتور WHMCS) رسیدگی کنید.</p>';
    echo '<ul class="nav nav-tabs" style="margin-bottom:10px">';
    foreach ($tabs as $key => $label) {
        if ($key === 'attention') {
            $count = Capsule::table($table)->whereIn('status', $attention)->count();
        } elseif ($key === 'all') {
            $count = Capsule::table($table)->count();
        } else {
            $count = Capsule::table($table)->where('status', $key)->count();
        }
        $active = $key === $filter ? ' class="active"' : '';
        echo '<li' . $active . '><a href="' . zibalreport_e($url(array('status' => $key, 'page' => 1))) . '">'
            . zibalreport_e($label) . ' (' . (int) $count . ')</a></li>';
    }
    echo '</ul>';

    // Search form.
    echo '<form method="get" action="addonmodules.php" class="form-inline" style="margin-bottom:10px">'
        . '<input type="hidden" name="module" value="zibalreport">'
        . '<input type="hidden" name="status" value="' . zibalreport_e($filter) . '">'
        . 'شماره فاکتور: <input type="text" name="invoice" class="form-control input-sm" value="' . ($invoiceFilter > 0 ? $invoiceFilter : '') . '"> '
        . 'trackId: <input type="text" name="track" class="form-control input-sm" value="' . zibalreport_e($trackFilter) . '"> '
        . '<button type="submit" class="btn btn-default btn-sm">جستجو</button> '
        . '<a class="btn btn-link btn-sm" href="' . zibalreport_e($link . '&status=' . rawurlencode($filter)) . '">پاک کردن</a>'
        . '</form>';

    if (!$rows || count($rows) === 0) {
        echo '<div class="alert alert-success">تراکنشی با این فیلتر وجود ندارد.</div></div>';
        return;
    }

    $zibalStatuses = zibalreport_zibal_statuses();
    $now = time();

    echo '<div class="table-responsive"><table class="table table-striped table-condensed">';
    echo '<thead><tr><th>#</th><th>فاکتور</th><th>trackId</th><th>orderId</th><th>مبلغ (ریال)</th><th>وضعیت</th>'
        . '<th>نتیجه verify</th><th>شماره مرجع</th><th>inquiry</th><th>ساخت</th><th>آخرین تغییر</th></tr></thead><tbody>';

    foreach ($rows as $row) {
        $frozen = !empty($row->locked) || (isset($row->inquiry_at) && $row->inquiry_at !== null);
        $status = isset($statuses[$row->status]) ? $statuses[$row->status] : $row->status;
        $badges = '';
        if ($frozen) {
            $badges .= ' <span class="label label-danger">منجمد</span>';
        }
        if ($row->status === 'verifying' && !$frozen && $now - (int) $row->created_at >= 300) {
            $badges .= ' <span class="label label-warning">گیرکرده</span>';
        }

        if (isset($row->inquiry_at) && $row->inquiry_at !== null) {
            $inquiry = 'result: ' . zibalreport_e($row->inquiry_result === null ? '—' : $row->inquiry_result);
            if ($row->zibal_status !== null) {
                $code = (int) $row->zibal_status;
                $inquiry .= '<br>status: ' . $code
                    . (isset($zibalStatuses[$code]) ? ' (' . zibalreport_e($zibalStatuses[$code]) . ')' : '');
            }
            $inquiry .= '<br><small>' . zibalreport_date($row->inquiry_at) . '</small>';
        } else {
            $inquiry = '—';
        }

        echo '<tr>'
            . '<td>' . (int) $row->id . '</td>'
            . '<td><a href="invoices.php?action=edit&amp;id=' . (int) $row->invoice_id . '">' . (int) $row->invoice_id . '</a></td>'
            . '<td>' . zibalreport_e($row->track_id) . '</td>'
            . '<td>' . zibalreport_e($row->order_id) . '</td>'
            . '<td>' . number_format((float) $row->amount) . '</td>'
            . '<td>' . zibalreport_e($status) . $badges . '</td>'
            . '<td>' . ($row->last_result === null ? '—' : (int) $row->last_result) . '</td>'
            . '<td>' . zibalreport_e($row->ref_number === null || $row->ref_number === '' ? '—' : $row->ref_number) . '</td>'
            . '<td>' . $inquiry . '</td>'
            . '<td>' . zibalreport_date($row->created_at) . '</td>'
            . '<td>' . zibalreport_date($row->updated_at) . '</td>'
            . '</tr>';
    }
    echo '</tbody></table></div>';

    if ($pages > 1) {
        echo '<ul class="pagination">';
        for ($i = 1; $i <= $pages; $i++) {
            $active = $i === $page ? ' class="active"' : '';
            echo '<li' . $active . '><a href="' . zibalreport_e($url(array('page' => $i))) . '">' . $i . '</a></li>';
        }
        echo '</ul>';
    }
    echo '</div>';
}
