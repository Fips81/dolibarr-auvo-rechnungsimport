<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Upload a supplier invoice PDF and list past imports.
 */

$res = 0;
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die('main.inc.php not found');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once __DIR__.'/class/importedinvoice.class.php';
require_once __DIR__.'/core/lib/auvorechnungsimport.lib.php';

$langs->loadLangs(array('auvorechnungsimport@auvorechnungsimport', 'companies', 'bills', 'other'));

// Stop with a clear error before list queries if Dolibarr did not provide its database API.
if (!($db instanceof DoliDB)) {
	die('Database connection is unavailable');
}

if (!isModEnabled('auvorechnungsimport')) {
	accessforbidden('Module not enabled');
}
// "My receipts" (#29): an employee's own expense receipts, with the setting on and the right for own receipts.
$expenseMode = GETPOST('mode', 'aZ09') === 'expense';
$canOwnExpenses = auvorechnungsimport_expense_enabled() && $user->hasRight('auvorechnungsimport', 'expense', 'own');
if (!$user->hasRight('auvorechnungsimport', 'imports', 'read')) {
	if (!$canOwnExpenses) accessforbidden();
	$expenseMode = true; // employees without access to the invoice import only see their receipts
}
if ($expenseMode && !$canOwnExpenses) accessforbidden();

