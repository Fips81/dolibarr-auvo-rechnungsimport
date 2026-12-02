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
 * CLI test of the supplier code of a new supplier against the numbering module (issue #24), with stand-ins for
 * Dolibarr's modules Leopard (free code), Monkey (generated, fixed pattern) and Elephant (generated from a mask),
 * and of where our customer number at the supplier goes (extrafield, supplier code or nowhere).
 * Needs no Dolibarr: php tests/supplier-code-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_suppliercode.php';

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

/** Stand-in for a numbering module: verif() like Dolibarr's (0 ok, -1 syntax, -2 required, -3 used). */
class StubCodeModule
{
	/** @var int */ public $code_auto;
	/** @var string */ private $pattern;
	/** @var string[] */ private $used;

	/**
	 * @param int      $auto
	 * @param string   $pattern
	 * @param string[] $used
	 */
	public function __construct($auto, $pattern, $used = array())
	{
		$this->code_auto = $auto;
		$this->pattern = $pattern;
		$this->used = $used;
	}

	/**
	 * @param mixed  $db
	 * @param string $code
	 * @param mixed  $soc
	 * @param int    $type
	 * @return int
	 */
	public function verif($db, &$code, $soc, $type)
	{
		$code = strtoupper(trim($code));
		if ($code === '') return -2;
		if (!preg_match($this->pattern, $code)) return -1;
		return in_array($code, $this->used, true) ? -3 : 0;
	}
}

$leopard = new StubCodeModule(0, '/^.+$/', array('K-4711'));
$monkey = new StubCodeModule(1, '/^SU\d{4}-\d{5}$/');
$elephant = new StubCodeModule(1, '/^L\d{5}$/');

// Leopard: free code, our customer number is offered and accepted
check(!auvorechnungsimport_supplier_code_is_auto($leopard), 'Leopard does not generate codes');
check(auvorechnungsimport_supplier_code_prefill($leopard, null, ' 108377 ') === '108377', 'Leopard: customer number is the prefill');
check(auvorechnungsimport_supplier_code_error($leopard, null, '108377') === '', 'Leopard: free code is accepted');
check(auvorechnungsimport_supplier_code_error($leopard, null, 'k-4711') === 'ErrorSupplierCodeAlreadyUsed', 'Leopard: a code in use is refused');
check(auvorechnungsimport_supplier_code_prefill($leopard, null, 'K-4711') === '', 'Leopard: a customer number already used as code is not offered');

// Monkey and Elephant generate codes: no prefill, a foreign code is a syntax error, empty is fine
foreach (array('Monkey' => $monkey, 'Elephant' => $elephant) as $name => $module) {
	check(auvorechnungsimport_supplier_code_is_auto($module), "$name generates codes");
	check(auvorechnungsimport_supplier_code_prefill($module, null, '108377') === '', "$name: no prefill with the customer number");
	check(auvorechnungsimport_supplier_code_error($module, null, '108377') === 'ErrorBadSupplierCodeSyntax', "$name: customer number as code is a syntax error (issue #24)");
	check(auvorechnungsimport_supplier_code_error($module, null, '') === '', "$name: empty code is left to the module");
}
check(auvorechnungsimport_supplier_code_error($monkey, null, 'SU2612-00001') === '', 'Monkey: a code in its pattern is accepted');
check(auvorechnungsimport_supplier_code_prefill($elephant, null, 'L00001') === '', 'Elephant: even a matching customer number is not offered (the module numbers)');

// No numbering module (or none found): nothing is checked, the customer number is offered
check(auvorechnungsimport_supplier_code_error(null, null, 'anything') === '', 'no module: no check');
check(auvorechnungsimport_supplier_code_prefill(null, null, '108377') === '108377', 'no module: customer number is the prefill');
check(auvorechnungsimport_supplier_code_prefill($leopard, null, '') === '', 'no customer number: empty prefill');

// Where our customer number goes (setting AUVORECHNUNGSIMPORT_CUSTOMER_NO_TARGET, issue #24)
check(auvorechnungsimport_customer_no_target('') === 'extrafield', 'customer number: default is the extrafield');
check(auvorechnungsimport_customer_no_target('supplier_code') === 'supplier_code', 'customer number: supplier code can be chosen');
check(auvorechnungsimport_customer_no_target('off') === 'off', 'customer number: off can be chosen');
check(auvorechnungsimport_customer_no_target('nonsense') === 'extrafield', 'customer number: an unknown value falls back to the extrafield');
check(auvorechnungsimport_customer_no_effective_target('extrafield', true) === 'extrafield', 'customer number: extrafield when the field exists');
check(auvorechnungsimport_customer_no_effective_target('extrafield', false) === 'off', 'customer number: nothing is stored while the field is missing (module not reactivated)');
check(auvorechnungsimport_customer_no_effective_target('supplier_code', false) === 'supplier_code', 'customer number: supplier code does not need the field');

// Take-over to an existing supplier: only into an empty field by default, a different number is kept
check(auvorechnungsimport_customer_no_default_action('', '108377') === 'take', 'customer number: an empty field takes the number');
check(auvorechnungsimport_customer_no_default_action('4711', '108377') === 'skip', 'customer number: a different stored number is kept');
check(auvorechnungsimport_customer_no_default_action('108377', '108377') === 'skip', 'customer number: the same number needs nothing');
check(auvorechnungsimport_customer_no_default_action('', '  ') === 'skip', 'customer number: nothing recognized, nothing taken');

echo "All $checks checks passed\n";
