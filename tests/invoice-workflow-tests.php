<?php
/*
 * Standalone regression checks for AuvoRechnungsimportSupplierInvoiceWorkflowService: the order of
 * draft creation, optional Core validate() and optional supplier order.
 * Core classes and the inner services are replaced by recording stubs, so this
 * checks the orchestration contract (draft, then optional validation, then optional order), not Dolibarr's own validation.
 * Run with: php tests/invoice-workflow-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

/** Shared call log and scenario switches for the stubs below. */
final class WorkflowStubState
{
	/** @var array<int,string> Calls made on the stubs, in order */
	public static $log = array();
	/** @var bool Whether the stubbed draft transaction succeeds */
	public static $createSucceeds = true;
	/** @var int Result of the stubbed Core validate(): 1 = ok, <= 0 = refused */
	public static $validateResult = 1;
	/** @var array<string,mixed> Result of the stubbed order service */
	public static $orderResult = array('success' => true);
	/** @var int Next invoice id to hand out */
	public static $nextId = 1;
	/** @var array<int,int> Stubbed invoice status by id */
	public static $status = array();

	/**
	 * Back to the initial state before each scenario.
	 *
	 * @return void
	 */
	public static function reset()
	{
		self::$log = array();
		self::$createSucceeds = true;
		self::$validateResult = 1;
		self::$orderResult = array('success' => true);
		self::$status = array();
	}
}

class FactureFournisseur
{
	const STATUS_DRAFT = 0;
	const STATUS_VALIDATED = 1;
	/** @var int */
	public $id = 0;
	/** @var int Invoice status (draft or validated) */
	public $statut = self::STATUS_DRAFT;
	/** @var string */
	public $error = '';
	/** @var array<int,string> */
	public $errors = array();

	/**
	 * @param mixed $db
	 */
	public function __construct($db) {}

	/**
	 * @param int $id
	 * @return int 1 if the stubbed invoice exists, 0 otherwise
	 */
	public function fetch($id)
	{
		if (!isset(WorkflowStubState::$status[$id])) return 0;
		$this->id = $id;
		$this->statut = WorkflowStubState::$status[$id];
		return 1;
	}

	/**
	 * @param mixed $user
	 * @return int Core result: 1 on success, <= 0 on failure
	 */
	public function validate($user)
	{
		WorkflowStubState::$log[] = 'validate:'.$this->id;
		if (WorkflowStubState::$validateResult <= 0) {
			$this->error = 'Core refused';
			$this->errors = array('Core refused');
			return WorkflowStubState::$validateResult;
		}
		WorkflowStubState::$status[$this->id] = self::STATUS_VALIDATED;
		$this->statut = self::STATUS_VALIDATED;
		return 1;
	}
}

/** Stub of the draft transaction: commits a draft invoice or reports failure. */
class AuvoRechnungsimportSupplierInvoiceService
{
	/**
	 * @param mixed $db
	 * @param mixed $user
	 * @param mixed $langs
	 */
	public function __construct($db, $user, $langs) {}

	/**
	 * @param AuvoRechnungsimportSupplierInvoiceCommand $command
	 * @return array<string,mixed> success flag and invoice or errors
	 */
	public function create($command)
	{
		WorkflowStubState::$log[] = 'create_draft';
		if (!WorkflowStubState::$createSucceeds) return array('success' => false, 'errors' => array('draft failed'));
		$invoice = new FactureFournisseur(null);
		$invoice->id = WorkflowStubState::$nextId++;
		WorkflowStubState::$status[$invoice->id] = FactureFournisseur::STATUS_DRAFT;
		return array('success' => true, 'invoice' => $invoice);
	}
}

class AuvoRechnungsimportSupplierOrderService
{
	/**
	 * @param mixed $db
	 * @param mixed $user
	 * @param FactureFournisseur $invoice
	 * @return array<string,mixed>
	 */
	public static function create($db, $user, $invoice)
	{
		WorkflowStubState::$log[] = 'order:'.$invoice->id.':status'.$invoice->statut;
		return WorkflowStubState::$orderResult;
	}
}

