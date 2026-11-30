<?php

/**
 * Builds the review screen's read-only data; the factory coordinates dependent reads before templates render.
 */
class AuvoRechnungsimportReviewViewModel
{
	/** @var array<string,mixed> */
	public array $supplier = array();

	/** @var array<string,mixed> */
	public array $supplierPreview = array();

	/** @var array<string,mixed> */
	public array $selfSupplierGuard = array();

	/** @var Societe|null */
	public ?Societe $supplierObject = null;

	/** @var array<string,mixed> */
	public array $payment = array();

	/** @var array<string,mixed> */
	public array $bank = array();

	/** @var array<int,array<string,mixed>> */
	public array $lines = array();

	/** @var array<int,Product> Product objects by id */
	public array $products = array();

	/** @var int */
	public int $cssVersion = 1;

	/** @var array<string,string> */
	public array $ajaxUrls = array();

	/** @var array<string,mixed> */
	public array $viewer = array();

	/** @var array<int,string> */
	public array $hints = array();

	/** @var array<int,array<string,mixed>> */
	public array $duplicateCandidates = array();

	/** @var array<int,array<string,mixed>> */
	public array $creditSourceCandidates = array();

	/** @var array<int,string> */
	public array $creditSourceReferences = array();

	/** @var bool */
	public bool $manualLine = false;

	/** @var string */
	public string $supplierMode = 'existing';

	/** @var int */
	public int $supplierId = 0;

	/** @var bool */
	public bool $hasStockableProduct = false;

	/** @var bool */
	public bool $editorEnabled = false;

	/** @var bool */
	public bool $canCreateSupplierBank = false;
	/** Whether a missing VAT ID / tax number of an unmatched e-invoice may be added to the chosen partner. */
	public bool $canFillSupplierIds = false;
	/** Why creating suppliers/bank accounts is not offered: '' (it is), 'setting' (module setting off) or 'right'. */
	public string $createDisabledReason = '';

	/** @var array<string,mixed> */
	public array $taxCountryConfig = array();

	/** @var array<string,int> */
	public array $fieldLimits = array();

	/**
	 * Form values re-rendered after a submit: posted value when present, else persisted.
	 * Keys: invoice_ref, existing_invoice (FactureFournisseur|null), supplier_values,
	 * supplier_actions, bank_actions (posted only), update_buyprice / create_order (bool|null = not posted).
	 *
	 * @var array<string,mixed>
	 */
	public array $form = array();

	/** @var array<string,mixed> Structured e-invoice lock state, see prepareStructured() */
	public array $structured = array('active' => false, 'incomplete' => false, 'missing' => array(), 'missing_fields' => array(), 'missing_lines' => array(), 'allow_save' => false);

	/**
	 * Build all review-page data in one place so dependent loaders run in a fixed order.
	 *
	 * @param DoliDB $db
	 * @param ImportedInvoice $import
	 * @param array<string,mixed> $extracted
	 * @param array<string,mixed> $pageState Normalized supplier, line, payment and notice inputs
	 * @return self
	 */
	public static function build($db, $import, array $extracted, array $pageState)
	{
		$view = new self();
		$view->supplierMode = (string) ($pageState['supplier_mode'] ?? 'existing');
		$view->supplierId = (int) ($pageState['supplier_id'] ?? 0);
		$view->editorEnabled = !empty($pageState['editor_enabled']);
		$view->canCreateSupplierBank = !empty($pageState['can_create_supplier_bank']);
		$view->canFillSupplierIds = !empty($pageState['can_fill_supplier_ids']);
		$view->createDisabledReason = (string) ($pageState['create_disabled_reason'] ?? '');
		$view->prepareStructured($db, is_array($pageState['structured'] ?? null) ? $pageState['structured'] : array());
		if ($view->editorEnabled) $view->fieldLimits = AuvoRechnungsimportFieldLimits::all($db);
		$view->taxCountryConfig = array(
			'tenant_country' => strtoupper((string) ($pageState['tenant_country'] ?? '')),
			'tenant_uses_vat' => !empty($pageState['tenant_uses_vat']),
			'mismatch' => (string) ($pageState['tax_country_mismatch'] ?? ''),
			'tenant_missing' => (string) ($pageState['tenant_country_missing'] ?? ''),
		);
		$view->lines = is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array();
		$view->manualLine = empty($view->lines);
		if ($view->editorEnabled && !$view->manualLine) {
			$view->lines = auvorechnungsimport_match_lines($db, (int) $import->fk_soc, $view->lines);
		}
		if ($view->editorEnabled) $view->loadLineProducts($db);
		// Load the selected supplier before payment and bank defaults depend on its stored terms/accounts.
		if ($view->supplierMode === 'existing') $view->loadSupplier($db, $view->supplierId);
		$view->preparePayment($db, $extracted, is_array($pageState['payment'] ?? null) ? $pageState['payment'] : array());
		$view->prepareViewer($import);
		if ($view->editorEnabled) {
			// Hints consume the parsed viewer data; keep viewer preparation above this editor-only group.
			$view->prepareSupplierPreview($db, $extracted, $pageState);
			$view->prepareBank($db, $extracted, $pageState);
			$view->prepareHints($pageState['langs'] ?? null, $pageState['duplicate_candidates'] ?? array());
			$view->prepareCreditNote($db, $import, $extracted);
			$view->prepareForm($db, $extracted, $pageState);
		}
		return $view;
	}

