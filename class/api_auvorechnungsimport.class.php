<?php

/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

use Luracast\Restler\RestException;

require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
require_once dirname(__DIR__).'/class/importedinvoice.class.php';
require_once dirname(__DIR__).'/core/lib/auvorechnungsimport_apiupload.php';
require_once dirname(__DIR__).'/core/lib/auvorechnungsimport_apimodel.php';
require_once dirname(__DIR__).'/core/lib/auvorechnungsimport_apiaccess.php';
require_once dirname(__DIR__).'/core/lib/auvorechnungsimport.lib.php';

/**
 * REST API of the invoice import: hand in an invoice, follow its analysis, delete the import (rights as in the user interface).
 *
 * @access protected
 * @class  DolibarrApiAccess {@requires user,external}
 */
class Auvorechnungsimport extends DolibarrApi
{
	/** @var array<int,string> Status values and their codes in the API */
	private static $statusCodes = array(
		ImportedInvoice::STATUS_PROCESSING => 'processing',
		ImportedInvoice::STATUS_NEEDS_REVIEW => 'needs_review',
		ImportedInvoice::STATUS_IMPORTED => 'imported',
		ImportedInvoice::STATUS_MATCHED => 'matched',
		ImportedInvoice::STATUS_QUEUED => 'queued',
		ImportedInvoice::STATUS_SPAM_REVIEW => 'spam_review',
		ImportedInvoice::STATUS_DUPLICATE => 'duplicate',
		ImportedInvoice::STATUS_SPAM_CONFIRMED => 'spam_confirmed',
		ImportedInvoice::STATUS_REJECTED => 'rejected',
		ImportedInvoice::STATUS_ERROR => 'error',
	);

	/**
	 * Constructor
	 */
	public function __construct()
	{
		global $db;
		$this->db = $db;
	}

	/**
	 * Hand in an invoice (PDF or XML): stored and queued for the analysis; follow it with GET imports/{id}.
	 *
	 * Test sample: { "filename": "rechnung.pdf", "filecontent": "JVBERi0xLjQK..." }
	 *
	 * @url POST imports
	 *
	 * @param string $filename    Name of the file, with the extension .pdf or .xml
	 * @param string $filecontent Content of the file, base64 encoded (up to 20 MB)
	 * @return array
	 * @phan-return array{id:int,status:string,queue_started:bool}
	 * @phpstan-return array{id:int,status:string,queue_started:bool}
	 *
	 * @throws RestException 400 The file is not acceptable
	 * @throws RestException 403 A right of the module is missing (the message names it)
	 * @throws RestException 409 The same file is already there (the message says where)
	 * @throws RestException 500 System error
	 */
	public function postImport($filename, $filecontent)
	{
		global $conf;

		$this->access('upload');
		$ownOnly = $this->access('read'); // upload implies read; true for a caller who may see only his own imports
		$check = auvorechnungsimport_api_check_upload($filename, $filecontent);
		if (!$check['ok']) {
			throw new RestException(400, 'File not accepted ('.$check['error'].'): a PDF or XML file up to 20 MB, sent as base64, is expected');
		}

		// Same bytes as an earlier import or an ECM file: not stored again, the error says where it is (as in the user interface).
		$hashes = auvorechnungsimport_content_hashes($check['content']);
		$matches = AuvoRechnungsimportFileDuplicateService::findAll($this->db, $hashes['sha256'], $hashes['md5']);
		if ($matches) {
			// The details become fields of "error" in the answer
			$found = array_values(array_unique(array_map('auvorechnungsimport_api_describe_duplicate', $matches), SORT_REGULAR));
			if ($ownOnly) {
				// Only his own imports are named (other imports are "not found" for him as well), the rest without details.
				$found = auvorechnungsimport_api_limit_duplicates($found, $this->ownImportIds($found));
			} else {
				// Links: url = card, file = the call that returns the document (this API, same key)
				foreach ($found as &$entry) {
					if ($entry['type'] === 'import') {
						$entry['url'] = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 2).'?id='.$entry['id'];
						$entry['file'] = 'GET imports/'.$entry['id'].'/file';
					} elseif ($entry['type'] === 'supplier_invoice') $entry['url'] = DOL_MAIN_URL_ROOT.'/fourn/facture/card.php?id='.$entry['id'];
				}
				unset($entry);
			}
			throw new RestException(409, 'File already exists', array('duplicates' => $found));
		}

		$object = new ImportedInvoice($this->db);
		$object->date_creation = dol_now();
		$object->fk_user_creat = DolibarrApiAccess::$user->id;
		$object->original_filename = $check['name'];
		$object->file_hash = $hashes['sha256'];
		$object->source = 'upload';
		$object->filepath = '';
		$object->status = ImportedInvoice::STATUS_QUEUED;