class AuvoRechnungsimportSupplierInvoiceCommand {}

class StubLangs
{
	/**
	 * @param string $key
	 * @param string $param
	 * @return string
	 */
	public function trans($key, $param = '') { return $key.($param !== '' ? ':'.$param : ''); }
}

require_once __DIR__.'/../class/service/supplierinvoiceworkflow.service.php';

$checks = 0;
/**
 * Count a passed check or stop with the failure.
 *
 * @param bool $condition
 * @param string $label
 * @return void
 */
function check($condition, $label)
{
	global $checks;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $label\n");
		exit(1);
	}
	$checks++;
}

$workflow = new AuvoRechnungsimportSupplierInvoiceWorkflowService(null, null, new StubLangs());
$command = new AuvoRechnungsimportSupplierInvoiceCommand();

// 1. Draft only: no validate(), no order, invoice stays a draft.
WorkflowStubState::reset();
$r = $workflow->create($command, false, false);
check(!empty($r['success']) && !$r['validation_failed'] && $r['order_result'] === null, 'draft: success without validation or order');
check(WorkflowStubState::$log === array('create_draft'), 'draft: validate() is not called');
check((int) $r['invoice']->statut === FactureFournisseur::STATUS_DRAFT, 'draft: invoice remains draft');

// 2. Draft + optional order: the order is created from the draft invoice.
WorkflowStubState::reset();
$r = $workflow->create($command, false, true);
$id = $r['invoice']->id;
check(WorkflowStubState::$log === array('create_draft', 'order:'.$id.':status0'), 'draft+order: order created after draft commit');
check(!empty($r['order_result']['success']), 'draft+order: order result returned');

// 3. Direct validation: validate() runs after the draft commit.
WorkflowStubState::reset();
$r = $workflow->create($command, true, false);
$id = $r['invoice']->id;
check(WorkflowStubState::$log === array('create_draft', 'validate:'.$id), 'validate: Core validate() after draft');
check(!$r['validation_failed'] && (int) $r['invoice']->statut === FactureFournisseur::STATUS_VALIDATED, 'validate: invoice validated');

// 4. Direct validation + order: order only after successful validation, from the validated invoice.
WorkflowStubState::reset();
$r = $workflow->create($command, true, true);
$id = $r['invoice']->id;
check(WorkflowStubState::$log === array('create_draft', 'validate:'.$id, 'order:'.$id.':status1'), 'validate+order: order after validation');

// 5. Failed validation: draft is kept (no rollback), no order is created, error is reported.
WorkflowStubState::reset();
WorkflowStubState::$validateResult = -1;
$r = $workflow->create($command, true, true);
$id = $r['invoice']->id;
check(!empty($r['success']) && $r['validation_failed'], 'failed validation: reported, draft creation still successful');
check(WorkflowStubState::$status[$id] === FactureFournisseur::STATUS_DRAFT, 'failed validation: draft kept');
check(WorkflowStubState::$log === array('create_draft', 'validate:'.$id), 'failed validation: no order created');
check(strpos((string) $r['validation_error'], 'Core refused') !== false && $r['validation_details'] === array('Core refused'), 'failed validation: Core error passed through');

// 6. Failed order: invoice is not rolled back, order failure is returned.
WorkflowStubState::reset();
WorkflowStubState::$orderResult = array('success' => false, 'errors' => array('order failed'));
$r = $workflow->create($command, true, true);
$id = $r['invoice']->id;
check(!empty($r['success']) && WorkflowStubState::$status[$id] === FactureFournisseur::STATUS_VALIDATED, 'failed order: invoice stays validated');
check(empty($r['order_result']['success']), 'failed order: failure returned to caller');

// 7. Failed draft: nothing else runs.
WorkflowStubState::reset();
WorkflowStubState::$createSucceeds = false;
$r = $workflow->create($command, true, true);
check(empty($r['success']) && WorkflowStubState::$log === array('create_draft'), 'failed draft: no validate() and no order');

echo "OK: ".$checks." invoice workflow checks passed.\n";
