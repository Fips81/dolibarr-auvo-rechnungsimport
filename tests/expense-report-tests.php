<?php
/**
 * Taking an expense receipt into an expense report (#29): header rules of a new report, the report lines of a receipt
 * and their comment. Needs no Dolibarr. Run: php tests/expense-report-tests.php
 */

require_once __DIR__.'/../class/service/expensereport.service.php';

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

$S = 'AuvoRechnungsimportExpenseReportService';

// headerRefusal(): a business trip needs a business partner or project, a reimbursement nothing (the title is the module's).
check($S::headerRefusal('', 0, 0) === 'AuvoRechnungsimportReportKindMissing', 'the kind is required');
check($S::headerRefusal('holiday', 1, 0) === 'AuvoRechnungsimportReportKindMissing', 'an unknown kind is refused');
check($S::headerRefusal('reimbursement', 0, 0) === '', 'a reimbursement needs nothing');
check($S::headerRefusal('trip', 0, 0) === 'AuvoRechnungsimportReportPartnerMissing', 'a trip needs a partner or project');
check($S::headerRefusal('trip', 3, 0) === '', 'a trip with a business partner');
check($S::headerRefusal('trip', 0, 9) === '', 'a trip with a project');

// validateRefusal(): only a business trip has required fields when the report is validated.
check($S::validateRefusal(array()) === '', 'a report without kind (made in Dolibarr) is not held up');
check($S::validateRefusal(array('options_auvori_kind' => 'reimbursement')) === '', 'a reimbursement needs nothing');
check($S::validateRefusal(array('options_auvori_kind' => 'trip', 'options_auvori_title' => 'Messe')) === 'AuvoRechnungsimportReportPartnerMissing', 'a trip without partner or project is refused');
check($S::validateRefusal(array('options_auvori_kind' => 'trip', 'options_auvori_soc' => '4')) === 'AuvoRechnungsimportReportTitleMissing', 'a trip without title is refused');
check($S::validateRefusal(array('options_auvori_kind' => 'trip', 'options_auvori_title' => 'Messe', 'options_auvori_project' => '9')) === '', 'a complete trip is validated');

// title(), tripPeriod(): the module's title, the period of a new trip.
check($S::title('2026-12-01', '2026-12-31', 'Auslagenersatz') === '2026-12-01 - 2026-12-31 - Auslagenersatz', 'a reimbursement: period and kind');
check($S::title('2026-12-03', '2026-12-05', 'Dienstreise', array('Müller GmbH', '', 'Messe')) === '2026-12-03 - 2026-12-05 - Dienstreise - Müller GmbH - Messe', 'a trip with partner and project, empty parts left out');
check($S::tripPeriod('2026-12-01', '2026-12-05', '2026-12-03') === array('2026-12-01', '2026-12-05'), 'a trip from start to end');
check($S::tripPeriod('', '', '2026-12-03') === array('2026-12-03', '2026-12-03'), 'without dates the receipt date');
check($S::tripPeriod('2026-12-04', '2026-12-05', '2026-12-03') === null, 'the receipt must lie in the trip');
check($S::tripPeriod('2026-12-05', '2026-12-01', '2026-12-03') === null, 'the end not before the start');

// newPeriod(): a new reimbursement covers the receipt's month when Dolibarr prefills the current month.
check($S::newPeriod('reimbursement', '2026-02-14', true) === array('2026-02-01', '2026-02-28'), 'the receipt month (February)');
check($S::newPeriod('reimbursement', '2028-02-14', true) === array('2028-02-01', '2028-02-29'), 'a leap year');
check($S::newPeriod('reimbursement', '2026-02-14', false) === array('2026-02-14', '2026-02-14'), 'without the setting the receipt date');
check($S::newPeriod('trip', '2026-02-14', true) === array('2026-02-14', '2026-02-14'), 'a trip starts on the receipt date');

