<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * Standalone regression tests for invoice review line arithmetic.
 *
 * This is separate from the production helper: it checks the helper against
 * Dolibarr's own calcul_price_total() using small framework stubs, without
 * requiring a configured Dolibarr database or running the full module UI.
 * The helper/test split was introduced following code review feedback.
 * Run with:
 *   php tests/invoice-calculation-tests.php
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}

require_once __DIR__.'/../core/lib/auvorechnungsimport_amounts.php';

// Load Dolibarr's real line calculator with small test-only stubs for the
// framework services it calls. VAT/local taxes are passed explicitly below,
// so these checks need neither a Dolibarr database nor an installed instance.
if (!defined('DOL_DOCUMENT_ROOT')) {
	define('DOL_DOCUMENT_ROOT', dirname(__DIR__, 3));
}
if (!defined('LOG_WARNING')) define('LOG_WARNING', 4);
if (!defined('LOG_ERR')) define('LOG_ERR', 3);
if (!function_exists('dol_syslog')) {
	/**
	 * Stub: logging is not needed here.
	 *
	 * @param string $message
	 * @param int $level
	 * @return void
	 */
	function dol_syslog($message, $level = 0) {}
}
if (!function_exists('price2num')) {
	/**
	 * @param mixed $value
	 * @param string $type
	 * @return float
	 */
	function price2num($value, $type = 'MU')
	{
		return round((float) $value, $type === 'MT' ? 2 : 8);
	}
}
if (!function_exists('getDolGlobalString')) {
	/**
	 * Stub: no configuration, always the default.
	 *
	 * @param string $key
	 * @param string $default
	 * @return string
	 */
	function getDolGlobalString($key, $default = '')
	{
		return $default;
	}
}
if (!function_exists('getDolGlobalFloat')) {
	/**
	 * Stub: no configuration, always the default.
	 *
	 * @param string $key
	 * @param mixed $default
	 * @return float
	 */
	function getDolGlobalFloat($key, $default = 0)
	{
		return (float) $default;
	}
}
require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';

class AuvoInvoiceCalculationTestHookManager
{
	/** @var array<string,mixed> Hook results (the stub never fills it) */
	public $resArray = array();
	/**
	 * Stub: no hook changes anything.
	 *
	 * @param string $hook
	 * @param array<string,mixed> $parameters
	 * @param object|null $object
	 * @param string $action
	 * @return int
	 */
	public function executeHooks($hook, $parameters = array(), $object = null, $action = '')
	{
		return 0;
	}
}

$conf = (object) array('global' => new stdClass());
$mysoc = (object) array();
$db = null;
$hookmanager = new AuvoInvoiceCalculationTestHookManager();
$testSeller = (object) array('country_id' => 1, 'localtax1_assuj' => 0, 'localtax2_assuj' => 0);

$passed = 0;
$failures = array();

/**
 * @param float $expectedNet
 * @param float $expectedGross
 * @param array{net:float,gross:float} $actual
 * @param string $label
 * @return void
 */
function check_amounts(float $expectedNet, float $expectedGross, array $actual, string $label)
{
	global $passed, $failures;
	$ok = abs($expectedNet - $actual['net']) < 0.005 && abs($expectedGross - $actual['gross']) < 0.005;
	if ($ok) {
		$passed++;
	} else {
		$failures[] = $label.' (expected net/gross '.$expectedNet.'/'.$expectedGross.', got '.$actual['net'].'/'.$actual['gross'].')';
	}
}

/**
 * @param float $quantity
 * @param float $unitPrice
 * @param float $vatRate
 * @param string $priceBase
 * @param string $label
 * @return void
 */
function compare_with_dolibarr(float $quantity, float $unitPrice, float $vatRate, string $priceBase, string $label)
{
	$core = calcul_price_total($quantity, $unitPrice, 0, $vatRate, 0, 0, 0, $priceBase, 0, 0, $GLOBALS['testSeller'], array(0, 0, 0, 0));
	$review = auvorechnungsimport_calculate_review_line_totals($quantity, $unitPrice, $vatRate, $priceBase);
	check_amounts($core[0], $core[2], $review, $label.' matches Dolibarr calcul_price_total');
}

