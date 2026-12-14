<?php
session_start();
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    header('Location: index.html');
    exit;
}

$inventoryColumns = [];
foreach ($pdo->query('SHOW COLUMNS FROM inventory')->fetchAll() as $column) {
    $inventoryColumns[$column['Field']] = true;
}
$stockStatuses = ['In Stock', 'Low Stock', 'Out of Stock'];
$statusExpression = "CASE WHEN i.quantity = 0 THEN 'Out of Stock' WHEN i.quantity <= i.reorder_level THEN 'Low Stock' ELSE 'In Stock' END";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function inventoryPageUrl($pageNumber, $search, $category, $status) {
    return '?' . http_build_query([
        'page' => $pageNumber,
        'search' => $search,
        'category' => $category,
        'status' => $status
    ]);
}

function validInventoryDate($value) {
    if (!is_string($value) || $value === '') {
        return null;
    }
    if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
        return false;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))
        && $date->format('Y-m-d') === $value ? $date : false;
}

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$selectedCategory = is_string($_GET['category'] ?? null) ? trim($_GET['category']) : '';
$selectedStatus = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
if (!in_array($selectedStatus, ['in-stock', 'low', 'out'], true)) {
    $selectedStatus = '';
}
$rawPage = $_GET['page'] ?? 1;
$page = is_string($rawPage) || is_int($rawPage) ? filter_var($rawPage, FILTER_VALIDATE_INT) : false;
$page = $page !== false && $page > 0 ? $page : 1;
$perPage = 6;

