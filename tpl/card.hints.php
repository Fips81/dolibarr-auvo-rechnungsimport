<?php
/* Plausibility and duplicate notices prepared by the review view model. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var Translate $langs */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
$hints = $reviewView->hints;
$duplicateCandidates = $reviewView->duplicateCandidates;
if (!empty($hints) || !empty($duplicateCandidates)) {
	print '<div class="warning"><b>'.$langs->trans('AuvoRechnungsimportCheckTitle').'</b><ul class="nomargintop nomarginbottom">';
	foreach ($hints as $hint) print '<li>'.dol_escape_htmltag($hint).'</li>';
	foreach ($duplicateCandidates as $duplicateCandidate) {
		$duplicateLink = '<a href="'.$_SERVER['PHP_SELF'].'?id='.(int) $duplicateCandidate['id'].'">'.dol_escape_htmltag($duplicateCandidate['ref']).' ('.dol_escape_htmltag($duplicateCandidate['filename']).')</a>';
		print '<li>'.$langs->trans('AuvoRechnungsimportCheckDuplicate', $duplicateLink).'</li>';
	}
	print '</ul></div>';
}