$action = GETPOST('action', 'aZ09');
// Dolibarr's upload form (form_attach_new_file) posts its button "sendit" instead of an action.
if ($action === '' && GETPOSTISSET('sendit')) $action = 'upload';
// Uploads and queue starts change import state, so reject link-triggered GET requests.
if (in_array($action, array('upload', 'startqueue'), true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
	accessforbidden('POST required for state-changing action');
}

// Invoices need the write right; in "My receipts" an employee uploads their own expense receipts.
$canUpload = $expenseMode ? $canOwnExpenses : $user->hasRight('auvorechnungsimport', 'imports', 'write');
if ($action == 'upload' && $canUpload) {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) accessforbidden('CSRF');
	// Several PDFs or XML e-invoices at once: each is only stored and queued here - the analysis
	// (text layer, OCR, matching) runs in the background worker, so the upload
	// returns at once and isn't bound to the web request's time limit.
	// userfile[] or, with MAIN_DISABLE_MULTIPLE_FILEUPLOAD, a single userfile.
	$files = array();
	if (!empty($_FILES['userfile']['name'])) {
		foreach ((array) $_FILES['userfile']['name'] as $k => $name) {
			$files[] = array('name' => $name, 'tmp_name' => ((array) $_FILES['userfile']['tmp_name'])[$k] ?? '', 'error' => ((array) $_FILES['userfile']['error'])[$k] ?? UPLOAD_ERR_NO_FILE);
		}
	}
	$queued = 0;
	$errors = array();
	$hashDuplicates = array();
	foreach ($files as $file) {
		if ($file['error'] == UPLOAD_ERR_NO_FILE) {
			continue;
		}
		$origname = dol_sanitizeFileName($file['name']);
		if ($file['error'] != UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
			$errors[] = $langs->trans('AuvoRechnungsimportErrUploadFile', $origname, $file['error']);
			continue;
		}
		if (!in_array(strtolower(pathinfo($origname, PATHINFO_EXTENSION)), array('pdf', 'xml'), true)) {
			$errors[] = $langs->trans('AuvoRechnungsimportErrNotPdfFile', $origname);
			continue;
		}
		// Same bytes as an earlier import or an ECM file: do not store it again, say where the original is.
		$fileHashes = auvorechnungsimport_file_hashes($file['tmp_name']);
		if ($fileHashes !== null) {
			// Every earlier file with the same content is named, not only the best one.
			$hashMatches = AuvoRechnungsimportFileDuplicateService::findAll($db, $fileHashes['sha256'], $fileHashes['md5']);
			if ($hashMatches && $expenseMode) {
				// An employee may not see the earlier import or document, so it is not linked.
				$hashDuplicates[] = $langs->transnoentities('AuvoRechnungsimportHashDuplicateSkippedNoLink', dol_escape_htmltag($origname));
				continue;
			}
			if ($hashMatches) {
				$hashLinks = array();
				foreach ($hashMatches as $hashMatch) {
					$hashLink = AuvoRechnungsimportFileDuplicateService::link($db, $user, $langs, $hashMatch);
					if ($hashLink !== '') $hashLinks[] = $hashLink;
				}
				// An import and an ECM file can lead to the same document: name it once.
				$hashDuplicates[] = $langs->transnoentities('AuvoRechnungsimportHashDuplicateSkipped', dol_escape_htmltag($origname), implode(', ', array_values(array_unique($hashLinks))));
				continue;
			}
		}
		$object = new ImportedInvoice($db);
		$object->date_creation = dol_now();
		$object->fk_user_creat = $user->id;
		$object->original_filename = $origname;
		$object->file_hash = $fileHashes['sha256'] ?? null;
		$object->source = 'manual';
		$object->filepath = '';
		$object->status = ImportedInvoice::STATUS_QUEUED;

		$db->begin();
		$ok = $object->create($user) > 0;
		if ($ok && $expenseMode) {
			// doc_type is not in ImportedInvoice::$fields (see auvorechnungsimport_doctype.php), so it is set here.
			$ok = (bool) $db->query("UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice SET doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."', fk_user_expense = ".((int) $user->id)." WHERE rowid = ".((int) $object->id));
		}
		if ($ok) {
			$destdir = DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->id;
			dol_mkdir($destdir);
			$ok = dol_move_uploaded_file($file['tmp_name'], $destdir.'/'.$origname, 1, 0, $file['error']) === 1;
			if ($ok) {
				$object->filepath = $object->id.'/'.$origname;
				$ok = $object->update($user) > 0;
			}
		}
		if ($ok) {
			$db->commit();
			$queued++;
		} else {
			$db->rollback();
			$errors[] = $langs->trans('AuvoRechnungsimportErrUploadFile', $origname, '');
		}
	}
	if ($queued) {
		$started = auvorechnungsimport_queue_start();
		if ($started) {
			setEventMessages($langs->trans('AuvoRechnungsimportQueued', $queued), null, 'mesgs');
		} elseif (auvorechnungsimport_queue_cron_active($db)) {
			setEventMessages($langs->trans('AuvoRechnungsimportQueuedCron', $queued), null, 'mesgs');
		} else {
			setEventMessages($langs->trans('AuvoRechnungsimportQueuedNotStarted', $queued), null, 'warnings');
		}
	}
	if ($hashDuplicates) {
		setEventMessages(null, $hashDuplicates, 'warnings');
	}
	if ($errors) {
		setEventMessages(null, $errors, 'errors');
	}
	if (!$queued && !$errors && !$hashDuplicates) {
		setEventMessages($langs->trans('AuvoRechnungsimportErrNoFile'), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].($expenseMode ? '?mode=expense' : (GETPOST('mode', 'aZ09') === 'upload' ? '?mode=upload' : '')));
	exit;
}

if ($action == 'startqueue' && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	if (!GETPOSTISSET('token') || GETPOST('token') !== newToken()) {
		accessforbidden('CSRF');
	}
	if (!auvorechnungsimport_queue_start()) {
		setEventMessages($langs->trans('AuvoRechnungsimportQueueStartFailed'), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].(GETPOST('mode', 'aZ09') === 'upload' ? '?mode=upload' : ''));
	exit;
}

// Views of the left menu: all, upload, or one status group.
$mode = $expenseMode ? 'expense' : GETPOST('mode', 'aZ09');
$searchStatus = GETPOST('search_status', 'intcomma');
$views = array(
	ImportedInvoice::STATUS_NEEDS_REVIEW.','.ImportedInvoice::STATUS_MATCHED => 'AuvoRechnungsimportFilterToReview',
	ImportedInvoice::STATUS_QUEUED.','.ImportedInvoice::STATUS_PROCESSING => 'AuvoRechnungsimportStatusQueued',
	(string) ImportedInvoice::STATUS_SPAM_REVIEW => 'AuvoRechnungsimportStatusSpamReview',
	ImportedInvoice::STATUS_DUPLICATE.','.ImportedInvoice::STATUS_SPAM_CONFIRMED => 'AuvoRechnungsimportMenuIrrelevant',
	(string) ImportedInvoice::STATUS_REJECTED => 'AuvoRechnungsimportStatusRejected',
	(string) ImportedInvoice::STATUS_ERROR => 'AuvoRechnungsimportStatusError',
	(string) ImportedInvoice::STATUS_IMPORTED => 'AuvoRechnungsimportStatusImported',
);
if ($searchStatus !== '' && !isset($views[$searchStatus])) {
	$searchStatus = '';
}

$counts = array();
// Only supplier invoices; expense receipts (#29) get their own list.
$docTypeSql = auvorechnungsimport_invoice_doc_type_sql($db);
$resql = $db->query("SELECT status, COUNT(*) as nb FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE entity IN (".getEntity('importedinvoice').")".($docTypeSql !== '' ? " AND ".$docTypeSql : '')." GROUP BY status");
while ($resql && ($obj = $db->fetch_object($resql))) {
	$counts[(int) $obj->status] = (int) $obj->nb;
}
$countOf = function ($statusList) use ($counts) {
	$n = 0;
	foreach (explode(',', $statusList) as $st) {
		$n += $counts[(int) $st] ?? 0;
	}
	return $n;
};

if ($expenseMode) {
	$title = $langs->trans('AuvoRechnungsimportMenuMyReceipts');
} elseif ($mode === 'upload') {
	$title = $langs->trans('AuvoRechnungsimportMenuUpload');
} elseif ($searchStatus !== '') {
	$title = $langs->trans($views[$searchStatus]).' ('.$countOf($searchStatus).')';
} else {
	$title = $langs->trans('ModuleAuvoRechnungsimportName');
}

llxHeader('', $title);

print load_fiche_titre($title, '', 'fa-file-invoice');

// Upload form on the upload view and the overview - not in the status lists
// Dolibarr's own upload form (several files at once, size limits, "file too large" check in main.inc.php).
if ($canUpload && ($expenseMode || $mode === 'upload' || $searchStatus === '')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formfile.class.php';
	$formfile = new FormFile($db);
	$formfile->form_attach_new_file($_SERVER['PHP_SELF'].($mode !== '' ? '?mode='.urlencode($mode) : ''), $langs->trans($expenseMode ? 'AuvoRechnungsimportUploadReceipts' : 'AuvoRechnungsimportUpload'), 0, 0, 1, 50, null, '', 1, '', 0, 'formuserfile', 'application/pdf,.pdf,application/xml,text/xml,.xml');
	// The web server's upload limits are what usually stops a big batch.
	// Per file the smaller of PHP's limit and Dolibarr's MAIN_UPLOAD_DOC (in KB), which the form enforces as well.
	$perFile = ini_get('upload_max_filesize');
	$dolibarrKb = (int) getDolGlobalString('MAIN_UPLOAD_DOC');
	if ($dolibarrKb > 0 && $dolibarrKb * 1024 < (int) preg_replace_callback('/^\s*(\d+)\s*([kmg]?)/i', function ($m) { return (string) ((int) $m[1] * (int) pow(1024, (int) strpos(' kmg', strtolower($m[2] ?: ' ')))); }, (string) $perFile)) $perFile = dol_print_size($dolibarrKb * 1024);
	print '<div class="opacitymedium small marginbottomonly">'.$langs->trans('AuvoRechnungsimportUploadLimits', (int) ini_get('max_file_uploads'), dol_escape_htmltag($perFile), dol_escape_htmltag(ini_get('post_max_size'))).'</div>';
}

// Queue state: refresh the list by itself while invoices are being analysed.
$pending = ($counts[ImportedInvoice::STATUS_QUEUED] ?? 0) + ($counts[ImportedInvoice::STATUS_PROCESSING] ?? 0);
if ($pending > 0 && !$expenseMode) {
	$running = auvorechnungsimport_queue_is_running();
	$cronActive = !$running && auvorechnungsimport_queue_cron_active($db);
	print '<div class="'.($running || $cronActive ? 'info' : 'warning').'">';
	if ($running) {
		print '<span class="fas fa-spinner fa-spin paddingright"></span>'.$langs->trans('AuvoRechnungsimportQueueRunning', $pending);
		// Reload while the worker runs - but not while the user is choosing files.
		print '<script>setTimeout(function () { if (!document.querySelector(\'input[type=file]\') || !document.querySelector(\'input[type=file]\').value) { location.reload(); } }, 5000);</script>';
	} else {
		print $langs->trans($cronActive ? 'AuvoRechnungsimportQueueWaitingCron' : 'AuvoRechnungsimportQueueStopped', $pending);
		if ($user->hasRight('auvorechnungsimport', 'imports', 'write')) {
			print ' '.auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'], 'startqueue', $langs->trans('AuvoRechnungsimportQueueStartBtn'), 'button smallpaddingimp', array('mode' => $mode));
		}
	}
	print '</div>';
}

$toReview = $countOf(ImportedInvoice::STATUS_NEEDS_REVIEW.','.ImportedInvoice::STATUS_MATCHED);
if ($toReview > 0 && !$expenseMode) {
	print '<div class="marginbottomonly"><a class="button" href="'.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.auvorechnungsimport_next_to_review($db, 0).'">'.$langs->trans('AuvoRechnungsimportReviewNextBtn', $toReview).'</a></div>';
}
$spamToReview = $counts[ImportedInvoice::STATUS_SPAM_REVIEW] ?? 0;
if ($spamToReview > 0 && !$expenseMode) {
	print '<div class="marginbottomonly"><a class="button buttonDelete" href="'.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.auvorechnungsimport_next_to_review($db, 0, true).'">'.$langs->trans('AuvoRechnungsimportReviewSpamBtn', $spamToReview).'</a></div>';
}

if ($mode === 'upload') {
	// Upload view: form and queue state only
	llxFooter();
	$db->close();
	exit;
}

$searchId = GETPOSTINT('search_id');
$searchUserCreat = GETPOSTINT('search_user_creat');
$searchUserModif = GETPOSTINT('search_user_modif');
$searchRef = trim((string) GETPOST('search_ref', 'alphanohtml'));
$searchFilename = trim((string) GETPOST('search_filename', 'restricthtml'));
// Date ranges from Dolibarr's date pickers: <name>day, <name>month, <name>year.
$dateRange = function ($name, $endOfDay) {
	return dol_mktime($endOfDay ? 23 : 0, $endOfDay ? 59 : 0, $endOfDay ? 59 : 0, GETPOSTINT($name.'month'), GETPOSTINT($name.'day'), GETPOSTINT($name.'year'));
};
$searchDates = array();
foreach (array('date_creation', 'invoice_date', 'due_date') as $dateField) {
	$searchDates[$dateField] = array('start' => $dateRange('search_'.$dateField.'_start', false), 'end' => $dateRange('search_'.$dateField.'_end', true));
}
$searchMethod = trim((string) GETPOST('search_method', 'alphanohtml'));
$searchSupplier = trim((string) GETPOST('search_supplier', 'restricthtml'));
$searchInvoiceRef = trim((string) GETPOST('search_invoice_ref', 'restricthtml'));
$searchAmount = trim((string) GETPOST('search_amount', 'alphanohtml'));
$filterStatuses = array_values(array_filter(array_map('intval', (array) GETPOST('filter_status', 'array')), function ($status) {
	return $status >= 0;
}));
$searchSource = GETPOST('search_source', 'alpha');
// With expense receipts on, receipts at an employee are listed greyed out; this filter hides them.
$hideReceipts = !$expenseMode && auvorechnungsimport_expense_enabled() && GETPOSTINT('hide_receipts') === 1;
// "Remove filters" button of the search row.
if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	$searchId = $searchUserCreat = $searchUserModif = 0;
	$searchRef = $searchFilename = $searchMethod = $searchSupplier = $searchInvoiceRef = $searchAmount = $searchSource = '';
	$filterStatuses = array();
	$hideReceipts = false;
	foreach ($searchDates as $dateField => $range) $searchDates[$dateField] = array('start' => '', 'end' => '');
}

