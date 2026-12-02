<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Normalized snapshot of the editable invoice-review request.
 * HTTP filtering is kept in fromPost(); fromArray() handles normalized input for tests and other callers.
 */
class AuvoRechnungsimportReviewRequest
{
	/** Maximum number of line rows accepted from one review request. */
	public const MAX_LINE_COUNT = 500;

	/** @var array<int,array<string,mixed>> Rows retain their submitted indexes. */
	public $lines = array();
	/** @var string */ public $invoiceRef = '';
	/** @var string */ public $invoiceDate = '';
	/** @var string */ public $dueDate = '';
	/** @var bool */ public $dueDateSubmitted = false;
	/** @var int */ public $paymentConditionId = 0;
	/** @var int */ public $paymentModeId = 0;
	/** @var int */ public $sourceInvoiceId = 0;
	/** @var string */ public $supplierMode = 'existing';
	/** @var int */ public $supplierId = 0;
	/** @var array<string,string> */ public $supplierActions = array();
	/** @var array<string,string> Explicitly submitted supplier values */
	public $supplierValues = array();
	/** @var string */ public $supplierOverrideName = '';
	/** @var string */ public $bankMode = 'skip';
	/** @var bool */ public $bankModeSubmitted = false;
	/** @var bool Make a newly created bank account the supplier's default account */ public $bankSetDefault = true;
	/** @var bool */ public $bankSetDefaultSubmitted = false;
	/** @var int */ public $bankId = 0;
	/** @var bool */ public $bankIdSubmitted = false;
	/** @var array<string,string> */ public $bankValues = array();
	/** @var array<string,string> */ public $bankActions = array();
	/** @var array<string,string> Only actions present in this request (no persisted fallback) */
	public $postedSupplierActions = array();
	/** @var array<string,string> Only actions present in this request (no persisted fallback) */
	public $postedBankActions = array();
	/** @var array<string,bool> Which scalar fields were present in the request (invoice_ref, update_buyprice, create_order) */
	public $submitted = array();
	/** @var bool */ public $updateBuyprice = false;
	/** @var bool */ public $createOrder = false;

