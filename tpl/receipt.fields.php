<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var ImportedInvoice $object */
/** @var array<string,mixed> $extracted */
/** @var array<int,string> $changedFields */
/** @var bool $canEdit */
/** @var Translate $langs */
/** @var FormProjets|null $formProject */
// The employee's fields of an expense receipt (#29), inside the review form of the page (its action
// savereceipt); rendering only, the page prepared everything. The amount comes from the lines.

$recognized = is_array($extracted['expense_recognized'] ?? null) ? $extracted['expense_recognized'] : array();
$disabled = $canEdit ? '' : ' disabled';
$recognizedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($recognized['invoice_date'] ?? '')) ? dol_print_date(dol_stringtotime($recognized['invoice_date']), 'day', 'gmt') : '';
$hospitality = !empty($extracted['expense_hospitality']);

print '<div class="div-table-responsive-no-min"><table class="border centpercent tableforfield">';
print '<tr class="liste_titre"><td colspan="2">'.img_picto('', 'fa-receipt', 'class="pictofixedwidth"').$langs->trans('AuvoRechnungsimportReceiptTitle', (int) $object->id).' &nbsp; '.$object->getLibStatut(5).'</td></tr>';

print '<tr><td class="titlefield">'.$langs->trans('Date').'</td><td>';
print '<input type="date" name="invoice_date" value="'.dol_escape_htmltag((string) ($extracted['invoice_date'] ?? '')).'"'.$disabled.'>';
// A date the employee changed shows what the recognition had found.
if (in_array('invoice_date', $changedFields, true)) {
	$text = $recognizedDate === '' ? $langs->trans('AuvoRechnungsimportReceiptRecognizedEmpty') : $langs->trans('AuvoRechnungsimportReceiptRecognized', $recognizedDate);
	print '<div class="opacitymedium small">'.img_picto('', 'fa-pen', 'class="pictofixedwidth"').dol_escape_htmltag($text).'</div>';
}
print '</td></tr>';

// The gross sum of the lines (without left-out ones), mirrored from the lines table, which the review script keeps up to date.
print '<tr id="auvorechnungsimport-receipt-sum-row" hidden><td>'.$langs->trans('AuvoRechnungsimportReviewGrossSum').'</td><td><strong id="auvorechnungsimport-receipt-sum"></strong> '.dol_escape_htmltag((string) ($extracted['currency'] ?? '')).'</td></tr>';

print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptPurpose').'</td><td>';
print '<input type="text" name="purpose" class="minwidth300 quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReceiptService::PURPOSE_MAX_LENGTH.'" placeholder="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReceiptPurposeHint')).'" value="'.dol_escape_htmltag((string) ($extracted['expense_purpose'] ?? '')).'"'.$disabled.'>';
print '</td></tr>';

print '<tr><td>'.$langs->trans('AuvoRechnungsimportReceiptHospitality').'</td><td>';
print '<label><input type="checkbox" name="hospitality" value="1" id="auvorechnungsimport-receipt-hospitality"'.($hospitality ? ' checked' : '').$disabled.'> '.$langs->trans('AuvoRechnungsimportReceiptHospitalityHint').'</label>';
print '<div id="auvorechnungsimport-receipt-participants"'.($hospitality ? '' : ' hidden').'>';
print '<textarea name="participants" rows="2" class="quatrevingtpercent" maxlength="'.AuvoRechnungsimportExpenseReceiptService::PARTICIPANTS_MAX_LENGTH.'" placeholder="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReceiptParticipants')).'"'.$disabled.'>'.dol_escape_htmltag((string) ($extracted['expense_participants'] ?? '')).'</textarea>';
print '</div></td></tr>';

if ($formProject) {
	print '<tr><td>'.$langs->trans('Project').'</td><td>';
	// Read only: the project's link, nothing for none.
	$receiptProjectView = '';
	if (!$canEdit && (int) ($extracted['expense_project_id'] ?? 0) > 0) {
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		$receiptProject = new Project($db);
		if ($receiptProject->fetch((int) $extracted['expense_project_id']) > 0) $receiptProjectView = $receiptProject->getNomUrl(1);
	}
	print $canEdit ? $formProject->select_projects(-1, (int) ($extracted['expense_project_id'] ?? 0), 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300') : $receiptProjectView;
	print '</td></tr>';
}
print '</table></div>';
if (!$canEdit) print '<div class="opacitymedium margintoponly">'.$langs->trans('AuvoRechnungsimportReceiptReadOnly').'</div>';
// Participants only for hospitality; the gross sum follows the lines table (shown only where there is one).
print '<script>document.addEventListener("DOMContentLoaded", function () {'
	.' var box = document.getElementById("auvorechnungsimport-receipt-hospitality"); var wrap = document.getElementById("auvorechnungsimport-receipt-participants");'
	.' if (box && wrap) box.addEventListener("change", function () { wrap.hidden = !box.checked; });'
	.' var source = document.getElementById("auvorechnungsimport-sum-gross"); var target = document.getElementById("auvorechnungsimport-receipt-sum"); var row = document.getElementById("auvorechnungsimport-receipt-sum-row");'
	.' if (!source || !target || !row) return; var copy = function () { target.textContent = source.textContent; }; copy(); row.hidden = false;'
	.' new MutationObserver(copy).observe(source, { childList: true, characterData: true, subtree: true });'
	.' });</script>';
