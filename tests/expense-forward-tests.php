<?php
/**
 * Forwarding an import to an employee (#29): when it is refused, and what forward() writes. Needs no Dolibarr and no
 * database (stubs below). Run: php tests/expense-forward-tests.php
 */

define('MAIN_DB_PREFIX', 'llx_');
$stubSettings = array();
function getDolGlobalInt($name, $default = 0)
{
	global $stubSettings;
	return isset($stubSettings[$name]) ? (int) $stubSettings[$name] : (int) $default;
}
function getDolGlobalString($name, $default = '')
{
	global $stubSettings;
	return isset($stubSettings[$name]) ? (string) $stubSettings[$name] : (string) $default;
}
function getEntity($element)
{
	return '1';
}

/** Stub database: answers the employee check and the doc_type column check, records the update. */
class StubDb
{
	public $queries = array();
	public $employeeActive = true;
	public $affected = 1;
	public function query($sql)
	{
		$this->queries[] = $sql;
		return array('sql' => $sql);
	}
	public function num_rows($resql)
	{
		if (strpos($resql['sql'], MAIN_DB_PREFIX.'user ') !== false) return $this->employeeActive ? 1 : 0;
		return $resql['sql'] === 'describe' ? 1 : 0; // the doc_type column exists
	}
	public function fetch_object($resql)
	{
		return (object) array('doc_type' => 'invoice');
	}
	public function DDLDescTable($table, $field)
	{
		return array('sql' => 'describe');
	}
	public function affected_rows($resql)
	{
		return $this->affected;
	}
}
/** Stub of the current user. */
class StubUser
{
	public $id = 5;
	public $canWrite = true;
	public function hasRight($module, $group, $perm)
	{
		return $this->canWrite && $group === 'imports' && $perm === 'write';
	}
}

require_once __DIR__.'/../class/service/expenseforward.service.php';

$failures = 0;
$checks = 0;
function check($condition, $label)
{
	global $failures, $checks;
	$checks++;
	if (!$condition) {
		$failures++;
		echo "FAIL: $label\n";
	}
}

// refusal(): one reason at a time, in a fixed order.
$ok = array(true, true, 'invoice', 1, 0, 7, true);
$call = function (array $args) {
	return call_user_func_array(array('AuvoRechnungsimportExpenseForwardService', 'refusal'), $args);
};
check($call($ok) === '', 'an open invoice import can be forwarded to an active employee');
check($call(array(true, true, '', 3, 0, 7, true)) === '', 'an empty doc type counts as invoice; status matched is fine');
check($call(array(true, true, 'invoice', 9, 0, 7, true)) === '', 'an import with an analysis error can be forwarded');
check($call(array(false, true, 'invoice', 1, 0, 7, true)) === 'AuvoRechnungsimportExpenseDisabled', 'refused while expense receipts are off');
check($call(array(true, false, 'invoice', 1, 0, 7, true)) === 'NotEnoughPermissions', 'refused without the right to edit imports');
check($call(array(true, true, 'expense', 1, 0, 7, true)) === 'AuvoRechnungsimportForwardNotInvoice', 'an expense receipt is not forwarded again');
foreach (array(0, 2, 4, 5, 6, 7, 8) as $status) {
	check($call(array(true, true, 'invoice', $status, 0, 7, true)) === 'AuvoRechnungsimportForwardWrongStatus', "refused in status $status");
}
check($call(array(true, true, 'invoice', 1, 12, 7, true)) === 'AuvoRechnungsimportForwardWrongStatus', 'refused once a supplier invoice was created from it');
check($call(array(true, true, 'invoice', 1, 0, 0, true)) === 'AuvoRechnungsimportForwardNoEmployee', 'refused without an employee');
check($call(array(true, true, 'invoice', 1, 0, 7, false)) === 'AuvoRechnungsimportForwardNoEmployee', 'refused for an inactive or unknown employee');

// forward(): writes doc type, employee and changing user, only while still an open invoice import.
$stubSettings['AUVORECHNUNGSIMPORT_EXPENSE_ENABLED'] = '1';
$import = (object) array('id' => 42, 'status' => 1, 'fk_facture_fourn' => 0);
$db = new StubDb();
$user = new StubUser();
check(AuvoRechnungsimportExpenseForwardService::forward($db, $import, 7, $user) === '', 'forward() succeeds');
$update = end($db->queries);
check(strpos($update, "SET doc_type = 'expense', fk_user_expense = 7, fk_user_modif = 5") !== false, 'the update sets doc type, employee and changing user');
check(strpos($update, 'WHERE rowid = 42') !== false && strpos($update, "(doc_type = 'invoice' OR doc_type IS NULL)") !== false, 'the update only touches this import while it is still an invoice');
check(strpos($update, '(fk_facture_fourn IS NULL OR fk_facture_fourn <= 0)') !== false, 'the update leaves an import with a supplier invoice alone');

$db = new StubDb();
$db->employeeActive = false;
check(AuvoRechnungsimportExpenseForwardService::forward($db, $import, 7, $user) === 'AuvoRechnungsimportForwardNoEmployee', 'forward() refuses an inactive employee');
check(count(array_filter($db->queries, function ($sql) {
	return strpos($sql, 'UPDATE') === 0;
})) === 0, 'nothing is written when refused');

$db = new StubDb();
$db->affected = 0;
check(AuvoRechnungsimportExpenseForwardService::forward($db, $import, 7, $user) === 'AuvoRechnungsimportForwardWrongStatus', 'a concurrent change (no row updated) is reported');

$stubSettings['AUVORECHNUNGSIMPORT_EXPENSE_ENABLED'] = '0';
$db = new StubDb();
check(AuvoRechnungsimportExpenseForwardService::forward($db, $import, 7, $user) === 'AuvoRechnungsimportExpenseDisabled', 'forward() refuses while expense receipts are off');

if ($failures) {
	echo "expense-forward-tests: $failures of $checks checks failed\n";
	exit(1);
}
echo "expense-forward-tests: $checks checks passed\n";
