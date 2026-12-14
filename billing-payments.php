<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

$patientColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM patients')->fetchAll() as $column) {
    $patientColumns[$column['Field']] = true;
}
$appointmentColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM appointments')->fetchAll() as $column) {
    $appointmentColumns[$column['Field']] = true;
}
$patientJoin = isset($patientColumns['user_id'])
    ? ' LEFT JOIN users u ON u.id = p.user_id'
    : ' LEFT JOIN users u ON 1 = 0';
$patientNameExpression = isset($patientColumns['full_name'])
    ? "COALESCE(NULLIF(p.full_name, ''), u.full_name, 'Patient')"
    : "COALESCE(u.full_name, 'Patient')";
$departmentJoin = '';
$departmentExpression = "''";
if (isset($appointmentColumns['department_id'])) {
    $departmentJoin = ' LEFT JOIN appointments ap ON ap.id = i.appointment_id LEFT JOIN departments d ON d.id = ap.department_id';
    $departmentExpression = "COALESCE(d.name, '')";
} elseif (isset($appointmentColumns['department'])) {
    $departmentJoin = ' LEFT JOIN appointments ap ON ap.id = i.appointment_id';
    $departmentExpression = "COALESCE(ap.department, '')";
}

$revenueParts = ' LEFT JOIN (SELECT invoice_id, SUM(quantity * unit_price) AS total_amount FROM invoice_items GROUP BY invoice_id) item_totals ON item_totals.invoice_id = i.id' .
    " LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid_amount FROM payments WHERE status = 'completed' GROUP BY invoice_id) payment_totals ON payment_totals.invoice_id = i.id";
$invoiceFrom = ' FROM invoices i JOIN patients p ON p.id = i.patient_id' . $patientJoin . $departmentJoin . $revenueParts;
$totalAmountExpression = 'COALESCE(item_totals.total_amount, 0)';
$paidAmountExpression = 'COALESCE(payment_totals.paid_amount, 0)';
$balanceExpression = 'GREATEST(' . $totalAmountExpression . ' - ' . $paidAmountExpression . ', 0)';
$invoiceStatusExpression =
    "CASE WHEN i.status = 'void' THEN 'Voided' " .
    "WHEN i.status = 'draft' THEN 'Draft' " .
    "WHEN i.status = 'paid' OR (" . $totalAmountExpression . ' > 0 AND ' . $paidAmountExpression . ' >= ' . $totalAmountExpression . ") THEN 'Paid' " .
    'WHEN i.due_at IS NOT NULL AND i.due_at < NOW() AND ' . $balanceExpression . " > 0 THEN 'Overdue' " .
    "ELSE 'Pending' END";
$paymentMethods = [
    'cash' => 'Cash',
    'card' => 'Card',
    'bank_transfer' => 'Bank transfer',
    'insurance' => 'Insurance',
    'other' => 'Other'
];

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($amount) {
    return 'KSh ' . number_format((float)$amount, 2);
}

function billingPageUrl($pageNumber, $search, $status, $period) {
    return '?' . http_build_query([
        'page' => $pageNumber,
        'search' => $search,
        'status' => $status,
        'period' => $period
    ]);
}

$patientOptions = $pdo->query(
    'SELECT p.id, ' . $patientNameExpression . ' AS full_name' .
    (isset($patientColumns['patient_number']) ? ', p.patient_number' : '') .
    ' FROM patients p' . $patientJoin . ' ORDER BY full_name'
)->fetchAll();
$appointmentOptions = [];
if (isset($appointmentColumns['patient_id'])) {
    $appointmentDate = isset($appointmentColumns['scheduled_at']) ? 'DATE(scheduled_at)' : 'appointment_date';
    $appointmentTime = isset($appointmentColumns['scheduled_at']) ? 'TIME(scheduled_at)' : 'appointment_time';
    $appointmentOptions = $pdo->query(
        'SELECT id, patient_id, ' . $appointmentDate . ' AS appointment_date, ' .
        $appointmentTime . ' AS appointment_time FROM appointments ORDER BY ' . $appointmentDate . ' DESC, id DESC'
    )->fetchAll();
}