	/**
	 * Read only known POST fields through Dolibarr's input filters, then use the shared mapper.
	 * The submitted line count is clamped before indexed fields are read.
	 *
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @return self
	 */
	public static function fromPost($extracted)
	{
		$input = array(
			'invoice_ref' => self::postString('ref_supplier', 'alphanohtml'),
			'invoice_date' => self::postString('invoice_date', 'alpha'),
			'due_date' => self::postString('due_date', 'alpha'),
			'due_date_submitted' => array_key_exists('due_date', $_POST),
			'payment_condition_id' => self::postInt('cond_reglement_id'),
			'payment_mode_id' => self::postInt('mode_reglement_id'),
			'source_invoice_id' => self::postInt('fac_avoir'),
			'supplier_mode' => self::postString('supplier_mode', 'alpha'),
			'create_supplier_legacy' => self::postInt('create_supplier') === 1,
			'supplier_id' => self::postInt('fk_soc'),
			'supplier_override_name' => self::postString('supplier_self_guard_override_name', 'restricthtml'),
			'bank_mode' => self::postString('bank_mode', 'alpha'),
			'bank_mode_submitted' => array_key_exists('bank_mode', $_POST),
			'bank_set_default' => self::postInt('bank_set_default') === 1,
			'bank_set_default_submitted' => array_key_exists('bank_set_default', $_POST),
			'bank_id' => self::postInt('existing_bank_id'),
			'bank_id_submitted' => array_key_exists('existing_bank_id', $_POST),
			'update_buyprice' => self::postInt('update_buyprice') === 1,
			'create_order' => self::postInt('create_order') === 1,
			'submitted' => array(
				'invoice_ref' => array_key_exists('ref_supplier', $_POST),
				'update_buyprice' => array_key_exists('update_buyprice', $_POST),
				'create_order' => array_key_exists('create_order', $_POST),
			),
		);
		foreach (array('name', 'vat', 'tax_id', 'address', 'zip', 'town', 'email', 'phone', 'country') as $field) {
			$key = 'supplier_value_'.$field;
			if (array_key_exists($key, $_POST)) $input['supplier_values'][$field] = self::postString($key, $field === 'country' ? 'alpha' : 'restricthtml');
			$actionKey = 'supplier_action_'.$field;
			if (array_key_exists($actionKey, $_POST)) $input['supplier_actions'][$field] = self::postString($actionKey, 'alpha');
		}
		foreach (array('iban' => array('bank_iban', 'alphanohtml'), 'account_holder' => array('bank_account_holder', 'restricthtml'), 'bic' => array('bank_bic', 'alphanohtml'), 'bank_name' => array('bank_name', 'restricthtml')) as $field => $control) {
			if (array_key_exists($control[0], $_POST)) $input['bank_values'][$field] = self::postString($control[0], $control[1]);
			$actionKey = 'bank_action_'.$field;
			if (array_key_exists($actionKey, $_POST)) $input['bank_actions'][$field] = self::postString($actionKey, 'alpha');
		}

		$persistedLines = is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array();
		$input['line_count'] = min(self::MAX_LINE_COUNT, max(1, self::postInt('line_count'), count($persistedLines)));
		$input['lines'] = array();
		for ($i = 0; $i < $input['line_count']; $i++) {
			$input['lines'][$i] = array(
				'qty' => self::postString('line_qty_'.$i, 'alpha'),
				'price' => self::postString('line_price_'.$i, 'alpha'),
				'vat' => self::postString('line_vat_'.$i, 'alpha'),
				'mode' => self::postString('line_mode_'.$i, 'aZ09'),
				'product_id' => self::postInt('lineprod_'.$i),
				'mirror_product_id' => self::postInt('line_product_id_'.$i),
				'product_touched' => self::postInt('line_product_touched_'.$i) === 1,
				'deleted' => self::postInt('line_deleted_'.$i) === 1,
				'ref_supplier' => self::postString('line_ref_supplier_'.$i, 'alphanohtml'),
				'left_out_reason' => self::postString('line_reason_'.$i, 'alphanohtml'),
				'left_out_reason_posted' => array_key_exists('line_reason_'.$i, $_POST),
				'label' => self::postString('line_label_'.$i, 'restricthtml'),
				'price_base' => self::postString('line_price_base_'.$i, 'alpha'),
				'create_variant' => self::postInt('create_variant_'.$i) === 1,
				'create_product' => self::postInt('create_product_'.$i) === 1,
				'new_product_ref' => self::postString('new_product_ref_'.$i, 'alphanohtml'),
				'new_product_label' => self::postString('new_product_label_'.$i, 'restricthtml'),
				'new_product_type' => self::postInt('new_product_type_'.$i) === 1 ? 1 : 0,
				'new_product_account' => self::postString('new_product_account_'.$i, 'alphanohtml'),
			);
		}

		return self::fromArray($input, $extracted);
	}