// reportLines(): one line per booked line with an amount, quantity 1 and the gross amount.
$lines = array(
	array('mode' => 'book', 'label' => 'Übernachtung', 'qty' => 2, 'price' => 100, 'vat_rate' => 7, 'price_base' => 'HT', 'fk_c_type_fees' => 4),
	array('mode' => 'cost', 'label' => 'Frühstück', 'qty' => 1, 'price' => 19.9, 'vat_rate' => '19', 'price_base' => 'TTC', 'fk_c_type_fees' => 5),
	array('mode' => 'skip', 'label' => 'Minibar', 'qty' => 1, 'price' => 8, 'vat_rate' => 19, 'left_out_reason' => 'privat'),
	array('mode' => 'book', 'label' => 'Info', 'qty' => 1, 'price' => 0, 'vat_rate' => 0),
	array('label' => 'Parken', 'qty' => 1.5, 'price' => 4, 'vat_rate' => '19,0', 'price_base' => 'TTC'),
	'not a line',
);
$report = $S::reportLines($lines);
check(count($report) === 3, 'left-out, zero and broken lines are not taken');
check($report[0]['gross'] === 214.0 && $report[0]['vat_rate'] === 7.0 && $report[0]['fee_type'] === 4, 'net price: gross of the whole line, VAT rate and expense type');
check($report[0]['comment'] === '2 × Übernachtung', 'another quantity stays readable in the label, no comment');
check($report[1]['gross'] === 19.9 && $report[1]['comment'] === 'Frühstück', 'gross price taken as it is, quantity 1 not shown');
check($report[2]['gross'] === 6.0 && $report[2]['vat_rate'] === 19.0 && $report[2]['fee_type'] === 0, 'decimal comma in the VAT rate, missing mode books, missing type is 0');
check($report[2]['comment'] === '1,5 × Parken', 'a decimal quantity');
check($S::reportLines(array(array('mode' => 'book', 'label' => 'Taxi', 'qty' => 1, 'price' => 20, 'vat_rate' => 7, 'price_base' => 'TTC')))[0]['comment'] === 'Taxi', 'no comment, label only');
check(abs(array_sum(array_column($report, 'gross')) - 239.9) < 0.001, 'the report lines add up to the booked total');

// reportLines() merged: one line per VAT rate (restaurant bill: food 7 %, drinks 19 %), left-out lines stay out.
$bill = array(
	array('mode' => 'book', 'label' => 'Schnitzel', 'qty' => 2, 'price' => 18.5, 'vat_rate' => 7, 'price_base' => 'TTC', 'fk_c_type_fees' => 6),
	array('mode' => 'book', 'label' => 'Salat', 'qty' => 1, 'price' => 9.9, 'vat_rate' => 7, 'price_base' => 'TTC', 'fk_c_type_fees' => 2),
	array('mode' => 'book', 'label' => 'Wein', 'qty' => 1, 'price' => 24, 'vat_rate' => 19, 'price_base' => 'TTC', 'fk_c_type_fees' => 6),
	array('mode' => 'skip', 'label' => 'Zigaretten', 'qty' => 1, 'price' => 8, 'vat_rate' => 19, 'left_out_reason' => 'privat'),
);
$merged = $S::reportLines($bill, array('label' => 'Bewirtung', 'fee_type' => 0));
check(count($merged) === 3, 'one line per VAT rate and expense type of the lines');
check($merged[0] === array('gross' => 37.0, 'fee_type' => 6, 'vat_rate' => 7.0, 'comment' => 'Bewirtung 7 %'), 'food: gross sum, label with rate');
check($merged[1]['gross'] === 9.9 && $merged[1]['fee_type'] === 2, 'another expense type stays apart');
check($merged[2]['gross'] === 24.0 && $merged[2]['comment'] === 'Bewirtung 19 %', 'drinks without the left-out line');
$chosen = $S::reportLines($bill, array('label' => 'Bewirtung', 'fee_type' => 9));
check(count($chosen) === 2 && $chosen[0]['gross'] === 46.9, 'a chosen expense type merges per VAT rate only');
check($S::reportLines($bill, array('label' => 'Bewirtung', 'fee_type' => 9))[1]['fee_type'] === 9, 'the chosen expense type');
check($S::reportLines($bill, array('label' => 'Bewirtung', 'fee_type' => 0, 'text' => 'Projekt X; Teilnehmer: Frau A'))[0]['comment'] === 'Bewirtung 7 % – Projekt X; Teilnehmer: Frau A', 'a merged line carries purpose and participants');
check($S::reportLines(array(array('mode' => 'book', 'label' => 'x', 'qty' => 1, 'price' => 10, 'vat_rate' => 5.5, 'price_base' => 'TTC')), array('label' => 'Beleg', 'fee_type' => 0))[0]['comment'] === 'Beleg 5,5 %', 'a decimal rate');