if (empty($_SESSION['billing_csrf'])) {
    $_SESSION['billing_csrf'] = bin2hex(random_bytes(32));
}
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedStatus = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
$validStatuses = ['Paid', 'Pending', 'Overdue', 'Draft', 'Voided'];
if (!in_array($selectedStatus, $validStatuses, true)) {
    $selectedStatus = '';
}
$selectedPeriod = is_string($_GET['period'] ?? null) ? $_GET['period'] : 'all';
if (!in_array($selectedPeriod, ['all', 'month', '30days', 'year'], true)) {
    $selectedPeriod = 'all';
}
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 6;
$message = $_SESSION['billing_flash'] ?? '';
$messageType = $_SESSION['billing_flash_type'] ?? 'success';
unset($_SESSION['billing_flash'], $_SESSION['billing_flash_type']);
$invoiceFormOpen = false;
$paymentFormOpen = false;
$invoiceValues = [];
$paymentValues = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($_SESSION['billing_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action === 'create_invoice') {
        $invoiceValues = [
            'patient_id' => is_string($_POST['patient_id'] ?? null) ? trim($_POST['patient_id']) : '',
            'appointment_id' => is_string($_POST['appointment_id'] ?? null) ? trim($_POST['appointment_id']) : '',
            'due_date' => is_string($_POST['due_date'] ?? null) ? trim($_POST['due_date']) : '',
            'notes' => is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '',
            'items' => []
        ];
        $descriptions = is_array($_POST['item_description'] ?? null) ? $_POST['item_description'] : [];
        $quantities = is_array($_POST['item_quantity'] ?? null) ? $_POST['item_quantity'] : [];
        $unitPrices = is_array($_POST['item_unit_price'] ?? null) ? $_POST['item_unit_price'] : [];
        $itemCount = max(count($descriptions), count($quantities), count($unitPrices));
        for ($index = 0; $index < $itemCount; $index++) {
            $invoiceValues['items'][] = [
                'description' => is_string($descriptions[$index] ?? null) ? trim($descriptions[$index]) : '',
                'quantity' => is_string($quantities[$index] ?? null) ? trim($quantities[$index]) : '',
                'unit_price' => is_string($unitPrices[$index] ?? null) ? trim($unitPrices[$index]) : ''
            ];
        }
        $invoiceFormOpen = true;
        $dueDate = $invoiceValues['due_date'] === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $invoiceValues['due_date']);
        $dueDateErrors = DateTimeImmutable::getLastErrors();
        $validItems = count($invoiceValues['items']) > 0 && count($invoiceValues['items']) <= 10;
        $total = 0.0;
        foreach ($invoiceValues['items'] as $item) {
            $validQuantity = preg_match('/^\\d+(?:\\.\\d{1,2})?$/', $item['quantity']) === 1;
            $validPrice = preg_match('/^\\d+(?:\\.\\d{1,2})?$/', $item['unit_price']) === 1;
            if ($item['description'] === '' || strlen($item['description']) > 255 || !$validQuantity || !$validPrice
                || (float)$item['quantity'] <= 0 || (float)$item['unit_price'] <= 0
                || (float)$item['quantity'] > 99999999 || (float)$item['unit_price'] > 99999999) {
                $validItems = false;
                continue;
            }
            $total += (float)$item['quantity'] * (float)$item['unit_price'];
        }

        if ($invoiceValues['patient_id'] === '' || strlen($invoiceValues['notes']) > 2000
            || ($invoiceValues['due_date'] !== '' && (!$dueDate || ($dueDateErrors && ($dueDateErrors['warning_count'] || $dueDateErrors['error_count']))))
            || !$validItems || $total <= 0 || $total > 99999999.99) {
            $message = 'Select a patient, enter valid invoice items and amounts, and check the optional fields.';
            $messageType = 'error';
        } else {
            try {
                $patientStmt = $pdo->prepare('SELECT COUNT(*) FROM patients WHERE id = ?');
                $patientStmt->execute([$invoiceValues['patient_id']]);
                if ((int)$patientStmt->fetchColumn() !== 1) {
                    throw new InvalidArgumentException('Select an existing patient.');
                }
                if ($invoiceValues['appointment_id'] !== '') {
                    $appointmentStmt = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE id = ? AND patient_id = ?');
                    $appointmentStmt->execute([$invoiceValues['appointment_id'], $invoiceValues['patient_id']]);
                    if ((int)$appointmentStmt->fetchColumn() !== 1) {
                        throw new InvalidArgumentException('Choose an appointment belonging to the selected patient.');
                    }
                }

                $pdo->beginTransaction();
                $invoiceNumber = 'INV-' . date('Ym') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $dueAt = $dueDate ? $dueDate->format('Y-m-d') . ' 23:59:59' : null;
                $stmt = $pdo->prepare(
                    'INSERT INTO invoices (patient_id, appointment_id, invoice_number, due_at, status, notes) VALUES (?, NULLIF(?, \'\'), ?, ?, ?, NULLIF(?, \'\'))'
                );
                $stmt->execute([
                    $invoiceValues['patient_id'],
                    $invoiceValues['appointment_id'],
                    $invoiceNumber,
                    $dueAt,
                    'unpaid',
                    $invoiceValues['notes']
                ]);
                $invoiceId = (int)$pdo->lastInsertId();
                $itemStmt = $pdo->prepare(
                    'INSERT INTO invoice_items (invoice_id, description, quantity, unit_price) VALUES (?, ?, ?, ?)'
                );
                foreach ($invoiceValues['items'] as $item) {
                    if ($item['description'] !== '' && is_numeric($item['quantity']) && is_numeric($item['unit_price'])
                        && (float)$item['quantity'] > 0 && (float)$item['unit_price'] > 0) {
                        $itemStmt->execute([$invoiceId, $item['description'], $item['quantity'], $item['unit_price']]);
                    }
                }
                $pdo->commit();
                $_SESSION['billing_flash'] = 'Invoice ' . $invoiceNumber . ' created.';
                $_SESSION['billing_flash_type'] = 'success';
                header('Location: billing-payments.php?' . http_build_query([
                    'search' => $search, 'status' => $selectedStatus, 'period' => $selectedPeriod
                ]));
                exit;
            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Invoice creation failed: ' . $e->getMessage());
                $message = 'Could not create this invoice. Please try again.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'record_payment') {
        $paymentValues = [
            'invoice_id' => is_string($_POST['invoice_id'] ?? null) ? trim($_POST['invoice_id']) : '',
            'amount' => is_string($_POST['amount'] ?? null) ? trim($_POST['amount']) : '',
            'payment_method' => is_string($_POST['payment_method'] ?? null) ? $_POST['payment_method'] : '',
            'reference' => is_string($_POST['reference'] ?? null) ? trim($_POST['reference']) : ''
        ];
        $paymentFormOpen = true;
        $invoiceId = filter_var($paymentValues['invoice_id'], FILTER_VALIDATE_INT);
        $validAmount = preg_match('/^\\d+(?:\\.\\d{1,2})?$/', $paymentValues['amount']) === 1;
        if ($invoiceId === false || $invoiceId < 1 || !$validAmount || (float)$paymentValues['amount'] <= 0
            || !isset($paymentMethods[$paymentValues['payment_method']]) || strlen($paymentValues['reference']) > 120) {
            $message = 'Enter a valid payment amount, method, and reference.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $invoiceStmt = $pdo->prepare('SELECT id, status FROM invoices WHERE id = ? FOR UPDATE');
                $invoiceStmt->execute([$invoiceId]);
                $invoice = $invoiceStmt->fetch();
                if (!$invoice || in_array($invoice['status'], ['draft', 'void'], true)) {
                    throw new InvalidArgumentException('This invoice cannot accept a payment.');
                }
                $totalStmt = $pdo->prepare('SELECT COALESCE(SUM(quantity * unit_price), 0) FROM invoice_items WHERE invoice_id = ?');
                $totalStmt->execute([$invoiceId]);
                $invoiceTotal = (float)$totalStmt->fetchColumn();
                $paidStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ? AND status = 'completed'");
                $paidStmt->execute([$invoiceId]);
                $amountPaid = (float)$paidStmt->fetchColumn();
                $balance = max(0, $invoiceTotal - $amountPaid);
                $amount = (float)$paymentValues['amount'];
                if ($amount > $balance + 0.001) {
                    throw new InvalidArgumentException('Payment exceeds the invoice balance of ' . money($balance) . '.');
                }
                $paymentStmt = $pdo->prepare(
                    "INSERT INTO payments (invoice_id, amount, payment_method, status, reference) VALUES (?, ?, ?, 'completed', NULLIF(?, ''))"
                );
                $paymentStmt->execute([
                    $invoiceId,
                    number_format($amount, 2, '.', ''),
                    $paymentValues['payment_method'],
                    $paymentValues['reference']
                ]);
                $newStatus = $amountPaid + $amount >= $invoiceTotal - 0.001 ? 'paid' : 'partially_paid';
                $updateStmt = $pdo->prepare('UPDATE invoices SET status = ? WHERE id = ?');
                $updateStmt->execute([$newStatus, $invoiceId]);
                $pdo->commit();
                $_SESSION['billing_flash'] = 'Payment recorded successfully.';
                $_SESSION['billing_flash_type'] = 'success';
                header('Location: billing-payments.php?' . http_build_query([
                    'search' => $search, 'status' => $selectedStatus, 'period' => $selectedPeriod
                ]));
                exit;
            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Payment recording failed: ' . $e->getMessage());
                $message = 'Could not record this payment. Please try again.';
                $messageType = 'error';
            }
        }
    } else {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    }
}

