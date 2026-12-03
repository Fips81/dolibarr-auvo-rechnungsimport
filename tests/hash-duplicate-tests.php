<?php

/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * CLI test of the pure helpers of the file-hash duplicate check (hashes, ECM path safety, stored duplicate data).
 * The database lookup itself needs Dolibarr and is not covered here. Run: php tests/hash-duplicate-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_filehash.php';

$checks = 0;

/**
 * @param bool   $condition
 * @param string $message
 * @return void
 */
function check($condition, $message)
{
	global $checks;
	$checks++;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $message\n");
		exit(1);
	}
}

// Hashes of content and of a file agree, and differ for different bytes.
$content = "%PDF-1.4 dummy invoice\n";
$hashes = auvorechnungsimport_content_hashes($content);
check(auvorechnungsimport_is_hex_hash($hashes['sha256'], 64) && auvorechnungsimport_is_hex_hash($hashes['md5'], 32), 'content hashes have the expected format');
$base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'auvo-hash-test-'.getmypid();
@mkdir($base.'/data/documents/sub', 0777, true);
@mkdir($base.'/outside', 0777, true);
$inside = $base.'/data/documents/sub/invoice.pdf';
file_put_contents($inside, $content);
file_put_contents($base.'/outside/secret.pdf', 'other');
check(auvorechnungsimport_file_hashes($inside) === $hashes, 'file hashes equal the content hashes');
check(auvorechnungsimport_content_hashes($content."x") !== $hashes, 'different bytes give different hashes');
check(auvorechnungsimport_file_hashes($base.'/missing.pdf') === null, 'a missing file has no hashes');
check(auvorechnungsimport_file_hashes('') === null, 'an empty path has no hashes');

// Hash format check.
check(!auvorechnungsimport_is_hex_hash('ABC', 64), 'short or upper-case values are not hashes');
check(!auvorechnungsimport_is_hex_hash(str_repeat('g', 32), 32), 'non-hex is not a hash');
check(auvorechnungsimport_is_hex_hash(str_repeat('a', 32), 32), 'a 32-digit hex value is an MD5');

// ECM paths stay inside the data root.
$root = $base.'/data';
check(auvorechnungsimport_ecm_safe_path($root, 'documents/sub', 'invoice.pdf') === realpath($inside), 'a file under the data root is accepted');
check(auvorechnungsimport_ecm_safe_path($root, '/documents/sub/', 'invoice.pdf') === realpath($inside), 'surrounding slashes in the directory are tolerated');
check(auvorechnungsimport_ecm_safe_path($root, '../outside', 'secret.pdf') === '', 'a path leaving the data root is rejected');
check(auvorechnungsimport_ecm_safe_path($root, 'documents/sub', '../../../outside/secret.pdf') === '', 'a file name with ".." is rejected');
check(auvorechnungsimport_ecm_safe_path($root, 'documents/sub', 'nothere.pdf') === '', 'a missing file is rejected');
check(auvorechnungsimport_ecm_safe_path($base.'/nope', 'documents', 'invoice.pdf') === '', 'a missing data root is rejected');

// Stored duplicate data.
$importMatch = auvorechnungsimport_hash_duplicate_data(array('source' => 'import', 'id' => 12, 'ref' => 'AVR-12', 'fk_facture_fourn' => 7), 1700000000);
check($importMatch['reason'] === 'file_hash' && $importMatch['duplicate_of_import_id'] === 12 && $importMatch['duplicate_of_import_ref'] === 'AVR-12' && $importMatch['duplicate_of_supplier_invoice_id'] === 7, 'import duplicate data');
$ecmMatch = auvorechnungsimport_hash_duplicate_data(array('source' => 'ecm', 'id' => 0, 'ref' => '', 'fk_facture_fourn' => 0, 'ecm_id' => 5, 'filename' => 'a.pdf'), 1700000000);
$ecmWithObject = auvorechnungsimport_hash_duplicate_data(array('source' => 'ecm', 'ecm_id' => 5, 'filename' => 'a.pdf', 'object_type' => 'invoice_supplier', 'object_id' => 9, 'fk_facture_fourn' => 9), 1700000000);
check($ecmWithObject['duplicate_of_ecm_object_type'] === 'invoice_supplier' && $ecmWithObject['duplicate_of_ecm_object_id'] === 9 && $ecmWithObject['duplicate_of_supplier_invoice_id'] === 9, 'ECM duplicate data keeps the attached document');
check($ecmMatch['reason'] === 'ecm_file' && $ecmMatch['duplicate_of_ecm_id'] === 5 && $ecmMatch['duplicate_of_ecm_filename'] === 'a.pdf' && !isset($ecmMatch['duplicate_of_import_id']) && !isset($ecmMatch['duplicate_of_supplier_invoice_id']), 'ECM duplicate data');