// Columns: each user shows or hides them with Dolibarr's column menu (saved per user in MAIN_SELECTEDFIELDS_<contextpage>).
$contextpage = $expenseMode ? 'auvorechnungsimportexpenselist' : 'auvorechnungsimportlist';
$arrayfields = array(
	't.rowid' => array('label' => 'ID', 'checked' => 1, 'position' => 5),
	't.ref' => array('label' => 'Ref', 'checked' => 0, 'position' => 10),
	't.original_filename' => array('label' => 'AuvoRechnungsimportOriginalFilename', 'checked' => 0, 'position' => 20),
	't.date_creation' => array('label' => 'DateCreation', 'checked' => 0, 'position' => 30),
	't.tms' => array('label' => 'DateModificationShort', 'checked' => 1, 'position' => 35),
	't.extraction_method' => array('label' => 'AuvoRechnungsimportExtractionMethod', 'checked' => 0, 'position' => 40),
	't.source' => array('label' => 'AuvoRechnungsimportSource', 'checked' => 0, 'position' => 50),
	's.nom' => array('label' => 'Supplier', 'checked' => 1, 'position' => 60),
	't.supplier_match_confidence' => array('label' => 'AuvoRechnungsimportMatchConfidence', 'checked' => 0, 'position' => 65),
	'invoice_ref' => array('label' => 'RefSupplier', 'checked' => 1, 'position' => 70),
	'invoice_date' => array('label' => 'DateInvoice', 'checked' => 1, 'position' => 72),
	'due_date' => array('label' => 'DateDue', 'checked' => 1, 'position' => 74),
	'amount_ttc' => array('label' => 'AmountTTC', 'checked' => 1, 'position' => 80),
	'lines' => array('label' => 'AuvoRechnungsimportLinesCol', 'checked' => 1, 'position' => 90),
	'f.ref' => array('label' => 'AuvoRechnungsimportSupplierInvoiceCol', 'checked' => 1, 'position' => 95),
	't.fk_user_creat' => array('label' => 'UserAuthor', 'checked' => 0, 'position' => 110),
	't.fk_user_modif' => array('label' => 'UserModif', 'checked' => 0, 'position' => 115),
	't.reminder_count' => array('label' => 'AuvoRechnungsimportReminderCountCol', 'checked' => 0, 'position' => 120),
	't.last_reminder' => array('label' => 'AuvoRechnungsimportLastReminderCol', 'checked' => 0, 'position' => 125),
	't.status' => array('label' => 'Status', 'checked' => 1, 'position' => 200),
);
if ($expenseMode) {
	// An employee sees issuer, date, amount and status; invoice-import details stay hidden by default.
	foreach ($arrayfields as $key => $field) {
		$arrayfields[$key]['checked'] = in_array($key, array('t.rowid', 't.tms', 's.nom', 'invoice_date', 'amount_ttc', 't.original_filename', 't.status'), true) ? 1 : 0;
	}
	unset($arrayfields['f.ref'], $arrayfields['t.reminder_count'], $arrayfields['t.last_reminder'], $arrayfields['t.supplier_match_confidence']);
	$arrayfields['s.nom']['label'] = 'AuvoRechnungsimportIssuer';
}
$arrayfields = dol_sort_array($arrayfields, 'position');
// Saving the column choice changes a user setting: only from the list form (POST, token checked by Dolibarr).
if ($_SERVER['REQUEST_METHOD'] === 'POST') include DOL_DOCUMENT_ROOT.'/core/actions_changeselectedfields.inc.php';
// Filter buttons and column menu sit left or right, as set in Dolibarr (MAIN_CHECKBOX_LEFT_COLUMN).
$selectorLeft = !empty($conf->main_checkbox_left_column);
$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $contextpage, $selectorLeft); // also applies the user's choice to $arrayfields
$shown = function ($key) use (&$arrayfields) {
	return !empty($arrayfields[$key]['checked']);
};
$nbColumns = 1;
foreach ($arrayfields as $field) if (!empty($field['checked'])) $nbColumns++;