$printId = is_string($_GET['print'] ?? null) ? filter_var($_GET['print'], FILTER_VALIDATE_INT) : false;
if ($printId !== false && $printId > 0) {
    $printStmt = $pdo->prepare(
        'SELECT i.id, i.invoice_number, i.issued_at, i.due_at, i.status, i.notes, ' .
        $patientNameExpression . ' AS patient_name, ' . $totalAmountExpression . ' AS total_amount, ' .
        $paidAmountExpression . ' AS paid_amount, ' . $invoiceStatusExpression . ' AS display_status' .
        $invoiceFrom . ' WHERE i.id = ?'
    );
    $printStmt->execute([$printId]);
    $printInvoice = $printStmt->fetch();
    if (!$printInvoice) {
        http_response_code(404);
        exit('Invoice not found.');
    }
    $printItemsStmt = $pdo->prepare('SELECT description, quantity, unit_price FROM invoice_items WHERE invoice_id = ? ORDER BY id');
    $printItemsStmt->execute([$printId]);
    $printItems = $printItemsStmt->fetchAll();
    $printPaymentsStmt = $pdo->prepare(
        "SELECT amount, payment_method, reference, paid_at FROM payments WHERE invoice_id = ? AND status = 'completed' ORDER BY paid_at, id"
    );
    $printPaymentsStmt->execute([$printId]);
    $printPayments = $printPaymentsStmt->fetchAll();
    ?>
    <!doctype html>
    <html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= h($printInvoice['invoice_number']) ?> | HMS Invoice</title>
      <style>body{max-width:760px;margin:35px auto;padding:24px;color:#17243a;font:14px Arial,sans-serif}.head{display:flex;justify-content:space-between;border-bottom:2px solid #20365a;padding-bottom:18px}.head h1{margin:0}.muted{color:#69778d}.meta{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:24px 0}.meta div{display:grid;gap:5px}table{width:100%;border-collapse:collapse;margin:22px 0}th,td{padding:10px;border-bottom:1px solid #e1e6ed;text-align:left}th{background:#f4f6f9}.num{text-align:right}.totals{margin-left:auto;width:min(330px,100%)}.totals p{display:flex;justify-content:space-between}.total{font-weight:bold;font-size:17px;border-top:1px solid #cdd5e0;padding-top:10px}.print-button{padding:9px 16px;border:0;border-radius:6px;color:white;background:#2e67c8;cursor:pointer}@media print{body{margin:0 auto}.print-button{display:none}}@media(max-width:600px){body{margin:10px;padding:12px}.meta{grid-template-columns:1fr}}</style>
    </head><body>
      <header class="head"><div><h1>HMS Hospital</h1><p class="muted">Invoice</p></div><div><strong><?= h($printInvoice['invoice_number']) ?></strong><p class="muted"><?= h(date('d M Y', strtotime($printInvoice['issued_at']))) ?></p></div></header>
      <section class="meta"><div><strong>Bill to</strong><span><?= h($printInvoice['patient_name']) ?></span></div><div><strong>Status</strong><span><?= h($printInvoice['display_status']) ?></span></div><div><strong>Due date</strong><span><?= $printInvoice['due_at'] ? h(date('d M Y', strtotime($printInvoice['due_at']))) : 'Not specified' ?></span></div></section>
      <table><thead><tr><th>Service</th><th class="num">Qty</th><th class="num">Unit price</th><th class="num">Amount</th></tr></thead><tbody>
      <?php foreach ($printItems as $item): ?><tr><td><?= h($item['description']) ?></td><td class="num"><?= h($item['quantity']) ?></td><td class="num"><?= h(money($item['unit_price'])) ?></td><td class="num"><?= h(money((float)$item['quantity'] * (float)$item['unit_price'])) ?></td></tr><?php endforeach; ?>
      </tbody></table>
      <div class="totals"><p><span>Invoice total</span><strong><?= h(money($printInvoice['total_amount'])) ?></strong></p><p><span>Paid</span><strong><?= h(money($printInvoice['paid_amount'])) ?></strong></p><p class="total"><span>Balance</span><span><?= h(money(max(0, (float)$printInvoice['total_amount'] - (float)$printInvoice['paid_amount']))) ?></span></p></div>
      <?php if ($printPayments): ?><h2>Payments</h2><table><thead><tr><th>Date</th><th>Method</th><th>Reference</th><th class="num">Amount</th></tr></thead><tbody><?php foreach ($printPayments as $payment): ?><tr><td><?= h(date('d M Y H:i', strtotime($payment['paid_at']))) ?></td><td><?= h($paymentMethods[$payment['payment_method']] ?? ucfirst($payment['payment_method'])) ?></td><td><?= h($payment['reference'] ?: '—') ?></td><td class="num"><?= h(money($payment['amount'])) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
      <?php if ($printInvoice['notes']): ?><p class="muted"><?= nl2br(h($printInvoice['notes'])) ?></p><?php endif; ?>
      <button class="print-button" type="button" onclick="window.print()">Print / Save as PDF</button>
    </body></html>
    <?php
    exit;
}

$whereParts = [];
$queryParams = [];
if ($search !== '') {
    $whereParts[] = '(i.invoice_number LIKE ? OR ' . $patientNameExpression . ' LIKE ?)';
    $pattern = '%' . $search . '%';
    $queryParams[] = $pattern;
    $queryParams[] = $pattern;
}
if ($selectedStatus !== '') {
    $whereParts[] = '(' . $invoiceStatusExpression . ') = ?';
    $queryParams[] = $selectedStatus;
}
$periodStart = null;
if ($selectedPeriod === 'month') {
    $periodStart = date('Y-m-01');
} elseif ($selectedPeriod === '30days') {
    $periodStart = date('Y-m-d', strtotime('-29 days'));
} elseif ($selectedPeriod === 'year') {
    $periodStart = date('Y-01-01');
}
if ($periodStart !== null) {
    $whereParts[] = 'DATE(i.issued_at) >= ?';
    $queryParams[] = $periodStart;
}
$whereSql = $whereParts ? ' WHERE ' . implode(' AND ', $whereParts) : '';
$countStmt = $pdo->prepare('SELECT COUNT(*)' . $invoiceFrom . $whereSql);
$countStmt->execute($queryParams);
$filteredInvoices = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredInvoices / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$invoiceStmt = $pdo->prepare(
    'SELECT i.id, i.invoice_number, i.patient_id, i.appointment_id, i.issued_at, i.due_at, i.status, i.notes, ' .
    $patientNameExpression . ' AS patient_name, ' . $departmentExpression . ' AS department_name, ' .
    $totalAmountExpression . ' AS total_amount, ' . $paidAmountExpression . ' AS paid_amount, ' .
    $balanceExpression . ' AS balance, ' . $invoiceStatusExpression . ' AS display_status, ' .
    "(SELECT GROUP_CONCAT(description ORDER BY id SEPARATOR ', ') FROM invoice_items WHERE invoice_id = i.id) AS services, " .
    "(SELECT payment_method FROM payments WHERE invoice_id = i.id AND status = 'completed' ORDER BY paid_at DESC, id DESC LIMIT 1) AS payment_method" .
    $invoiceFrom . $whereSql . ' ORDER BY i.issued_at DESC, i.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$invoiceStmt->execute($queryParams);
$invoices = $invoiceStmt->fetchAll();

$totalRevenue = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'completed'")->fetchColumn();
$invoiceStatsStmt = $pdo->query(
    'SELECT ' . $invoiceStatusExpression . ' AS display_status, COUNT(*) AS invoice_count' . $invoiceFrom . ' GROUP BY display_status'
);
$invoiceStats = ['Paid' => 0, 'Pending' => 0, 'Overdue' => 0, 'Draft' => 0, 'Voided' => 0];
foreach ($invoiceStatsStmt->fetchAll() as $stat) {
    $invoiceStats[$stat['display_status']] = (int)$stat['invoice_count'];
}

$sixMonthsStart = new DateTimeImmutable('first day of this month -5 months');
$chartStart = $sixMonthsStart->format('Y-m-01');
$chartStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(paid_at, '%Y-%m-01') AS month_start, SUM(amount) AS revenue
     FROM payments WHERE status = 'completed' AND paid_at >= ? GROUP BY month_start ORDER BY month_start"
);
$chartStmt->execute([$chartStart]);
$chartValues = [];
foreach ($chartStmt->fetchAll() as $chartRow) {
    $chartValues[$chartRow['month_start']] = (float)$chartRow['revenue'];
}
$chartMonths = [];
for ($offsetMonth = 0; $offsetMonth < 6; $offsetMonth++) {
    $month = $sixMonthsStart->modify('+' . $offsetMonth . ' months');
    $monthKey = $month->format('Y-m-01');
    $chartMonths[] = ['label' => $month->format('M'), 'value' => $chartValues[$monthKey] ?? 0];
}
$chartMax = max(array_column($chartMonths, 'value') ?: [0]);
$canCreateInvoice = count($patientOptions) > 0;
$adminName = $_SESSION['user_name'] ?? 'Admin User';
$nameParts = preg_split('/\\s+/', trim((string)$adminName));
$adminInitials = '';
foreach (array_slice($nameParts, 0, 2) as $part) {
    if ($part !== '') {
        $adminInitials .= strtoupper(substr($part, 0, 1));
    }
}
if ($adminInitials === '') {
    $adminInitials = 'AU';
}
$firstResult = $filteredInvoices === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredInvoices);
$invoiceValues += [
    'patient_id' => '',
    'appointment_id' => '',
    'due_date' => '',
    'notes' => '',
    'items' => [['description' => '', 'quantity' => '1', 'unit_price' => '']]
];
$paymentValues += ['invoice_id' => '', 'amount' => '', 'payment_method' => '', 'reference' => ''];
$autoOpenInvoice = !$invoiceFormOpen && !$paymentFormOpen && (($_GET['create'] ?? '') === '1');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#101a3c">
  <title>Billing &amp; Payments | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select,textarea{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:19px 24px 12px}.topbar{min-height:47px;display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:15px}.page-title h1{margin:0;color:#121d43;font-size:27px;font-weight:760;letter-spacing:-.6px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:12px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#34435d;transform:translateY(-50%);pointer-events:none}.top-search input{width:195px;height:35px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:8px;outline:none;background:#fff;font-size:10px}.top-search input:focus,.filters input:focus,.filters select:focus{border-color:#507dc7;box-shadow:0 0 0 3px rgba(39,104,204,.12)}.notification{width:28px;height:28px;display:grid;place-items:center;color:#344258}.notification svg{width:19px;height:19px}.top-date{color:#48546a;font-size:10px;white-space:nowrap}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:15px}.summary-card{min-height:112px;padding:13px 14px;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-card.revenue{color:#168862}.summary-card.paid{color:#356ac2}.summary-card.pending{color:#dc8b2a}.summary-card.overdue{color:#d34b50}.summary-icon{width:30px;height:30px;display:grid;place-items:center;border-radius:50%;background:#e5f4ed}.paid .summary-icon{background:#e6edff}.pending .summary-icon{background:#fff0df}.overdue .summary-icon{background:#fde9ea}.summary-icon svg{width:18px;height:18px}.summary-label{margin-top:7px;color:#38445a;font-size:10px}.summary-number{margin-top:3px;color:#111c40;font-size:25px;font-weight:760;line-height:1.15}.summary-note{display:block;margin-top:5px;color:#738097;font-size:8px}
    .toolbar{display:flex;align-items:center;gap:9px;margin-bottom:13px;padding:9px;border:1px solid #edf0f5;border-radius:9px;background:#fff;box-shadow:var(--shadow)}.filters{min-width:0;flex:1;display:flex;gap:8px}.search-field{position:relative;min-width:140px;flex:1}.search-field svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#4f5c70;transform:translateY(-50%);pointer-events:none}.filters input,.filters select{height:36px;padding:0 9px;border:1px solid #d8dee8;border-radius:7px;outline:none;color:#343e53;background:#fff;font-size:10px}.filters input{width:100%;padding-left:33px}.filters select{min-width:140px}.primary-button{min-height:36px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 13px;border:0;border-radius:7px;color:#fff;background:#2e67c8;font-size:10px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button:disabled{background:#aab8ce;cursor:not-allowed}.primary-button svg{width:16px;height:16px}
    .content-grid{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(255px,.9fr);align-items:stretch;gap:12px}.panel{min-width:0;overflow:hidden;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.panel-header{display:flex;align-items:baseline;justify-content:space-between;gap:8px;padding:12px 12px 9px}.panel-header h2{margin:0;color:#131d43;font-size:18px;letter-spacing:-.4px}.panel-meta{color:#6e7a90;font-size:9px;white-space:nowrap}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}thead{background:#f8f9fb}th{padding:9px 7px;color:#4e596d;font-size:9px;font-weight:650;white-space:nowrap}td{padding:9px 7px;border-bottom:1px solid #edf0f4;color:#344258;font-size:9px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.invoice-id{color:#34445c;font-weight:700}.patient-cell{display:grid;gap:2px;color:#27334b;font-weight:620}.subtle{color:#8490a2;font-size:8px;font-weight:450}.service-cell{max-width:125px;overflow:hidden;text-overflow:ellipsis}.amount{font-weight:650}.status{display:inline-flex;align-items:center;padding:4px 7px;border-radius:6px;font-size:8px;font-weight:700}.status.paid{color:#247a50;background:#e1f3e7}.status.pending{color:#a76c19;background:#fff0d9}.status.overdue{color:#a8343d;background:#fde8e9}.status.draft,.status.voided{color:#657187;background:#edf0f4}.actions{display:flex;align-items:center;gap:4px}.table-button{min-height:25px;padding:0 6px;border:1px solid #d3dae5;border-radius:5px;color:#344258;background:#fff;font-size:8px;font-weight:650;cursor:pointer;text-decoration:none}.table-button:hover{border-color:#2e67c8;color:#2e67c8}.table-button.pay{border-color:#8fc5a6;color:#18744d}.empty-state{padding:32px 12px;color:#78859a;font-size:10px;text-align:center}.empty-state a{color:#2e67c8;font-weight:650}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;color:#657187;font-size:9px}.pagination{display:flex;gap:4px}.page-link{min-width:26px;height:26px;display:grid;place-items:center;padding:0 6px;border:1px solid #dce2eb;border-radius:6px;color:#344258;background:#fff;font-size:9px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}
    .chart-panel{padding:12px}.chart-title h2{margin:0;color:#131d43;font-size:17px}.chart-title p{margin:3px 0 0;color:#7a8698;font-size:9px}.chart-area{height:190px;display:flex;align-items:flex-end;justify-content:space-around;gap:8px;margin-top:16px;padding:0 4px;border-bottom:1px solid #dfe4eb;background:repeating-linear-gradient(to top,transparent 0,transparent 45px,#f0f2f6 46px)}.chart-column{height:100%;flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:5px}.chart-value{color:#56637a;font-size:8px;white-space:nowrap}.chart-bar{width:min(35px,75%);min-height:3px;border-radius:5px 5px 0 0;background:linear-gradient(180deg,#f09637,#3177c9)}.chart-month{padding:6px 0 0;color:#66738a;font-size:8px}.chart-legend{display:flex;justify-content:center;gap:13px;margin-top:10px;color:#606d82;font-size:8px}.legend-dot{width:7px;height:7px;display:inline-block;margin-right:4px;border-radius:50%;background:#2b9b70}.legend-dot.pending{background:#e99534}.legend-dot.overdue{background:#d64e52}.flash{margin:0 0 10px;padding:9px 11px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:10px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(640px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{position:sticky;top:0;z-index:1;display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:1px solid var(--line);background:#fff}.modal-header h2{margin:0;color:#17243a;font-size:15px}.close-button{width:29px;height:29px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.invoice-form{display:grid;gap:11px;padding:16px}.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:9px;font-weight:700}.field input,.field select,.field textarea{width:100%;min-height:35px;padding:7px 8px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:10px}.date-input{position:relative}.date-input input{padding-left:28px}.date-input .date-icon{position:absolute;left:9px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#64748b;pointer-events:none}.field textarea{min-height:58px;resize:vertical}.items-heading{display:flex;align-items:center;justify-content:space-between;color:#29364d;font-size:10px;font-weight:700}.item-row{display:grid;grid-template-columns:minmax(0,1fr) 78px 105px 29px;gap:6px;align-items:center}.item-row input{min-width:0;height:34px;padding:6px;border:1px solid #dfe6ef;border-radius:5px;font-size:9px}.remove-item{width:28px;height:28px;border:0;border-radius:5px;color:#ad4148;background:#fdebed;font-size:15px;cursor:pointer}.add-item{min-height:28px;padding:0 8px;border:1px solid #d6deea;border-radius:5px;color:#355078;background:#fff;font-size:9px;cursor:pointer}.form-actions{display:flex;justify-content:flex-end;gap:8px;padding-top:2px}.secondary-button{min-height:33px;padding:0 11px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:9px;font-weight:650;cursor:pointer}.details-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;padding:16px}.detail-item{display:grid;gap:4px;min-width:0}.detail-item.full{grid-column:1/-1}.detail-item strong{color:#718096;font-size:8px;text-transform:uppercase;letter-spacing:.4px}.detail-item span{overflow-wrap:anywhere;color:#263248;font-size:11px}
    @media(max-width:1080px){.main{padding-right:14px;padding-left:14px}.content-grid{grid-template-columns:minmax(0,1.25fr) minmax(230px,.8fr)}.summary-grid{gap:8px}.summary-card{padding:11px}.filters select{min-width:120px}.actions{gap:3px}.table-button{padding:0 5px}}
    @media(max-width:850px){.content-grid{grid-template-columns:minmax(0,1fr)}.chart-area{height:160px}.toolbar{align-items:stretch;flex-direction:column}.primary-button{width:100%}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 10px}.topbar{justify-content:flex-start;gap:7px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:19px;height:19px}.page-title{flex:1;min-width:0}.page-title h1{font-size:20px}.page-title p{font-size:9px}.top-actions{gap:5px}.top-search input{width:min(120px,30vw)}.notification{display:none}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:11px}.summary-card{min-height:84px;padding:9px}.summary-number{font-size:22px}.summary-note{font-size:7px}.filters{flex-wrap:wrap}.search-field{flex-basis:100%}.filters select{min-width:0;flex:1}.panel-header h2{font-size:16px}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.item-row{grid-template-columns:minmax(0,1fr) 60px 85px 27px}.item-row input{font-size:8px}.details-grid{grid-template-columns:1fr}.detail-item.full{grid-column:auto}}
    @media(max-width:430px){.summary-grid{grid-template-columns:1fr}.top-date{display:none}.filters select{flex-basis:100%}.item-row{grid-template-columns:minmax(0,1fr) 55px 77px 25px;gap:4px}.item-row input{padding:5px 3px}.remove-item{width:25px;height:25px}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition-duration:.01ms!important}}
  </style>
  <style>
    html, body { width: 100%; }
    body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
    .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
    .sidebar { height: 100vh; height: 100dvh; }
  </style>
  <style>
    @media (min-width: 1200px) {
      .app-shell { grid-template-columns: 250px minmax(0, 1fr); }
      .sidebar { padding: 21px 13px; }
      .brand-mark { width: 42px; height: 44px; }
      .brand-mark svg { width: 40px; height: 40px; }
      .brand-name { font-size: 25px; }
      .profile { margin: 22px 0 27px; }
      .profile .avatar { width: 64px; height: 64px; font-size: 19px; }
      .profile h2 { font-size: 15px; }
      .profile p { font-size: 12px; }
      .nav-list { gap: 5px; }
      .nav-link { min-height: 42px; gap: 10px; padding: 0 11px; font-size: 12px; }
      .nav-link svg { width: 18px; height: 18px; }
      .main { padding: 22px 28px 16px; }
      .topbar { min-height: 58px; margin-bottom: 20px; }
      .page-title h1 { font-size: 32px; }
      .page-title p { font-size: 14px; }
      .top-search input { width: 230px; height: 40px; font-size: 12px; }
      .top-actions { gap: 16px; }
      .summary-grid { gap: 16px; margin-bottom: 19px; }
      .summary-card { min-height: 145px; padding: 16px 18px; border-radius: 12px; }
      .summary-icon { width: 38px; height: 38px; }
      .summary-label { margin-top: 10px; font-size: 13px; }
      .summary-number { font-size: 29px; }
      .summary-note { margin-top: 7px; font-size: 10px; }
      .toolbar { gap: 12px; margin-bottom: 18px; padding: 12px; border-radius: 11px; }
      .filters { gap: 10px; }
      .filters input, .filters select { height: 43px; font-size: 12px; }
      .filters select { min-width: 175px; }
      .primary-button { min-height: 43px; padding: 0 17px; font-size: 12px; }
      .content-grid { gap: 16px; }
      .panel { border-radius: 12px; }
      .panel-header { padding: 16px 16px 11px; }
      .panel-header h2, .chart-title h2 { font-size: 21px; }
      .panel-meta { font-size: 11px; }
      th { padding: 11px 9px; font-size: 10px; }
      td { padding: 12px 9px; font-size: 10px; }
      .table-footer { padding: 13px 16px; font-size: 10px; }
      .chart-panel { padding: 17px; }
      .chart-area { height: 245px; margin-top: 20px; }
      .chart-value, .chart-month, .chart-legend { font-size: 10px; }
      .chart-bar { width: min(42px, 75%); background: linear-gradient(180deg, #24a58a, #3479ca); }
      .chart-column:last-child .chart-bar { background: linear-gradient(180deg, #f09637, #e56830); }
    }
  </style>
  <style>
    .close-button,.remove-item{display:grid;place-items:center}
    .close-button svg{width:16px;height:16px}
    .remove-item svg{width:14px;height:14px}
    .add-item{display:inline-flex;align-items:center;gap:5px}
    .add-item svg{width:14px;height:14px}
    .page-link svg{width:14px;height:14px}
  </style>
  <script src="messages-nav.js" defer></script>
  <link rel="stylesheet" href="dashboard-sidebar.css">
</head>
<body>
  <div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Administration navigation">
      <a class="brand" href="admin dashboard.php"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><path d="M18 2 31 6v11c0 8.5-5.3 13.7-13 17C10.3 30.7 5 25.5 5 17V6L18 2Z" fill="currentColor"/><path d="M16 8h4v7h7v4h-7v7h-4v-7H9v-4h7V8Z" fill="#101a3c"/></svg></span><span><span class="brand-name">HMS</span><span class="brand-caption">Hospital Management System</span></span></a>
      <div class="profile"><div class="avatar" aria-hidden="true"><?= h($adminInitials) ?></div><h2><?= h($adminName) ?></h2><p>Administrator</p></div>
      <nav aria-label="Admin navigation"><ul class="nav-list">
        <li><a class="nav-link" href="admin dashboard.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z" fill="currentColor"/></svg><span class="nav-label">Dashboard</span></a></li>
        <li><a class="nav-link" href="user management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="9" cy="8" r="3" stroke="currentColor" stroke-width="2"/><circle cx="17" cy="9" r="2.5" stroke="currentColor" stroke-width="2"/><path d="M3 20v-1a6 6 0 0 1 12 0v1H3Zm13-5a5 5 0 0 1 5 5h-3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Users Management</span></a></li>
        <li><a class="nav-link" href="department-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="3" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="3" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/><rect x="14" y="14" width="7" height="7" rx="1" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Departments</span></a></li>
        <li><a class="nav-link" href="staff-management.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="7" r="3" stroke="currentColor" stroke-width="2"/><path d="M5 21v-2a7 7 0 0 1 14 0v2H5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Staff Management</span></a></li>
        <li><a class="nav-link" href="patient-records.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 3h10l4 4v14H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2"/><path d="M14 3v5h5M8 13h8m-8 4h8" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Patient Records</span></a></li>
        <li><a class="nav-link" href="appointments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 3v4m10-4v4M3 10h18" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Appointments</span></a></li>
        <li><a class="nav-link active" href="billing-payments.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4m-12-8V4h15v2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Billing &amp; Payments</span></a></li>
        <li><a class="nav-link" href="inventory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Inventory</span></a></li>
        <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Laboratory</span></a></li>
        <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
        <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">System Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main">
      <header class="topbar"><button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="page-title"><h1>Billing &amp; Payments</h1><p>Welcome back, <?= h($adminName) ?></p></div><div class="top-actions"><label class="top-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" value="<?= h($search) ?>" placeholder="Search..." aria-label="Search invoices"></label><span class="notification" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><span class="top-date"><?= h(date('j M Y')) ?></span></div></header>
      <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
      <section class="summary-grid" aria-label="Billing overview">
        <article class="summary-card revenue"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m4 16 5-5 4 3 7-8m-6 0h6v6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><div class="summary-label">Total Revenue</div><div class="summary-number"><?= h(money($totalRevenue)) ?></div><span class="summary-note">Completed payments received</span></article>
        <article class="summary-card paid"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m8 12 2.5 2.5L16 9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-label">Paid Invoices</div><div class="summary-number"><?= number_format($invoiceStats['Paid']) ?></div><span class="summary-note">Fully settled invoices</span></article>
        <article class="summary-card pending"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-label">Pending Payments</div><div class="summary-number"><?= number_format($invoiceStats['Pending']) ?></div><span class="summary-note">Awaiting payment</span></article>
        <article class="summary-card overdue"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3 2.8 19h18.4L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v4m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-label">Overdue</div><div class="summary-number"><?= number_format($invoiceStats['Overdue']) ?></div><span class="summary-note">Past due with remaining balance</span></article>
      </section>
      <form class="toolbar" id="billing-filters" method="get" action="billing-payments.php">
        <div class="filters"><label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="search" value="<?= h($search) ?>" placeholder="Search invoice or patient..." aria-label="Search invoices"></label>
          <select name="status" aria-label="Filter by payment status"><option value="">All payment statuses</option><?php foreach ($validStatuses as $statusOption): ?><option value="<?= h($statusOption) ?>" <?= $selectedStatus === $statusOption ? 'selected' : '' ?>><?= h($statusOption) ?></option><?php endforeach; ?></select>
          <select name="period" aria-label="Filter by issue date"><option value="all" <?= $selectedPeriod === 'all' ? 'selected' : '' ?>>All dates</option><option value="month" <?= $selectedPeriod === 'month' ? 'selected' : '' ?>>This month</option><option value="30days" <?= $selectedPeriod === '30days' ? 'selected' : '' ?>>Last 30 days</option><option value="year" <?= $selectedPeriod === 'year' ? 'selected' : '' ?>>This year</option></select>
        </div><button class="primary-button" id="create-invoice-button" type="button" <?= $canCreateInvoice ? '' : 'disabled' ?>><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg>Create Invoice</button>
      </form>
      <?php if (!$canCreateInvoice): ?><div class="flash">Add a patient record before creating an invoice.</div><?php endif; ?>
      <div class="content-grid">
        <section class="panel" aria-label="Invoice list">
          <header class="panel-header"><h2>Invoices</h2><span class="panel-meta">Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredInvoices) ?></span></header>
          <div class="table-wrap"><table><thead><tr><th>Invoice ID</th><th>Patient Name</th><th>Department / Service</th><th>Amount</th><th>Payment Method</th><th>Date</th><th>Status</th><th>Actions</th></tr></thead><tbody>
            <?php if (!$invoices): ?><tr><td class="empty-state" colspan="8"><?= $search !== '' || $selectedStatus !== '' || $selectedPeriod !== 'all' ? 'No invoices match these filters.' : 'No invoices yet. Create an invoice after adding a patient record.' ?></td></tr>
            <?php else: foreach ($invoices as $invoice):
                $displayStatus = $invoice['display_status'];
                $statusSlug = strtolower($displayStatus);
                $payload = [
                    'invoice_number' => $invoice['invoice_number'],
                    'patient_name' => $invoice['patient_name'],
                    'department_name' => $invoice['department_name'],
                    'services' => $invoice['services'] ?: '—',
                    'total_amount' => money($invoice['total_amount']),
                    'paid_amount' => money($invoice['paid_amount']),
                    'balance' => money($invoice['balance']),
                    'payment_method' => $invoice['payment_method'] ? ($paymentMethods[$invoice['payment_method']] ?? ucfirst($invoice['payment_method'])) : '—',
                    'issued_at' => date('d M Y', strtotime($invoice['issued_at'])),
                    'due_at' => $invoice['due_at'] ? date('d M Y', strtotime($invoice['due_at'])) : 'Not specified',
                    'status' => $displayStatus,
                    'notes' => $invoice['notes'] ?: ''
                ];
            ?>
              <tr><td class="invoice-id"><?= h($invoice['invoice_number']) ?></td><td class="patient-cell"><?= h($invoice['patient_name']) ?><span class="subtle">Patient record #<?= (int)$invoice['patient_id'] ?></span></td>
                <td class="service-cell" title="<?= h(($invoice['department_name'] ? $invoice['department_name'] . ' · ' : '') . ($invoice['services'] ?? '')) ?>"><?= h(($invoice['department_name'] ? $invoice['department_name'] . ' · ' : '') . ($invoice['services'] ?: '—')) ?></td>
                <td class="amount"><?= h(money($invoice['total_amount'])) ?></td><td><?= h($invoice['payment_method'] ? ($paymentMethods[$invoice['payment_method']] ?? ucfirst($invoice['payment_method'])) : '—') ?></td>
                <td><?= h(date('d M Y', strtotime($invoice['issued_at']))) ?></td><td><span class="status <?= h($statusSlug) ?>"><?= h($displayStatus) ?></span></td>
                <td><div class="actions"><button class="table-button view-invoice" type="button" data-invoice="<?= h(json_encode($payload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>">View</button><a class="table-button" href="billing-payments.php?print=<?= (int)$invoice['id'] ?>" target="_blank" rel="noopener">Print</a><?php if ((float)$invoice['balance'] > 0 && !in_array($invoice['status'], ['draft', 'void'], true)): ?><button class="table-button pay record-payment" type="button" data-id="<?= (int)$invoice['id'] ?>" data-number="<?= h($invoice['invoice_number']) ?>" data-balance="<?= h(number_format((float)$invoice['balance'], 2, '.', '')) ?>">Pay</button><?php endif; ?></div></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody></table></div>
          <div class="table-footer"><span><?= number_format($filteredInvoices) ?> invoice<?= $filteredInvoices === 1 ? '' : 's' ?></span>
          <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Invoice pages"><a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(billingPageUrl(max(1, $page - 1), $search, $selectedStatus, $selectedPeriod)) ?>" aria-label="Previous page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m15 18-6-6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a><?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?><a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(billingPageUrl($pageNumber, $search, $selectedStatus, $selectedPeriod)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a><?php endfor; ?><a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(billingPageUrl(min($totalPages, $page + 1), $search, $selectedStatus, $selectedPeriod)) ?>" aria-label="Next page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a></nav><?php endif; ?>
          </div>
        </section>
        <section class="panel chart-panel" aria-label="Revenue overview">
          <div class="chart-title"><h2>Revenue Overview</h2><p>Completed payments · Last 6 months</p></div>
          <div class="chart-area" role="img" aria-label="Revenue chart for the last six months">
            <?php foreach ($chartMonths as $month): $barHeight = $chartMax > 0 ? max(7, (int)round($month['value'] / $chartMax * 100)) : 3; ?>
              <div class="chart-column"><span class="chart-value"><?= $month['value'] > 0 ? h(number_format($month['value'] / 1000, 0)) . 'k' : '' ?></span><span class="chart-bar" style="height:<?= $barHeight ?>%"></span><span class="chart-month"><?= h($month['label']) ?></span></div>
            <?php endforeach; ?>
          </div>
          <div class="chart-legend"><span><i class="legend-dot"></i>Paid revenue</span><span><i class="legend-dot pending"></i>Pending balances</span><span><i class="legend-dot overdue"></i>Overdue</span></div>
        </section>
      </div>
      <footer class="footer">HMS Hospital Management System · Billing records</footer>
    </main>
  </div>

  <section class="modal-backdrop" id="invoice-modal" aria-label="Create invoice form" <?= $invoiceFormOpen || $autoOpenInvoice ? '' : 'hidden' ?>>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="invoice-modal-title"><header class="modal-header"><h2 id="invoice-modal-title">Create Invoice</h2><button class="close-button" id="invoice-modal-close" type="button" aria-label="Close form"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m18 6-12 12M6 6l12 12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button></header>
      <form class="invoice-form" method="post" action="billing-payments.php<?= h('?' . http_build_query(['search' => $search, 'status' => $selectedStatus, 'period' => $selectedPeriod])) ?>">
        <input type="hidden" name="action" value="create_invoice"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['billing_csrf']) ?>">
        <div class="form-grid"><div class="field"><label for="invoice-patient">Patient *</label><select id="invoice-patient" name="patient_id" required><option value="">Select patient</option><?php foreach ($patientOptions as $patient): ?><option value="<?= (int)$patient['id'] ?>" <?= (string)$invoiceValues['patient_id'] === (string)$patient['id'] ? 'selected' : '' ?>><?= h($patient['full_name']) ?><?= !empty($patient['patient_number']) ? ' · ' . h($patient['patient_number']) : '' ?></option><?php endforeach; ?></select></div>
          <?php if ($appointmentOptions): ?><div class="field"><label for="invoice-appointment">Related appointment</label><select id="invoice-appointment" name="appointment_id"><option value="">None</option><?php foreach ($appointmentOptions as $appointment): ?><option value="<?= (int)$appointment['id'] ?>" data-patient-id="<?= (int)$appointment['patient_id'] ?>" <?= (string)$invoiceValues['appointment_id'] === (string)$appointment['id'] ? 'selected' : '' ?>>APT-<?= str_pad((string)$appointment['id'], 3, '0', STR_PAD_LEFT) ?> · <?= h(date('d M Y', strtotime($appointment['appointment_date']))) ?> <?= h(date('h:i A', strtotime($appointment['appointment_time']))) ?></option><?php endforeach; ?></select></div><?php endif; ?>
          <div class="field"><label for="invoice-due-date">Due date</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="invoice-due-date" name="due_date" type="date" value="<?= h($invoiceValues['due_date']) ?>"></div></div>
          <div class="field"><label for="invoice-notes">Notes</label><input id="invoice-notes" name="notes" maxlength="2000" value="<?= h($invoiceValues['notes']) ?>"></div></div>
        <div class="items-heading"><span>Invoice items *</span><button class="add-item" id="add-invoice-item" type="button"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>Add line</button></div>
        <div id="invoice-items"><?php foreach ($invoiceValues['items'] as $item): ?><div class="item-row"><input name="item_description[]" maxlength="255" placeholder="Service or item" required value="<?= h($item['description']) ?>"><input name="item_quantity[]" type="number" min="0.01" step="0.01" placeholder="Qty" required value="<?= h($item['quantity']) ?>"><input name="item_unit_price[]" type="number" min="0.01" step="0.01" placeholder="Unit price" required value="<?= h($item['unit_price']) ?>"><button class="remove-item" type="button" aria-label="Remove item" title="Remove item"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M5 7l1 14h12l1-14M9 7V4h6v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button></div><?php endforeach; ?></div>
        <div class="form-actions"><button class="secondary-button" id="invoice-modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit" <?= $canCreateInvoice ? '' : 'disabled' ?>>Create Invoice</button></div>
      </form>
    </div>
  </section>
  <section class="modal-backdrop" id="payment-modal" aria-label="Record payment form" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="payment-modal-title"><header class="modal-header"><h2 id="payment-modal-title">Record Payment</h2><button class="close-button" id="payment-modal-close" type="button" aria-label="Close form"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m18 6-12 12M6 6l12 12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button></header>
      <form class="invoice-form" method="post" action="billing-payments.php<?= h('?' . http_build_query(['search' => $search, 'status' => $selectedStatus, 'period' => $selectedPeriod])) ?>">
        <input type="hidden" name="action" value="record_payment"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['billing_csrf']) ?>"><input type="hidden" name="invoice_id" id="payment-invoice-id" value="<?= h($paymentValues['invoice_id']) ?>">
        <div class="field"><label for="payment-invoice-number">Invoice</label><input id="payment-invoice-number" readonly value=""></div>
        <div class="field"><label for="payment-amount">Payment amount (KSh) *</label><input id="payment-amount" name="amount" type="number" min="0.01" step="0.01" max="" required value="<?= h($paymentValues['amount']) ?>"></div>
        <div class="field"><label for="payment-method">Payment method *</label><select id="payment-method" name="payment_method" required><option value="">Select method</option><?php foreach ($paymentMethods as $methodKey => $methodLabel): ?><option value="<?= h($methodKey) ?>" <?= $paymentValues['payment_method'] === $methodKey ? 'selected' : '' ?>><?= h($methodLabel) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="payment-reference">Reference</label><input id="payment-reference" name="reference" maxlength="120" value="<?= h($paymentValues['reference']) ?>"></div>
        <div class="form-actions"><button class="secondary-button" id="payment-modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit">Record Payment</button></div>
      </form>
    </div>
  </section>
  <section class="modal-backdrop" id="details-modal" aria-label="Invoice details" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="details-title"><header class="modal-header"><h2 id="details-title">Invoice Details</h2><button class="close-button" id="details-close" type="button" aria-label="Close details"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m18 6-12 12M6 6l12 12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button></header><div class="details-grid" id="details-content"></div></div>
  </section>
  <script>
    (() => {
      const sidebar = document.querySelector("#sidebar");
      const menuToggle = document.querySelector("#menu-toggle");
      const sidebarBackdrop = document.querySelector("#sidebar-backdrop");
      const invoiceModal = document.querySelector("#invoice-modal");
      const paymentModal = document.querySelector("#payment-modal");
      const detailsModal = document.querySelector("#details-modal");
      const invoiceForm = invoiceModal.querySelector("form");
      const topSearch = document.querySelector("#top-search");
      const filterSearch = document.querySelector("#billing-filters input[name='search']");
      const openInvoiceForm = () => {
        invoiceModal.hidden = false;
        document.querySelector("#invoice-patient").focus();
      };
      document.querySelector("#create-invoice-button").addEventListener("click", openInvoiceForm);
      document.querySelector("#invoice-modal-close").addEventListener("click", () => { invoiceModal.hidden = true; });
      document.querySelector("#invoice-modal-cancel").addEventListener("click", () => { invoiceModal.hidden = true; });
      document.querySelector("#payment-modal-close").addEventListener("click", () => { paymentModal.hidden = true; });
      document.querySelector("#payment-modal-cancel").addEventListener("click", () => { paymentModal.hidden = true; });
      document.querySelector("#details-close").addEventListener("click", () => { detailsModal.hidden = true; });
      document.querySelector("#add-invoice-item").addEventListener("click", () => {
        const rows = document.querySelectorAll("#invoice-items .item-row");
        if (rows.length >= 10) return;
        const row = document.createElement("div");
        row.className = "item-row";
        row.innerHTML = '<input name="item_description[]" maxlength="255" placeholder="Service or item" required><input name="item_quantity[]" type="number" min="0.01" step="0.01" placeholder="Qty" required value="1"><input name="item_unit_price[]" type="number" min="0.01" step="0.01" placeholder="Unit price" required><button class="remove-item" type="button" aria-label="Remove item" title="Remove item"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M5 7l1 14h12l1-14M9 7V4h6v3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></button>';
        document.querySelector("#invoice-items").append(row);
        row.querySelector("input").focus();
      });
      document.querySelector("#invoice-items").addEventListener("click", (event) => {
        const removeButton = event.target.closest(".remove-item");
        if (!removeButton) return;
        const rows = document.querySelectorAll("#invoice-items .item-row");
        if (rows.length > 1) removeButton.closest(".item-row").remove();
      });
      document.querySelectorAll(".record-payment").forEach((button) => {
        button.addEventListener("click", () => {
          document.querySelector("#payment-invoice-id").value = button.dataset.id;
          document.querySelector("#payment-invoice-number").value = button.dataset.number;
          document.querySelector("#payment-amount").max = button.dataset.balance;
          document.querySelector("#payment-amount").value = button.dataset.balance;
          paymentModal.hidden = false;
          document.querySelector("#payment-amount").focus();
        });
      });
      document.querySelectorAll(".view-invoice").forEach((button) => {
        button.addEventListener("click", () => {
          const invoice = JSON.parse(button.dataset.invoice);
          const fields = [["Invoice", "invoice_number"], ["Patient", "patient_name"], ["Department", "department_name"], ["Services", "services"], ["Total", "total_amount"], ["Paid", "paid_amount"], ["Balance", "balance"], ["Payment method", "payment_method"], ["Issue date", "issued_at"], ["Due date", "due_at"], ["Status", "status"], ["Notes", "notes"]];
          const content = document.querySelector("#details-content");
          content.replaceChildren();
          fields.forEach(([label, key]) => {
            const item = document.createElement("div");
            item.className = "detail-item" + (["services", "notes"].includes(key) ? " full" : "");
            const title = document.createElement("strong");
            title.textContent = label;
            const value = document.createElement("span");
            value.textContent = invoice[key] || "Not recorded";
            item.append(title, value);
            content.append(item);
          });
          detailsModal.hidden = false;
        });
      });
      [invoiceModal, paymentModal, detailsModal].forEach((modal) => {
        modal.addEventListener("click", (event) => {
          if (event.target === modal) modal.hidden = true;
        });
      });
      document.querySelectorAll("#billing-filters select").forEach((select) => {
        select.addEventListener("change", () => document.querySelector("#billing-filters").requestSubmit());
      });
      topSearch.addEventListener("input", () => { filterSearch.value = topSearch.value; });
      topSearch.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          document.querySelector("#billing-filters").requestSubmit();
        }
      });
      filterSearch.addEventListener("input", () => { topSearch.value = filterSearch.value; });
      menuToggle.addEventListener("click", () => {
        const open = !sidebar.classList.contains("open");
        sidebar.classList.toggle("open", open);
        sidebarBackdrop.hidden = !open;
        menuToggle.setAttribute("aria-expanded", String(open));
      });
      sidebarBackdrop.addEventListener("click", () => {
        sidebar.classList.remove("open");
        sidebarBackdrop.hidden = true;
        menuToggle.setAttribute("aria-expanded", "false");
      });
      document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
          invoiceModal.hidden = true;
          paymentModal.hidden = true;
          detailsModal.hidden = true;
          sidebar.classList.remove("open");
          sidebarBackdrop.hidden = true;
          menuToggle.setAttribute("aria-expanded", "false");
        }
      });
      <?php if ($invoiceFormOpen || $autoOpenInvoice): ?>invoiceModal.hidden = false;<?php endif; ?>
      <?php if ($paymentFormOpen): ?>paymentModal.hidden = false;<?php endif; ?>
    })();
  </script>
</body>
</html>