// Download target of an ECM file (document.php modulepart and relative file).
check(auvorechnungsimport_ecm_download_target('fournisseur/facture/8/1/SI2611-0012', 'a b.pdf') === array('modulepart' => 'facture_fournisseur', 'file' => '8/1/SI2611-0012/a b.pdf'), 'supplier invoice folder');
check(auvorechnungsimport_ecm_download_target('facture/VK1', 'x.pdf') === array('modulepart' => 'facture', 'file' => 'VK1/x.pdf'), 'customer invoice folder is not mistaken for the supplier one');
check(auvorechnungsimport_ecm_download_target('fournisseur/commande/C1', 'x.pdf')['modulepart'] === 'commande_fournisseur', 'supplier order folder');
check(auvorechnungsimport_ecm_download_target('ecm/Unterlagen/2026', 'x.pdf') === array('modulepart' => 'ecm', 'file' => 'Unterlagen/2026/x.pdf'), 'ECM folder');
check(auvorechnungsimport_ecm_download_target('unknown/place', 'x.pdf') === null, 'an unknown folder has no download target');
check(auvorechnungsimport_ecm_download_target('ecm/../etc', 'x.pdf') === null, 'a path with .. is refused');
check(auvorechnungsimport_ecm_download_target('ecm/a', '../x.pdf') === null, 'a file name with .. is refused');

// ECM directory relative to the data root.
check(auvorechnungsimport_ecm_relative_dir('C:/data/documents', 'C:/data/documents/fournisseur/facture/6/3/SI2610-0023') === 'fournisseur/facture/6/3/SI2610-0023', 'relative ECM directory');
check(auvorechnungsimport_ecm_relative_dir('C:\\data\\documents\\', 'C:\\data\\documents\\fournisseur\\facture') === 'fournisseur/facture', 'Windows separators and a trailing slash in the root');
check(auvorechnungsimport_ecm_relative_dir('/data', '/other/place') === 'other/place', 'a directory outside the root is only trimmed');

// Identity of a match.
check(auvorechnungsimport_duplicate_key(array('id' => 4)) === 'import:4' && auvorechnungsimport_duplicate_key(array('id' => 0, 'ecm_id' => 9)) === 'ecm:9' && auvorechnungsimport_duplicate_key(array()) === '', 'match identity keys');

// Which original is named first.
$withInvoice = array('source' => 'import', 'fk_facture_fourn' => 4);
$ecmWithDoc = array('source' => 'ecm', 'object_type' => 'facture', 'object_id' => 2, 'fk_facture_fourn' => 0);
$plainImport = array('source' => 'import', 'id' => 7, 'fk_facture_fourn' => 0);
$bareEcm = array('source' => 'ecm', 'ecm_id' => 5, 'fk_facture_fourn' => 0);
check(auvorechnungsimport_duplicate_rank($withInvoice) < auvorechnungsimport_duplicate_rank($ecmWithDoc), 'a match with a supplier invoice comes first');
check(auvorechnungsimport_duplicate_rank($ecmWithDoc) < auvorechnungsimport_duplicate_rank($plainImport), 'an ECM file attached to a document beats a plain import');
check(auvorechnungsimport_duplicate_rank($plainImport) < auvorechnungsimport_duplicate_rank($bareEcm), 'a plain import beats a bare ECM file');
check(auvorechnungsimport_duplicate_rank(array('source' => 'ecm', 'fk_facture_fourn' => 9, 'object_type' => 'invoice_supplier')) === 0, 'an ECM file of a supplier invoice ranks first');

