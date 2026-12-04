<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var ImportedInvoice $object */
/** @var array<string,mixed> $extracted */
/** @var array<int,string> $changedFields */
/** @var bool $canEdit */
/** @var Translate $langs */
/** @var bool $receiptReportShown */
/** @var array{types:array<int,string>,default:int} $receiptFeeTypes */
// The employee's fields of an expense receipt (#29), inside the review form of the page (its action
// savereceipt); rendering only, the page prepared everything. The amount comes from the lines.

$recognized = is_array($extracted['expense_recognized'] ?? null) ? $extracted['expense_recognized'] : array();
$hospitality = !empty($extracted['expense_hospitality']);

// With the expense report choice (tpl/receipt.report.php): its kind on top, the report at the bottom of this block.
if (!empty($receiptReportShown)) print load_fiche_titre($langs->trans('AuvoRechnungsimportReportSection'), '', 'trip');
print '<div class="div-table-responsive-no-min"><table class="border centpercent tableforfield" id="auvorechnungsimport-report">';
if (!empty($receiptReportShown)) {
	$reportPart = 'top';
	require __DIR__.'/receipt.report.php';
}

print '<tr><td class="titlefield">'.$langs->trans('Date').'</td><td>';
$receiptDate = (string) ($extracted['invoice_date'] ?? '');
// Read only: plain values, no empty inputs or hints to fill in.
print $canEdit ? '<input type="date" name="invoice_date" value="'.dol_escape_htmltag($receiptDate).'">'
	: (preg_match('/^\d{4}-\d{2}-\d{2}$/', $receiptDate) ? dol_print_date(dol_stringtotime($receiptDate), 'day', 'gmt') : '');
// A date the employee changed shows what the recognition had found.
if (in_array('invoice_date', $changedFields, true)) {
	$text = $recognizedDate === '' ? $langs->trans('AuvoRechnungsimportReceiptRecognizedEmpty') : $langs->trans('AuvoRechnungsimportReceiptRecognized', $recognizedDate);
	print '<div class="opacitymedium small">'.img_picto('', 'fa-pen', 'class="pictofixedwidth"').dol_escape_htmltag($text).'</div>';
}
print '</td></tr>';

// The gross sum of the lines (without left-out ones), mirrored from the lines table, which the review script keeps up to date.
print '<tr id="auvorechnungsimport-receipt-sum-row" hidden><td>'.$langs->trans('AuvoRechnungsimportReviewGrossSum').'</td><td><strong id="auvorechnungsimport-receipt-sum"></strong> '.dol_escape_htmltag((string) ($extracted['currency'] ?? '')).'</td></tr>';