	/**
 * Map already filtered request values to the normalized request snapshot.
	 *
	 * @param array<string,mixed> $input Filtered input values
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @return self
	 */
	public static function fromArray(array $input, array $extracted)
	{
		$request = new self();
		$request->invoiceRef = trim((string) ($input['invoice_ref'] ?? ''));
		$request->invoiceDate = trim((string) ($input['invoice_date'] ?? ''));
		$request->dueDate = trim((string) ($input['due_date'] ?? ''));
		$request->dueDateSubmitted = !empty($input['due_date_submitted']);
		$request->paymentConditionId = max(0, (int) ($input['payment_condition_id'] ?? 0));
		$request->paymentModeId = max(0, (int) ($input['payment_mode_id'] ?? 0));
		$request->sourceInvoiceId = max(0, (int) ($input['source_invoice_id'] ?? 0));
		$supplierMode = (string) ($input['supplier_mode'] ?? '');
		$request->supplierMode = in_array($supplierMode, array('existing', 'new'), true) ? $supplierMode : (!empty($input['create_supplier_legacy']) ? 'new' : 'existing');
		$request->supplierId = max(0, (int) ($input['supplier_id'] ?? 0));
		$request->supplierOverrideName = trim((string) ($input['supplier_override_name'] ?? ''));
		$request->bankModeSubmitted = !empty($input['bank_mode_submitted']);
		$request->bankSetDefaultSubmitted = !empty($input['bank_set_default_submitted']);
		$request->bankSetDefault = $request->bankSetDefaultSubmitted ? !empty($input['bank_set_default']) : (!array_key_exists('bank_set_default', $extracted) || !empty($extracted['bank_set_default']));
		$bankMode = (string) ($input['bank_mode'] ?? '');
		$request->bankMode = in_array($bankMode, array('existing', 'new', 'skip'), true) ? $bankMode : 'skip';
		$request->bankId = max(0, (int) ($input['bank_id'] ?? 0));
		$request->bankIdSubmitted = !empty($input['bank_id_submitted']);
		$request->updateBuyprice = !empty($input['update_buyprice']);
		$request->createOrder = !empty($input['create_order']);
		foreach (is_array($input['submitted'] ?? null) ? $input['submitted'] : array() as $field => $present) $request->submitted[(string) $field] = !empty($present);

		$persistedSupplierActions = is_array($extracted['supplier_actions'] ?? null) ? $extracted['supplier_actions'] : array();
		$supplierActions = self::normalizeActions($persistedSupplierActions);
		if (is_array($input['supplier_actions'] ?? null)) {
			$request->postedSupplierActions = self::normalizeActions($input['supplier_actions']);
			$supplierActions = array_merge($supplierActions, $request->postedSupplierActions);
		}
		$request->supplierActions = $supplierActions;
		foreach (is_array($input['supplier_values'] ?? null) ? $input['supplier_values'] : array() as $field => $value) {
			if (in_array($field, array('name', 'vat', 'tax_id', 'address', 'zip', 'town', 'email', 'phone', 'country'), true)) {
				$request->supplierValues[$field] = self::normalizeSupplierValue($field, (string) $value);
			}
		}

		$persistedBankActions = is_array($extracted['bank_field_actions'] ?? null) ? $extracted['bank_field_actions'] : array();
		$bankActions = self::normalizeActions($persistedBankActions);
		if (is_array($input['bank_actions'] ?? null)) {
			$request->postedBankActions = self::normalizeActions($input['bank_actions']);
			$bankActions = array_merge($bankActions, $request->postedBankActions);
		}
		$request->bankActions = $bankActions;
		foreach (is_array($input['bank_values'] ?? null) ? $input['bank_values'] : array() as $field => $value) {
			if (in_array($field, array('iban', 'account_holder', 'bic', 'bank_name'), true)) {
				$request->bankValues[$field] = self::normalizeBankValue($field, (string) $value);
			}
		}

		$persistedLines = is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array();
		$count = min(self::MAX_LINE_COUNT, max(1, (int) ($input['line_count'] ?? 0), count($persistedLines)));
		$postedLines = is_array($input['lines'] ?? null) ? $input['lines'] : array();
		$smallBusiness19 = !empty($extracted['small_business_19_detected']);
		$storedDeletedLines = AuvoRechnungsimportLeftOutLinesService::storedDeletedLines($extracted);
		global $conf;
		$keepFourByteChars = isset($conf->db->character_set) && stripos((string) $conf->db->character_set, 'utf8mb4') === 0;
		for ($i = 0; $i < $count; $i++) {
			$line = is_array($persistedLines[$i] ?? null) ? $persistedLines[$i] : array();
			$persistedLine = $line;
			$line['position'] = AuvoRechnungsimportLeftOutLinesService::linePosition($persistedLine, $i, isset($persistedLines[$i]));
			$posted = is_array($postedLines[$i] ?? null) ? $postedLines[$i] : array();
			$qty = trim((string) ($posted['qty'] ?? ''));
			$price = trim((string) ($posted['price'] ?? ''));
			$vat = trim((string) ($posted['vat'] ?? ''));
			$mode = (string) ($posted['mode'] ?? '');
			if (!in_array($mode, AUVORECHNUNGSIMPORT_LINE_MODES, true)) $mode = 'book';
			$selectedProduct = max(0, (int) ($posted['product_id'] ?? 0));
			$mirrorProduct = max(0, (int) ($posted['mirror_product_id'] ?? 0));
			$productTouched = !empty($posted['product_touched']);
			$line['product_input_id'] = max(0, $selectedProduct > 0 ? $selectedProduct : $mirrorProduct);
			$line['mode'] = $mode;
			$line['deleted'] = !empty($posted['deleted']);
			$line['ref_supplier'] = (string) ($posted['ref_supplier'] ?? '');
			// Without a reason field (setting off) the stored reason is kept, so switching the setting back does not lose it.
			// Emoji only where the database connection can store them (utf8mb4; Dolibarr default for old installations is utf8).
			$line['left_out_reason'] = AuvoRechnungsimportLeftOutLinesService::normalizeReason(!empty($posted['left_out_reason_posted']) || !array_key_exists('left_out_reason_posted', $posted) ? ($posted['left_out_reason'] ?? '') : ($persistedLine['left_out_reason'] ?? ''), $keepFourByteChars);
			$line['label'] = (string) ($posted['label'] ?? '');
			$line['qty_input'] = $qty;
			$line['price_input'] = $price;
			$line['vat_input'] = $vat;
			$line['qty'] = $qty === '' ? null : (float) price2num($qty);
			$line['price'] = $price === '' ? null : (float) price2num($price, 'MU');
			$line['vat_rate'] = $smallBusiness19 ? 0 : ($vat === '' ? null : (float) price2num($vat));
			$priceBase = (string) ($posted['price_base'] ?? '');
			$line['price_base'] = $smallBusiness19 ? 'TTC' : (in_array($priceBase, array('HT', 'TTC'), true) ? $priceBase : 'HT');
			if ($selectedProduct > 0 || $mirrorProduct > 0 || $productTouched) {
				$line['fk_product'] = max(0, $selectedProduct > 0 ? $selectedProduct : $mirrorProduct);
				$line['product_user_selected'] = 1;
			} else {
				$line['fk_product'] = (int) ($line['fk_product'] ?? 0);
			}
			$line['create_variant'] = !empty($posted['create_variant']);
			// New simple product for a line without match (ref, label, type as entered on the review).
			$line['create_product'] = !empty($posted['create_product']);
			$line['new_product_ref'] = trim((string) ($posted['new_product_ref'] ?? ''));
			$line['new_product_label'] = trim((string) ($posted['new_product_label'] ?? ''));
			$line['new_product_type'] = (int) ($posted['new_product_type'] ?? 0) === 1 ? 1 : 0;
			$line['new_product_account'] = trim((string) ($posted['new_product_account'] ?? ''));
			// A deleted line posts its amounts as hidden fields; where one is missing, the recognized amount is used,
			// so the review can take the line off the expected totals.
			if ($line['deleted']) {
				foreach (array('qty', 'price', 'vat_rate') as $key) {
					if ($line[$key] === null && isset($persistedLine[$key])) $line[$key] = $persistedLine[$key];
				}
				if ($line['label'] === '' && isset($persistedLine['label'])) $line['label'] = (string) $persistedLine['label'];
				if ($priceBase === '' && isset($persistedLine['price_base'])) $line['price_base'] = $persistedLine['price_base'];
			}
			$line['total'] = ($line['qty'] ?? 0) * ($line['price'] ?? 0);
			$request->lines[$i] = $line;
		}
		// Lines deleted before the review was saved are not on the page any more: they come back as deleted lines,
		// so the totals check, the note and the next save keep them with their reason.
		foreach ($storedDeletedLines as $stored) {
			$request->lines[] = array_merge($stored, array(
				'deleted' => true, 'mode' => 'skip', 'ref_supplier' => '', 'fk_product' => 0, 'product_input_id' => 0,
				'qty_input' => '', 'price_input' => '', 'vat_input' => '', 'create_variant' => false, 'create_product' => false,
				'price_base' => $smallBusiness19 ? 'TTC' : $stored['price_base'], 'vat_rate' => $smallBusiness19 ? 0 : $stored['vat_rate'],
				'total' => (float) ($stored['qty'] ?? 0) * (float) ($stored['price'] ?? 0),
			));
		}
		return $request;
	}

