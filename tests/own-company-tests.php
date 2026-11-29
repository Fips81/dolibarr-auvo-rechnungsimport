<?php
/*
 * Own-company detection: VAT ID / tax number / name, and the identifier-first rule for structured e-invoices.
 * Loads the module library against Dolibarr's core functions (like invoice-calculation-tests.php), no database needed.
 * Not part of CI because it needs the Dolibarr core next to the module.
 * Run with: php tests/own-company-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

$coreRoot = realpath(__DIR__.'/../../../');
if ($coreRoot === false || !is_file($coreRoot.'/core/lib/functions.lib.php')) {
	fwrite(STDERR, "SKIP: Dolibarr core not found next to the module.\n");
	exit(0);
}
define('DOL_DOCUMENT_ROOT', $coreRoot);

$conf = new stdClass();
$conf->global = new stdClass();
$conf->global->MAIN_INFO_SOCIETE_NOM = 'Musterverein 1900 e.V. Musterstadt';
$conf->global->MAIN_INFO_TVAINTRA = 'DE111222333';
$conf->global->MAIN_INFO_SIREN = '12 345 67890';
$conf->global->AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES = 'Mustersportverein 1900 e.V.; SV Musterstadt';
$mysoc = new stdClass();

require_once __DIR__.'/../core/lib/auvorechnungsimport.lib.php';

$checks = 0;
/**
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

/**
 * @param string $name
 * @param string $vat
 * @param string $taxId
 * @param bool $identifiersDecide
 * @return bool
 */
function is_own($name, $vat, $taxId, $identifiersDecide)
{
	// No database object: the detection only reads settings unless a selected partner has to be loaded.
	return auvorechnungsimport_is_own_company_supplier(null, array('supplier_name' => $name, 'supplier_vat' => $vat, 'supplier_tax_id' => $taxId), 0, $identifiersDecide);
}

$ownName = 'Musterverein 1900 e.V. Musterstadt';

// Text / OCR: the name alone is enough (identifiers may be missed or misread there).
check(is_own($ownName, '', '', false), 'OCR: own name is detected');
check(is_own($ownName, 'DE999888777', '99 999 99999', false), 'OCR: a different identifier does not clear a matching name');
check(is_own('Ganz Anders AG', 'DE 111 222 333', '', false), 'OCR: own VAT ID is detected');
check(is_own('Ganz Anders AG', '', '12/345/67890', false), 'OCR: own tax number is detected in another spelling');
check(!is_own('Ganz Anders AG', 'DE999888777', '99 999 99999', false), 'OCR: a different company is not own');

// Structured e-invoice: a comparable identifier decides, the name only when there is none.
check(!is_own($ownName, 'DE999888777', '', true), 'e-invoice: same-looking name but a different VAT ID is a different company');
check(!is_own($ownName, '', '99 999 99999', true), 'e-invoice: same-looking name but a different tax number is a different company');
check(is_own('Ganz Anders AG', 'DE111222333', '', true), 'e-invoice: own VAT ID is own, whatever the name');
check(is_own('Ganz Anders AG', '', '12 345 67890', true), 'e-invoice: own tax number is own, whatever the name');
check(is_own($ownName, '', '', true), 'e-invoice without any identifier: the name decides');
check(!is_own('Ganz Anders AG', '', '', true), 'e-invoice without identifier and another name is not own');

// Reasons say which comparison fired.
$reasons = array();
auvorechnungsimport_is_own_company_supplier(null, array('supplier_name' => 'Ganz Anders AG', 'supplier_vat' => '', 'supplier_tax_id' => '12 345 67890'), 0, true, $reasons);
check($reasons['tax_id'] === true && $reasons['vat'] === false && $reasons['name'] === false, 'reasons: only the tax number fired');

echo "OK: ".$checks." own-company checks passed.\n";
