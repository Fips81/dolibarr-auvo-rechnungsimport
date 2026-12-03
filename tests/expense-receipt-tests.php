<?php
/**
 * Fields of an employee's expense receipt (#29): who may edit, how input is applied, what counts as changed.
 * Needs no Dolibarr. Run: php tests/expense-receipt-tests.php
 */

require_once __DIR__.'/../class/service/expensereceipt.service.php';

$failures = 0;
$checks = 0;
function check($condition, $label)
{
	global $failures, $checks;
	$checks++;
	if (!$condition) {
		$failures++;
		echo "FAIL: $label\n";
	}
}

$S = 'AuvoRechnungsimportExpenseReceiptService';

// canEdit(): own, open expense receipt only.
check($S::canEdit('expense', 7, 7, 1), 'the employee edits their open receipt');
check(!$S::canEdit('expense', 7, 8, 1), 'another user does not');
check(!$S::canEdit('invoice', 7, 7, 1), 'an invoice import is not a receipt');
check(!$S::canEdit('expense', 0, 0, 1), 'a receipt without employee is nobody\'s');
foreach (array(0, 2, 4, 5, 6, 7, 8) as $status) check(!$S::canEdit('expense', 7, 7, $status), "not editable in status $status");

// apply(): values, cleaning, recognized values kept once.
$recognized = array('supplier_name' => 'Hotel Adler', 'invoice_date' => '2026-11-26', 'amount_ttc' => 119.0, 'lines' => array(array('label' => 'Room')));
$input = array('issuer' => "  Hotel Adler GmbH\t", 'date' => '2026-11-25', 'amount' => '1.234,50', 'purpose' => 'Kundentermin Köln 🙂', 'hospitality' => '1', 'participants' => 'Frau A, Herr B', 'project_id' => '12');
$result = $S::apply($recognized, $input);
$data = $result['data'];
check($result['error'] === '', 'valid input is applied');
check($data['supplier_name'] === 'Hotel Adler GmbH', 'issuer trimmed, tab removed');
check($data['invoice_date'] === '2026-11-25', 'date stored as YYYY-MM-DD');
check($data['amount_ttc'] === 1234.5, 'German amount with thousands separator');
check($data['expense_purpose'] === 'Kundentermin Köln 🙂', 'purpose keeps umlauts and emoji on utf8mb4');
check($data['expense_hospitality'] === true && $data['expense_participants'] === 'Frau A, Herr B', 'hospitality with participants');
check($data['expense_project_id'] === 12, 'project id');
check($data['lines'] === $recognized['lines'], 'recognized lines stay untouched');
check($data['expense_recognized'] === array('supplier_name' => 'Hotel Adler', 'invoice_date' => '2026-11-26', 'amount_ttc' => 119.0), 'recognized values are kept');
$again = $S::apply($data, array('issuer' => 'X', 'date' => '', 'amount' => '', 'purpose' => '', 'project_id' => ''))['data'];
check($again['expense_recognized']['supplier_name'] === 'Hotel Adler', 'recognized values are kept only once, not overwritten by a later save');
check($again['invoice_date'] === null && $again['amount_ttc'] === null, 'empty date and amount are stored as empty');
check($again['expense_hospitality'] === false && $again['expense_participants'] === '', 'participants are dropped without hospitality');
check($S::apply($recognized, array('amount' => '12.5'))['data']['amount_ttc'] === 12.5, 'amount with decimal point');
check($S::apply($recognized, array('purpose' => 'Essen 🙂'), false)['data']['expense_purpose'] === 'Essen', 'emoji dropped without utf8mb4');
check(mb_strlen($S::apply($recognized, array('purpose' => str_repeat('a', 400)))['data']['expense_purpose']) === 255, 'purpose is cut to 255 characters');
check($S::apply($recognized, array('date' => '26.11.2026'))['error'] === 'ErrorBadDateFormat', 'a date not in YYYY-MM-DD is refused');
check($S::apply($recognized, array('amount' => '12 Euro'))['error'] === 'AuvoRechnungsimportReceiptBadAmount', 'an amount that is not a number is refused');
check(!isset($S::apply($recognized, array('amount' => 'x'))['data']['expense_recognized']), 'nothing is changed when refused');

// changedFields()
check($S::changedFields($recognized) === array(), 'nothing changed before the employee saved');
check($S::changedFields($data) === array('supplier_name', 'invoice_date', 'amount_ttc'), 'issuer, date and amount changed');
$same = $S::apply($recognized, array('issuer' => 'Hotel Adler', 'date' => '2026-11-26', 'amount' => '119,00'))['data'];
check($S::changedFields($same) === array(), 'the same values in another spelling are not a change');

if ($failures) {
	echo "expense-receipt-tests: $failures of $checks checks failed\n";
	exit(1);
}
echo "expense-receipt-tests: $checks checks passed\n";
