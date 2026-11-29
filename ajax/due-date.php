<?php
require_once __DIR__.'/bootstrap.php';

$invoiceDate = trim((string) GETPOST('invoice_date', 'alpha'));
$conditionId = GETPOSTINT('cond_reglement_id');
$dueDate = ($invoiceDate !== '' && $conditionId > 0)
	? auvorechnungsimport_calculate_due_date($db, dol_stringtotime($invoiceDate), $conditionId)
	: 0;
print json_encode(array('due_date' => $dueDate > 0 ? dol_print_date($dueDate, '%Y-%m-%d') : ''));
