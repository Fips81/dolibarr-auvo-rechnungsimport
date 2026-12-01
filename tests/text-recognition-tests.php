<?php
/*
 * Recognition of invoice header values in the text layer (synthetic snippets, no real invoices).
 * Loads the module library against Dolibarr's core functions (like own-company-tests.php), no database needed.
 * Not part of CI because it needs the Dolibarr core next to the module.
 * Run with: php tests/text-recognition-tests.php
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
 * @param string $text
 * @return array<string,mixed>
 */
function parse($text)
{
	return auvorechnungsimport_parse_fields($text);
}

// Invoice number printed as the document title, without a label such as "Nr."
check(parse("Rechnung RE2026-0042\n\nRechnungsdatum : 23.11.2026\n")['invoice_ref'] === 'RE2026-0042', 'title "Rechnung RE2026-0042" is the invoice number');
check(parse("      Rechnung RE-2026/118   \nDatum 01.02.2026\n")['invoice_ref'] === 'RE-2026/118', 'indented title with slash and trailing spaces');
check(parse("Rechnung Nr. 4711\nDatum 01.02.2026\n")['invoice_ref'] === '4711', 'a labelled number still wins');
check(parse("Rechnung an Max Mustermann\n")['invoice_ref'] === '', 'a heading without a digit is not a number');
check(parse("Rechnung 2026\n")['invoice_ref'] === '', 'a bare year is not a number');
check(parse("Rechnung 12\n")['invoice_ref'] === '', 'too short to be a number');
check(parse("Rechnung (PROV238) -\n")['invoice_ref'] === '', 'a draft reference in parentheses is not taken');
check(parse("Rechnung RE2026-0042 vom 23.11.2026\n")['invoice_ref'] === '', 'a title line with more text is left alone');
// Label in running text: "Rechnungsnummer innerhalb von 10" is no number; the title line is used instead.
check(parse("Rechnungsnummer\nRechnung 2.607.739\nWir bitten Sie, den Rechnungsbetrag unter Angabe der Rechnungsnummer innerhalb von 10 \nTagen zu überweisen.\n")['invoice_ref'] === '2.607.739', 'label in running text is skipped, title number taken');
check(parse("Rechnung Beleg-Nr.: 115-IN01201597 vom 27.11.2026\tSeite 2 von 2\n")['invoice_ref'] === '115-IN01201597', 'number stops before "vom <date>" and page info');
check(parse("Rechnungsnummer: 1234 5678 9012\n")['invoice_ref'] === '1234 5678 9012', 'number grouped by spaces is kept');
check(parse("Rechnungs-Nr. RE 2026 0042\n")['invoice_ref'] === 'RE 2026 0042', 'short letter prefix with groups is kept');
check(parse("Rechnungsnr. vom 12.11.2026\n")['invoice_ref'] === '', 'a date after "vom" is not a number');
check(parse("Rechnung\u{00A0}2.607.739\n")['invoice_ref'] === '2.607.739', 'no-break space between words counts as a space');
check(parse("Beleg-Nr. 115-IN01201597\nKunden-Nr.:     11143377\n")['customer_number'] === '11143377', 'customer number after "Kunden-Nr.:"');
check(parse("Kundennummer                      1.670\n")['customer_number'] === '1.670', 'customer number after "Kundennummer"');
check(parse("Kundennr 108377 Rechnungsnr 381214R\n")['customer_number'] === '108377', 'customer number without punctuation');
check(parse("Kundenservice: Mo-Fr\n")['customer_number'] === '', 'no number after "Kundenservice"');

// Net total from the VAT summary when several groups are printed and one base is negative (credit line at 0 %).
$groups = parse("Zwischensumme EUR 45,28 SC\nincl. MwSt. mit Steuercode 0 0,00 % von -154,72 0,00\nincl. MwSt. mit Steuercode 502 7,00 % von 186,92 13,08\nEndsumme EUR 45,28\n");
check(abs($groups['amount_ht'] - 32.20) < 0.001 && abs($groups['amount_ttc'] - 45.28) < 0.001, 'net total is the sum of all VAT group bases, a negative base included');
check(abs(parse("MwSt 7 % von 121,50 8,50\nMwSt 19 % auf 100,00 19,00\nGesamtbetrag 249,00\n")['amount_ht'] - 221.50) < 0.001, 'positive bases still add up');