// Failed and rejected imports are left out of the comparison, so such a file can be uploaded again.
class ImportedInvoice
{
	const STATUS_PROCESSING = 0;
	const STATUS_NEEDS_REVIEW = 1;
	const STATUS_IMPORTED = 2;
	const STATUS_MATCHED = 3;
	const STATUS_QUEUED = 4;
	const STATUS_SPAM_REVIEW = 5;
	const STATUS_DUPLICATE = 6;
	const STATUS_SPAM_CONFIRMED = 7;
	const STATUS_REJECTED = 8;
	const STATUS_ERROR = 9;
}
define('MAIN_DB_PREFIX', 'llx_');
/**
 * Stub: the entities of an element.
 *
 * @param string $element
 * @return string
 */
function getEntity($element)
{
	return '1';
}
/** Stub of the database: remembers the queries and finds nothing. */
class StubDb
{
	/** @var array<int,string> */
	public $queries = array();
	/**
	 * @param string $value
	 * @return string
	 */
	public function escape($value)
	{
		return $value;
	}
	/**
	 * @param int $limit
	 * @return string
	 */
	public function plimit($limit)
	{
		return ' LIMIT '.$limit;
	}
	/**
	 * @param string $sql
	 * @return bool
	 */
	public function query($sql)
	{
		$this->queries[] = $sql;
		return false;
	}
}
/**
 * Stub: a module setting; unset, so the default (checks on) applies.
 *
 * @param string $name
 * @param int $default
 * @return int
 */
function getDolGlobalInt($name, $default = 0)
{
	return isset($GLOBALS['stubSettings'][$name]) ? (int) $GLOBALS['stubSettings'][$name] : $default;
}
/**
 * Stub: a module setting as text.
 *
 * @param string $name
 * @param string $default
 * @return string
 */
function getDolGlobalString($name, $default = '')
{
	return isset($GLOBALS['stubSettings'][$name]) ? (string) $GLOBALS['stubSettings'][$name] : $default;
}
/**
 * Stub: the ECM module is off here.
 *
 * @param string $module
 * @return bool
 */
function isModEnabled($module)
{
	return false;
}
require_once __DIR__.'/../class/service/fileduplicate.service.php';
$stubDb = new StubDb();
AuvoRechnungsimportFileDuplicateService::findAll($stubDb, str_repeat('a', 64), str_repeat('b', 32));
check(count($stubDb->queries) === 1 && strpos($stubDb->queries[0], 'status NOT IN (8, 9)') !== false, 'by default the import query leaves out rejected (8) and failed (9) imports');
$GLOBALS['stubSettings']['AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES'] = '';
$stubDb = new StubDb();
AuvoRechnungsimportFileDuplicateService::findAll($stubDb, str_repeat('a', 64), str_repeat('b', 32));
check(strpos($stubDb->queries[0], 'NOT IN') === false, 'an empty setting lets every status count');
$GLOBALS['stubSettings']['AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES'] = '6, 8,x,99,6';
$stubDb = new StubDb();
AuvoRechnungsimportFileDuplicateService::findAll($stubDb, str_repeat('a', 64), str_repeat('b', 32));
check(strpos($stubDb->queries[0], 'status NOT IN (6, 8)') !== false, 'the setting decides: duplicates and unknown or repeated values are cleaned');
$GLOBALS['stubSettings']['AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES'] = auvorechnungsimport_status_list_setting_value(array());
$stubDb = new StubDb();
AuvoRechnungsimportFileDuplicateService::findAll($stubDb, str_repeat('a', 64), str_repeat('b', 32));
check(strpos($stubDb->queries[0], 'NOT IN') === false, 'an empty selection, stored as "none" (Dolibarr deletes an empty constant), lets every status count');
check(auvorechnungsimport_status_list_setting_value(array(8, 9)) === '8,9', 'a selection is stored comma separated');
unset($GLOBALS['stubSettings']['AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES']);
check(auvorechnungsimport_parse_status_list(array('9', 8, '9', 'a'), array(8, 9)) === array(9, 8), 'a posted array is read the same way');
check(strpos($stubDb->queries[0], "file_hash = '".str_repeat('a', 64)."'") !== false, 'the import query still compares the hash');

// Clean up.
@unlink($inside);
@unlink($base.'/outside/secret.pdf');
@rmdir($base.'/data/documents/sub');
@rmdir($base.'/data/documents');
@rmdir($base.'/data');
@rmdir($base.'/outside');
@rmdir($base);

echo "OK: $checks hash duplicate checks passed.\n";
