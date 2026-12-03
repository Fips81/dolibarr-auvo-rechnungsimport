<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var ImportedInvoice $object */
/** @var array<string,mixed> $extracted */
/** @var array<int,string> $changedFields */
/** @var bool $canEdit */
/** @var Translate $langs */
/** @var bool $receiptReportShown */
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

$purpose = (string) ($extracted['expense_purpose'] ?? '');
if ($canEdit) {
	print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptPurpose').'</td><td>';
	print '<input type="text" name="purpose" class="minwidth300 quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReceiptService::PURPOSE_MAX_LENGTH.'" placeholder="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReceiptPurposeHint')).'" value="'.dol_escape_htmltag($purpose).'">';
	print '</td></tr>';
} elseif ($purpose !== '') {
	print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptPurpose').'</td><td>'.dol_escape_htmltag($purpose).'</td></tr>';
}

if (!$canEdit) {
	if ($hospitality) print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitality').'</td><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitalityHint').'<br>'.dol_escape_htmltag((string) ($extracted['expense_participants'] ?? '')).'</td></tr>';
} else {
	print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitality').'</td><td>';
	print '<label><input type="checkbox" name="hospitality" value="1" id="auvorechnungsimport-receipt-hospitality"'.($hospitality ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportReceiptHospitalityHint').'</label>';
	print '<div id="auvorechnungsimport-receipt-participants"'.($hospitality ? '' : ' hidden').'>';
	print '<textarea name="participants" rows="2" class="quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReceiptService::PARTICIPANTS_MAX_LENGTH.'" placeholder="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReceiptParticipants')).'">'.dol_escape_htmltag((string) ($extracted['expense_participants'] ?? '')).'</textarea>';
	print '</div></td></tr>';
}

if (!empty($receiptReportShown)) {
	$reportPart = 'bottom';
	require __DIR__.'/receipt.report.php';
}
print '</table></div>';
// Taken into an expense report: the status panel says so already.
if (!$canEdit && (int) $object->status !== ImportedInvoice::STATUS_IMPORTED) print '<div class="opacitymedium margintoponly">'.$langs->trans('AuvoRechnungsimportReceiptReadOnly').'</div>';
// Participants only for hospitality; the gross sum follows the lines table (shown only where there is one).
print '<script>document.addEventListener("DOMContentLoaded", function () {'
	.' var box = document.getElementById("auvorechnungsimport-receipt-hospitality"); var wrap = document.getElementById("auvorechnungsimport-receipt-participants");'
	.' if (box && wrap) box.addEventListener("change", function () { wrap.hidden = !box.checked; });'
	.' var source = document.getElementById("auvorechnungsimport-sum-gross"); var target = document.getElementById("auvorechnungsimport-receipt-sum"); var row = document.getElementById("auvorechnungsimport-receipt-sum-row");'
	.' if (!source || !target || !row) return; var copy = function () { target.textContent = source.textContent; }; copy(); row.hidden = false;'
	.' new MutationObserver(copy).observe(source, { childList: true, characterData: true, subtree: true });'
	.' });</script>';