	/**
	 * Structured e-invoice: replace posted values of read-only fields with the e-invoice values.
	 * The browser's readonly state is only UX; this is the enforcement. Review choices (line mode,
	 * product, supplier take/skip, payment and bank data) stay as posted. Extra lines are dropped.
	 *
	 * @param array<string,mixed> $locked Result of auvorechnungsimport_structured_locked_values()
	 * @param bool $smallBusiness19 § 19 UStG hint: lines are gross prices at 0 %
	 * @return void
	 */
	public function applyStructuredLock(array $locked, $smallBusiness19)
	{
		$this->invoiceRef = (string) $locked['invoice_ref'];
		$this->invoiceDate = (string) $locked['invoice_date'];
		$this->submitted['invoice_ref'] = true;
		foreach (AUVORECHNUNGSIMPORT_STRUCTURED_SUPPLIER_FIELDS as $field) {
			$this->supplierValues[$field] = self::normalizeSupplierValue($field, (string) ($locked['supplier'][$field] ?? ''));
		}
		$toInput = function ($value) {
			if ($value === null) return '';
			return rtrim(rtrim(sprintf('%.8F', (float) $value), '0'), '.');
		};
		$lines = array();
		foreach ($locked['lines'] as $i => $lockedLine) {
			$line = is_array($this->lines[$i] ?? null) ? $this->lines[$i] : array('mode' => 'book', 'fk_product' => 0, 'product_input_id' => 0, 'create_variant' => false);
			$line['deleted'] = false;
			$line['label'] = $lockedLine['label'];
			$line['ref_supplier'] = $lockedLine['ref_supplier'];
			$line['qty_input'] = $toInput($lockedLine['qty']);
			$line['price_input'] = $toInput($lockedLine['price']);
			$line['vat_input'] = $smallBusiness19 ? '0' : $toInput($lockedLine['vat_rate']);
			$line['qty'] = $lockedLine['qty'];
			$line['price'] = $lockedLine['price'];
			$line['vat_rate'] = $smallBusiness19 ? 0 : $lockedLine['vat_rate'];
			$line['price_base'] = $smallBusiness19 ? 'TTC' : $lockedLine['price_base'];
			$line['unit_code'] = $lockedLine['unit_code'];
			$line['total'] = (float) ($lockedLine['qty'] ?? 0) * (float) ($lockedLine['price'] ?? 0);
			$lines[$i] = $line;
		}
		$this->lines = $lines;
	}