// Hospitality (business meal): purpose and participants, both required for taking it into an expense report; they go
// once into the public note of the report, not on each line.
$purpose = (string) ($extracted['expense_purpose'] ?? '');
// An earlier version prefilled the purpose with the kind of report ("Auslagenersatz", "Dienstreise – …"): not a purpose.
foreach (array('AuvoRechnungsimportReportKindTrip', 'AuvoRechnungsimportReportKindReimbursement') as $kindKey) {
	$kindText = $langs->trans($kindKey);
	if ($purpose === $kindText || strpos($purpose, $kindText.' – ') === 0) $purpose = '';
}
$participants = (string) ($extracted['expense_participants'] ?? '');
if (!$canEdit) {
	if ($hospitality) {
		print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitality').'</td><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitalityHint').'</td></tr>';
		print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptPurpose').'</td><td>'.dol_escape_htmltag($purpose).'</td></tr>';
		print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptParticipants').'</td><td>'.dol_escape_htmltag($participants).'</td></tr>';
	}
} else {
	print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitality').'</td><td>';
	print '<label><input type="checkbox" name="hospitality" value="1" id="auvorechnungsimport-receipt-hospitality"'.($hospitality ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportReceiptHospitalityHint').'</label>';
	print '</td></tr>';
	print '<tr class="auvorechnungsimport-receipt-meal"'.($hospitality ? '' : ' hidden').'><td class="fieldrequired">'.$langs->trans('AuvoRechnungsimportReceiptPurpose').'</td><td>';
	print '<input type="text" name="purpose" class="minwidth300 quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReceiptService::PURPOSE_MAX_LENGTH.'" placeholder="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReceiptPurposeHint')).'" value="'.dol_escape_htmltag($purpose).'">';
	print '</td></tr>';
	print '<tr class="auvorechnungsimport-receipt-meal"'.($hospitality ? '' : ' hidden').'><td class="fieldrequired">'.$langs->trans('AuvoRechnungsimportReceiptParticipants').'</td><td>';
	print '<textarea name="participants" rows="2" class="quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReceiptService::PARTICIPANTS_MAX_LENGTH.'">'.dol_escape_htmltag($participants).'</textarea>';
	print '</td></tr>';
}

// Lines merged per VAT rate in the expense report (a restaurant bill of many lines), with one expense type; the receipt
// keeps its lines.
$mergeLines = !empty($extracted['expense_merge_lines']);
$mergeFee = (int) ($extracted['expense_merge_fee'] ?? 0);
$mergeTypes = isset($receiptFeeTypes['types']) && is_array($receiptFeeTypes['types']) ? $receiptFeeTypes['types'] : array();
if ($canEdit) {
	print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptMergeLines').'</td><td>';
	print '<label><input type="checkbox" name="merge_lines" value="1" id="auvorechnungsimport-receipt-merge"'.($mergeLines ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportReceiptMergeHint').'</label>';
	if ($mergeTypes) {
		print ' <span id="auvorechnungsimport-receipt-merge-fee"'.($mergeLines ? '' : ' hidden').'>'.$langs->trans('AuvoRechnungsimportReceiptFeeType').' <select name="merge_fee" class="flat">';
		print '<option value="0">'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReceiptMergeFeeLines')).'</option>';
		foreach ($mergeTypes as $feeTypeId => $feeTypeLabel) print '<option value="'.((int) $feeTypeId).'"'.((int) $feeTypeId === $mergeFee ? ' selected' : '').'>'.dol_escape_htmltag($feeTypeLabel).'</option>';
		print '</select></span>';
	}
	print '</td></tr>';
} elseif ($mergeLines) {
	print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptMergeLines').'</td><td>'.$langs->trans('AuvoRechnungsimportReceiptMergeHint').($mergeFee > 0 && isset($mergeTypes[$mergeFee]) ? ' ('.dol_escape_htmltag($mergeTypes[$mergeFee]).')' : '').'</td></tr>';
}

if (!empty($receiptReportShown)) {
	$reportPart = 'bottom';
	require __DIR__.'/receipt.report.php';
}
print '</table></div>';
// Taken into an expense report: the status panel says so already.
if (!$canEdit && (int) $object->status !== ImportedInvoice::STATUS_IMPORTED) print '<div class="opacitymedium margintoponly">'.$langs->trans('AuvoRechnungsimportReceiptReadOnly').'</div>';
// Purpose and participants only for hospitality; the gross sum follows the lines table (shown only where there is one).
print '<script>document.addEventListener("DOMContentLoaded", function () {'
	.' var box = document.getElementById("auvorechnungsimport-receipt-hospitality");'
	.' if (box) box.addEventListener("change", function () { document.querySelectorAll(".auvorechnungsimport-receipt-meal").forEach(function (row) { row.hidden = !box.checked; }); });'
	.' var merge = document.getElementById("auvorechnungsimport-receipt-merge"), mergeFee = document.getElementById("auvorechnungsimport-receipt-merge-fee");'
	.' var feeSelect = document.querySelector("select[name=merge_fee]");'
	.' var syncMerge = function () { if (!merge) return; if (mergeFee) mergeFee.hidden = !merge.checked;'
	.' var oneType = merge.checked && feeSelect && feeSelect.value !== "0";'
	.' document.querySelectorAll("select[name^=line_fee_type_]").forEach(function (sel) { sel.parentNode.hidden = oneType; }); };'
	.' if (merge) merge.addEventListener("change", syncMerge); if (feeSelect) feeSelect.addEventListener("change", syncMerge); syncMerge();'
	.' var source = document.getElementById("auvorechnungsimport-sum-gross"); var target = document.getElementById("auvorechnungsimport-receipt-sum"); var row = document.getElementById("auvorechnungsimport-receipt-sum-row");'
	.' if (!source || !target || !row) return; var copy = function () { target.textContent = source.textContent; }; copy(); row.hidden = false;'
	.' new MutationObserver(copy).observe(source, { childList: true, characterData: true, subtree: true });'
	.' });</script>';
