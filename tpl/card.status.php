<?php
/* Renders terminal/import status panels and decides whether the editable review form follows. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var bool $allowCreateOrder */
/** @var array<string,mixed> $extracted */
/** @var Translate $langs */
/** @var ImportedInvoice $object */
/** @var AuvoRechnungsimportInvoiceStatusViewModel $statusView */
/** @var User $user */
/** @var DoliDB $db */
/** @var int $receiptReportId */
if ($object->status == ImportedInvoice::STATUS_IMPORTED && !empty($receiptReportId)) {
	// A receipt taken into an expense report (#29).
	require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
	$receiptReport = new ExpenseReport($db);
	print '<div class="info">'.$langs->trans('AuvoRechnungsimportReportTaken').' ';
	if ($receiptReport->fetch((int) $receiptReportId) > 0) print $receiptReport->getNomUrl(1).' '.$receiptReport->getLibStatut(5);
	print '</div>';
} elseif ($object->status == ImportedInvoice::STATUS_IMPORTED && $object->fk_facture_fourn > 0) {
	$invoice = $statusView->invoice;
	print '<div class="info">'.$langs->trans('AuvoRechnungsimportAlreadyImported').' ';
	if ($invoice) print $invoice->getNomUrl(1);
	print '</div>';
	if ($invoice && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
		print '<table class="border centpercent">';
		// Goods receipt needs a supplier order (see auvorechnungsimport_create_supplier_order)
		if (isModEnabled('supplier_order')) {
			print '<tr><td class="titlefield">'.$langs->trans('AuvoRechnungsimportOrderForReception').'</td><td>';
			$order = $statusView->order;
			if ($order) {
				print $order->getNomUrl(1).' '.$order->getLibStatut(5);
				$releasableStatuses = array(CommandeFournisseur::STATUS_DRAFT, CommandeFournisseur::STATUS_VALIDATED);
				if ($allowCreateOrder && in_array((int) $order->status, $releasableStatuses, true)) {
					print ' '.auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'releaseorder', $langs->trans('AuvoRechnungsimportReleaseOrderBtn'), 'button smallpaddingimp auvorechnungsimport-release-order');
				}
			} elseif ($allowCreateOrder) {
				print auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'createorder', $langs->trans('AuvoRechnungsimportCreateOrderBtn'), 'button smallpaddingimp');
			}
			print '</td></tr>';
		}
		print '<tr><td>'.$langs->trans('AuvoRechnungsimportOriginalAttached').'</td><td>';
		if ($statusView->originalAttached) {
			print img_picto('', 'tick').' '.$langs->trans('Yes');
		} else {
			print auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'attachpdf', $langs->trans('AuvoRechnungsimportAttachBtn'), 'button smallpaddingimp');
		}
		print '</td></tr>';
		print '</table>';
	}
} elseif (in_array((int) $object->status, array(ImportedInvoice::STATUS_QUEUED, ImportedInvoice::STATUS_PROCESSING), true)) {
	print '<div class="info"><span class="fas fa-spinner fa-spin paddingright"></span>'.$langs->trans('AuvoRechnungsimportBeingAnalysed').'</div>';
	print '<script>setTimeout(function () { location.reload(); }, 5000);</script>';
	} elseif ((int) $object->status === ImportedInvoice::STATUS_SPAM_REVIEW) {
	$spamDetection = is_array($extracted['spam_detection'] ?? null) ? $extracted['spam_detection'] : array();
	print '<div class="warning">'.$langs->trans('AuvoRechnungsimportSpamHeld', dol_escape_htmltag((string) ($spamDetection['header'] ?? '')),
		dol_escape_htmltag((string) ($spamDetection['value'] ?? ''))).'</div>';
	} elseif ((int) $object->status === ImportedInvoice::STATUS_SPAM_CONFIRMED) {
	print '<div class="info">'.$langs->trans('AuvoRechnungsimportSpamConfirmed').'</div>';
	} elseif ((int) $object->status === ImportedInvoice::STATUS_DUPLICATE) {
	$duplicateConfirmation = is_array($extracted['duplicate_confirmation'] ?? null) ? $extracted['duplicate_confirmation'] : array();
	print '<div class="warning">'.$langs->trans('AuvoRechnungsimportDuplicateConfirmed').'</div>';
	$duplicateTarget = $statusView->duplicate;
	$hashOriginal = '';
	// Recognized by identical file content: name the original (supplier invoice, earlier import or ECM file).
	if (in_array($duplicateConfirmation['reason'] ?? '', array('file_hash', 'ecm_file'), true)) {
		$hashOriginal = AuvoRechnungsimportFileDuplicateService::link($db, $user, $langs, array(
			'fk_facture_fourn' => (int) ($duplicateConfirmation['duplicate_of_supplier_invoice_id'] ?? 0),
			'id' => (int) ($duplicateConfirmation['duplicate_of_import_id'] ?? 0),
			'ref' => (string) ($duplicateConfirmation['duplicate_of_import_ref'] ?? ''),
			'ecm_id' => (int) ($duplicateConfirmation['duplicate_of_ecm_id'] ?? 0),
			'filename' => (string) ($duplicateConfirmation['duplicate_of_ecm_filename'] ?? ''),
			'filepath' => (string) ($duplicateConfirmation['duplicate_of_ecm_filepath'] ?? ''),
			'object_type' => (string) ($duplicateConfirmation['duplicate_of_ecm_object_type'] ?? ''),
			'object_id' => (int) ($duplicateConfirmation['duplicate_of_ecm_object_id'] ?? 0),
		));
	}
	// One sentence naming every place the file already is (the stored original first, then what else exists now), comma separated.
	if ($hashOriginal !== '') {
		$hashFinds = array($hashOriginal);
		if (!empty($object->file_hash)) {
			$storedKey = auvorechnungsimport_duplicate_key(array('id' => (int) ($duplicateConfirmation['duplicate_of_import_id'] ?? 0), 'ecm_id' => (int) ($duplicateConfirmation['duplicate_of_ecm_id'] ?? 0)));
			$ownHashes = auvorechnungsimport_file_hashes(DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->filepath);
			foreach (AuvoRechnungsimportFileDuplicateService::findAll($db, (string) $object->file_hash, $ownHashes['md5'] ?? '', (int) $object->id) as $alsoMatch) {
				if (auvorechnungsimport_duplicate_key($alsoMatch) === $storedKey) continue;
				$alsoLink = AuvoRechnungsimportFileDuplicateService::link($db, $user, $langs, $alsoMatch);
				if ($alsoLink !== '' && !in_array($alsoLink, $hashFinds, true)) $hashFinds[] = $alsoLink;
			}
		}
		print '<p>'.$langs->transnoentities('AuvoRechnungsimportHashDuplicateReason', implode(', ', $hashFinds)).'</p>';
	}
	elseif ($duplicateTarget) print '<p>'.$langs->trans('AuvoRechnungsimportDuplicateOf').' '.$duplicateTarget->getNomUrl(1).'</p>';
	} elseif ((int) $object->status === ImportedInvoice::STATUS_REJECTED) {
		$rejection = is_array($extracted['rejection'] ?? null) ? $extracted['rejection'] : array();
		print '<div class="info">'.$langs->trans('AuvoRechnungsimportRejected');
		if (!empty($rejection['date'])) print ' <span class="opacitymedium small">'.dol_print_date($rejection['date'], 'dayhour').'</span>';
		print '</div>';
}