	/**
	 * Structured e-invoice lock for the templates: which fields are read-only and which are missing.
	 * Keys of missing_fields: invoice_ref, invoice_date, supplier_<field>, lines,
	 * document; missing_lines: line index => list of line_label/line_qty/line_price/line_vat.
	 *
	 * @param DoliDB $db
	 * @param array<string,mixed> $state Structured state prepared by the card
	 * @return void
	 */
	private function prepareStructured($db, array $state)
	{
		$this->structured = array(
			'active' => !empty($state['active']),
			'missing' => is_array($state['missing'] ?? null) ? $state['missing'] : array(),
			'allow_save' => !empty($state['allow_save']),
			'missing_fields' => array(),
			'missing_lines' => array(),
		);
		foreach ($this->structured['missing'] as $entry) {
			if (isset($entry['line'])) $this->structured['missing_lines'][(int) $entry['line']][] = (string) $entry['key'];
			else $this->structured['missing_fields'][(string) $entry['key']] = true;
		}
		$this->structured['incomplete'] = $this->structured['active'] && !empty($this->structured['missing']);
		// Identifier-based supplier: decision plus display names of the allowed partners.
		$supplier = is_array($state['supplier'] ?? null) ? $state['supplier'] : array('locked' => false, 'mode' => '', 'id' => 0, 'choices' => array(), 'by' => 'none');
		$supplier['names'] = array();
		foreach ($supplier['choices'] as $partnerId) {
			$partner = new Societe($db);
			if ($partner->fetch((int) $partnerId) > 0) $supplier['names'][(int) $partnerId] = (string) $partner->name;
		}
		$supplier['vat'] = (string) ($state['supplier_vat'] ?? '');
		$supplier['tax_id'] = (string) ($state['supplier_tax_id'] ?? '');
		$this->structured['supplier'] = $supplier;
	}

	/**
	 * Why "create new supplier/bank account" is not available, as HTML for the review page (empty when it is).
	 * The setting is linked for administrators.
	 *
	 * @param Translate $langs
	 * @param User $user
	 * @return string
	 */
	public function createDisabledHint($langs, $user)
	{
		if ($this->createDisabledReason === '') return '';
		if ($this->createDisabledReason === 'right') return dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportCreateDisabledRight'));
		$setting = dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportAutocreateSupplier'));
		if (!empty($user->admin)) $setting = '<a href="'.dol_buildpath('/auvorechnungsimport/admin/setup.php', 1).'">'.$setting.'</a>';
		return $langs->transnoentitiesnoconv('AuvoRechnungsimportCreateDisabledSetting', $setting);
	}

