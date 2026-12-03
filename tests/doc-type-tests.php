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
 * CLI test of the document type of an import (#29, part 1): invoice is the default, invoice pages and lists only see
 * invoices, and nothing breaks before the doc_type column exists. Run: php tests/doc-type-tests.php
 */

if (!defined('MAIN_DB_PREFIX')) define('MAIN_DB_PREFIX', 'llx_');
require_once __DIR__.'/../core/lib/auvorechnungsimport_doctype.php';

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
		fwrite(STDERR, "FAIL: ".$message."\n");
		exit(1);
	}
}

/**
 * Minimal database stub: the doc_type column exists, rows by id.
 */
class DocTypeTestDb
{
	/** @var array<int,?string> */
	public $rows = array(1 => 'invoice', 2 => 'expense', 3 => null, 4 => 'something');
	/** @var string[] */
	public $queries = array();

	/**
	 * @param string $table
	 * @param string $field
	 * @return array<int,string>
	 */
	public function DDLDescTable($table, $field = '')
	{
		$this->queries[] = 'DESC '.$table.' '.$field;
		return array('doc_type');
	}

	/**
	 * @param mixed $resql
	 * @return int
	 */
	public function num_rows($resql)
	{
		return count($resql);
	}

	/**
	 * @param string $sql
	 * @return array<int,object>|false
	 */
	public function query($sql)
	{
		$this->queries[] = $sql;
		if (!preg_match('/rowid = (\d+)/', $sql, $m) || !array_key_exists((int) $m[1], $this->rows)) return array();
		return array((object) array('doc_type' => $this->rows[(int) $m[1]]));
	}

	/**
	 * @param array<int,object> $resql
	 * @return object|null
	 */
	public function fetch_object(&$resql)
	{
		return array_shift($resql);
	}
}

// Normalizing
check(auvorechnungsimport_normalize_doc_type('expense') === 'expense', 'expense stays expense');
check(auvorechnungsimport_normalize_doc_type('invoice') === 'invoice', 'invoice stays invoice');
foreach (array('', null, 'EXPENSE', 'other', 0) as $value) {
	check(auvorechnungsimport_normalize_doc_type($value) === 'invoice', 'empty or unknown type is an invoice: '.var_export($value, true));
}

// SQL condition for invoice pages and lists
check(auvorechnungsimport_invoice_doc_type_condition(false) === '', 'no condition before the column exists (module not reactivated)');
check(auvorechnungsimport_invoice_doc_type_condition(false, 't.') === '', 'no condition with alias either');
check(auvorechnungsimport_invoice_doc_type_condition(true) === "(doc_type = 'invoice' OR doc_type IS NULL)", 'condition without alias');
check(auvorechnungsimport_invoice_doc_type_condition(true, 't.') === "(t.doc_type = 'invoice' OR t.doc_type IS NULL)", 'condition with alias');

// Database helpers
$db = new DocTypeTestDb();
check(auvorechnungsimport_has_doc_type_column($db), 'column detected');
check(auvorechnungsimport_has_doc_type_column($db) && count(array_filter($db->queries, function ($q) { return strpos($q, 'DESC ') === 0; })) === 1, 'column checked once per request');
check(auvorechnungsimport_invoice_doc_type_sql($db, 't.') === "(t.doc_type = 'invoice' OR t.doc_type IS NULL)", 'invoice filter with column');
check(auvorechnungsimport_import_doc_type($db, 1) === 'invoice', 'stored invoice');
check(auvorechnungsimport_import_doc_type($db, 2) === 'expense', 'stored expense receipt');
check(auvorechnungsimport_import_doc_type($db, 3) === 'invoice', 'NULL is an invoice');
check(auvorechnungsimport_import_doc_type($db, 4) === 'invoice', 'unknown value is an invoice');
check(auvorechnungsimport_import_doc_type($db, 99) === 'invoice', 'missing row is an invoice (the page refuses it anyway)');

// Schema: existing imports become invoices
$update = (string) file_get_contents(__DIR__.'/../sql/update_003.sql');
check(strpos($update, "ADD COLUMN doc_type varchar(16) DEFAULT 'invoice' NOT NULL") !== false, 'update adds doc_type with default invoice');
check(strpos($update, 'ADD COLUMN fk_user_expense integer NULL') !== false, 'update adds fk_user_expense');
check(auvorechnungsimport_own_expense_condition(true, 7, 't.') === "(t.doc_type = 'expense' AND t.fk_user_expense = 7)", 'my receipts: expense receipts of this employee only');
check(auvorechnungsimport_own_expense_condition(false, 7) === '1 = 0', 'my receipts: nothing while the column is missing');
check(auvorechnungsimport_own_expense_condition(true, 0) === '1 = 0', 'my receipts: nothing without a user');

echo "OK: ".$checks." document type checks passed.\n";