// A filter of a hidden column is not shown, so it does not apply either.
$hiddenFilters = array(
	't.rowid' => function () use (&$searchId) { $searchId = 0; },
	't.ref' => function () use (&$searchRef) { $searchRef = ''; },
	't.original_filename' => function () use (&$searchFilename) { $searchFilename = ''; },
	't.date_creation' => function () use (&$searchDates) { $searchDates['date_creation'] = array('start' => '', 'end' => ''); },
	't.extraction_method' => function () use (&$searchMethod) { $searchMethod = ''; },
	't.source' => function () use (&$searchSource) { $searchSource = ''; },
	's.nom' => function () use (&$searchSupplier) { $searchSupplier = ''; },
	'invoice_ref' => function () use (&$searchInvoiceRef) { $searchInvoiceRef = ''; },
	'invoice_date' => function () use (&$searchDates) { $searchDates['invoice_date'] = array('start' => '', 'end' => ''); },
	'due_date' => function () use (&$searchDates) { $searchDates['due_date'] = array('start' => '', 'end' => ''); },
	'amount_ttc' => function () use (&$searchAmount) { $searchAmount = ''; },
	't.fk_user_creat' => function () use (&$searchUserCreat) { $searchUserCreat = 0; },
	't.fk_user_modif' => function () use (&$searchUserModif) { $searchUserModif = 0; },
	't.status' => function () use (&$filterStatuses) { $filterStatuses = array(); },
);
foreach ($hiddenFilters as $key => $clear) if (!$shown($key)) $clear();

$limit = GETPOSTINT('limit') ?: (int) $conf->liste_limit;
$page = max(0, GETPOSTINT('page'));
$offset = $page * $limit;
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = strtoupper(GETPOST('sortorder', 'aZ09'));
$sortorder = in_array($sortorder, array('ASC', 'DESC'), true) ? $sortorder : 'DESC';
$sortExpressions = array(
	't.rowid' => 't.rowid',
	't.ref' => 't.ref',
	't.original_filename' => 't.original_filename',
	't.date_creation' => 't.date_creation',
	't.extraction_method' => 't.extraction_method',
	't.source' => 't.source',
	's.nom' => 's.nom',
	't.fk_soc' => 't.fk_soc',
	't.status' => 't.status',
	't.tms' => 't.tms',
	'f.ref' => 'f.ref',
	't.supplier_match_confidence' => 't.supplier_match_confidence',
	't.reminder_count' => 't.reminder_count',
	't.last_reminder' => 't.last_reminder',
);
$jsonSortExpressions = array();
if (in_array(strtolower((string) $db->type), array('mysqli', 'mysql'), true)) {
	$jsonSortExpressions = array(
		'invoice_ref' => "CASE WHEN JSON_VALID(t.extracted_data) THEN JSON_UNQUOTE(JSON_EXTRACT(t.extracted_data, '$.invoice_ref')) ELSE '' END",
		'amount_ttc' => "CASE WHEN JSON_VALID(t.extracted_data) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(t.extracted_data, '$.amount_ttc')) AS DECIMAL(24,8)) ELSE NULL END",
		'invoice_date' => "CASE WHEN JSON_VALID(t.extracted_data) THEN NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(t.extracted_data, '$.invoice_date')), 'null'), '') ELSE NULL END",
		'due_date' => "CASE WHEN JSON_VALID(t.extracted_data) THEN NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(t.extracted_data, '$.due_date')), 'null'), '') ELSE NULL END",
		'supplier_name' => "CASE WHEN JSON_VALID(t.extracted_data) THEN NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(t.extracted_data, '$.supplier_name')), 'null'), '') ELSE NULL END",
		'duplicate_invoice_id' => "CASE WHEN JSON_VALID(t.extracted_data) THEN CAST(JSON_EXTRACT(t.extracted_data, '$.duplicate_confirmation.duplicate_of_supplier_invoice_id') AS SIGNED) ELSE NULL END",
		'duplicate_import_id' => "CASE WHEN JSON_VALID(t.extracted_data) THEN CAST(JSON_EXTRACT(t.extracted_data, '$.duplicate_confirmation.duplicate_of_import_id') AS SIGNED) ELSE NULL END",
	);
} elseif (in_array(strtolower((string) $db->type), array('pgsql', 'postgresql'), true)) {
	$jsonSortExpressions = array(
		'invoice_ref' => "t.extracted_data::jsonb ->> 'invoice_ref'",
		'amount_ttc' => "NULLIF(t.extracted_data::jsonb ->> 'amount_ttc', '')::numeric",
		'invoice_date' => "NULLIF(t.extracted_data::jsonb ->> 'invoice_date', '')",
		'due_date' => "NULLIF(t.extracted_data::jsonb ->> 'due_date', '')",
		'supplier_name' => "NULLIF(t.extracted_data::jsonb ->> 'supplier_name', '')",
		'duplicate_invoice_id' => "NULLIF(t.extracted_data::jsonb -> 'duplicate_confirmation' ->> 'duplicate_of_supplier_invoice_id', '')::integer",
		'duplicate_import_id' => "NULLIF(t.extracted_data::jsonb -> 'duplicate_confirmation' ->> 'duplicate_of_import_id', '')::integer",
	);
}
$sortExpressions += $jsonSortExpressions;
// The supplier column shows the recognized name while no supplier is assigned: sort and search by it too.
$recognizedSupplierSql = $jsonSortExpressions['supplier_name'] ?? '';
unset($sortExpressions['supplier_name'], $sortExpressions['duplicate_invoice_id'], $sortExpressions['duplicate_import_id']);
if ($recognizedSupplierSql !== '') $sortExpressions['s.nom'] = 'COALESCE(s.nom, '.$recognizedSupplierSql.')';
if (!isset($sortExpressions[$sortfield])) $sortfield = 't.tms'; // last change first (DESC by default)