	/**
	 * Resolve re-rendered form values and the supplier-invoice duplicate lookup outside the templates.
	 *
	 * @param DoliDB $db
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @param array<string,mixed> $pageState Page input prepared by the card
	 * @return void
	 */
	private function prepareForm($db, array $extracted, array $pageState)
	{
		$request = $pageState['request'] ?? null;
		$hasRequest = $request instanceof AuvoRechnungsimportReviewRequest;
		$submitted = $hasRequest ? $request->submitted : array();
		$invoiceRef = !empty($submitted['invoice_ref']) ? $request->invoiceRef : (string) ($extracted['invoice_ref'] ?? '');
		$savedSupplierActions = is_array($extracted['supplier_actions'] ?? null) ? $extracted['supplier_actions'] : array();
		$this->form = array(
			'invoice_ref' => $invoiceRef,
			// Checks the supplier invoice table itself (the hint block checks imported documents).
			'existing_invoice' => auvorechnungsimport_find_existing_invoice($db, $this->supplierMode === 'existing' ? $this->supplierId : 0, $invoiceRef),
			'supplier_values' => $hasRequest ? $request->supplierValues : array(),
			'supplier_actions' => array_merge($savedSupplierActions, $hasRequest ? $request->postedSupplierActions : array()),
			'bank_actions' => $hasRequest ? $request->postedBankActions : array(),
			// New bank accounts become the supplier's default account unless the user unticks it.
			'bank_set_default' => $hasRequest && $request->bankSetDefaultSubmitted ? $request->bankSetDefault : (array_key_exists('bank_set_default', $extracted) ? !empty($extracted['bank_set_default']) : true),
			'update_buyprice' => !empty($submitted['update_buyprice']) ? $request->updateBuyprice : null,
			'create_order' => !empty($submitted['create_order']) ? $request->createOrder : null,
		);
	}

	/**
	 * Prepare recognized supplier edits and the review-only self-supplier guard.
	 *
	 * @param DoliDB $db
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @param array<string,mixed> $pageState Page input prepared by the card
	 * @return void
	 */
	private function prepareSupplierPreview($db, array $extracted, array $pageState)
	{
		$preview = auvorechnungsimport_supplier_details_from_fields($extracted);
		$request = $pageState['request'] ?? null;
		if ($request instanceof AuvoRechnungsimportReviewRequest) {
			foreach ($request->supplierValues as $field => $value) $preview[$field] = $value;
		}
		$mode = $this->supplierMode;
		if (!$this->canCreateSupplierBank) $mode = 'existing';
		$overrideName = trim((string) ($extracted['own_company_override_name'] ?? ''));
		$postedOverrideName = $request instanceof AuvoRechnungsimportReviewRequest ? $request->supplierOverrideName : '';
		$this->supplierPreview = $preview;
		$this->selfSupplierGuard = AuvoRechnungsimportSupplierReviewService::selfSupplierGuard($db, $preview, $this->supplierId, $mode, $overrideName, $postedOverrideName, !empty($this->structured['active']));
	}

