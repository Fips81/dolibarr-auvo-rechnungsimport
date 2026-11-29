<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var array<string,mixed> $extracted */
/** @var Translate $langs */
/** @var ImportedInvoice $object */
// Expects $object, $extracted and $langs from the card controller's include scope.
// Render the import identity and detected summary before the review workspace.
print '<div class="fichecenter">';
print '<div class="fichehalfleft">';
print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">'.$langs->trans('Ref').'</td><td>'.dol_escape_htmltag($object->ref).'</td></tr>';
print '<tr><td>'.$langs->trans('AuvoRechnungsimportOriginalFilename').'</td><td>'.dol_escape_htmltag($object->original_filename).'</td></tr>';
print '<tr><td>'.$langs->trans('AuvoRechnungsimportExtractionMethod').'</td><td>'.dol_escape_htmltag($object->extraction_method).'</td></tr>';
print '<tr><td>'.$langs->trans('Status').'</td><td>'.$object->getLibStatut(1).'</td></tr>';
print '</table>';
print '</div>';

print '<div class="fichehalfright">';
print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">'.$langs->trans('AuvoRechnungsimportDetectedVat').'</td><td>'.dol_escape_htmltag($extracted['supplier_vat_detected'] ?? $extracted['supplier_vat'] ?? '').'</td></tr>';
print '<tr><td>'.$langs->trans('AuvoRechnungsimportDetectedName').'</td><td>'.dol_escape_htmltag($extracted['supplier_name_detected'] ?? $extracted['supplier_name'] ?? '').'</td></tr>';
print '<tr><td>'.$langs->trans('AuvoRechnungsimportMatchConfidence').'</td><td>'.dol_escape_htmltag($object->supplier_match_confidence).'</td></tr>';
print '<tr><td>'.$langs->trans('AuvoRechnungsimportDetectedAmount').'</td><td>'.(isset($extracted['amount_ttc']) && is_numeric($extracted['amount_ttc']) ? price((float) $extracted['amount_ttc']).' '.dol_escape_htmltag($extracted['currency'] ?? '') : '').'</td></tr>';
print '</table>';
print '</div>';
print '<div class="clearboth"></div>';
print '</div>';