$where = array('t.entity IN ('.getEntity('importedinvoice').')');
if ($expenseMode) $where[] = auvorechnungsimport_own_expense_sql($db, (int) $user->id, 't.');
// Receipts forwarded to an employee stay in the list of the invoice import, greyed out, so they do not disappear (#29).
elseif ((!auvorechnungsimport_expense_enabled() || $hideReceipts) && auvorechnungsimport_invoice_doc_type_sql($db, 't.') !== '') $where[] = auvorechnungsimport_invoice_doc_type_sql($db, 't.');
if ($searchStatus !== '') $where[] = 't.status IN ('.$db->sanitize($searchStatus).')';
if ($filterStatuses) $where[] = 't.status IN ('.implode(',', $filterStatuses).')';
if ($searchId > 0) $where[] = 't.rowid = '.((int) $searchId);
if ($searchUserCreat > 0) $where[] = 't.fk_user_creat = '.((int) $searchUserCreat);
if ($searchUserModif > 0) $where[] = 't.fk_user_modif = '.((int) $searchUserModif);
if ($searchRef !== '') $where[] = "t.ref LIKE '%".$db->escape($db->escapeforlike($searchRef))."%'";
if ($searchFilename !== '') $where[] = "t.original_filename LIKE '%".$db->escape($db->escapeforlike($searchFilename))."%'";
if ($searchDates['date_creation']['start']) $where[] = "t.date_creation >= '".$db->idate($searchDates['date_creation']['start'])."'";
if ($searchDates['date_creation']['end']) $where[] = "t.date_creation <= '".$db->idate($searchDates['date_creation']['end'])."'";
// Invoice and due date are stored as YYYY-MM-DD in the recognized data, so they compare as text (MySQL/MariaDB and PostgreSQL).
foreach (array('invoice_date', 'due_date') as $dateField) {
	if (!isset($jsonSortExpressions[$dateField])) continue;
	if ($searchDates[$dateField]['start']) $where[] = $jsonSortExpressions[$dateField]." >= '".dol_print_date($searchDates[$dateField]['start'], '%Y-%m-%d')."'";
	if ($searchDates[$dateField]['end']) $where[] = $jsonSortExpressions[$dateField]." <= '".dol_print_date($searchDates[$dateField]['end'], '%Y-%m-%d')."'";
}
if ($searchMethod !== '') $where[] = "t.extraction_method LIKE '%".$db->escape($db->escapeforlike($searchMethod))."%'";
if ($searchSupplier !== '') {
	// The supplier of the import, or the recognized name while no supplier is assigned (shown as text in the list).
	$supplierFilter = "s.nom LIKE '%".$db->escape($db->escapeforlike($searchSupplier))."%'";
	$needle = $db->escape($db->escapeforlike($searchSupplier));
	if ($recognizedSupplierSql !== '') {
		$supplierFilter .= " OR ((t.fk_soc IS NULL OR t.fk_soc <= 0) AND ".$recognizedSupplierSql." LIKE '%".$needle."%')";
		// A duplicate that was never analysed shows the supplier of its original: find it by that name too.
		$originSupplier = function ($table, $entityElement, $idSql) use ($db, $needle) {
			return "EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX.$table." as o INNER JOIN ".MAIN_DB_PREFIX."societe as so ON so.rowid = o.fk_soc AND so.entity IN (".getEntity('societe').")"
				." WHERE o.rowid = ".$idSql." AND o.entity IN (".getEntity($entityElement).") AND so.nom LIKE '%".$needle."%')";
		};
		$supplierFilter .= " OR ((t.fk_soc IS NULL OR t.fk_soc <= 0) AND ".$recognizedSupplierSql." IS NULL AND (".$originSupplier('facture_fourn', 'supplier_invoice', $jsonSortExpressions['duplicate_invoice_id'])." OR ".$originSupplier('auvorechnungsimport_importedinvoice', 'importedinvoice', $jsonSortExpressions['duplicate_import_id'])."))";
	} else {
		// Without JSON functions: the name right after its key, in both slash spellings (\/ until the review is saved).
		$supplierFilter .= " OR ((t.fk_soc IS NULL OR t.fk_soc <= 0) AND (t.extracted_data LIKE '%\"supplier_name\":\"".$needle."%' OR t.extracted_data LIKE '%\"supplier_name\":\"".$db->escape($db->escapeforlike(str_replace('/', '\\/', $searchSupplier)))."%'))";
	}
	if (ctype_digit($searchSupplier)) $supplierFilter .= ' OR t.fk_soc = '.((int) $searchSupplier);
	$where[] = '('.$supplierFilter.')';
}
if ($searchInvoiceRef !== '') {
	// A slash is stored escaped (RE\/2026) until the review is saved, unescaped afterwards: search both spellings.
	$refConditions = array("t.extracted_data LIKE '%\"invoice_ref\":\"%".$db->escape($db->escapeforlike($searchInvoiceRef))."%'");
	if (strpos($searchInvoiceRef, '/') !== false) {
		$refConditions[] = "t.extracted_data LIKE '%\"invoice_ref\":\"%".$db->escape($db->escapeforlike(str_replace('/', '\\/', $searchInvoiceRef)))."%'";
	}
	$where[] = '('.implode(' OR ', $refConditions).')';
}
if ($searchAmount !== '') {
	$amountNeedle = str_replace(',', '.', $searchAmount);
	if (is_numeric($amountNeedle)) $amountNeedle = rtrim(rtrim(sprintf('%.8F', (float) $amountNeedle), '0'), '.');
	$where[] = "t.extracted_data LIKE '%\"amount_ttc\":%".$db->escape($db->escapeforlike($amountNeedle))."%'";
}
if (in_array($searchSource, array('manual', 'emailcollector', 'upload', 'unknown'), true)) $where[] = "t.source = '".$db->escape($searchSource)."'";
$whereSql = implode(' AND ', $where);

$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice as t";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = t.fk_soc AND s.entity IN (".getEntity('societe').")";
$sql .= " WHERE ".$whereSql;
$resql = $db->query($sql);
$total = 0;
if ($resql && ($count = $db->fetch_object($resql))) $total = (int) $count->nb;
$num = min($limit, max(0, $total - $offset));

$param = '';
foreach (array('mode' => $mode, 'search_status' => $searchStatus, 'search_id' => $searchId ?: '', 'search_user_creat' => $searchUserCreat ?: '', 'search_user_modif' => $searchUserModif ?: '', 'search_ref' => $searchRef, 'search_filename' => $searchFilename, 'search_method' => $searchMethod, 'search_supplier' => $searchSupplier, 'search_invoice_ref' => $searchInvoiceRef, 'search_amount' => $searchAmount, 'search_source' => $searchSource) as $key => $value) {
	if ($value !== '' && $value !== null) $param .= '&'.$key.'='.urlencode((string) $value);
}
foreach ($filterStatuses as $status) $param .= '&filter_status[]='.((int) $status);
if ($hideReceipts) $param .= '&hide_receipts=1';
foreach ($searchDates as $dateField => $range) {
	foreach ($range as $edge => $date) {
		if (!$date) continue;
		$param .= '&search_'.$dateField.'_'.$edge.'day='.((int) dol_print_date($date, '%d')).'&search_'.$dateField.'_'.$edge.'month='.((int) dol_print_date($date, '%m')).'&search_'.$dateField.'_'.$edge.'year='.((int) dol_print_date($date, '%Y'));
	}
}