// Mixed VAT rates, including HT and TTC prices.
$standard = auvorechnungsimport_calculate_review_line_totals(2, 100, 19, 'HT');
$reduced = auvorechnungsimport_calculate_review_line_totals(3, 10, 7, 'HT');
$grossPrice = auvorechnungsimport_calculate_review_line_totals(10, 11.90, 19, 'TTC');
check_amounts(200, 238, $standard, '19% HT line');
check_amounts(30, 32.10, $reduced, '7% HT line');
check_amounts(100, 119, $grossPrice, '19% TTC line converts back to net');
check_amounts(330, 389.10, array(
	'net' => $standard['net'] + $reduced['net'] + $grossPrice['net'],
	'gross' => $standard['gross'] + $reduced['gross'] + $grossPrice['gross'],
), 'mixed rates and price bases sum line-rounded totals');
compare_with_dolibarr(2, 100, 19, 'HT', '19% HT line');
compare_with_dolibarr(3, 10, 7, 'HT', '7% HT line');
compare_with_dolibarr(10, 11.90, 19, 'TTC', '19% TTC line');

// Small unit values and large quantities must retain cent-level line totals.
check_amounts(10, 11.90, auvorechnungsimport_calculate_review_line_totals(1000, 0.01, 19, 'HT'), 'many small units');
check_amounts(1234.56, 1469.13, auvorechnungsimport_calculate_review_line_totals(123456, 0.01, 19, 'HT'), 'large quantity');
compare_with_dolibarr(1000, 0.01, 19, 'HT', 'many small units');
compare_with_dolibarr(123456, 0.01, 19, 'HT', 'large quantity');

// Negative lines remain negative, and zero VAT keeps net equal to gross.
check_amounts(-10, -11.90, auvorechnungsimport_calculate_review_line_totals(1, -10, 19, 'HT'), 'negative adjustment line');
check_amounts(625, 625, auvorechnungsimport_calculate_review_line_totals(1, 625, 0, 'TTC'), 'zero-rated gross-price line');
compare_with_dolibarr(1, -10, 19, 'HT', 'negative adjustment line');
compare_with_dolibarr(1, 625, 0, 'TTC', 'zero-rated TTC line');

// Dolibarr rounds each line before summing; this intentionally differs from
// applying 19% once to the invoice-wide net total.
$manyLines = array();
for ($i = 0; $i < 100; $i++) {
	$manyLines[] = auvorechnungsimport_calculate_review_line_totals(1, 0.05, 19, 'HT');
}
$sumNet = 0;
$sumGross = 0;
foreach ($manyLines as $line) {
	$sumNet += $line['net'];
	$sumGross += $line['gross'];
}
check_amounts(5, 6, array('net' => $sumNet, 'gross' => $sumGross), 'many lines sum rounded per-line totals');
$coreSumNet = 0;
$coreSumGross = 0;
for ($i = 0; $i < 100; $i++) {
	$coreLine = calcul_price_total(1, 0.05, 0, 19, 0, 0, 0, 'HT', 0, 0, $testSeller, array(0, 0, 0, 0));
	$coreSumNet += $coreLine[0];
	$coreSumGross += $coreLine[2];
}
check_amounts($coreSumNet, $coreSumGross, array('net' => $sumNet, 'gross' => $sumGross), '100-line rounding aggregate matches Dolibarr');

if ($failures) {
	fwrite(STDERR, implode(PHP_EOL, $failures).PHP_EOL);
	fwrite(STDERR, count($failures).' invoice calculation test(s) failed.'.PHP_EOL);
	exit(1);
}

fwrite(STDOUT, 'OK: '.$passed.' invoice calculation checks passed.'.PHP_EOL);
