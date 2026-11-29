<?php
/* Viewer layout consumes paths, URLs and e-invoice data prepared before rendering. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var Translate $langs */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
$viewer = $reviewView->viewer;
$fileUrl = (string) ($viewer['file_url'] ?? '');
$detachedViewerUrl = (string) ($viewer['detached_url'] ?? '');
$einvoice = $viewer['einvoice'] ?? null;
print '<link rel="stylesheet" href="'.dol_buildpath('/auvorechnungsimport/css/auvorechnungsimport_review.css', 1).'?v='.(int) $reviewView->cssVersion.'">';
print '<button type="button" id="auvorechnungsimport-menu-toggle" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportShowMenu')).'" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportShowMenu')).'"><span class="fas fa-angle-right valignmiddle btnTitle-icon" aria-hidden="true"></span></button>';
print '<button type="button" id="auvorechnungsimport-back-to-top" class="auvorechnungsimport-back-to-top" hidden aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportBackToTop')).'" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportBackToTop')).'"><span class="fas fa-arrow-up" aria-hidden="true"></span></button>';
print '<div id="auvorechnungsimport-review-shell"><div id="auvorechnungsimport-review-layout"><div class="auvorechnungsimport-review-width-control">';
print '<div id="auvorechnungsimport-viewer-restore" class="auvorechnungsimport-viewer-restore" style="display:none"><button type="button" id="auvorechnungsimport-viewer-restore-button" class="flat" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportRestorePreview')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportRestorePreview')).'"><span class="fas fa-eye" aria-hidden="true"></span></button></div>';
print '<button type="button" id="auvorechnungsimport-review-width-toggle" class="flat" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportToggleWideReview')).'" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportToggleWideReview')).'"><span class="fas fa-expand" aria-hidden="true"></span></button></div><aside id="auvorechnungsimport-review-preview">';
if (!empty($viewer['readable'])) {
	if (!empty($viewer['is_xml'])) {
		print '<div id="auvorechnungsimport-xml-viewer">';
		print auvorechnungsimport_render_viewer_panel($einvoice, $fileUrl, $detachedViewerUrl);
		print '</div>';
	} else {
		if ($einvoice !== null) {
			$embeddedXmlUrl = $fileUrl.'&embeddedxml=1';
			print auvorechnungsimport_render_viewer_panel($einvoice, $embeddedXmlUrl, $detachedViewerUrl, true, 'auvorechnungsimport-pdf-viewer');
		}
		print '<div class="auvorechnungsimport-viewer-actions"><a class="auvorechnungsimport-detach-viewer" href="'.$fileUrl.'" target="auvorechnungsimport-viewer" rel="noopener" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportOpenPdfSeparate')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportOpenPdfSeparate')).'" data-detach-target="auvorechnungsimport-pdf-viewer" data-detach-url="'.$fileUrl.'" data-open-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportOpenPdfSeparate')).'" data-show-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportShowPdfInline')).'"><span class="fas fa-external-link-alt" aria-hidden="true"></span> '.$langs->trans('AuvoRechnungsimportOpenPdfSeparate').'</a></div>';
		print '<div id="auvorechnungsimport-pdf-viewer" class="auvorechnungsimport-pdf-viewer"><div class="div-table-responsive-no-min marginbottomonly"><div class="center"><iframe class="auvorechnungsimport-review-pdf-frame" src="'.$fileUrl.'" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportOriginalFilename')).'"></iframe></div></div></div>';
	}
}
$ajaxUrls = $reviewView->ajaxUrls;
print '</aside><div id="auvorechnungsimport-review-splitter" role="separator" aria-orientation="vertical" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportResizePreview')).'" aria-valuemin="25" aria-valuemax="65" aria-valuenow="40" tabindex="0"></div><main id="auvorechnungsimport-review-form" data-due-date-url="'.dol_escape_htmltag($ajaxUrls['due_date'] ?? '').'" data-supplier-details-url="'.dol_escape_htmltag($ajaxUrls['supplier_details'] ?? '').'" data-identifier-url="'.dol_escape_htmltag($ajaxUrls['identifiers'] ?? '').'" data-invoice-ref-url="'.dol_escape_htmltag($ajaxUrls['invoice_ref'] ?? '').'" data-bank-lookup-url="'.dol_escape_htmltag(getDolGlobalInt('AUVORECHNUNGSIMPORT_BANK_LOOKUP') ? ($ajaxUrls['bank_lookup'] ?? '') : '').'" data-selected-supplier-is-supplier="'.($reviewView->supplierObject ? (empty($reviewView->supplierObject->fournisseur) ? '0' : '1') : '').'">';
