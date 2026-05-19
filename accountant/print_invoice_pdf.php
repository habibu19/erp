<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$invoice_id = (int)($_GET['id'] ?? 0);
if ($invoice_id <= 0) {
    die('Invalid invoice ID.');
}

$stmt = $pdo->prepare("
    SELECT
        i.*,
        c.customer_name,
        c.phone,
        c.email,
        c.address,
        tech.full_name AS technician_name,
        sales.full_name AS sales_person_name
    FROM invoices i
    LEFT JOIN customers c ON c.id = i.customer_id
    LEFT JOIN users tech ON tech.id = i.technician_id
    LEFT JOIN users sales ON sales.id = i.sales_person_id
    WHERE i.id = ?
    LIMIT 1
");
$stmt->execute([$invoice_id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    die('Invoice not found.');
}

$stmt = $pdo->prepare("
    SELECT
        ii.*,
        d.device_name,
        d.model
    FROM invoice_items ii
    LEFT JOIN devices d ON d.id = ii.device_id
    WHERE ii.invoice_id = ?
    ORDER BY ii.id ASC
");
$stmt->execute([$invoice_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($value)
{
    return number_format((float)$value, 2);
}

$companyName    = "LESOTECH COMPANY LIMITED";
$companyPhone   = "+255 XXX XXX XXX";
$companyEmail   = "info@lesotech.co.tz";
$companyAddress = "Dar es Salaam, Tanzania";

$invoiceStatus = strtoupper((string)($invoice['invoice_status'] ?? 'DRAFT'));
$paymentStatus = strtoupper((string)($invoice['payment_status'] ?? 'UNPAID'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice <?php echo e($invoice['invoice_no'] ?? ''); ?></title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 20px;
            font-family: Arial, Helvetica, sans-serif;
            background: #f3f4f6;
            color: #0f172a;
            font-size: 13px;
        }
        .page {
            max-width: 980px;
            margin: 0 auto;
            background: #fff;
            padding: 30px 34px;
        }
        .no-print {
            text-align: right;
            margin-bottom: 16px;
        }
        .print-btn {
            background: #0b2d52;
            color: #fff;
            border: 0;
            padding: 10px 16px;
            cursor: pointer;
        }
        .header {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        .header td {
            vertical-align: top;
        }
        .title {
            font-size: 28px;
            font-weight: 700;
            margin-bottom: 8px;
        }
        .company {
            text-align: right;
            font-size: 16px;
            font-weight: 700;
            color: #0b2d52;
        }
        .meta-bar {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        .meta-bar td {
            background: #0b2d52;
            color: #fff;
            padding: 12px 14px;
            width: 50%;
        }
        .section-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 20px 0;
            margin-bottom: 20px;
        }
        .section-grid td {
            width: 50%;
            vertical-align: top;
            padding: 0;
        }
        .section-title {
            font-size: 16px;
            font-weight: 700;
            color: #0b2d52;
            margin-bottom: 10px;
        }
        .section-box {
            min-height: 120px;
        }
        .line {
            margin-bottom: 6px;
        }
        .items-title {
            font-size: 16px;
            font-weight: 700;
            color: #0b2d52;
            margin: 18px 0 10px;
        }
        table.items {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        table.items th {
            background: #59bdb9;
            color: #fff;
            padding: 10px 8px;
            text-align: left;
            font-size: 12px;
        }
        table.items td {
            padding: 8px;
            border-bottom: 1px solid #ddd;
        }
        table.items tbody tr:nth-child(odd) {
            background: #f1f1f1;
        }
        .text-right {
            text-align: right;
        }
        .summary {
            width: 100%;
            border-collapse: collapse;
            margin: 0 0 22px 0;
        }
        .summary td {
            background: #0b2d52;
            color: #fff;
            padding: 10px 14px;
            font-weight: 600;
        }
        .lower-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 20px 0;
            margin-top: 10px;
        }
        .lower-grid td {
            width: 50%;
            vertical-align: top;
        }
        .footer {
            margin-top: 30px;
            font-size: 12px;
            color: #374151;
            text-align: right;
        }
        @media print {
            body {
                background: #fff;
                padding: 0;
            }
            .no-print {
                display: none;
            }
            .page {
                max-width: 100%;
                padding: 20px;
            }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <button class="print-btn" onclick="window.print()">Print Invoice</button>
    </div>

    <div class="page">
        <table class="header">
            <tr>
                <td style="width:50%;">
                    <div class="title">Invoice Service</div>
                </td>
                <td style="width:50%;" class="company">
                    <?php echo e($companyName); ?>
                </td>
            </tr>
        </table>

        <table class="meta-bar">
            <tr>
                <td>
                    <strong>Invoice Number:</strong>
                    <?php echo e($invoice['invoice_no'] ?? '-'); ?><br>
                    <strong>Invoice Date:</strong>
                    <?php echo e($invoice['invoice_date'] ?? '-'); ?>
                </td>
                <td class="text-right">
                    <strong>Status:</strong> <?php echo e($invoiceStatus); ?><br>
                    <strong>Payment:</strong> <?php echo e($paymentStatus); ?>
                </td>
            </tr>
        </table>

        <table class="section-grid">
            <tr>
                <td>
                    <div class="section-title">Billing Information:</div>
                    <div class="section-box">
                        <div class="line"><strong>Company Name:</strong> <?php echo e($companyName); ?></div>
                        <div class="line"><strong>Company Address:</strong> <?php echo e($companyAddress); ?></div>
                        <div class="line"><strong>Phone Number:</strong> <?php echo e($companyPhone); ?></div>
                        <div class="line"><strong>Email:</strong> <?php echo e($companyEmail); ?></div>
                    </div>
                </td>
                <td>
                    <div class="section-title">Bill To:</div>
                    <div class="section-box">
                        <div class="line"><strong>Customer Name:</strong> <?php echo e($invoice['customer_name'] ?? '-'); ?></div>
                        <div class="line"><strong>Billing Address:</strong> <?php echo e($invoice['address'] ?? '-'); ?></div>
                        <div class="line"><strong>Phone:</strong> <?php echo e($invoice['phone'] ?? '-'); ?></div>
                        <div class="line"><strong>Email:</strong> <?php echo e($invoice['email'] ?? '-'); ?></div>
                    </div>
                </td>
            </tr>
        </table>

        <div class="items-title">Service Details:</div>

        <table class="items">
            <thead>
                <tr>
                    <th style="width:50px;">No</th>
                    <th>Item Description</th>
                    <th style="width:120px;">Hours/Units</th>
                    <th style="width:140px;">Rate/Unit ($)</th>
                    <th style="width:140px;">Total ($)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($items)): ?>
                    <?php foreach ($items as $index => $item): ?>
                        <tr>
                            <td><?php echo $index + 1; ?></td>
                            <td>
                                <?php echo e($item['description'] ?? '-'); ?>
                                <?php if (!empty($item['device_name'])): ?>
                                    <br><small><?php echo e($item['device_name']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?php echo number_format((float)($item['qty'] ?? 0), 0); ?></td>
                            <td><?php echo money($item['unit_price'] ?? 0); ?></td>
                            <td><?php echo money($item['line_total'] ?? $item['total_amount'] ?? 0); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" style="text-align:center;">No invoice items found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <table class="summary">
            <tr>
                <td style="width:70%;">Subtotal</td>
                <td class="text-right"><?php echo money($invoice['subtotal'] ?? 0); ?></td>
            </tr>
            <tr>
                <td>Sales Tax</td>
                <td class="text-right"><?php echo money($invoice['tax_amount'] ?? 0); ?></td>
            </tr>
            <tr>
                <td>Total Amount Due</td>
                <td class="text-right"><?php echo money($invoice['total_amount'] ?? 0); ?></td>
            </tr>
        </table>

        <table class="lower-grid">
            <tr>
                <td>
                    <div class="section-title">Billing Information:</div>
                    <div class="line"><strong>Payment Method:</strong> <?php echo e($invoice['payment_method'] ?? '-'); ?></div>
                    <div class="line"><strong>Due Date:</strong> <?php echo e($invoice['due_date'] ?? '-'); ?></div>
                    <div class="line"><strong>Bank Account:</strong> <?php echo e($invoice['bank_account_id'] ?? '-'); ?></div>
                    <div class="line"><strong>Paid Amount:</strong> <?php echo money($invoice['paid_amount'] ?? 0); ?></div>
                    <div class="line"><strong>Balance:</strong> <?php echo money($invoice['balance_amount'] ?? 0); ?></div>
                </td>
                <td>
                    <div class="section-title">Terms and Conditions:</div>
                    <ul style="margin-top:0; padding-left:20px;">
                        <li>Payment is due upon receipt of this invoice.</li>
                        <li>Late payments may incur additional charges.</li>
                        <li>Please make checks payable to <?php echo e($companyName); ?>.</li>
                    </ul>
                </td>
            </tr>
        </table>

        <div class="footer">
            Date: <?php echo e($invoice['invoice_date'] ?? '-'); ?>
        </div>
    </div>

    <script>
        window.onload = function () {
            window.print();
        };
    </script>
</body>
</html>