	/**
	 * Resolve bank-account choices and recognized/default values before the bank template renders.
	 *
	 * @param DoliDB $db
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @param array<string,mixed> $pageState Page input prepared by the card
	 * @return void
	 */
	private function prepareBank($db, array $extracted, array $pageState)
	{
		$request = $pageState['request'] ?? null;
		$canCreate = $this->canCreateSupplierBank;
		$details = array_merge(array(
			'iban' => $extracted['iban'] ?? '',
			'account_holder' => $extracted['account_name'] ?? '',
			'bic' => $extracted['bic'] ?? '',
			'bank_name' => $extracted['supplier_bank_details']['bank_name'] ?? '',
		), is_array($extracted['bank_details'] ?? null) ? $extracted['bank_details'] : array());
		if ($request instanceof AuvoRechnungsimportReviewRequest) {
			foreach ($request->bankValues as $field => $value) $details[$field] = $value;
		}
		if (!($request instanceof AuvoRechnungsimportReviewRequest)) {
			$details['iban'] = AuvoRechnungsimportReviewRequest::normalizeBankValue('iban', $details['iban'] ?? '');
		}
		$accounts = array();
		$existingId = 0;
		if ($this->supplierMode === 'existing' && $this->supplierId > 0 && $this->supplierObject) {
			$accounts = $this->supplierObject->get_all_rib();
			if (!is_array($accounts)) $accounts = array();
			$existingId = auvorechnungsimport_find_supplier_bank($db, $this->supplierId, $details['iban']);
		}
		$mode = ($request instanceof AuvoRechnungsimportReviewRequest && $request->bankModeSubmitted)
			? $request->bankMode : (string) ($extracted['bank_mode'] ?? '');
		// Default without a saved choice: a matching account of the supplier is used; with other accounts and a
		// different IBAN a new account is offered (never overwriting the old one); without accounts a new one is
		// offered. "skip" is only ever chosen by hand. Without the permission to create accounts: existing or skip.
		if (!in_array($mode, array('existing', 'new', 'skip'), true)) {
			if ($existingId > 0) $mode = 'existing';
			elseif (!empty($accounts)) $mode = ($canCreate && $details['iban'] !== '') ? 'new' : 'existing';
			else $mode = $canCreate ? 'new' : 'skip';
		}
		if ($mode === 'existing' && empty($accounts)) $mode = $canCreate ? 'new' : 'skip';
		if ($mode === 'new' && !$canCreate) $mode = 'skip';
		$selectedId = ($request instanceof AuvoRechnungsimportReviewRequest && $request->bankIdSubmitted)
			? $request->bankId : (int) ($extracted['existing_bank_id'] ?? $existingId);
		$selected = null;
		foreach ($accounts as $account) if ((int) $account->id === $selectedId) $selected = $account;
		// The select has no empty option ("skip" is its own radio): without a valid choice the browser shows the
		// first account, so select that one here too and keep current values and the posted id consistent.
		if ($selected === null && !empty($accounts)) { $selected = reset($accounts); $selectedId = (int) $selected->id; }
		// The supplier's current account is shown for context in "new" mode as well (nothing to decide there).
		$showCurrent = $mode !== 'skip' && $selected !== null;
		$current = array(
			'iban' => $showCurrent ? (string) ($selected->iban ?? '') : '',
			'account_holder' => $showCurrent ? (string) ($selected->owner_name ?? '') : '',
			'bic' => $showCurrent ? (string) ($selected->bic ?? '') : '',
			'bank_name' => $showCurrent ? (string) ($selected->label ?? '') : '',
		);
		$supplierName = $this->supplierMode === 'existing' ? (string) ($this->supplier['name'] ?? '') : (string) ($pageState['supplier_name'] ?? '');
		if ($this->supplierMode === 'new' && $request instanceof AuvoRechnungsimportReviewRequest && isset($request->supplierValues['name'])) {
			$supplierName = (string) $request->supplierValues['name'];
		}
		if (trim((string) ($details['account_holder'] ?? '')) === '') $details['account_holder'] = $supplierName;
		$actions = is_array($extracted['bank_field_actions'] ?? null) ? $extracted['bank_field_actions'] : array();
		if ($request instanceof AuvoRechnungsimportReviewRequest) $actions = array_merge($actions, $request->bankActions);
		$this->bank = array('details' => $details, 'accounts' => $accounts, 'mode' => $mode, 'selected_id' => $selectedId, 'selected' => $selected, 'current' => $current, 'actions' => $actions);
	}

	/**
	 * Prepare plausibility notices once so the card template only renders them.
	 *
	 * @param Translate|null $langs
	 * @param array<int,array<string,mixed>>|null $duplicateCandidates Imports with the same invoice number and amount
	 * @return void
	 */
	private function prepareHints($langs, $duplicateCandidates)
	{
		$this->duplicateCandidates = is_array($duplicateCandidates) ? $duplicateCandidates : array();
		$einvoice = $this->viewer['einvoice'] ?? null;
		if ($einvoice !== null && $langs) {
			foreach (auvorechnungsimport_check_einvoice($einvoice) as $hint) {
				$this->hints[] = call_user_func_array(array($langs, 'transnoentities'), array_merge(array('AuvoRechnungsimportCheck'.$hint['key']), $hint['args']));
			}
		}
		if ($this->supplierObject && empty($this->supplierObject->fournisseur) && $langs) {
			$this->hints[] = $langs->trans('AuvoRechnungsimportSupplierPromotionNotice', $this->supplierObject->name);
		}
	}