$statusOptions = array(
	(string) ImportedInvoice::STATUS_QUEUED => $langs->trans('AuvoRechnungsimportStatusQueued'),
	(string) ImportedInvoice::STATUS_SPAM_REVIEW => $langs->trans('AuvoRechnungsimportStatusSpamReview'),
	(string) ImportedInvoice::STATUS_DUPLICATE => $langs->trans('AuvoRechnungsimportStatusDuplicate'),
	(string) ImportedInvoice::STATUS_SPAM_CONFIRMED => $langs->trans('AuvoRechnungsimportStatusSpamConfirmed'),
	(string) ImportedInvoice::STATUS_REJECTED => $langs->trans('AuvoRechnungsimportStatusRejected'),
	(string) ImportedInvoice::STATUS_PROCESSING => $langs->trans('AuvoRechnungsimportStatusProcessing'),
	(string) ImportedInvoice::STATUS_NEEDS_REVIEW => $langs->trans('AuvoRechnungsimportStatusNeedsReview'),
	(string) ImportedInvoice::STATUS_MATCHED => $langs->trans('AuvoRechnungsimportStatusMatched'),
	(string) ImportedInvoice::STATUS_IMPORTED => $langs->trans('AuvoRechnungsimportStatusImported'),
	(string) ImportedInvoice::STATUS_ERROR => $langs->trans('AuvoRechnungsimportStatusError'),
);
$sourceLabels = array('manual' => 'AuvoRechnungsimportSourceManual', 'emailcollector' => 'AuvoRechnungsimportSourceEmail', 'upload' => 'AuvoRechnungsimportSourceUpload', 'unknown' => 'AuvoRechnungsimportSourceUnknown');
print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" id="searchFormList">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="mode" value="'.dol_escape_htmltag($mode).'">';
print '<input type="hidden" name="search_status" value="'.dol_escape_htmltag($searchStatus).'">';
print '<input type="hidden" name="sortfield" value="'.dol_escape_htmltag($sortfield).'">';
print '<input type="hidden" name="sortorder" value="'.dol_escape_htmltag($sortorder).'">';
print '<input type="hidden" name="page" value="0">';
// Eye button: show or hide receipts at an employee (keeps the other filters).
$receiptToggle = '';
if (!$expenseMode && auvorechnungsimport_expense_enabled()) {
	if ($hideReceipts) print '<input type="hidden" name="hide_receipts" value="1">';
	$toggleParam = $hideReceipts ? str_replace('&hide_receipts=1', '', $param) : $param.'&hide_receipts=1';
	$receiptToggle = dolGetButtonTitle($langs->trans($hideReceipts ? 'AuvoRechnungsimportShowReceipts' : 'AuvoRechnungsimportHideReceipts'), '', 'fa fa-eye'.($hideReceipts ? '-slash' : ''), $_SERVER['PHP_SELF'].'?'.ltrim($toggleParam.'&sortfield='.urlencode($sortfield).'&sortorder='.urlencode($sortorder), '&'), '', $hideReceipts ? 2 : 1);
}
print_barre_liste($title, $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, '', $num, $total, 'generic', 0, $receiptToggle, '', $limit);
print '<div class="div-table-responsive"><table class="noborder centpercent liste">';

// Search row
$filterButtonsCell = '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons($selectorLeft ? 'left' : '').'</td>';
print '<tr class="liste_titre">';
if ($selectorLeft) print $filterButtonsCell;
if ($shown('t.rowid')) print '<td class="liste_titre"><input class="flat maxwidth50" type="text" name="search_id" value="'.($searchId ?: '').'"></td>';
if ($shown('t.ref')) print '<td class="liste_titre"><input class="flat maxwidth75" type="text" name="search_ref" value="'.dol_escape_htmltag($searchRef).'"></td>';
if ($shown('t.original_filename')) print '<td class="liste_titre"><input class="flat minwidth150" type="text" name="search_filename" value="'.dol_escape_htmltag($searchFilename).'"></td>';
if ($shown('t.date_creation')) print '<td class="liste_titre center"><div class="nowrapfordate">'.$form->selectDate($searchDates['date_creation']['start'] ?: -1, 'search_date_creation_start', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('From')).'</div><div class="nowrapfordate">'.$form->selectDate($searchDates['date_creation']['end'] ?: -1, 'search_date_creation_end', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('to')).'</div></td>';
if ($shown('t.tms')) print '<td class="liste_titre"></td>';
if ($shown('t.extraction_method')) print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="search_method" value="'.dol_escape_htmltag($searchMethod).'"></td>';
if ($shown('t.source')) {
	print '<td class="liste_titre"><select class="flat maxwidth100" name="search_source">';
	print '<option value="">&nbsp;</option>';
	foreach ($sourceLabels as $sourceCode => $sourceLabel) {
		print '<option value="'.$sourceCode.'"'.($searchSource === $sourceCode ? ' selected' : '').'>'.$langs->trans($sourceLabel).'</option>';
	}
	print '</select></td>';
}
if ($shown('s.nom')) print '<td class="liste_titre"><input class="flat minwidth150" type="text" name="search_supplier" value="'.dol_escape_htmltag($searchSupplier).'"></td>';
if ($shown('t.supplier_match_confidence')) print '<td class="liste_titre"></td>';
if ($shown('invoice_ref')) print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="search_invoice_ref" value="'.dol_escape_htmltag($searchInvoiceRef).'"></td>';
if ($shown('invoice_date')) print '<td class="liste_titre center"><div class="nowrapfordate">'.$form->selectDate($searchDates['invoice_date']['start'] ?: -1, 'search_invoice_date_start', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('From')).'</div><div class="nowrapfordate">'.$form->selectDate($searchDates['invoice_date']['end'] ?: -1, 'search_invoice_date_end', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('to')).'</div></td>';
if ($shown('due_date')) print '<td class="liste_titre center"><div class="nowrapfordate">'.$form->selectDate($searchDates['due_date']['start'] ?: -1, 'search_due_date_start', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('From')).'</div><div class="nowrapfordate">'.$form->selectDate($searchDates['due_date']['end'] ?: -1, 'search_due_date_end', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('to')).'</div></td>';
if ($shown('amount_ttc')) print '<td class="liste_titre right"><input class="flat maxwidth100" type="text" name="search_amount" value="'.dol_escape_htmltag($searchAmount).'"></td>';
if ($shown('lines')) print '<td class="liste_titre"></td>';
if ($shown('f.ref')) print '<td class="liste_titre"></td>';
foreach (array('t.fk_user_creat' => array('search_user_creat', $searchUserCreat, 'fk_user_creat'), 't.fk_user_modif' => array('search_user_modif', $searchUserModif, 'fk_user_modif')) as $key => $userFilter) {
	if (!$shown($key)) continue;
	// Only users who created or changed an import (array(-1) when none: an empty or falsy list means all users).
	$userIds = array();
	$resql = $db->query("SELECT DISTINCT ".$userFilter[2]." as uid FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE entity IN (".getEntity('importedinvoice').") AND ".$userFilter[2]." > 0");
	while ($resql && ($obj = $db->fetch_object($resql))) $userIds[] = (int) $obj->uid;
	print '<td class="liste_titre">'.$form->select_dolusers($userFilter[1] ?: '', $userFilter[0], 1, null, 0, $userIds ?: array(-1), '', '0', 0, 0, '', 0, '', 'maxwidth150').'</td>';
}
foreach (array('t.reminder_count', 't.last_reminder') as $key) if ($shown($key)) print '<td class="liste_titre"></td>';
if ($shown('t.status')) {
	print '<td class="liste_titre">'.Form::multiselectarray('filter_status', $statusOptions, array_map('strval', $filterStatuses), 0, 0, 'maxwidth150', 0, 0).'</td>';
}
if (!$selectorLeft) print $filterButtonsCell;
print '</tr>';

