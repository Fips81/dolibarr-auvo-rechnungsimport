<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/** Reads destination column limits from the active Dolibarr database schema. */
class AuvoRechnungsimportFieldLimits
{
	/** @var array<string,int>|null */
	private static $cache = null;

	/** Destination table and column for each review-form field. */
	private const MAP = array(
		'invoice_ref' => array('facture_fourn', 'ref_supplier'),
		// addline() stores the line text in description (TEXT, no varchar limit); label is unused.
		'line_label' => array('facture_fourn_det', 'description'),
		'line_ref_supplier' => array('facture_fourn_det', 'ref'),
		'supplier_name' => array('societe', 'nom'),
		'supplier_vat' => array('societe', 'tva_intra'),
		'supplier_tax_id' => array('societe', 'siren'),
		'supplier_address' => array('societe', 'address'),
		'supplier_zip' => array('societe', 'zip'),
		'supplier_town' => array('societe', 'town'),
		'supplier_email' => array('societe', 'email'),
		'supplier_phone' => array('societe', 'phone'),
		// No limit for the IBAN: its column may hold an encrypted form, so a schema length says nothing about a valid IBAN.
		'bank_bic' => array('societe_rib', 'bic'),
		'bank_account_holder' => array('societe_rib', 'proprio'),
		// The bank name is written to CompanyBankAccount::label (societe_rib.label).
		'bank_name' => array('societe_rib', 'label'),
	);

	/**
	 * Return varchar/char limits keyed by review field. A schema-read failure leaves
	 * that field unchecked instead of blocking invoice review on metadata access.
	 *
	 * @param DoliDB $db
	 * @return array<string,int>
	 */
	public static function all($db)
	{
		if (self::$cache !== null) return self::$cache;
		self::$cache = array();
		$tables = array();
		foreach (self::MAP as $target) $tables[$target[0]] = true;
		$columns = array();
		foreach (array_keys($tables) as $table) {
			$resql = $db->DDLDescTable(MAIN_DB_PREFIX.$table);
			if (!$resql) continue;
			while ($row = $db->fetch_object($resql)) {
				if (preg_match('/^(?:var)?char\((\d+)\)/i', (string) ($row->Type ?? ''), $match)) {
					$columns[$table.'.'.strtolower((string) ($row->Field ?? ''))] = (int) $match[1];
				}
			}
		}
		foreach (self::MAP as $key => $target) {
			$column = $target[0].'.'.strtolower($target[1]);
			if (isset($columns[$column])) self::$cache[$key] = $columns[$column];
		}
		return self::$cache;
	}

	/**
	 * Render a safe maxlength attribute only where the live schema has a bounded text column.
	 *
	 * @param array<string,int> $limits Limits by review field, see all()
	 * @param string $field Review field key, e.g. supplier_name
	 * @return string HTML attribute with a leading space, or an empty string
	 */
	public static function maxlengthAttribute(array $limits, $field)
	{
		return isset($limits[$field]) && $limits[$field] > 0 ? ' maxlength="'.(int) $limits[$field].'"' : '';
	}

	/**
	 * Return all values that exceed their destination column limits.
	 *
	 * @param DoliDB $db
	 * @param AuvoRechnungsimportReviewRequest $request
	 * @param string $supplierMode
	 * @param string $bankMode
	 * @return array<int,array{field:string,length:int,max:int,line?:int}>
	 */
	public static function validate($db, $request, $supplierMode, $bankMode)
	{
		$limits = self::all($db);
		$errors = array();
		$add = static function ($field, $value, $line = null) use (&$errors, $limits) {
			if (!isset($limits[$field]) || !is_string($value) || $value === '') return;
			$length = mb_strlen($value, 'UTF-8');
			if ($length > $limits[$field]) {
				$error = array('field' => $field, 'length' => $length, 'max' => $limits[$field]);
				if ($line !== null) $error['line'] = $line + 1;
				$errors[] = $error;
			}
		};

		$add('invoice_ref', $request->invoiceRef);
		foreach ($request->lines as $index => $line) {
			if (!empty($line['deleted']) || ($line['mode'] ?? 'book') === 'skip') continue;
			$add('line_label', (string) ($line['label'] ?? ''), $index);
			$add('line_ref_supplier', (string) ($line['ref_supplier'] ?? ''), $index);
		}
		foreach (array('name' => 'supplier_name', 'vat' => 'supplier_vat', 'tax_id' => 'supplier_tax_id', 'address' => 'supplier_address', 'zip' => 'supplier_zip', 'town' => 'supplier_town', 'email' => 'supplier_email', 'phone' => 'supplier_phone') as $key => $field) {
			if ($supplierMode === 'new' || ($request->supplierActions[$key] ?? '') === 'take') $add($field, (string) ($request->supplierValues[$key] ?? ''));
		}
		foreach (array('iban' => 'bank_iban', 'bic' => 'bank_bic', 'account_holder' => 'bank_account_holder', 'bank_name' => 'bank_name') as $key => $field) {
			if ($bankMode === 'new' || ($bankMode === 'existing' && ($request->bankActions[$key] ?? '') === 'take')) $add($field, (string) ($request->bankValues[$key] ?? ''));
		}
		return $errors;
	}
}
