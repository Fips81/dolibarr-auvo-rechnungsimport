<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/** Applies only the supplier master-data choices explicitly accepted in review. */
class AuvoRechnungsimportSupplierReviewService
{
	/**
	 * Map the review's stable field names to Dolibarr third-party properties.
	 *
	 * @return array<string,string> Review field => Societe property
	 */
	public static function supplierPropertyMap()
	{
		return array('name' => 'name', 'vat' => 'tva_intra', 'tax_id' => 'idprof1', 'address' => 'address', 'zip' => 'zip', 'town' => 'town', 'email' => 'email', 'phone' => 'phone', 'country' => 'country_code');
	}

	/**
	 * Load the compact partner field set returned to the review AJAX endpoint.
	 *
	 * @param DoliDB $db
	 * @param int $supplierId Third-party id
	 * @return array<string,string> Field set, empty if the partner does not exist
	 */
	public static function loadSupplierFields($db, $supplierId)
	{
		$supplier = new Societe($db);
		if ($supplierId <= 0 || $supplier->fetch($supplierId) <= 0) return array();
		$fields = self::fieldsFromSupplier($supplier);
		unset($fields['mode_reglement_supplier_id'], $fields['cond_reglement_supplier_id']);
		return $fields;
	}

	/**
	 * Map a loaded Dolibarr partner to the shared review data shape.
	 *
	 * @param Societe $supplier Loaded third party
	 * @return array<string,string> Review field => value
	 */
	public static function fieldsFromSupplier($supplier)
	{
		$fields = array();
		foreach (self::supplierPropertyMap() as $field => $property) $fields[$field] = (string) ($supplier->{$property} ?? '');
		// Our customer number at the supplier (module extrafield, #24); empty where the field does not exist.
		$fields['customer_no'] = (string) ($supplier->array_options['options_auvori_customer_no'] ?? '');
		$fields['mode_reglement_supplier_id'] = (string) ($supplier->mode_reglement_supplier_id ?? '');
		$fields['cond_reglement_supplier_id'] = (string) ($supplier->cond_reglement_supplier_id ?? '');
		return $fields;
	}

	/**
	 * Compare reviewed names case-insensitively while preserving UTF-8 characters.
	 *
	 * @param mixed $left
	 * @param mixed $right
	 * @return bool
	 */
	public static function sameSupplierName($left, $right)
	{
		$left = trim((string) $left);
		$right = trim((string) $right);
		return dol_strtolower($left, 'UTF-8') === dol_strtolower($right, 'UTF-8');
	}