	/**
	 * Load credit-note source choices before rendering the invoice form.
	 *
	 * @param DoliDB $db
	 * @param ImportedInvoice $import The record under review
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @return void
	 */
	private function prepareCreditNote($db, $import, array $extracted)
	{
		if (empty($extracted['is_credit_note'])) return;
		$this->creditSourceCandidates = auvorechnungsimport_source_invoice_candidates($db, (int) $import->fk_soc, (string) ($extracted['invoice_ref'] ?? ''));
		foreach ($extracted['preceding_invoices'] ?? array() as $precedingInvoice) {
			$this->creditSourceReferences[] = (string) ($precedingInvoice['ref'] ?? '');
		}
	}

	/**
	 * Resolve payment defaults and due date before the invoice form is rendered.
	 *
	 * @param DoliDB $db
	 * @param array<string,mixed> $extracted Persisted extraction data
	 * @param array<string,mixed> $input Posted payment values (null where not submitted)
	 * @return void
	 */
	private function preparePayment($db, array $extracted, array $input)
	{
		$this->payment = array(
			'invoice_date' => (string) ($input['invoice_date'] ?? $extracted['invoice_date'] ?? ''),
			'due_date' => (string) ($input['due_date'] ?? $extracted['due_date'] ?? ''),
			'condition_id' => (int) ($input['condition_id'] ?? $extracted['payment_condition_id'] ?? $this->supplier['cond_reglement_supplier_id'] ?? 0),
			'mode_id' => (int) ($input['mode_id'] ?? $extracted['payment_mode_id'] ?? 0),
		);
		$this->payment['mode_ambiguous'] = false;
		if ($this->payment['mode_id'] <= 0) {
			$this->payment['mode_id'] = auvorechnungsimport_payment_type_id($db, auvorechnungsimport_payment_means_to_dolibarr($extracted['payment_means_code'] ?? ''));
			// A text invoice that says "Überweisung" or "Lastschrift" names its payment type; if it says both, nothing is
			// chosen (not even the supplier default) and the row is marked for the user.
			$hint = (string) ($extracted['payment_means_hint'] ?? '');
			if ($this->payment['mode_id'] <= 0 && $hint === 'transfer') $this->payment['mode_id'] = auvorechnungsimport_payment_type_id($db, 'VIR');
			elseif ($this->payment['mode_id'] <= 0 && $hint === 'debit') $this->payment['mode_id'] = auvorechnungsimport_payment_type_id($db, 'PRE');
			elseif ($this->payment['mode_id'] <= 0 && $hint === 'both') $this->payment['mode_ambiguous'] = true;
			if ($this->payment['mode_id'] <= 0 && !$this->payment['mode_ambiguous']) $this->payment['mode_id'] = (int) ($this->supplier['mode_reglement_supplier_id'] ?? 0);
		}
		$this->payment['quick_terms'] = self::loadQuickPaymentTerms($db);
		if (empty($input['due_date_submitted']) && $this->payment['due_date'] === '' && $this->payment['invoice_date'] !== '' && $this->payment['condition_id'] > 0) {
			$calculatedDue = auvorechnungsimport_calculate_due_date($db, dol_stringtotime($this->payment['invoice_date']), $this->payment['condition_id']);
			if ($calculatedDue > 0) $this->payment['due_date'] = dol_print_date($calculatedDue, '%Y-%m-%d');
		}
	}

	/**
	 * Active payment terms with a plain day count ("due on receipt", "N days"), offered as one-click
	 * shortcuts next to the due date. Terms with month-end or offset rules stay in the full select only.
	 * The due date itself is still computed by Dolibarr via the due-date endpoint.
	 *
	 * @param DoliDB $db
	 * @return array<int,array{id:int,code:string,label:string,days:int}>
	 */
	private static function loadQuickPaymentTerms($db)
	{
		$terms = array();
		$sql = "SELECT rowid, code, libelle as label, nbjour FROM ".MAIN_DB_PREFIX."c_payment_term";
		$sql .= " WHERE entity IN (".getEntity('c_payment_term').") AND active > 0";
		$sql .= " AND (type_cdr IS NULL OR type_cdr = 0) AND (decalage IS NULL OR decalage = 0)";
		$sql .= " AND (deposit_percent IS NULL OR deposit_percent = '')";
		$sql .= " ORDER BY nbjour, sortorder";
		$resql = $db->query($sql);
		if (!$resql) return $terms;
		while ($obj = $db->fetch_object($resql)) {
			$code = strtoupper((string) $obj->code);
			$days = (int) $obj->nbjour;
			// Same rule as auvorechnungsimport_calculate_due_date(): the immediate term RECEP, otherwise more than one day.
			if ($code !== 'RECEP' && $days <= 1) continue;
			$terms[] = array('id' => (int) $obj->rowid, 'code' => (string) $obj->code, 'label' => (string) $obj->label, 'days' => $days);
			if (count($terms) >= 6) break;
		}
		return $terms;
	}

