<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Creates a supplier invoice and keeps its database transaction boundary.
 */
class AuvoRechnungsimportSupplierInvoiceService
{
	/** @var DoliDB */
	private $db;
	/** @var User */
	private $user;
	/** @var Translate */
	private $langs;

	/**
	 * @param DoliDB $db
	 * @param User $user
	 * @param Translate $langs
	 */
	public function __construct($db, $user, $langs)
	{
		$this->db = $db;
		$this->user = $user;
		$this->langs = $langs;
	}

	/**
	 * Create the invoice draft and import link atomically. Core validation is intentionally
	 * performed by the caller after this method commits, preserving a recoverable draft.
	 *
	 * @param AuvoRechnungsimportSupplierInvoiceCommand $command Prepared, server-validated invoice data
	 * @return array{success:bool,invoice:FactureFournisseur,errors:array<int,string>,warnings:array<int,string>,messages:array<int,string>}
	 */
	public function create(AuvoRechnungsimportSupplierInvoiceCommand $command)
	{
		$db = $this->db;
		$user = $this->user;
		$langs = $this->langs;
		$object = $command->import;
		$extracted = $command->extracted;
		$request = $command->request;
		$supplierId = (int) $command->supplierId;
		$supplierMode = $command->supplierMode;
		$supplierDetails = $command->supplierDetails;
		$allowSupplierChanges = $command->allowSupplierChanges;
		$bankMode = $command->bankMode;
		$bankId = (int) $command->bankId;
		$bankActions = $command->bankActions;
		$bankDetails = $command->bankDetails;
		$canUpdateBuyprice = $command->canUpdateBuyprice;
		$updateBuypriceMode = $command->updateBuypriceMode;
		$canCreateProduct = $command->canCreateProduct;
		$isCreditNote = $command->isCreditNote;
		$smallBusiness19 = $command->smallBusiness19;
		$totalMismatchDetected = $command->totalMismatchDetected;
		$action = $command->action;
		$lineInputErrorMessage = $command->lineInputErrorMessage;
		$invoiceLines = $command->lines;
		$previousImportState = array(
			'status' => $object->status,
			'fk_facture_fourn' => $object->fk_facture_fourn,
			'fk_soc' => $object->fk_soc,
			'supplier_match_confidence' => $object->supplier_match_confidence,
		);
		$result = 1;
		$warnings = array();
		$messages = array();
		$createdVariants = array();
		$createdProducts = array();

		$db->begin();
		$invoice = new FactureFournisseur($db);
		$supplierCreated = false;
		if ($supplierMode === 'new') {
			list($matchedSupplierId, $matchConfidence) = auvorechnungsimport_match_supplier($db, $supplierDetails['vat'] ?? '', $supplierDetails['name'] ?? '', $supplierDetails['tax_id'] ?? '');
			$supplierErrors = array();
			$supplierId = auvorechnungsimport_create_supplier($db, $user, $supplierDetails, $supplierErrors, array($matchedSupplierId, $matchConfidence));
			if ($supplierId > 0) {
				$supplierCreated = !$matchedSupplierId;
				$object->fk_soc = $supplierId;
				$object->supplier_match_confidence = $supplierCreated ? 'created' : $matchConfidence;
				$invoice->socid = $supplierId;
			} else {
				$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrSupplier');
				$invoice->errors = array_merge($invoice->errors, $supplierErrors);
				$result = -1;
			}
		} else {
			$invoice->socid = $supplierId;
		}
		if ($result > 0) {
			$duplicateInvoice = auvorechnungsimport_find_existing_invoice($db, $supplierId, $request->invoiceRef);
			if ($duplicateInvoice) {
				$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrDuplicateRef', dol_escape_htmltag($request->invoiceRef), auvorechnungsimport_supplier_invoice_link($duplicateInvoice));
				$result = -1;
			}
		}
		$invoice->ref_supplier = $request->invoiceRef;
		$invoice->date = $request->invoiceDate ? dol_stringtotime($request->invoiceDate) : dol_now();
		$invoice->type = $isCreditNote ? FactureFournisseur::TYPE_CREDIT_NOTE : FactureFournisseur::TYPE_STANDARD;
		// Never use the raw POST value: only the card-validated id, and only for credit notes.
		$invoice->fk_facture_source = ($isCreditNote && (int) $command->sourceInvoiceId > 0) ? (int) $command->sourceInvoiceId : '';
		$invoice->fk_project = 0;
		// The note is HTML only where Dolibarr edits and shows it with the WYSIWYG editor (core/tpl/notes.tpl.php).
		$invoice->note_private = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote(
			langs: $langs,
			importRef: (string) $object->ref,
			headerNote: auvorechnungsimport_header_note($extracted, auvorechnungsimport_header_labels($langs)),
			taxIdMissing: (bool) $command->taxIdMissing,
			identifierMismatches: $command->identifierMismatches,
			lines: $command->lines,
			smallBusiness19: (bool) $command->smallBusiness19,
			html: isModEnabled('fckeditor') && (bool) getDolGlobalString('FCKEDITOR_ENABLE_NOTE_PRIVATE'),
			formatAmount: function ($amount) use ($langs) {
				return price($amount, 0, $langs, 0, -1, 2);
			},
			reasonMode: (string) $command->leftOutReasonMode,
			// HTML note only: the import ref links to the module card (Dolibarr shows a plain note as text).
			links: array((string) $object->ref => dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.((int) $object->id))
		);
		$invoice->cond_reglement_id = $request->paymentConditionId;
		$invoice->mode_reglement_id = $request->paymentModeId;
		if ($request->dueDate) {
			$invoice->date_echeance = dol_stringtotime($request->dueDate);
		} elseif ($invoice->cond_reglement_id > 0) {
			$invoice->date_echeance = auvorechnungsimport_calculate_due_date($db, $invoice->date, $invoice->cond_reglement_id);
		}

		// Apply accepted partner edits and supplier promotion in the same invoice transaction.
		if ($result > 0) {
			$supplierResult = AuvoRechnungsimportSupplierReviewService::applyAcceptedChanges($db, $user, $langs, $supplierId, $supplierMode, $supplierDetails, $request->supplierActions, $allowSupplierChanges);
			if (!$supplierResult['success']) {
				$invoice->errors = array_merge($invoice->errors, $supplierResult['errors']);
				$result = -1;
			}
		}
		// Our customer number at the supplier into the module's extrafield (#24), when taken over on the review. A new
		// supplier gets it on creation.
		if ($result > 0 && $supplierMode === 'existing' && !empty($command->customerNoTake)
			&& auvorechnungsimport_set_supplier_customer_no($db, $supplierId, (string) ($supplierDetails['customer_no'] ?? '')) < 0) {
			$warnings[] = $langs->trans('AuvoRechnungsimportErrCustomerNo');
		}

		if ($result > 0 && $bankMode === 'existing' && $bankId > 0) {
			require_once DOL_DOCUMENT_ROOT.'/societe/class/companybankaccount.class.php';
			$bankAccount = new CompanyBankAccount($db);
			if ($bankAccount->fetch($bankId, '', $supplierId) <= 0) {
				$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrBank');
				$result = -1;
			} else {
				$bankChanged = false;
				foreach (array('iban' => 'iban', 'account_holder' => 'owner_name', 'bic' => 'bic', 'bank_name' => 'label') as $field => $property) {
					if (($bankActions[$field] ?? '') !== 'take') continue;
					$value = trim((string) ($bankDetails[$field] ?? ''));
					if ($field === 'iban') $value = strtoupper(preg_replace('/\s+/', '', $value));
					if ($field === 'bic') $value = strtoupper($value);
					if ((string) ($bankAccount->{$property} ?? '') !== $value) {
						$bankAccount->{$property} = $value;
						$bankChanged = true;
					}
				}
				if ($bankChanged && $bankAccount->update($user) <= 0) {
					$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrBank');
					if (!empty($bankAccount->errors)) $invoice->errors = array_merge($invoice->errors, $bankAccount->errors);
					$result = -1;
				}
			}
		}

		if ($result > 0) $result = $invoice->create($user);
		if ($result > 0) $invoice->fetch_thirdparty();
		if ($result > 0 && $command->syncSellerContact && $command->sellerContact) {
			$contactId = auvorechnungsimport_sync_supplier_contact($db, $user, $supplierId, $command->sellerContact, $invoice, $warnings);
			if ($contactId > 0) $messages[] = $langs->trans('AuvoRechnungsimportContactLinked', dol_escape_htmltag(trim(($command->sellerContact['name'] ?? '') !== '' ? $command->sellerContact['name'] : ($command->sellerContact['email'] ?? ''))));
		}
		$updateBuyprice = $command->updateBuyprice && $canUpdateBuyprice && $updateBuypriceMode !== 'deny' && !$isCreditNote;
		$productTypes = array();
		foreach ($invoiceLines as $i => $line) {
			$submittedLine = $request->lines[$i] ?? array();
			if (!empty($submittedLine['deleted'])) continue;
			if ($result <= 0) break;
			$mode = $submittedLine['mode'] ?? 'book';
			$fkProduct = $mode === 'book' ? (int) ($submittedLine['product_input_id'] ?? 0) : 0;
			$line['ref_supplier'] = $submittedLine['ref_supplier'] ?? '';
			$line['label'] = $submittedLine['label'] ?? '';
			$lineHasInput = trim((string) $line['label']) !== '' || trim((string) $line['ref_supplier']) !== ''
				|| ($submittedLine['qty_input'] ?? '') !== '' || ($submittedLine['price_input'] ?? '') !== ''
				|| ($submittedLine['vat_input'] ?? '') !== '' || $fkProduct > 0 || !empty($submittedLine['create_variant']) || !empty($submittedLine['create_product']);
			if (!$lineHasInput) continue;
			$submittedPriceBase = $submittedLine['price_base'] ?? '';
			if (in_array($submittedPriceBase, array('HT', 'TTC'), true)) $line['price_base'] = $submittedPriceBase;
			if (auvorechnungsimport_learn_line_mode($db, $user, $supplierId, $line, $mode) < 0) {
				$invoice->errors[] = $db->lasterror();
				$result = -1;
				break;
			}
			if ($mode === 'skip') continue;
			$line['qty'] = (float) ($submittedLine['qty'] ?? 0);
			$line['price'] = (float) ($submittedLine['price'] ?? 0);
			$line['vat_rate'] = $smallBusiness19 ? 0.0 : (float) ($submittedLine['vat_rate'] ?? 0);
			if ($smallBusiness19) $line['price_base'] = 'TTC';
			if ($mode === 'book' && $fkProduct <= 0 && !empty($submittedLine['create_variant']) && $canCreateProduct) {
				$planned = auvorechnungsimport_match_lines($db, $supplierId, array($line));
				$planned = $planned[0];
				if (!empty($planned['fk_product'])) $fkProduct = (int) $planned['fk_product'];
				elseif (!empty($planned['variant_plan'])) {
					$variantErrors = array();
					$fkProduct = auvorechnungsimport_create_variant($db, $user, (int) $planned['variant_parent'], $planned['variant_plan'], $variantErrors);
					if ($fkProduct <= 0) {
						$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrCreateVariant', $planned['variant_plan']['ref']);
						$invoice->errors = array_merge($invoice->errors, $variantErrors);
						$result = -1;
						break;
					}
					$createdVariants[] = $planned['variant_plan']['ref'];
				}
			}
			// New simple product from the line (ref, label, type from the review); the supplier price
			// and the line mapping below make the next invoice of this supplier find it.
			$newProductCreated = false;
			if ($mode === 'book' && $fkProduct <= 0 && !empty($submittedLine['create_product']) && $command->canCreateNewProduct) {
				$productErrors = array();
				$fkProduct = auvorechnungsimport_create_product($db, $user, (string) ($submittedLine['new_product_ref'] ?? ''), (string) ($submittedLine['new_product_label'] ?? $line['label']), (int) ($submittedLine['new_product_type'] ?? 0), $line, $productErrors, auvorechnungsimport_buy_account_value($command->newProductBuyAccountMode, (string) ($submittedLine['new_product_account'] ?? '')));
				if ($fkProduct <= 0) {
					$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrCreateProduct', (string) ($submittedLine['new_product_ref'] ?? ''));
					$invoice->errors = array_merge($invoice->errors, $productErrors);
					$result = -1;
					break;
				}
				$newProductCreated = true;
				$createdProducts[] = (string) $submittedLine['new_product_ref'];
			}
			// Variant planning can come back empty: never book a line without a product silently.
			if ($mode === 'book' && $fkProduct <= 0) {
				$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrProductRequired');
				$result = -1;
				break;
			}
			$type = 0;
			if ($fkProduct > 0) {
				if (!isset($productTypes[$fkProduct])) {
					$product = new Product($db);
					$productTypes[$fkProduct] = $product->fetch($fkProduct) > 0 ? (int) $product->type : 0;
				}
				$type = $productTypes[$fkProduct];
			}
			$qty = $line['qty'];
			$unitPrice = $line['price'];
			if ($unitPrice < 0) {
				$unitPrice = -$unitPrice;
				$qty = -$qty;
			}
			$unitId = getDolGlobalInt('PRODUCT_USE_UNITS') ? auvorechnungsimport_unit_id($db, (string) ($line['unit_code'] ?? '')) : null;
			try {
				$lineResult = $invoice->addline($line['label'], $unitPrice, $line['vat_rate'], 0, 0, $qty, $fkProduct, 0, '', '', 0, 0, (($line['price_base'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT'), $type, -1, 1, array(), $unitId, 0, 0, (string) ($line['ref_supplier'] ?? ''));
			} catch (Throwable $e) {
				dol_syslog(__METHOD__.': addline exception: '.$e->getMessage(), LOG_ERR);
				$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrCreate');
				$result = -1;
				break;
			}
			if ($lineResult <= 0) {
				$result = -1;
				break;
			}
			if ($mode === 'book' && auvorechnungsimport_learn_line($db, $user, $supplierId, $line, $fkProduct) < 0) {
				$invoice->errors[] = $db->lasterror();
				$result = -1;
				break;
			}
			if (($updateBuyprice || $newProductCreated) && $fkProduct > 0 && $line['price'] > 0 && auvorechnungsimport_update_buyprice($db, $user, $supplierId, $fkProduct, $line) < 0) {
				$invoice->errors[] = $langs->trans('AuvoRechnungsimportErrBuyprice', $line['label']);
				$result = -1;
				break;
			}
		}

		if ($result > 0 && $bankMode === 'new' && $allowSupplierChanges && !empty($bankDetails['iban'])
			&& auvorechnungsimport_create_supplier_bank($db, $user, $supplierId, $bankDetails['iban'], $bankDetails['bic'], $bankDetails['account_holder'], $bankDetails['bank_name'], $command->bankSetDefault) < 0) {
			$warnings[] = $langs->trans('AuvoRechnungsimportErrBank');
		}

		if ($result > 0) {
			if ($supplierCreated) $messages[] = $langs->trans('AuvoRechnungsimportSupplierCreated', $supplierDetails['name']);
			if ($totalMismatchDetected && $action === 'createinvoice') $warnings[] = $lineInputErrorMessage.' '.$langs->trans('AuvoRechnungsimportMismatchDraftAllowed');
			$tolerance = max(0.02, 0.0025 * count($invoiceLines));
			// Left-out and deleted lines are taken off the PDF total, like in the review's totals check.
			$expectedGross = abs((float) ($extracted['amount_ttc'] ?? 0)) - (float) $command->skippedGross;
			if (!$totalMismatchDetected && !empty($extracted['amount_ttc']) && $invoice->fetch($invoice->id) > 0
				&& abs(abs((float) $invoice->total_ttc) - $expectedGross) > $tolerance && (float) $invoice->total_ttc != 0) {
				$warnings[] = $langs->trans('AuvoRechnungsimportWarnTotalMismatch', price(abs($invoice->total_ttc)), price($expectedGross));
			}
			if (!empty($createdVariants)) $messages[] = $langs->trans('AuvoRechnungsimportVariantsCreated', implode(', ', $createdVariants));
			if (!empty($createdProducts)) $messages[] = $langs->trans('AuvoRechnungsimportProductsCreated', implode(', ', $createdProducts));
			if (auvorechnungsimport_attach_original($object, $invoice) < 0) $warnings[] = $langs->trans('AuvoRechnungsimportErrAttach');
			$object->fk_facture_fourn = $invoice->id;
			$object->status = ImportedInvoice::STATUS_IMPORTED;
			$importUpdateResult = 0;
			try {
				$importUpdateResult = $object->update($user);
			} catch (Throwable $e) {
				dol_syslog(__METHOD__.': failed to link created invoice to import: '.$e->getMessage(), LOG_ERR);
				$object->errors[] = $langs->trans('AuvoRechnungsimportErrCreate');
			}
			if ($importUpdateResult > 0) {
				$db->commit();
				return array('success' => true, 'invoice' => $invoice, 'errors' => array(), 'warnings' => $warnings, 'messages' => $messages);
			}
		}
		$db->rollback();
		// Rollback restores database state, but the shared PHP object must also match what is persisted.
		$object->status = $previousImportState['status'];
		$object->fk_facture_fourn = $previousImportState['fk_facture_fourn'];
		$object->fk_soc = $previousImportState['fk_soc'];
		$object->supplier_match_confidence = $previousImportState['supplier_match_confidence'];
		return array('success' => false, 'invoice' => $invoice, 'errors' => array_merge($invoice->errors, $object->errors), 'warnings' => $warnings, 'messages' => $messages);
	}
}