	/**
	 * Keep the own-company safety override consistent between validation and review rendering.
	 *
	 * A seller counts as the own company when its name, VAT ID or tax number matches the own identity (including the
	 * configured aliases), or when the selected partner is the own company. The result says whether that blocks creation.
	 *
	 * @param DoliDB $db
	 * @param array<string,mixed> $details Reviewed seller values (name, vat, tax_id)
	 * @param int $supplierId Selected partner id (0 = none)
	 * @param string $mode existing or new
	 * @param string $savedOverride Own-company override name stored with the import
	 * @param string $submittedOverride Override name posted with the form
	 * @param bool $identifiersDecide Structured e-invoice: comparable identifiers (VAT ID, tax number) decide, not the name
	 * @return array<string,mixed> detected, selected, causes (name, vat, tax_id, selected), override_matches,
	 *                             override_pending, override_needs_save, override_name, posted_override_name,
	 *                             override_field_value, blocked
	 */
	public static function selfSupplierGuard($db, array $details, $supplierId, $mode, $savedOverride, $submittedOverride, $identifiersDecide = false)
	{
		$name = trim((string) ($details['name'] ?? ''));
		$savedOverride = trim((string) $savedOverride);
		$submittedOverride = trim((string) $submittedOverride);
		$detectedReasons = array();
		$detectedOwnCompany = auvorechnungsimport_is_own_company_supplier($db, array(
			'supplier_name' => $name,
			'supplier_vat' => (string) ($details['vat'] ?? ''),
			'supplier_tax_id' => (string) ($details['tax_id'] ?? ''),
		), 0, (bool) $identifiersDecide, $detectedReasons);
		$selectedOwnCompany = auvorechnungsimport_is_own_company_supplier($db, array(), (int) $supplierId, (bool) $identifiersDecide);
		$savedOverrideMatches = $savedOverride !== '' && self::sameSupplierName($savedOverride, $name);
		$submittedOverrideMatches = $submittedOverride !== '' && self::sameSupplierName($submittedOverride, $name);
		$overrideNeedsSave = $mode === 'new' && $submittedOverrideMatches && !$savedOverrideMatches;
		$overridePending = $mode === 'new' && $submittedOverrideMatches && !$savedOverrideMatches;
		return array(
			'detected' => $detectedOwnCompany,
			'selected' => $selectedOwnCompany,
			// Which comparison caused the detection, for messages and marking the fields.
			'causes' => array(
				'name' => !empty($detectedReasons['name']),
				'vat' => !empty($detectedReasons['vat']),
				'tax_id' => !empty($detectedReasons['tax_id']),
				'selected' => (bool) $selectedOwnCompany,
			),
			'override_matches' => $savedOverrideMatches,
			'override_pending' => $overridePending,
			'override_needs_save' => $overrideNeedsSave,
			'override_name' => $savedOverride,
			'posted_override_name' => $submittedOverride,
			'override_field_value' => $savedOverrideMatches ? $savedOverride : ($overridePending ? $submittedOverride : ''),
			'blocked' => $selectedOwnCompany || ($detectedOwnCompany && ($mode === 'new' || (int) $supplierId <= 0) && !$savedOverrideMatches) || $overrideNeedsSave,
		);
	}

	/**
	 * Apply accepted edits and ensure the selected business partner is a supplier.
	 * The caller owns the surrounding transaction.
	 *
	 * @param DoliDB $db
	 * @param User $user
	 * @param Translate $langs
	 * @param int $supplierId
	 * @param string $mode
	 * @param array<string,mixed> $details
	 * @param array<string,string> $actions
	 * @param bool $allowPromotion
	 * @return array{success:bool,errors:array<int,string>}
	 */
	public static function applyAcceptedChanges($db, $user, $langs, $supplierId, $mode, array $details, array $actions, $allowPromotion)
	{
		$supplier = new Societe($db);
		if ($supplier->fetch($supplierId) <= 0) {
			return array('success' => false, 'errors' => array($langs->trans('AuvoRechnungsimportErrNoSupplier')));
		}
		$changed = false;
		if ($mode === 'existing') {
			foreach (self::supplierPropertyMap() as $field => $property) {
				if (($actions[$field] ?? '') !== 'take') continue;
				$value = trim((string) ($details[$field] ?? ''));
				if ($field === 'vat') $value = auvorechnungsimport_normalize_vat($value);
				if ((string) ($supplier->{$property} ?? '') !== $value) {
					$supplier->{$property} = $value;
					$changed = true;
				}
				if ($field === 'country') {
					$countryId = $value !== '' ? (int) getCountry($value, '3') : 0;
					if ((int) ($supplier->country_id ?? 0) !== $countryId) {
						$supplier->country_id = $countryId;
						$changed = true;
					}
				}
			}
		}
		if (empty($supplier->fournisseur)) {
			if (!$allowPromotion) return array('success' => false, 'errors' => array($langs->trans('AuvoRechnungsimportErrSupplierPromotionPermission')));
			$supplier->fournisseur = 1;
			$supplier->code_fournisseur = '-1';
			$changed = true;
		}
		if ($changed && $supplier->update($supplier->id, $user, 1, 0, 1) < 0) {
			$errors = array($langs->trans('AuvoRechnungsimportErrSupplierPromotion', $supplier->name));
			if (!empty($supplier->errors)) $errors = array_merge($errors, $supplier->errors);
			elseif (!empty($supplier->error)) $errors[] = $supplier->error;
			return array('success' => false, 'errors' => $errors);
		}
		return array('success' => true, 'errors' => array());
	}
}
