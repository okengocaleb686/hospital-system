<?php
require 'db.php';
$cols = [];
foreach ($pdo->query('SHOW COLUMNS FROM invoices') as $row) {
    $cols[] = $row['Field'] . ' (' . $row['Type'] . ')';
}
echo 'invoices columns: ' . PHP_EOL . implode(PHP_EOL, $cols) . PHP_EOL;