	/** Normalize legacy action values once when loading persisted review state. */
	public static function normalizePersistedActions(array &$extracted)
	{
		if (is_array($extracted['supplier_actions'] ?? null)) $extracted['supplier_actions'] = self::normalizeActions($extracted['supplier_actions']);
		if (is_array($extracted['bank_field_actions'] ?? null)) $extracted['bank_field_actions'] = self::normalizeActions($extracted['bank_field_actions']);
	}

	/**
	 * Normalize one supplier value at the request boundary.
	 *
	 * @param string $field Supplier field name (vat, country, name, ...)
	 * @param mixed $value Raw posted value
	 * @return string
	 */
	public static function normalizeSupplierValue($field, $value)
	{
		$value = trim((string) $value);
		if ($field === 'vat') return auvorechnungsimport_normalize_vat($value);
		if ($field === 'country') return strtoupper($value);
		return $value;
	}

	/**
	 * Normalize one bank value at the request boundary.
	 *
	 * @param string $field Bank field name (iban, bic, account_holder, bank_name)
	 * @param mixed $value Raw posted value
	 * @return string
	 */
	public static function normalizeBankValue($field, $value)
	{
		$value = trim((string) $value);
		if ($field === 'iban') return strtoupper(preg_replace('/\s+/', '', $value));
		if ($field === 'bic') return strtoupper($value);
		return $value;
	}

	/** Map historic aliases onto the current take/skip vocabulary. */
	private static function normalizeActions(array $actions)
	{
		foreach ($actions as $field => $action) {
			if (in_array($action, array('keep', 'blank'), true)) $actions[$field] = 'skip';
			elseif (!in_array($action, array('take', 'skip'), true)) $actions[$field] = '';
		}
		return $actions;
	}

	/**
	 * Read and sanitize a POST integer only when the key was actually submitted.
	 *
	 * @param string $key POST key
	 * @return int
	 */
	private static function postInt($key)
	{
		return array_key_exists($key, $_POST) && is_scalar($_POST[$key]) ? GETPOSTINT($key) : 0;
	}

	/**
	 * Read a POST value only when the request actually supplied that key.
	 *
	 * @param string $key POST key
	 * @param string $filter Dolibarr GETPOST filter, e.g. "alpha" or "restricthtml"
	 * @return string
	 */
	private static function postString($key, $filter)
	{
		if (!array_key_exists($key, $_POST) || !is_scalar($_POST[$key])) return '';
		// Cleaned before Dolibarr's filter (#26): invalid UTF-8 could make the filter drop the whole value, and an
		// emoji makes saving fail on a utf8 database connection. All review fields are single-line.
		$value = auvorechnungsimport_clean_text($_POST[$key], false, auvorechnungsimport_db_keeps_four_byte_chars());
		if (function_exists('sanitizeVal')) return (string) sanitizeVal($value, $filter);
		return (string) GETPOST($key, $filter);
	}
}