if (empty($_SESSION['inventory_csrf'])) {
    $_SESSION['inventory_csrf'] = bin2hex(random_bytes(32));
}
$message = $_SESSION['inventory_flash'] ?? '';
$messageType = $_SESSION['inventory_flash_type'] ?? 'success';
unset($_SESSION['inventory_flash'], $_SESSION['inventory_flash_type']);
$formOpen = false;
$formValues = [];
$restockOpen = false;
$restockValues = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($_SESSION['inventory_csrf'], $submittedToken)) {
        $message = 'Your form session expired. Please try again.';
        $messageType = 'error';
    } elseif ($action === 'save_item') {
        $rawId = $_POST['item_id'] ?? '';
        $itemId = $rawId === '' ? null : (is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false);
        $isEdit = $rawId !== '';
        $formValues = [
            'item_id' => $rawId,
            'item_name' => is_string($_POST['item_name'] ?? null) ? trim($_POST['item_name']) : '',
            'category' => is_string($_POST['category'] ?? null) ? trim($_POST['category']) : '',
            'quantity' => is_string($_POST['quantity'] ?? null) ? trim($_POST['quantity']) : '',
            'unit' => is_string($_POST['unit'] ?? null) ? trim($_POST['unit']) : '',
            'reorder_level' => is_string($_POST['reorder_level'] ?? null) ? trim($_POST['reorder_level']) : '',
            'expiry_date' => is_string($_POST['expiry_date'] ?? null) ? trim($_POST['expiry_date']) : '',
            'supplier' => is_string($_POST['supplier'] ?? null) ? trim($_POST['supplier']) : ''
        ];
        $formOpen = true;
        $expiryDate = validInventoryDate($formValues['expiry_date']);
        $validQuantity = preg_match('/^\\d+$/', $formValues['quantity']) === 1;
        $validReorder = preg_match('/^\\d+$/', $formValues['reorder_level']) === 1;
        if ($formValues['item_name'] === '' || strlen($formValues['item_name']) > 150
            || strlen($formValues['category']) > 100 || strlen($formValues['unit']) > 30
            || strlen($formValues['supplier']) > 150 || !$validQuantity || !$validReorder
            || (int)$formValues['quantity'] > 4294967295 || (int)$formValues['reorder_level'] > 4294967295
            || ($formValues['expiry_date'] !== '' && $expiryDate === false)
            || ($isEdit && ($itemId === false || $itemId < 1))) {
            $message = 'Check the item name, stock quantities, and optional field lengths.';
            $messageType = 'error';
        } else {
            try {
                if ($isEdit) {
                    $existsStmt = $pdo->prepare('SELECT id FROM inventory WHERE id = ?');
                    $existsStmt->execute([$itemId]);
                    if (!$existsStmt->fetchColumn()) {
                        throw new InvalidArgumentException('This inventory item no longer exists.');
                    }
                    $stmt = $pdo->prepare(
                        'UPDATE inventory SET item_name = ?, category = NULLIF(?, \'\'), quantity = ?, unit = NULLIF(?, \'\'), reorder_level = ?, expiry_date = ?, supplier = NULLIF(?, \'\') WHERE id = ?'
                    );
                    $stmt->execute([
                        $formValues['item_name'],
                        $formValues['category'],
                        (int)$formValues['quantity'],
                        $formValues['unit'],
                        (int)$formValues['reorder_level'],
                        $expiryDate ? $expiryDate->format('Y-m-d') : null,
                        $formValues['supplier'],
                        $itemId
                    ]);
                    $message = 'Inventory item updated successfully.';
                } else {
                    $insertColumns = ['item_name', 'category', 'quantity', 'unit', 'reorder_level', 'expiry_date', 'supplier'];
                    $insertValues = [
                        $formValues['item_name'],
                        $formValues['category'],
                        (int)$formValues['quantity'],
                        $formValues['unit'],
                        (int)$formValues['reorder_level'],
                        $expiryDate ? $expiryDate->format('Y-m-d') : null,
                        $formValues['supplier']
                    ];
                    if (isset($inventoryColumns['created_by'])) {
                        $insertColumns[] = 'created_by';
                        $insertValues[] = $_SESSION['user_id'];
                    }
                    $quotedColumns = '`' . implode('`, `', $insertColumns) . '`';
                    $stmt = $pdo->prepare(
                        'INSERT INTO inventory (' . $quotedColumns . ') VALUES (?, NULLIF(?, \'\'), ?, NULLIF(?, \'\'), ?, ?, NULLIF(?, \'\')' .
                        (isset($inventoryColumns['created_by']) ? ', ?' : '') . ')'
                    );
                    $stmt->execute($insertValues);
                    $message = 'Inventory item added successfully.';
                }
                $_SESSION['inventory_flash'] = $message;
                $_SESSION['inventory_flash_type'] = 'success';
                header('Location: inventory.php?' . http_build_query([
                    'search' => $search,
                    'category' => $selectedCategory,
                    'status' => $selectedStatus
                ]));
                exit;
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
                $messageType = 'error';
            } catch (PDOException $e) {
                error_log('Inventory item save failed: ' . $e->getMessage());
                $message = 'Could not save this inventory item. Please try again.';
                $messageType = 'error';
            }
        }
    } elseif ($action === 'restock_item') {
        $rawItemId = $_POST['item_id'] ?? '';
        $itemId = is_string($rawItemId) ? filter_var($rawItemId, FILTER_VALIDATE_INT) : false;
        $rawAmount = is_string($_POST['restock_quantity'] ?? null) ? trim($_POST['restock_quantity']) : '';
        $restockValues = [
            'item_id' => $rawItemId,
            'restock_quantity' => $rawAmount,
            'item_name' => is_string($_POST['item_name'] ?? null) ? trim($_POST['item_name']) : ''
        ];
        $restockOpen = true;
        if ($itemId === false || $itemId < 1 || preg_match('/^[1-9]\\d*$/', $rawAmount) !== 1
            || (float)$rawAmount > 4294967295) {
            $message = 'Enter a valid positive restock quantity.';
            $messageType = 'error';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT quantity FROM inventory WHERE id = ? FOR UPDATE');
                $stmt->execute([$itemId]);
                $currentQuantity = $stmt->fetchColumn();
                if ($currentQuantity === false) {
                    throw new InvalidArgumentException('This inventory item no longer exists.');
                }
                $restockQuantity = (int)$rawAmount;
                if ((int)$currentQuantity + $restockQuantity > 4294967295) {
                    throw new InvalidArgumentException('This restock would exceed the maximum stock quantity.');
                }
                $stmt = $pdo->prepare('UPDATE inventory SET quantity = quantity + ? WHERE id = ?');
                $stmt->execute([$restockQuantity, $itemId]);
                $pdo->commit();
                $_SESSION['inventory_flash'] = 'Stock updated successfully.';
                $_SESSION['inventory_flash_type'] = 'success';
                header('Location: inventory.php?' . http_build_query([
                    'search' => $search,
                    'category' => $selectedCategory,
                    'status' => $selectedStatus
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
                error_log('Inventory restock failed: ' . $e->getMessage());
                $message = 'Could not restock this item. Please try again.';
                $messageType = 'error';
            }
        }
    } else {
        $message = 'The requested action is not valid.';
        $messageType = 'error';
    }
}

$totalItems = (int)$pdo->query('SELECT COUNT(*) FROM inventory')->fetchColumn();
$inStockCount = (int)$pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity > reorder_level')->fetchColumn();
$lowStockCount = (int)$pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity > 0 AND quantity <= reorder_level')->fetchColumn();
$outOfStockCount = (int)$pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity = 0')->fetchColumn();
$categoryStmt = $pdo->query("SELECT DISTINCT category FROM inventory WHERE category IS NOT NULL AND category <> '' ORDER BY category");
$categories = $categoryStmt->fetchAll(PDO::FETCH_COLUMN);

$conditions = [];
$params = [];
if ($search !== '') {
    $conditions[] = '(i.item_name LIKE ? OR i.category LIKE ? OR i.supplier LIKE ? OR CONCAT("ITM-", LPAD(i.id, 3, "0")) LIKE ?)';
    $pattern = '%' . $search . '%';
    array_push($params, $pattern, $pattern, $pattern, $pattern);
}
if ($selectedCategory !== '') {
    $conditions[] = 'i.category = ?';
    $params[] = $selectedCategory;
}
if ($selectedStatus === 'in-stock') {
    $conditions[] = 'i.quantity > i.reorder_level';
} elseif ($selectedStatus === 'low') {
    $conditions[] = 'i.quantity > 0 AND i.quantity <= i.reorder_level';
} elseif ($selectedStatus === 'out') {
    $conditions[] = 'i.quantity = 0';
}
$whereSql = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
$countStmt = $pdo->prepare('SELECT COUNT(*) FROM inventory i' . $whereSql);
$countStmt->execute($params);
$filteredItems = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($filteredItems / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$itemsStmt = $pdo->prepare(
    'SELECT i.id, i.item_name, i.category, i.quantity, i.unit, i.reorder_level, i.expiry_date, i.supplier, ' .
    $statusExpression . ' AS stock_status FROM inventory i' . $whereSql .
    ' ORDER BY CASE WHEN i.quantity = 0 THEN 0 WHEN i.quantity <= i.reorder_level THEN 1 ELSE 2 END, i.item_name LIMIT ' .
    $perPage . ' OFFSET ' . $offset
);
$itemsStmt->execute($params);
$items = $itemsStmt->fetchAll();
$alertsStmt = $pdo->query(
    "SELECT id, item_name, category, quantity, unit, reorder_level FROM inventory
     WHERE quantity = 0 OR (quantity > 0 AND quantity <= reorder_level)
     ORDER BY CASE WHEN quantity = 0 THEN 0 ELSE 1 END, quantity, item_name LIMIT 5"
);
$alerts = $alertsStmt->fetchAll();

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
$firstResult = $filteredItems === 0 ? 0 : $offset + 1;
$lastResult = min($offset + $perPage, $filteredItems);
$formValues += [
    'item_id' => '',
    'item_name' => '',
    'category' => '',
    'quantity' => '0',
    'unit' => '',
    'reorder_level' => '0',
    'expiry_date' => '',
    'supplier' => ''
];
$restockValues += ['item_id' => '', 'restock_quantity' => '', 'item_name' => ''];
$autoOpenAdd = !$formOpen && !$restockOpen && (($_GET['add'] ?? '') === '1');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#101a3c">
  <title>Inventory | HMS Hospital</title>
  <style>
    :root{font-family:Inter,"Segoe UI",Arial,sans-serif;color:#17243a;background:#f3f5fa;font-synthesis:none;text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;--navy:#101a3c;--blue:#2768cc;--line:#e6eaf1;--shadow:0 4px 13px rgba(24,38,66,.08)}
    *{box-sizing:border-box}body{min-width:320px;min-height:100vh;margin:0}button,input,select{font:inherit}a{color:inherit}.app-shell{min-height:100vh;display:grid;grid-template-columns:180px minmax(0,1fr)}
.sidebar{position:sticky;top:0;height:100vh;display:flex;flex-direction:column;padding:17px 10px;color:#fff;background:linear-gradient(180deg,#121c40,#0c1737 72%,#101a3c)}.brand{display:flex;align-items:center;gap:7px;padding:0 4px;color:#fff;text-decoration:none}.brand-mark{width:37px;height:40px;display:grid;place-items:center}.brand-mark svg{width:36px;height:36px}.brand-name{display:block;font-size:23px;font-weight:730;line-height:1}.brand-caption{display:block;margin-top:3px;font-size:8px;white-space:nowrap}.profile{display:flex;align-items:center;gap:9px;margin:20px 2px;padding:0 4px}.avatar{width:40px;height:40px;display:grid;place-items:center;border-radius:50%;color:#fff;background:#e58a42;font-size:12px;font-weight:700}.profile h2{margin:0 0 3px;font-size:12px}.profile p{margin:0;color:#aab8d5;font-size:10px}.nav-list{display:grid;gap:3px;margin:0;padding:0;list-style:none}.nav-link{min-height:35px;display:flex;align-items:center;gap:9px;padding:0 9px;border-radius:7px;color:#e0e6f4;font-size:10px;text-decoration:none}.nav-link:hover{color:#fff;background:rgba(255,255,255,.09)}.nav-link.active{color:#fff;background:#f07830;box-shadow:0 5px 14px rgba(240,120,48,.22)}.nav-link svg{width:17px;height:17px;flex:0 0 auto}.sidebar-bottom{margin-top:auto;padding-top:10px}.sidebar-divider{height:1px;margin:0 6px 8px;background:rgba(255,255,255,.17)}
    .main{min-width:0;padding:19px 24px 12px}.topbar{min-height:47px;display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:15px}.page-title h1{margin:0;color:#121d43;font-size:27px;font-weight:760;letter-spacing:-.6px}.page-title p{margin:3px 0 0;color:#59657b;font-size:12px}.top-actions{display:flex;align-items:center;gap:12px}.top-search{position:relative}.top-search svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#34435d;transform:translateY(-50%);pointer-events:none}.top-search input{width:195px;height:35px;padding:0 10px 0 34px;border:1px solid #dfe4eb;border-radius:8px;outline:none;background:#fff;font-size:10px}.top-search input:focus,.filters input:focus,.filters select:focus{border-color:#507dc7;box-shadow:0 0 0 3px rgba(39,104,204,.12)}.top-date{color:#48546a;font-size:10px;white-space:nowrap}
    .summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:15px}.summary-card{min-height:112px;padding:13px 13px;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.summary-card.total{color:#168b9b}.summary-card.stock{color:#299566}.summary-card.low{color:#db942b}.summary-card.out{color:#cc4d52}.summary-icon{width:29px;height:29px;display:grid;place-items:center;border-radius:6px;background:#e1f3f4}.stock .summary-icon{background:#e2f4e9}.low .summary-icon{background:#fff1dc}.out .summary-icon{background:#fde9eb}.summary-icon svg{width:19px;height:19px}.summary-label{margin-top:7px;color:#38445a;font-size:10px}.summary-number{margin-top:3px;color:#111c40;font-size:28px;font-weight:760;line-height:1}.summary-note{display:block;margin-top:5px;color:#738097;font-size:8px}
    .toolbar{display:flex;align-items:center;gap:9px;margin-bottom:13px;padding:9px;border:1px solid #edf0f5;border-radius:9px;background:#fff;box-shadow:var(--shadow)}.filters{min-width:0;flex:1;display:flex;gap:8px}.search-field{position:relative;min-width:140px;flex:1}.search-field svg{position:absolute;top:50%;left:10px;width:17px;height:17px;color:#4f5c70;transform:translateY(-50%);pointer-events:none}.filters input,.filters select{height:36px;padding:0 9px;border:1px solid #d8dee8;border-radius:7px;outline:none;color:#343e53;background:#fff;font-size:10px}.filters input{width:100%;padding-left:33px}.filters select{min-width:145px}.primary-button{min-height:36px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:0 13px;border:0;border-radius:7px;color:#fff;background:#2e67c8;font-size:10px;font-weight:680;cursor:pointer}.primary-button:hover{background:#2158b5}.primary-button:disabled{background:#aab8ce;cursor:not-allowed}.primary-button svg{width:16px;height:16px}
    .content-grid{display:grid;grid-template-columns:minmax(0,1fr) 220px;align-items:start;gap:12px}.panel{min-width:0;overflow:hidden;border:1px solid #edf0f5;border-radius:10px;background:#fff;box-shadow:var(--shadow)}.table-wrap{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}thead{background:#f8f9fb}th{padding:9px 7px;color:#4e596d;font-size:9px;font-weight:650;white-space:nowrap}td{padding:9px 7px;border-bottom:1px solid #edf0f4;color:#344258;font-size:9px;white-space:nowrap}tbody tr:last-child td{border-bottom:0}.item-id{color:#34445c;font-weight:700}.item-name{color:#27334b;font-weight:650}.category{display:inline-flex;align-items:center;padding:4px 7px;border-radius:5px;color:#3768a7;background:#e6effc;font-size:8px;font-weight:650}.category.supplies{color:#45516a;background:#e9edf3}.category.equipment{color:#7050a6;background:#eee8fa}.quantity{font-weight:700}.stock-status{display:inline-flex;align-items:center;padding:4px 7px;border-radius:6px;font-size:8px;font-weight:700}.stock-status.in-stock{color:#18784d;background:#e1f3e7}.stock-status.low-stock{color:#9e6817;background:#fff0d4}.stock-status.out-of-stock{color:#ad3740;background:#fde8ea}.expiry.expired{color:#b43e47;font-weight:700}.actions{display:flex;align-items:center;gap:4px}.table-button{min-height:25px;padding:0 7px;border:1px solid #9aacc8;border-radius:5px;color:#254a7b;background:#fff;font-size:8px;font-weight:650;cursor:pointer}.table-button:hover{border-color:#2e67c8;color:#2e67c8}.empty-state{padding:34px 12px;color:#78859a;font-size:10px;text-align:center}.table-footer{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:10px 12px;color:#657187;font-size:9px}.pagination{display:flex;gap:4px}.page-link{min-width:26px;height:26px;display:grid;place-items:center;padding:0 6px;border:1px solid #dce2eb;border-radius:6px;color:#344258;background:#fff;font-size:9px;text-decoration:none}.page-link:hover,.page-link.current{border-color:#2e67c8;color:#fff;background:#2e67c8}.page-link.disabled{color:#aab3c0;background:#f6f7f9;pointer-events:none}
    .alerts-panel{padding:12px}.alerts-head{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:10px}.alerts-head h2{margin:0;color:#17243a;font-size:13px}.alert-count{color:#c77d1d;font-size:15px}.alert-list{display:grid;gap:10px;margin:0;padding:0;list-style:none}.alert-item{display:grid;grid-template-columns:19px minmax(0,1fr);gap:7px;padding-bottom:9px;border-bottom:1px solid #edf0f4}.alert-item:last-child{padding-bottom:0;border-bottom:0}.alert-icon{width:18px;height:18px;display:grid;place-items:center;border-radius:4px;color:#b27615;background:#fff0ca;font-size:11px;font-weight:700}.alert-icon.out{color:#ad3740;background:#fde8ea}.alert-copy{min-width:0}.alert-copy strong{display:block;overflow:hidden;color:#29364d;font-size:9px;text-overflow:ellipsis;white-space:nowrap}.alert-copy span{display:block;margin-top:3px;color:#778398;font-size:8px;line-height:1.4}.alert-footer{display:block;margin-top:11px;padding:8px 7px;border:1px solid #9aacc8;border-radius:6px;color:#31517d;font-size:9px;font-weight:650;text-align:center;text-decoration:none}.alert-footer:hover{border-color:#2e67c8;color:#2e67c8}.alerts-empty{color:#778398;font-size:9px;line-height:1.5}.flash{margin:0 0 10px;padding:9px 11px;border-radius:7px;color:#21734f;background:#e5f5ec;font-size:10px}.flash.error{color:#a1323e;background:#fff0f1}.footer{padding:12px 0 0;color:#8994a4;font-size:9px;text-align:center}
    .modal-backdrop{position:fixed;z-index:60;inset:0;display:grid;place-items:center;padding:16px;background:rgba(12,22,44,.48)}.modal-backdrop[hidden]{display:none}.modal{width:min(560px,100%);max-height:calc(100vh - 32px);overflow-y:auto;border-radius:11px;background:#fff;box-shadow:0 18px 50px rgba(20,40,70,.24)}.modal-header{display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:1px solid var(--line)}.modal-header h2{margin:0;color:#17243a;font-size:15px}.close-button{width:29px;height:29px;border:0;border-radius:6px;color:#657187;background:#f1f4f8;font-size:18px;cursor:pointer}.item-form{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:16px}.field{display:grid;gap:5px}.field.full{grid-column:1/-1}.field label{color:#4b5870;font-size:9px;font-weight:700}.field input,.field select{width:100%;min-height:35px;padding:7px 8px;border:1px solid #dfe6ef;border-radius:6px;color:#263248;background:#fff;font-size:10px}.date-input{position:relative}.date-input input{padding-left:28px}.date-input .date-icon{position:absolute;left:9px;top:50%;transform:translateY(-50%);width:14px;height:14px;color:#64748b;pointer-events:none}.form-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;padding-top:3px}.secondary-button{min-height:33px;padding:0 11px;border:1px solid #dfe6ef;border-radius:6px;color:#59677b;background:#fff;font-size:9px;font-weight:650;cursor:pointer}.restock-content{display:grid;gap:10px;padding:16px}.restock-item-name{margin:0;color:#42516a;font-size:10px}.mobile-toggle,.sidebar-backdrop{display:none}
    @media(max-width:1100px){.main{padding-right:14px;padding-left:14px}.content-grid{grid-template-columns:minmax(0,1fr) 200px}.summary-grid{gap:8px}.summary-card{padding:11px}.filters select{min-width:120px}.actions{gap:3px}.table-button{padding:0 5px}}
    @media(max-width:900px){.content-grid{grid-template-columns:minmax(0,1fr)}.alerts-panel{display:grid;grid-template-columns:1fr 2fr;gap:12px}.alerts-head{align-items:flex-start}.alert-list{grid-template-columns:repeat(2,minmax(0,1fr))}.alert-footer{grid-column:1/-1;margin-top:0}}
    @media(max-width:760px){.app-shell{display:block}.sidebar{position:fixed;z-index:40;left:0;top:0;width:255px;transform:translateX(-105%);transition:transform .2s ease}.sidebar.open{transform:translateX(0)}.sidebar-backdrop{position:fixed;z-index:30;inset:0;display:block;border:0;background:rgba(12,27,46,.42)}.sidebar-backdrop[hidden]{display:none}.main{padding:12px 10px}.topbar{justify-content:flex-start;gap:7px}.mobile-toggle{display:grid;flex:0 0 auto;width:30px;height:30px;place-items:center;border:0;border-radius:6px;color:#34445c;background:transparent}.mobile-toggle svg{width:19px;height:19px}.page-title{flex:1;min-width:0}.page-title h1{font-size:20px}.page-title p{font-size:9px}.top-actions{gap:5px}.top-search input{width:min(120px,30vw)}.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:11px}.summary-card{min-height:82px;padding:9px}.summary-number{font-size:24px}.summary-note{font-size:7px}.toolbar{align-items:stretch;flex-direction:column}.filters{flex-wrap:wrap}.search-field{flex-basis:100%}.filters select{flex:1;min-width:0}.primary-button{width:100%}.table-footer{align-items:flex-start;flex-direction:column}.pagination{align-self:flex-end}.alerts-panel{display:block}.alert-list{grid-template-columns:1fr}.alert-footer{margin-top:10px}}
    @media(max-width:430px){.summary-grid{grid-template-columns:1fr}.top-date{display:none}.filters select{flex-basis:100%}.item-form{grid-template-columns:1fr}.field.full,.form-actions{grid-column:auto}}
    @media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition-duration:.01ms!important}}
  </style>
  <style>
    html, body { width: 100%; }
    body { min-width: 0; min-height: 100vh; min-height: 100dvh; }
    .app-shell { width: 100%; min-height: 100vh; min-height: 100dvh; }
    .sidebar { height: 100vh; height: 100dvh; }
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
        <li><a class="nav-link" href="billing-payments.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="6" width="18" height="14" rx="2" stroke="currentColor" stroke-width="2"/><path d="M3 10h18m-9 4h4" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Billing &amp; Payments</span></a></li>
        <li><a class="nav-link active" href="inventory.php" aria-current="page"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span class="nav-label">Inventory</span></a></li>
        <li><a class="nav-link" href="laboratory.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 3h6m-5 0v7l-5 9a1.5 1.5 0 0 0 1.3 2h11.4a1.5 1.5 0 0 0 1.3-2l-5-9V3" stroke="currentColor" stroke-width="2"/></svg><span class="nav-label">Laboratory</span></a></li>
        <li><a class="nav-link" href="reports-analytics.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 20V11m8 9V4m8 16v-6" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg><span class="nav-label">Reports</span></a></li>
        <li><a class="nav-link" href="system-settings.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/><path d="m19 15 2 1-2 4-2-1-2 1v2h-5v-2l-2-1-2 1-2-4 2-1v-2l-2-1 2-4 2 1 2-1V6h5v2l2 1 2-1 2 4-2 1v2Z" stroke="currentColor" stroke-width="1.5"/></svg><span class="nav-label">System Settings</span></a></li>
      </ul></nav>
      <div class="sidebar-bottom"><div class="sidebar-divider"></div><a class="nav-link" href="logout.php"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m5-4 4-4-4-4m4 4H9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span class="nav-label">Logout</span></a></div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <main class="main">
      <header class="topbar"><button class="mobile-toggle" id="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button><div class="page-title"><h1>Inventory</h1><p>Welcome back, <?= h($adminName) ?></p></div><div class="top-actions"><label class="top-search"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input id="top-search" type="search" value="<?= h($search) ?>" placeholder="Search..." aria-label="Search inventory"></label><span class="top-date"><?= h(date('j M Y')) ?></span></div></header>
      <?php if ($message !== ''): ?><div class="flash <?= $messageType === 'error' ? 'error' : '' ?>" role="status"><?= h($message) ?></div><?php endif; ?>
      <section class="summary-grid" aria-label="Inventory totals">
        <article class="summary-card total"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z" stroke="currentColor" stroke-width="2"/><path d="m3 8 9 5 9-5m-9 5v8" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-label">Total Items</div><div class="summary-number"><?= number_format($totalItems) ?></div><span class="summary-note">Tracked inventory records</span></article>
        <article class="summary-card stock"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m5 12 4 4L19 6" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/><rect x="2" y="2" width="20" height="20" rx="4" stroke="currentColor" stroke-width="2"/></svg></span><div class="summary-label">In Stock</div><div class="summary-number"><?= number_format($inStockCount) ?></div><span class="summary-note">Above reorder threshold</span></article>
        <article class="summary-card low"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 10 18H2L12 3Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><path d="M12 9v5m0 3h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-label">Low Stock</div><div class="summary-number"><?= number_format($lowStockCount) ?></div><span class="summary-note">At or below reorder level</span></article>
        <article class="summary-card out"><span class="summary-icon"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="m9 9 6 6m0-6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span><div class="summary-label">Out of Stock</div><div class="summary-number"><?= number_format($outOfStockCount) ?></div><span class="summary-note">Zero quantity remaining</span></article>
      </section>
      <form class="toolbar" id="inventory-filters" method="get" action="inventory.php">
        <div class="filters"><label class="search-field"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/><path d="m16 16 5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><input type="search" name="search" value="<?= h($search) ?>" placeholder="Search medicine or equipment..." aria-label="Search inventory"></label>
          <select name="category" aria-label="Filter by category"><option value="">All categories</option><?php foreach ($categories as $category): ?><option value="<?= h($category) ?>" <?= $selectedCategory === $category ? 'selected' : '' ?>><?= h($category) ?></option><?php endforeach; ?></select>
          <select name="status" aria-label="Filter by stock status"><option value="">All stock statuses</option><option value="in-stock" <?= $selectedStatus === 'in-stock' ? 'selected' : '' ?>>In Stock</option><option value="low" <?= $selectedStatus === 'low' ? 'selected' : '' ?>>Low Stock</option><option value="out" <?= $selectedStatus === 'out' ? 'selected' : '' ?>>Out of Stock</option></select>
        </div><button class="primary-button" id="add-item-button" type="button"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14m-7-7h14" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/></svg>Add New Item</button>
      </form>
      <div class="content-grid">
        <section class="panel" aria-label="Inventory items">
          <div class="table-wrap"><table><thead><tr><th>Item ID</th><th>Item Name</th><th>Category</th><th>Quantity</th><th>Unit</th><th>Expiry Date</th><th>Supplier</th><th>Stock Status</th><th>Actions</th></tr></thead><tbody>
            <?php if (!$items): ?><tr><td class="empty-state" colspan="9"><?= $search !== '' || $selectedCategory !== '' || $selectedStatus !== '' ? 'No inventory items match these filters.' : 'No inventory items yet. Add an item to start tracking stock.' ?></td></tr>
            <?php else: foreach ($items as $item):
                $itemStatus = $item['stock_status'];
                $statusSlug = strtolower(str_replace(' ', '-', $itemStatus));
                $categorySlug = strtolower((string)$item['category']);
                $itemPayload = [
                    'id' => $item['id'],
                    'item_name' => $item['item_name'],
                    'category' => $item['category'],
                    'quantity' => $item['quantity'],
                    'unit' => $item['unit'],
                    'reorder_level' => $item['reorder_level'],
                    'expiry_date' => $item['expiry_date'],
                    'supplier' => $item['supplier']
                ];
                $expiryPassed = $item['expiry_date'] && $item['expiry_date'] < date('Y-m-d');
            ?>
              <tr><td class="item-id">ITM-<?= h(str_pad((string)$item['id'], 3, '0', STR_PAD_LEFT)) ?></td><td class="item-name"><?= h($item['item_name']) ?></td>
                <td><span class="category <?= strpos($categorySlug, 'suppl') !== false ? 'supplies' : (strpos($categorySlug, 'equip') !== false ? 'equipment' : '') ?>"><?= h($item['category'] ?: 'Uncategorized') ?></span></td>
                <td class="quantity"><?= number_format((int)$item['quantity']) ?></td><td><?= h($item['unit'] ?: '—') ?></td>
                <td class="expiry <?= $expiryPassed ? 'expired' : '' ?>"><?= $item['expiry_date'] ? h(date('d/m/Y', strtotime($item['expiry_date']))) . ($expiryPassed ? ' · Expired' : '') : '—' ?></td>
                <td><?= h($item['supplier'] ?: '—') ?></td><td><span class="stock-status <?= h($statusSlug) ?>"><?= h($itemStatus) ?></span></td>
                <td><div class="actions"><button class="table-button edit-item" type="button" data-item="<?= h(json_encode($itemPayload, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG)) ?>">Edit</button><button class="table-button restock-item" type="button" data-id="<?= (int)$item['id'] ?>" data-name="<?= h($item['item_name']) ?>">Restock</button></div></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody></table></div>
          <div class="table-footer"><span>Showing <?= number_format($firstResult) ?>–<?= number_format($lastResult) ?> of <?= number_format($filteredItems) ?> items</span>
            <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Inventory pages"><a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(inventoryPageUrl(max(1, $page - 1), $search, $selectedCategory, $selectedStatus)) ?>" aria-label="Previous page">‹</a><?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?><a class="page-link <?= $pageNumber === $page ? 'current' : '' ?>" href="<?= h(inventoryPageUrl($pageNumber, $search, $selectedCategory, $selectedStatus)) ?>" <?= $pageNumber === $page ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a><?php endfor; ?><a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(inventoryPageUrl(min($totalPages, $page + 1), $search, $selectedCategory, $selectedStatus)) ?>" aria-label="Next page">›</a></nav><?php endif; ?>
          </div>
        </section>
        <aside class="panel alerts-panel" aria-label="Low stock alerts"><div><header class="alerts-head"><h2>Low Stock Alerts</h2><span class="alert-count" aria-label="<?= count($alerts) ?> items need attention">⚠</span></header><p class="alerts-empty"><?= count($alerts) ?> item<?= count($alerts) === 1 ? '' : 's' ?> at or below reorder level</p></div>
          <div><?php if (!$alerts): ?><p class="alerts-empty">No low or out-of-stock items right now.</p><?php else: ?><ul class="alert-list"><?php foreach ($alerts as $alert): $isOut = (int)$alert['quantity'] === 0; ?><li class="alert-item"><span class="alert-icon <?= $isOut ? 'out' : '' ?>" aria-hidden="true">!</span><div class="alert-copy"><strong><?= h($alert['item_name']) ?></strong><span><?= $isOut ? 'Out of stock' : number_format((int)$alert['quantity']) . ' ' . h($alert['unit'] ?: 'units') . ' remaining · reorder at ' . number_format((int)$alert['reorder_level']) ?></span></div></li><?php endforeach; ?></ul><?php endif; ?><a class="alert-footer" href="inventory.php?status=low">View Low Stock</a></div>
        </aside>
      </div>
      <footer class="footer">HMS Hospital Management System · Inventory records</footer>
    </main>
  </div>
  <button class="sidebar-backdrop" id="sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
  <section class="modal-backdrop" id="item-modal" aria-label="Inventory item form" <?= $formOpen || $autoOpenAdd ? '' : 'hidden' ?>><div class="modal" role="dialog" aria-modal="true" aria-labelledby="item-modal-title">
    <header class="modal-header"><h2 id="item-modal-title"><?= $formValues['item_id'] !== '' ? 'Edit Inventory Item' : 'Add Inventory Item' ?></h2><button class="close-button" id="item-modal-close" type="button" aria-label="Close form">×</button></header>
    <form class="item-form" method="post" action="inventory.php<?= h('?' . http_build_query(['search' => $search, 'category' => $selectedCategory, 'status' => $selectedStatus])) ?>">
      <input type="hidden" name="action" value="save_item"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['inventory_csrf']) ?>"><input type="hidden" name="item_id" id="form-item-id" value="<?= h($formValues['item_id']) ?>">
      <div class="field full"><label for="item-name">Item name *</label><input id="item-name" name="item_name" maxlength="150" required value="<?= h($formValues['item_name']) ?>"></div>
      <div class="field"><label for="item-category">Category</label><input id="item-category" name="category" maxlength="100" list="inventory-categories" value="<?= h($formValues['category']) ?>"><datalist id="inventory-categories"><?php foreach ($categories as $category): ?><option value="<?= h($category) ?>"><?php endforeach; ?></datalist></div>
      <div class="field"><label for="item-supplier">Supplier</label><input id="item-supplier" name="supplier" maxlength="150" value="<?= h($formValues['supplier']) ?>"></div>
      <div class="field"><label for="item-quantity">Quantity *</label><input id="item-quantity" name="quantity" type="number" min="0" max="4294967295" step="1" required value="<?= h($formValues['quantity']) ?>"></div>
      <div class="field"><label for="item-unit">Unit</label><input id="item-unit" name="unit" maxlength="30" placeholder="e.g. boxes, pcs" value="<?= h($formValues['unit']) ?>"></div>
      <div class="field"><label for="item-reorder-level">Reorder level *</label><input id="item-reorder-level" name="reorder_level" type="number" min="0" max="4294967295" step="1" required value="<?= h($formValues['reorder_level']) ?>"></div>
        <div class="field"><label for="item-expiry">Expiry date</label><div class="date-input"><svg class="date-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><input id="item-expiry" name="expiry_date" type="date" value="<?= h($formValues['expiry_date']) ?>"></div></div>
      <div class="form-actions"><button class="secondary-button" id="item-modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit">Save Item</button></div>
    </form>
  </div></section>
  <section class="modal-backdrop" id="restock-modal" aria-label="Restock item form" <?= $restockOpen ? '' : 'hidden' ?>><div class="modal" role="dialog" aria-modal="true" aria-labelledby="restock-title">
    <header class="modal-header"><h2 id="restock-title">Restock Item</h2><button class="close-button" id="restock-modal-close" type="button" aria-label="Close form">×</button></header>
    <form class="restock-content" method="post" action="inventory.php<?= h('?' . http_build_query(['search' => $search, 'category' => $selectedCategory, 'status' => $selectedStatus])) ?>">
      <input type="hidden" name="action" value="restock_item"><input type="hidden" name="csrf_token" value="<?= h($_SESSION['inventory_csrf']) ?>"><input type="hidden" name="item_id" id="restock-item-id" value="<?= h($restockValues['item_id']) ?>">
      <p class="restock-item-name" id="restock-item-name"><?= h($restockValues['item_name']) ?></p><div class="field"><label for="restock-quantity">Quantity to add *</label><input id="restock-quantity" name="restock_quantity" type="number" min="1" step="1" required value="<?= h($restockValues['restock_quantity']) ?>"></div>
      <div class="form-actions"><button class="secondary-button" id="restock-modal-cancel" type="button">Cancel</button><button class="primary-button" type="submit">Add Stock</button></div>
    </form>
  </div></section>
  <script>
    (() => {
      const sidebar = document.querySelector("#sidebar");
      const menuToggle = document.querySelector("#menu-toggle");
      const sidebarBackdrop = document.querySelector("#sidebar-backdrop");
      const itemModal = document.querySelector("#item-modal");
      const restockModal = document.querySelector("#restock-modal");
      const itemForm = itemModal.querySelector("form");
      const topSearch = document.querySelector("#top-search");
      const filterSearch = document.querySelector("#inventory-filters input[name='search']");
      const openItemForm = () => {
        itemModal.hidden = false;
        document.querySelector("#item-name").focus();
      };
      document.querySelector("#add-item-button").addEventListener("click", () => {
        itemForm.reset();
        document.querySelector("#form-item-id").value = "";
        document.querySelector("#item-quantity").value = "0";
        document.querySelector("#item-reorder-level").value = "0";
        document.querySelector("#item-modal-title").textContent = "Add Inventory Item";
        openItemForm();
      });
      document.querySelector("#item-modal-close").addEventListener("click", () => { itemModal.hidden = true; });
      document.querySelector("#item-modal-cancel").addEventListener("click", () => { itemModal.hidden = true; });
      document.querySelector("#restock-modal-close").addEventListener("click", () => { restockModal.hidden = true; });
      document.querySelector("#restock-modal-cancel").addEventListener("click", () => { restockModal.hidden = true; });
      document.querySelectorAll(".edit-item").forEach((button) => {
        button.addEventListener("click", () => {
          const item = JSON.parse(button.dataset.item);
          Object.keys(item).forEach((key) => {
            const input = itemForm.elements.namedItem(key);
            if (input) input.value = item[key] ?? "";
          });
          document.querySelector("#form-item-id").value = item.id;
          document.querySelector("#item-modal-title").textContent = "Edit Inventory Item";
          openItemForm();
        });
      });
      document.querySelectorAll(".restock-item").forEach((button) => {
        button.addEventListener("click", () => {
          document.querySelector("#restock-item-id").value = button.dataset.id;
          document.querySelector("#restock-item-name").textContent = button.dataset.name;
          document.querySelector("#restock-quantity").value = "";
          restockModal.hidden = false;
          document.querySelector("#restock-quantity").focus();
        });
      });
      [itemModal, restockModal].forEach((modal) => {
        modal.addEventListener("click", (event) => {
          if (event.target === modal) modal.hidden = true;
        });
      });
      document.querySelectorAll("#inventory-filters select").forEach((select) => {
        select.addEventListener("change", () => document.querySelector("#inventory-filters").requestSubmit());
      });
      topSearch.addEventListener("input", () => { filterSearch.value = topSearch.value; });
      topSearch.addEventListener("keydown", (event) => {
        if (event.key === "Enter") {
          event.preventDefault();
          document.querySelector("#inventory-filters").requestSubmit();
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
          itemModal.hidden = true;
          restockModal.hidden = true;
          sidebar.classList.remove("open");
          sidebarBackdrop.hidden = true;
          menuToggle.setAttribute("aria-expanded", "false");
        }
      });
      <?php if ($formOpen || $autoOpenAdd): ?>itemModal.hidden = false;<?php endif; ?>
      <?php if ($restockOpen): ?>restockModal.hidden = false;<?php endif; ?>
    })();
  </script>
</body>
</html>
