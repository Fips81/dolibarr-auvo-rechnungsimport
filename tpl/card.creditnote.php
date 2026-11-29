<?php
/* Credit-note source selector; candidate queries are prepared by the review view model. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var Translate $langs */
/** @var ImportedInvoice $object */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
$candidates = $reviewView->creditSourceCandidates;
$wanted = $reviewView->creditSourceReferences;
print '<tr><td class="'.(getDolGlobalString('INVOICE_CREDIT_NOTE_STANDALONE') ? '' : 'fieldrequired').'">'.$langs->trans('AuvoRechnungsimportCreditSource').'</td><td>';
print '<select name="fac_avoir" class="minwidth300"><option value="0"></option>';
$preselected = 0;
foreach ($candidates as $candidate) {
	$isWanted = in_array($candidate['ref_supplier'], $wanted, true);
	if ($isWanted && !$preselected) $preselected = $candidate['id'];
	$label = $candidate['ref_supplier'].' ('.$candidate['ref'].') '.dol_print_date($candidate['date'], 'day').' '.price($candidate['total_ttc']);
	if ((int) $object->fk_soc <= 0) $label .= ' - '.$candidate['socname'];
	print '<option value="'.(int) $candidate['id'].'"'.($isWanted ? ' selected' : '').'>'.dol_escape_htmltag($label).'</option>';
}
print '</select>';
if (!$preselected && !empty($wanted)) print ' <span class="opacitymedium">'.img_warning().' '.$langs->trans('AuvoRechnungsimportCreditSourceNotFound', dol_escape_htmltag(implode(', ', $wanted))).'</span>';
print '</td></tr>';