// hospitalityRefusal(), hospitalityLines(): a business meal needs purpose and participants; they go once into the public note.
check($S::hospitalityRefusal(array()) === '', 'no hospitality, nothing required');
check($S::hospitalityRefusal(array('expense_hospitality' => true, 'expense_purpose' => 'Essen')) === 'AuvoRechnungsimportReportHospitalityMissing', 'participants are required');
check($S::hospitalityRefusal(array('expense_hospitality' => true, 'expense_participants' => 'Frau A')) === 'AuvoRechnungsimportReportHospitalityMissing', 'the purpose is required');
check($S::hospitalityRefusal(array('expense_hospitality' => true, 'expense_purpose' => 'Essen', 'expense_participants' => 'Frau A')) === '', 'complete');
$noteLangs = new class {
	public function transnoentitiesnoconv($key, $p1 = '')
	{
		return sprintf(array('AuvoRechnungsimportNoteHospitality' => 'Bewirtung: Beleg vom %s', 'AuvoRechnungsimportReceiptPurpose' => 'Anlass', 'AuvoRechnungsimportReceiptParticipants' => 'Teilnehmer')[$key], $p1);
	}
};
check($S::hospitalityLines(array('expense_purpose' => 'x'), $noteLangs, '03.12.2026') === array(), 'no hospitality, no paragraph');
check($S::hospitalityLines(array('expense_hospitality' => true, 'expense_purpose' => 'Projekt <b>X</b>', 'expense_participants' => 'Frau A, Herr B'), $noteLangs, '03.12.2026, 149,99 EUR (R-1)')
	=== array('Bewirtung: Beleg vom 03.12.2026, 149,99 EUR (R-1)', 'Anlass: Projekt X', 'Teilnehmer: Frau A, Herr B'), 'which receipt, purpose and participants as plain text');

// lateTo(), lateRefusal(): a receipt of a settled period is submitted late, the period of the report stays.
$settled = array(12 => array('ref' => 'ER2611-0003', 'status' => 5, 'start' => '2026-11-01', 'end' => '2026-11-30'), 14 => array('ref' => 'ER2612-0001', 'status' => 2, 'start' => '2026-12-01', 'end' => '2026-12-31'));
check($S::lateTo($settled, '2026-11-14') === array('id' => 12, 'ref' => 'ER2611-0003', 'status' => 5, 'start' => '2026-11-01', 'end' => '2026-11-30'), 'a receipt of an approved month is late, with the settled report');
check($S::lateTo($settled, '2026-12-03') === null, 'a report waiting for approval does not make a receipt late');
check($S::pendingAt($settled, '2026-12-03')['ref'] === 'ER2612-0001', 'it has to be set back to draft');
check($S::pendingAt($settled, '2026-11-14') === null, 'an approved report is not pending');
check($S::lateTo($settled, '2026-12-01') === null && $S::lateTo(array(), '2026-11-14') === null, 'not late outside a settled period');
check($S::lateRefusal('2026-11-14', '2026-12-01', '2026-12-31', false) === '', 'a late line outside the period only warns in Dolibarr');
check($S::lateRefusal('2026-11-14', '2026-12-01', '2026-12-31', true) === 'AuvoRechnungsimportReportLateBlocked', 'refused when Dolibarr blocks lines outside the period');
check($S::lateRefusal('2026-12-02', '2026-12-01', '2026-12-31', true) === '', 'a date inside the period is never refused');

echo $failures ? "expense-report-tests: $failures of $checks checks FAILED\n" : "expense-report-tests: $checks checks passed\n";
exit($failures ? 1 : 0);