// Gross total labelled "Bruttosumme"
check(abs((float) parse("Nettosumme 48,00\nBruttosumme 48,00\n")['amount_ttc'] - 48.0) < 0.005, 'Bruttosumme is the gross total');
check(abs((float) parse("Summe brutto 119,00 EUR\n")['amount_ttc'] - 119.0) < 0.005, 'Summe brutto is the gross total');

// Due date after a label, on the same line
check(parse("Rechnung RE2026-0042\nRechnungsdatum : 23.11.2026\nFälligkeitsdatum : 24.11.2026\n")['due_date'] === '2026-11-24', 'Fälligkeitsdatum is taken');
check(parse("Rechnungsdatum 01.03.2026\nZahlbar bis 15.03.2026\n")['due_date'] === '2026-03-15', 'Zahlbar bis is taken');
check(parse("Invoice date 01.03.2026\nDue date: 2026-03-31\n")['due_date'] === '2026-03-31', 'ISO date after Due date is taken');
check(parse("Rechnungsdatum 01.03.2026\nFälligkeit 14 Tage netto\n")['due_date'] === '', 'a term without a date gives no due date');
check(parse("Rechnungsdatum 10.03.2026\nFälligkeitsdatum : 01.03.2026\n")['due_date'] === '', 'a due date before the invoice date is dropped');
check(parse("Rechnungsdatum 01.03.2026\nFälligkeitsdatum : 31.02.2026\n")['due_date'] === '', 'an impossible date is dropped');
// Payment type announced by the wording
check(parse("Zahlung per Überweisung bitte auf folgendes Konto:\n")['payment_means_hint'] === 'transfer', 'Überweisung gives transfer');
check(parse("Zahlung erfolgt durch Einzugsermächtigung des Kunden\n")['payment_means_hint'] === 'debit', 'Einzugsermächtigung gives debit');
check(parse("Wir buchen den Betrag per SEPA-Lastschrift ab.\n")['payment_means_hint'] === 'debit', 'SEPA-Lastschrift gives debit');
check(parse("Zahlbar per Überweisung oder Lastschrift\n")['payment_means_hint'] === 'both', 'both words give both');
check(parse("Zahlbar innerhalb von 14 Tagen netto\n")['payment_means_hint'] === '', 'no payment wording gives nothing');
// Dolibarr's own names for the payment types are used as well (German "Banküberweisung", French "Virement bancaire")
check(parse("Zahlung per Banküberweisung\n")['payment_means_hint'] === 'transfer', 'Dolibarr label Banküberweisung gives transfer');
check(parse("Paiement par virement bancaire\n")['payment_means_hint'] === 'transfer', 'Dolibarr label Virement bancaire gives transfer');
check(parse("Please pay by direct debit\n")['payment_means_hint'] === 'debit', 'English direct debit gives debit');
// Bundle sub-positions with a nested position number and a 0.00 price are lines of their own
$bundle = auvorechnungsimport_parse_text_lines(
	"1    1                     as-       [BUNDLE] Ballset Jugendball League 290     199,00                   199,00\n"
	."                           877699    inkl. Ballsack\n"
	."1.1  10                         as-  [-] Jugendball Bundesliga Torfabrik  0,00                     0,00\n"
	."                           875838    League 290\n"
);
check(count($bundle) === 2, 'bundle row and its 1.1 sub-position are both recognized');
check(strpos($bundle[0]['label'], '875838') === false, 'the sub-position does not end up in the bundle label');
check(($bundle[1]['label'] ?? '') === 'Jugendball Bundesliga Torfabrik League 290' && ($bundle[1]['ref_supplier'] ?? '') === '875838' && (float) $bundle[1]['qty'] === 10.0 && (float) $bundle[1]['total'] === 0.0, 'sub-position 1.1 keeps label, qty 10 and total 0');
echo "OK: ".$checks." text recognition checks passed.\n";