	/**
	 * Prepare CSS, endpoint and document-viewer data for the templates.
	 *
	 * @param ImportedInvoice $import The record under review
	 * @return void
	 */
	private function prepareViewer($import)
	{
		$cssPath = dirname(__DIR__, 2).'/css/auvorechnungsimport_review.css';
		$this->cssVersion = is_file($cssPath) ? filemtime($cssPath) : 1;
		$ajaxBaseUrl = dol_buildpath('/auvorechnungsimport/ajax/', 1);
		$this->ajaxUrls = array(
			'due_date' => $ajaxBaseUrl.'due-date.php',
			'supplier_details' => $ajaxBaseUrl.'supplier-details.php',
			'identifiers' => $ajaxBaseUrl.'validate-identifiers.php',
			'invoice_ref' => $ajaxBaseUrl.'invoice-ref.php',
			'bank_lookup' => $ajaxBaseUrl.'bank-lookup.php',
		);
		$this->viewer = array('readable' => false, 'is_xml' => false, 'einvoice' => null, 'file_url' => '', 'detached_url' => '');
		$path = DOL_DATA_ROOT.'/auvorechnungsimport/'.$import->filepath;
		if (!is_readable($path)) return;
		$this->viewer['readable'] = true;
		$this->viewer['is_xml'] = auvorechnungsimport_is_xml_file($path);
		$this->viewer['file_url'] = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_file.php', 1).'?id='.$import->id;
		$this->viewer['detached_url'] = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_viewer.php', 1).'?id='.(int) $import->id;
		$this->viewer['einvoice'] = auvorechnungsimport_load_einvoice($path);
	}

	/**
	 * Resolve product objects referenced by prepared line data before template rendering.
	 *
	 * @param DoliDB $db
	 * @return void
	 */
	private function loadLineProducts($db)
	{
		foreach ($this->lines as $line) {
			$productId = (int) ($line['fk_product'] ?? 0);
			if ($productId > 0) {
				$this->loadProduct($db, $productId);
				if (($line['mode'] ?? 'book') === 'book' && isset($this->products[$productId])
					&& (int) $this->products[$productId]->type === Product::TYPE_PRODUCT) $this->hasStockableProduct = true;
			}
			$parentId = (int) ($line['variant_parent'] ?? 0);
			if ($parentId > 0) $this->loadProduct($db, $parentId);
		}
	}

	/**
	 * Load a referenced product at most once.
	 *
	 * @param DoliDB $db
	 * @param int $productId
	 * @return void
	 */
	private function loadProduct($db, $productId)
	{
		if (isset($this->products[$productId])) return;
		$product = new Product($db);
		if ($product->fetch($productId) > 0) $this->products[$productId] = $product;
	}

	/**
	 * Load the selected supplier once and expose only the fields needed by the review.
	 *
	 * @param DoliDB $db
	 * @param int $supplierId
	 * @return array<string,string>
	 */
	/**
	 * Load the selected supplier and its review/payment fields once for this page.
	 *
	 * @param DoliDB $db
	 * @param int $supplierId
	 * @return void
	 */
	private function loadSupplier($db, $supplierId)
	{
		$this->supplier = array();
		$this->supplierObject = null;
		if ($supplierId <= 0) return;
		$supplier = new Societe($db);
		if ($supplier->fetch($supplierId) <= 0) return;
		$this->supplierObject = $supplier;
		$this->supplier = AuvoRechnungsimportSupplierReviewService::fieldsFromSupplier($supplier);
	}
}
