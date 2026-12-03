<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var ImportedInvoice $object */
/** @var array<string,mixed> $extracted */
/** @var array<int,string> $changedFields */
/** @var bool $canEdit */
/** @var Translate $langs */
/** @var Form $form */
/** @var FormProjets|null $formProject */
// The employee's fields of an expense receipt (#29); rendering only, the page prepared everything.

$recognized = is_array($extracted['expense_recognized'] ?? null) ? $extracted['expense_recognized'] : array();
// A field the employee changed shows what the recognition had found.
$changedHint = function ($key, $display) use ($changedFields, $langs) {
	if (!in_array($key, $changedFields, true)) return '';
	$text = $display === '' ? $langs->trans('AuvoRechnungsimportReceiptRecognizedEmpty') : $langs->trans('AuvoRechnungsimportReceiptRecognized', $display);
	return '<div class="opacitymedium small">'.img_picto('', 'fa-pen', 'class="pictofixedwidth"').dol_escape_htmltag($text).'</div>';
};
$disabled = $canEdit ? '' : ' disabled';
$amount = isset($extracted['amount_ttc']) && is_numeric($extracted['amount_ttc']) ? price((float) $extracted['amount_ttc'], 0, '', 0, -1, 2) : '';
$recognizedAmount = isset($recognized['amount_ttc']) && is_numeric($recognized['amount_ttc']) ? price((float) $recognized['amount_ttc'], 0, '', 0, -1, 2) : '';
$recognizedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($recognized['invoice_date'] ?? '')) ? dol_print_date(dol_stringtotime($recognized['invoice_date']), 'day', 'gmt') : '';
$hospitality = !empty($extracted['expense_hospitality']);

print '<form method="POST" action="'.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_receipt.php', 1).'?id='.(int) $object->id.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<div class="div-table-responsive-no-min"><table class="border centpercent tableforfield">';
print '<tr class="liste_titre"><td colspan="2">'.img_picto('', 'fa-receipt', 'class="pictofixedwidth"').$langs->trans('AuvoRechnungsimportReceiptTitle', (int) $object->id).' &nbsp; '.$object->getLibStatut(5).'</td></tr>';

print '<tr><td class="titlefield">'.$langs->trans('AuvoRechnungsimportIssuer').'</td><td>';
print '<input type="text" name="issuer" class="minwidth300" maxlength="'.AuvoRechnungsimportExpenseReceiptService::ISSUER_MAX_LENGTH.'" value="'.dol_escape_htmltag((string) ($extracted['supplier_name'] ?? '')).'"'.$disabled.'>';
print $changedHint('supplier_name', (string) ($recognized['supplier_name'] ?? '')).'</td></tr>';

print '<tr><td>'.$langs->trans('Date').'</td><td>';
print '<input type="date" name="invoice_date" value="'.dol_escape_htmltag((string) ($extracted['invoice_date'] ?? '')).'"'.$disabled.'>';
print $changedHint('invoice_date', $recognizedDate).'</td></tr>';

print '<tr><td>'.$langs->trans('AmountTTC').'</td><td>';
print '<input type="text" name="amount" class="maxwidth100 right" inputmode="decimal" value="'.dol_escape_htmltag($amount).'"'.$disabled.'> '.dol_escape_htmltag((string) ($extracted['currency'] ?? ''));
print $changedHint('amount_ttc', $recognizedAmount).'</td></tr>';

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
	print $canEdit ? $formProject->select_projects(-1, (int) ($extracted['expense_project_id'] ?? 0), 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300') : dol_escape_htmltag((string) ($extracted['expense_project_id'] ?? ''));
	print '</td></tr>';
}
print '</table></div>';

if ($canEdit) {
	print '<div class="center margintoponly"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>';
} else {
	print '<div class="opacitymedium margintoponly">'.$langs->trans('AuvoRechnungsimportReceiptReadOnly').'</div>';
}
print '</form>';
// Participants only for hospitality.
print '<script>(function () { var box = document.getElementById("auvorechnungsimport-receipt-hospitality"); var wrap = document.getElementById("auvorechnungsimport-receipt-participants"); if (box && wrap) box.addEventListener("change", function () { wrap.hidden = !box.checked; }); })();</script>';