// Title row
$selectorTitleCell = getTitleFieldOfList($selectedfields, 0, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
print '<tr class="liste_titre">';
if ($selectorLeft) print $selectorTitleCell;
foreach ($arrayfields as $key => $field) {
	if (empty($field['checked'])) continue;
	$cssClass = in_array($key, array('amount_ttc', 't.status'), true) ? 'right ' : (in_array($key, array('lines', 't.reminder_count'), true) ? 'center ' : '');
	print_liste_field_titre($field['label'], $_SERVER['PHP_SELF'], isset($sortExpressions[$key]) ? $key : '', '', $param, '', $sortfield, $sortorder, $cssClass);
}
if (!$selectorLeft) print $selectorTitleCell;
print '</tr>';

// A supplier for the list from its columns in a query row (no fetch per row).
$listSupplier = function ($row, $idColumn) use ($db) {
	$soc = new Societe($db);
	$soc->id = (int) $row->$idColumn;
	$soc->name = (string) $row->soc_name;
	$soc->name_alias = (string) $row->soc_name_alias;
	$soc->status = (int) $row->soc_status;
	$soc->client = (int) $row->soc_client;
	$soc->fournisseur = (int) $row->soc_fournisseur;
	$soc->code_fournisseur = (string) $row->soc_code_fournisseur;
	return $soc;
};
// The supplier comes with the query (one join instead of loading each supplier on its own).
$sql = "SELECT t.*, s.nom as soc_name, s.name_alias as soc_name_alias, s.status as soc_status, s.client as soc_client, s.fournisseur as soc_fournisseur, s.code_fournisseur as soc_code_fournisseur";
$sql .= ", f.ref as fac_ref";
$sql .= " FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice as t";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = t.fk_soc AND s.entity IN (".getEntity('societe').")";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn as f ON f.rowid = t.fk_facture_fourn AND f.entity IN (".getEntity('supplier_invoice').")";
$sql .= " WHERE ".$whereSql." ORDER BY ".$sortExpressions[$sortfield]." ".$sortorder;
$sql .= $db->plimit($limit, $offset);
$resql = $db->query($sql);
$records = array();
$listSuppliers = array();
$listInvoiceRefs = array();
$listReminders = array();
$listExpenseOwners = array();
if ($resql) {
	while ($row = $db->fetch_object($resql)) {
		$rec = new ImportedInvoice($db);
		$rec->setVarsFromFetchObj($row);
		if ((int) $row->fk_soc > 0 && $row->soc_name !== null) {
			$soc = $listSupplier($row, 'fk_soc');
			$listSuppliers[$rec->id] = $soc;
		}
		$listInvoiceRefs[$rec->id] = (string) $row->fac_ref;
		$listReminders[$rec->id] = array('count' => (int) $row->reminder_count, 'last' => $row->last_reminder ? $db->jdate($row->last_reminder) : '');
		$listExpenseOwners[$rec->id] = auvorechnungsimport_normalize_doc_type((string) ($row->doc_type ?? '')) === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE ? (int) ($row->fk_user_expense ?? 0) : 0;
		$records[] = $rec;
	}
}
// A duplicate that was never analysed has no supplier and no recognized name: show the supplier of the existing
// supplier invoice, or of the earlier import, it duplicates (one query each, only for these rows).
$duplicateOf = array('invoice' => array(), 'import' => array());
foreach ($records as $rec) {
	if (isset($listSuppliers[$rec->id]) || trim((string) ($rec->getExtractedData()['supplier_name'] ?? '')) !== '') continue;
	$duplicate = $rec->getExtractedData()['duplicate_confirmation'] ?? array();
	if (!empty($duplicate['duplicate_of_supplier_invoice_id'])) $duplicateOf['invoice'][(int) $duplicate['duplicate_of_supplier_invoice_id']][] = $rec->id;
	elseif (!empty($duplicate['duplicate_of_import_id'])) $duplicateOf['import'][(int) $duplicate['duplicate_of_import_id']][] = $rec->id;
}
foreach (array('invoice' => array('facture_fourn', 'supplier_invoice'), 'import' => array('auvorechnungsimport_importedinvoice', 'importedinvoice')) as $kind => $origin) {
	list($table, $entityElement) = $origin;
	if (!$duplicateOf[$kind]) continue;
	$sql = "SELECT o.rowid as origin_id, s.rowid as soc_id, s.nom as soc_name, s.name_alias as soc_name_alias, s.status as soc_status, s.client as soc_client, s.fournisseur as soc_fournisseur, s.code_fournisseur as soc_code_fournisseur";
	$sql .= " FROM ".MAIN_DB_PREFIX.$table." as o INNER JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = o.fk_soc AND s.entity IN (".getEntity('societe').")";
	$sql .= " WHERE o.rowid IN (".$db->sanitize(implode(',', array_keys($duplicateOf[$kind]))).") AND o.entity IN (".getEntity($entityElement).")";
	$resql = $db->query($sql);
	while ($resql && ($row = $db->fetch_object($resql))) {
		$soc = $listSupplier($row, 'soc_id');
		foreach ($duplicateOf[$kind][(int) $row->origin_id] ?? array() as $recId) $listSuppliers[$recId] = $soc;
	}
}

// Users of the author / last change columns, loaded once each.
$listUserCache = array();
$listUser = function ($userId) use ($db, &$listUserCache) {
	if ($userId <= 0) return '';
	if (!isset($listUserCache[$userId])) {
		$listUserCache[$userId] = '';
		$tmpUser = new User($db);
		if ($tmpUser->fetch($userId) > 0) $listUserCache[$userId] = $tmpUser->getNomUrl(-1);
	}
	return $listUserCache[$userId];
};

if ($records) {
	foreach ($records as $rec) {
		print '<tr class="oddeven'.(!$expenseMode && !empty($listExpenseOwners[$rec->id]) ? ' opacitymedium' : '').'">';
		if ($selectorLeft) print '<td></td>';
		$data = $rec->getExtractedData();
		// An employee opens the receipt itself (the invoice review page is not theirs).
		$receiptUrl = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_file.php', 1).'?id='.((int) $rec->id);
		$receiptPageUrl = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.((int) $rec->id);
		if ($shown('t.rowid') && $expenseMode) print '<td class="nowraponall"><a href="'.$receiptPageUrl.'">'.img_object('', $rec->picto, 'class="paddingright"').((int) $rec->id).'</a></td>';
		elseif ($shown('t.rowid')) print '<td class="nowraponall"><a href="'.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.((int) $rec->id).'">'.img_object('', $rec->picto, 'class="paddingright"').((int) $rec->id).'</a></td>';
		if ($shown('t.ref')) print '<td class="nowraponall">'.$rec->getNomUrl(1).'</td>';
		if ($shown('t.original_filename') && $expenseMode) print '<td class="tdoverflowmax200"><a href="'.$receiptUrl.'" target="_blank" rel="noopener">'.img_mime($rec->original_filename, '', 'paddingright').dol_escape_htmltag($rec->original_filename).'</a></td>';
		elseif ($shown('t.original_filename')) print '<td>'.dol_escape_htmltag($rec->original_filename).'</td>';
		if ($shown('t.date_creation')) print '<td>'.dol_print_date($rec->date_creation, 'dayhour').'</td>';
		if ($shown('t.tms')) print '<td>'.dol_print_date($rec->tms, 'dayhour').'</td>';
		if ($shown('t.extraction_method')) print '<td>'.dol_escape_htmltag($rec->extraction_method).'</td>';
		if ($shown('t.source')) print '<td>'.(isset($sourceLabels[$rec->source]) ? $langs->trans($sourceLabels[$rec->source]) : dol_escape_htmltag($rec->source)).'</td>';
		if ($shown('s.nom')) {
			print '<td>';
			// Assigned supplier with link; else the name recognized on the invoice as plain text, so the issuer is visible.
			$recognizedSupplier = trim((string) ($data['supplier_name'] ?? ''));
			if (isset($listSuppliers[$rec->id]) && $expenseMode) print dol_escape_htmltag($listSuppliers[$rec->id]->name);
			elseif (isset($listSuppliers[$rec->id])) print $listSuppliers[$rec->id]->getNomUrl(1);
			elseif ($recognizedSupplier !== '') print '<span title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportSupplierRecognizedOnly')).'">'.dol_escape_htmltag($recognizedSupplier).'</span>';
			else print '<span class="opacitymedium">'.$langs->trans('AuvoRechnungsimportNoSupplierMatch').'</span>';
			print '</td>';
		}
		if ($shown('t.supplier_match_confidence')) print '<td>'.dol_escape_htmltag((string) $rec->supplier_match_confidence).'</td>';
		if ($shown('invoice_ref')) print '<td>'.dol_escape_htmltag($data['invoice_ref'] ?? '').'</td>';
		foreach (array('invoice_date', 'due_date') as $dateKey) {
			if (!$shown($dateKey)) continue;
			$dateValue = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($data[$dateKey] ?? '')) ? dol_stringtotime($data[$dateKey]) : '';
			print '<td class="nowraponall">'.($dateValue ? dol_print_date($dateValue, 'day', 'gmt') : '').'</td>';
		}
		if ($shown('amount_ttc')) print '<td class="right nowraponall">'.(isset($data['amount_ttc']) && $data['amount_ttc'] !== null ? price($data['amount_ttc']) : '').'</td>';
		if ($shown('lines')) {
			print '<td class="center">';
			if (!empty($data['lines'])) {
				print count($data['lines']);
				if (($data['lines_check'] ?? '') === 'mismatch') print ' '.img_warning($langs->trans('AuvoRechnungsimportLinesSumMismatchShort'));
			}
			print '</td>';
		}
		if ($shown('f.ref')) {
			print '<td class="nowraponall">';
			if ((int) $rec->fk_facture_fourn > 0 && ($listInvoiceRefs[$rec->id] ?? '') !== '') {
				print '<a href="'.DOL_URL_ROOT.'/fourn/facture/card.php?facid='.((int) $rec->fk_facture_fourn).'">'.img_object('', 'supplier_invoice', 'class="paddingright"').dol_escape_htmltag($listInvoiceRefs[$rec->id]).'</a>';
			}
			print '</td>';
		}
		foreach (array('t.fk_user_creat' => 'fk_user_creat', 't.fk_user_modif' => 'fk_user_modif') as $key => $property) {
			if (!$shown($key)) continue;
			print '<td class="tdoverflowmax150">'.$listUser((int) $rec->$property).'</td>';
		}
		if ($shown('t.reminder_count')) print '<td class="center">'.($listReminders[$rec->id]['count'] ?: '').'</td>';
		if ($shown('t.last_reminder')) print '<td>'.dol_print_date($listReminders[$rec->id]['last'], 'dayhour').'</td>';
		if ($shown('t.status')) print '<td class="right">'.(!$expenseMode && !empty($listExpenseOwners[$rec->id]) ? $langs->trans('AuvoRechnungsimportAtEmployee').'<br>'.$listUser($listExpenseOwners[$rec->id]) : $rec->getLibStatut(1)).'</td>';
		if (!$selectorLeft) print '<td></td>';
		print '</tr>';
	}
} else {
	print '<tr><td colspan="'.$nbColumns.'" class="opacitymedium">'.$langs->trans('NoRecordFound').'</td></tr>';
}
print '</table></div></form>';

llxFooter();