		$this->db->begin();
		$ok = $object->create(DolibarrApiAccess::$user) > 0;
		$destdir = '';
		if ($ok) {
			$destdir = DOL_DATA_ROOT.'/auvorechnungsimport/'.((int) $object->id);
			$ok = dol_mkdir($destdir) >= 0 && file_put_contents($destdir.'/'.$check['name'], $check['content']) !== false;
		}
		if ($ok) {
			$object->filepath = ((int) $object->id).'/'.$check['name'];
			$ok = $object->update(DolibarrApiAccess::$user) > 0;
		}
		if (!$ok) {
			$this->db->rollback();
			if ($destdir !== '') {
				dol_delete_dir_recursive($destdir);
			}
			throw new RestException(500, 'Error storing the import', array_merge(array($object->error), $object->errors));
		}
		$this->db->commit();

		$started = auvorechnungsimport_queue_start();

		return array('id' => (int) $object->id, 'status' => self::$statusCodes[ImportedInvoice::STATUS_QUEUED], 'queue_started' => (bool) $started);
	}

	/**
	 * Get one import: status and, once analysed, the recognized values.
	 *
	 * @url GET imports/{id}
	 *
	 * @param int    $id         ID of the import
	 * @param string $properties Comma separated properties to return (default: all of the model)
	 * @param int    $full       1 adds "extracted": the internal analysis data (not stable, may change without notice)
	 * @return array
	 * @phan-return array<string,mixed>
	 * @phpstan-return array<string,mixed>
	 *
	 * @throws RestException 400 Unknown property
	 * @throws RestException 403 A right of the module is missing (the message names it)
	 * @throws RestException 404 Not found
	 */
	public function getImport($id, $properties = '', $full = 0)
	{
		$object = $this->loadImport($id, 'read');
		$result = $this->present($object, $properties, array());
		if ((int) $full === 1) {
			$result['extracted'] = $object->getExtractedData();
		}
		return $result;
	}

	/**
	 * The original file of an import, base64 encoded (like the core documents API).
	 *
	 * @url GET imports/{id}/file
	 *
	 * @param int $id ID of the import
	 * @return array
	 * @phan-return array{filename:string,content-type:string,filesize:int,content:string,encoding:string}
	 * @phpstan-return array{filename:string,content-type:string,filesize:int,content:string,encoding:string}
	 *
	 * @throws RestException 403 A right of the module is missing (the message names it)
	 * @throws RestException 404 Not found
	 */
	public function getImportFile($id)
	{
		$object = $this->loadImport($id, 'read');
		$base = realpath(DOL_DATA_ROOT.'/auvorechnungsimport');
		$path = $object->filepath !== '' ? realpath(DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->filepath) : false;
		// Only below the module's folder (the path comes from the database, checked anyway).
		if ($base === false || $path === false || strpos($path, $base.DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
			throw new RestException(404, 'File not found');
		}
		$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		return array(
			'filename' => (string) $object->original_filename,
			'content-type' => $extension === 'xml' ? 'application/xml' : 'application/pdf',
			'filesize' => (int) filesize($path),
			'content' => base64_encode((string) file_get_contents($path)),
			'encoding' => 'base64',
		);
	}

	/**
	 * List imports, newest first.
	 *
	 * @url GET imports
	 *
	 * @param int    $limit  Number of entries (1 to 100)
	 * @param int    $page   Page, starting at 0
	 * @param string $status Only this status code (for example needs_review, error, queued); empty for all
	 * @param string $properties Comma separated properties to return (default: id, filename, status, source, date_creation, supplier_id, supplier_invoice_id, invoice_ref, invoice_date, amount_ttc); see GET imports/{id} for all
	 * @return array
	 * @phan-return array<int,array<string,mixed>>
	 * @phpstan-return array<int,array<string,mixed>>
	 *
	 * @throws RestException 400 Unknown status or property
	 * @throws RestException 403 A right of the module is missing (the message names it)
	 */
	public function listImports($limit = 25, $page = 0, $status = '', $properties = '')
	{
		$ownOnly = $this->access('read');
		$limit = max(1, min(100, (int) $limit));
		$filter = $ownOnly ? 't.fk_user_creat = '.((int) DolibarrApiAccess::$user->id) : '';
		if ($status !== '') {
			$statusValue = array_search((string) $status, self::$statusCodes, true);
			if ($statusValue === false) {
				throw new RestException(400, 'Unknown status, use one of: '.implode(', ', self::$statusCodes));
			}
			$filter .= ($filter !== '' ? ' AND ' : '').'t.status = '.((int) $statusValue);
		}
		// Only supplier invoices (#29).
		$docTypeSql = auvorechnungsimport_invoice_doc_type_sql($this->db, 't.');
		if ($docTypeSql !== '') $filter .= ($filter !== '' ? ' AND ' : '').$docTypeSql;
		$object = new ImportedInvoice($this->db);
		$records = $object->fetchAll('DESC', 't.rowid', $limit, max(0, (int) $page) * $limit, $filter);
		if (!is_array($records)) {
			throw new RestException(500, 'Error reading the imports');
		}
		$list = array();
		foreach ($records as $record) {
			$list[] = $this->present($record, $properties, auvorechnungsimport_api_list_default_properties());
		}
		return $list;
	}

	/**
	 * Delete an import and its file; 409 if the administrator blocked deleting for its status.
	 *
	 * @url DELETE imports/{id}
	 *
	 * @param int $id ID of the import
	 * @return array
	 * @phan-return array{success:array{code:int,message:string}}
	 * @phpstan-return array{success:array{code:int,message:string}}
	 *
	 * @throws RestException 403 A right of the module is missing (the message names it)
	 * @throws RestException 404 Not found
	 * @throws RestException 409 Deleting is blocked for this status
	 * @throws RestException 500 System error
	 */
	public function deleteImport($id)
	{
		$object = $this->loadImport($id, 'delete');
		$filetoremove = DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->filepath;

		// Same rule as in the card.
		$blocked = array_map('intval', array_filter(explode(',', getDolGlobalString('AUVORECHNUNGSIMPORT_DELETE_BLOCKED_STATUSES')), 'strlen'));
		if (in_array((int) $object->status, $blocked, true)) {
			throw new RestException(409, 'Deleting is blocked for imports in this status');
		}

		$result = $object->delete(DolibarrApiAccess::$user);
		if ($result < 0) {
			throw new RestException(500, 'Error deleting the import', array_merge(array($object->error), $object->errors));
		}
		if ($object->filepath !== '' && is_file($filetoremove)) {
			dol_delete_file($filetoremove, 1);
			dol_delete_dir(dirname($filetoremove), 1);
		}
		return array('success' => array('code' => 200, 'message' => 'Import deleted'));
	}

	/**
	 * The import with this ID, if the user may see it.
	 *
	 * @param int $id ID of the import
	 * @param string $action 'read' or 'delete'
	 * @return ImportedInvoice
	 *
	 * @throws RestException 403|404
	 */
	private function loadImport($id, $action)
	{
		$ownOnly = $this->access($action);
		$id = (int) $id;
		$object = new ImportedInvoice($this->db);
		// Another entity, or with the own-imports right an import of someone else, counts as not found.
		if ($id < 1 || $object->fetch($id) <= 0 || !in_array((int) $object->entity, array_map('intval', explode(',', getEntity('importedinvoice'))), true)
			|| ($ownOnly && (int) $object->fk_user_creat !== (int) DolibarrApiAccess::$user->id)) {
			throw new RestException(404, 'Import not found');
		}
		return $object;
	}

	/**
	 * Ids of the imports among the entries that the calling user handed in.
	 *
	 * @param array<int,array<string,mixed>> $entries Entries of the duplicate error
	 * @return array<int,int>
	 */
	private function ownImportIds(array $entries)
	{
		$ids = array();
		foreach ($entries as $entry) {
			if ($entry['type'] === 'import') $ids[] = (int) $entry['id'];
		}
		$own = array();
		if ($ids) {
			$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid IN (".implode(',', $ids).") AND fk_user_creat = ".((int) DolibarrApiAccess::$user->id));
			while ($resql && ($row = $this->db->fetch_object($resql))) $own[] = (int) $row->rowid;
		}
		return $own;
	}

	/**
	 * Checks the module rights of the API user for an action.
	 *
	 * @param string $action 'upload', 'read' or 'delete'
	 * @return bool True if the user may only see the imports he handed in
	 *
	 * @throws RestException 403
	 */
	private function access($action)
	{
		$user = DolibarrApiAccess::$user;
		$access = auvorechnungsimport_api_access(
			$action,
			$user->hasRight('auvorechnungsimport', 'imports', 'read'),
			$user->hasRight('auvorechnungsimport', 'imports', 'write'),
			$user->hasRight('auvorechnungsimport', 'api', 'own')
		);
		if (!$access['allowed']) {
			throw new RestException(403, 'Missing right: Auvorechnungsimport '.$access['missing']);
		}
		return $access['own_only'];
	}

	/**
	 * An import in the fixed model, reduced to the chosen properties; an unknown name is a request error.
	 *
	 * @param ImportedInvoice $object The import
	 * @param string $properties Comma separated names; empty = $default
	 * @param array<int,string> $default Properties for an empty choice (empty array = all)
	 * @return array<string,mixed>
	 *
	 * @throws RestException 400
	 */
	private function present(ImportedInvoice $object, $properties, array $default)
	{
		$status = (int) $object->status;
		$created = $object->date_creation;
		$model = auvorechnungsimport_api_model(array(
			'id' => (int) $object->id,
			'filename' => (string) $object->original_filename,
			'status' => self::$statusCodes[$status] ?? (string) $status,
			'source' => (string) $object->source,
			'date_creation' => $created ? dol_print_date(is_numeric($created) ? (int) $created : $this->db->jdate($created), '%Y-%m-%dT%H:%M:%S', 'gmt') : null,
			'supplier_id' => $object->fk_soc ? (int) $object->fk_soc : null,
			'supplier_invoice_id' => $object->fk_facture_fourn ? (int) $object->fk_facture_fourn : null,
		), $object->getExtractedData());
		$unknown = array();
		$result = auvorechnungsimport_api_select($model, (string) $properties, $default, $unknown);
		if ($unknown) {
			throw new RestException(400, 'Unknown property: '.implode(', ', $unknown).'. Use: '.implode(', ', auvorechnungsimport_api_model_properties()));
		}
		return $result;
	}
}
