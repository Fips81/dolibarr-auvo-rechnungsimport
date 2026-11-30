<?php
/*
 * Test invoice generator: writes invented supplier invoices as PDF with a text layer, to try the review and the booking
 * by hand. Everything in them is made up (companies, addresses, tax numbers, IBANs); nothing here is real data.
 *
 * Usage: php tests/tools/generate-invoices.php [count] [output directory] [seed] [layout]
 *   count     number of invoices (default 5)
 *   directory default: "auvo-test-invoices" in the system temp directory
 *   seed      same seed, same invoices (default: random)
 *   layout    simple, dolibarr (a table with a grid and a totals box, like the Dolibarr invoice templates)
 *             or mixed (default: both, at random)
 * Next to the PDFs it writes manifest.json (number, net, gross, lines per file), which import-roundtrip.php compares with the analysis.
 */

if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__.'/../../vendor/setasign/fpdf/fpdf.php';

$count = isset($argv[1]) ? max(1, min(200, (int) $argv[1])) : 5;
$outDir = isset($argv[2]) && $argv[2] !== '' ? $argv[2] : sys_get_temp_dir().DIRECTORY_SEPARATOR.'auvo-test-invoices';
$seed = isset($argv[3]) && $argv[3] !== '' ? (int) $argv[3] : random_int(1, 999999);
$layoutArg = isset($argv[4]) && in_array($argv[4], array('simple', 'dolibarr'), true) ? $argv[4] : 'mixed';
mt_srand($seed);
if (!is_dir($outDir) && !mkdir($outDir, 0777, true)) {
	fwrite(STDERR, "Cannot create $outDir\n");
	exit(1);
}

/** @param string $text UTF-8 text @return string for FPDF (Windows-1252, the euro sign is 0x80) */
function pdftext($text)
{
	return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
}

/** @param float $amount @return string "1.234,56" */
function money($amount)
{
	return number_format($amount, 2, ',', '.');
}

/** Valid IBAN checksum (mod 97) for an invented German account at the example bank code 37040044. */
function fake_iban()
{
	$bban = '37040044'.str_pad((string) mt_rand(0, 99999), 5, '0', STR_PAD_LEFT).str_pad((string) mt_rand(0, 99999), 5, '0', STR_PAD_LEFT);
	$numeric = '';
	foreach (str_split($bban.'DE00') as $char) $numeric .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
	$rest = 0;
	foreach (str_split($numeric) as $digit) $rest = ($rest * 10 + (int) $digit) % 97;
	return 'DE'.str_pad((string) (98 - $rest), 2, '0', STR_PAD_LEFT).$bban;
}

/**
 * Layout "simple": supplier on top, plain list, totals right-aligned underneath.
 *
 * @param FPDF $pdf
 * @param array<string,mixed> $inv The invoice data
 * @return void
 */
function draw_simple($pdf, array $inv)
{
	$pdf->SetFont('Helvetica', 'B', 14);
	$pdf->Cell(0, 7, pdftext($inv['supplier'][0]), 0, 1);
	$pdf->SetFont('Helvetica', '', 9);
	$pdf->Cell(0, 5, pdftext($inv['supplier'][1].', '.$inv['supplier'][2]), 0, 1);
	$pdf->Cell(0, 5, pdftext('USt-IdNr.: '.$inv['vatId'].'   Steuernummer: '.$inv['taxNumber']), 0, 1);
	$pdf->Ln(8);
	$pdf->SetFont('Helvetica', '', 10);
	$pdf->Cell(0, 5, pdftext('Beispielkunde GmbH'), 0, 1);
	$pdf->Cell(0, 5, pdftext('Kundenweg 1'), 0, 1);
	$pdf->Cell(0, 5, pdftext('12345 Musterstadt'), 0, 1);
	$pdf->Ln(10);
	$pdf->SetFont('Helvetica', 'B', 16);
	$pdf->Cell(0, 9, 'Rechnung', 0, 1);
	$pdf->SetFont('Helvetica', '', 10);
	$pdf->Cell(0, 5, pdftext('Rechnungsnummer: '.$inv['number']), 0, 1);
	$pdf->Cell(0, 5, pdftext('Rechnungsdatum: '.date('d.m.Y', $inv['date'])), 0, 1);
	$pdf->Ln(6);

	$pdf->SetFont('Helvetica', 'B', 9);
	$pdf->Cell(10, 6, 'Pos', 'B');
	$pdf->Cell(80, 6, 'Beschreibung', 'B');
	$pdf->Cell(20, 6, 'Menge', 'B', 0, 'R');
	$pdf->Cell(25, 6, 'Einzelpreis', 'B', 0, 'R');
	$pdf->Cell(15, 6, 'MwSt', 'B', 0, 'R');
	$pdf->Cell(30, 6, 'Gesamt', 'B', 1, 'R');
	$pdf->SetFont('Helvetica', '', 9);
	foreach ($inv['lines'] as $i => $line) {
		$pdf->Cell(10, 6, (string) ($i + 1));
		$pdf->Cell(80, 6, pdftext($line[0]));
		$pdf->Cell(20, 6, pdftext($line[1].' '.$line[2]), 0, 0, 'R');
		$pdf->Cell(25, 6, pdftext(money($line[3]).' €'), 0, 0, 'R');
		$pdf->Cell(15, 6, $line[4].' %', 0, 0, 'R');
		$pdf->Cell(30, 6, pdftext(money($line[5]).' €'), 0, 1, 'R');
	}
	$pdf->Ln(4);
	$pdf->Cell(150, 6, 'Nettobetrag', 0, 0, 'R');
	$pdf->Cell(30, 6, pdftext(money($inv['totalNet']).' €'), 0, 1, 'R');
	foreach ($inv['net'] as $rate => $amount) {
		$pdf->Cell(150, 6, pdftext('zzgl. '.$rate.' % MwSt'), 0, 0, 'R');
		$pdf->Cell(30, 6, pdftext(money(round($amount * $rate / 100, 2)).' €'), 0, 1, 'R');
	}
	$pdf->SetFont('Helvetica', 'B', 10);
	$pdf->Cell(150, 7, 'Gesamtbetrag', 0, 0, 'R');
	$pdf->Cell(30, 7, pdftext(money($inv['gross']).' €'), 0, 1, 'R');
	$pdf->Ln(6);
	$pdf->SetFont('Helvetica', '', 9);
	$pdf->Cell(0, 5, pdftext($inv['days'] > 0 ? 'Zahlbar innerhalb von '.$inv['days'].' Tagen ohne Abzug bis '.date('d.m.Y', $inv['due']).'.' : 'Zahlbar sofort ohne Abzug.'), 0, 1);
	$pdf->Cell(0, 5, pdftext('Bankverbindung: IBAN '.trim(chunk_split($inv['iban'], 4, ' ')).'   BIC: COBADEFFXXX'), 0, 1);
}

/**
 * Layout "dolibarr": title and dates top right, customer left and sender right, a table with a grid,
 * a totals box with a grey gross line, bank data under the table and a centered footer.
 *
 * @param FPDF $pdf
 * @param array<string,mixed> $inv The invoice data
 * @return void
 */
function draw_dolibarr($pdf, array $inv)
{
	$navy = array(0, 0, 90);
	$pdf->SetMargins(10, 10, 10);
	$pdf->SetXY(10, 12);
	$pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
	$pdf->SetFont('Helvetica', 'B', 13);
	$pdf->Cell(190, 7, pdftext('Rechnung '.$inv['number']), 0, 1, 'R');
	$pdf->Ln(6);
	$pdf->SetFont('Helvetica', '', 8);
	$pdf->Cell(190, 4, pdftext('Rechnungsdatum : '.date('d.m.Y', $inv['date'])), 0, 1, 'R');
	$pdf->Cell(190, 4, pdftext('Fälligkeitsdatum : '.date('d.m.Y', $inv['due'])), 0, 1, 'R');
	$pdf->Cell(190, 4, pdftext('Kundennummer : CU'.date('ym', $inv['date']).'-00001'), 0, 1, 'R');

	// Customer (left) and sender (right), side by side.
	$pdf->SetXY(20, 52);
	$pdf->SetFont('Helvetica', 'B', 10);
	$pdf->Cell(80, 5, pdftext('Beispielkunde GmbH'), 0, 2);
	$pdf->SetFont('Helvetica', '', 9);
	$pdf->Cell(80, 5, pdftext('Kundenweg 1'), 0, 2);
	$pdf->Cell(80, 5, pdftext('12345 Musterstadt'), 0, 2);
	$pdf->SetXY(112, 52);
	$pdf->SetFont('Helvetica', 'B', 10);
	$pdf->Cell(88, 5, pdftext($inv['supplier'][0]), 0, 2);
	$pdf->SetFont('Helvetica', '', 9);
	$pdf->Cell(88, 5, pdftext($inv['supplier'][1]), 0, 2);
	$pdf->Cell(88, 5, pdftext($inv['supplier'][2]), 0, 2);
	$pdf->SetXY(112, $pdf->GetY() + 3);
	$pdf->Cell(88, 5, pdftext('Tel.: +49 30 5550100'), 0, 2);
	$pdf->Cell(88, 5, pdftext('E-Mail: info@beispiel-lieferant.example'), 0, 2);
	$pdf->Cell(88, 5, pdftext('Internet: https://beispiel-lieferant.example'), 0, 2);

	// Table with a grid.
	$pdf->SetTextColor(0, 0, 0);
	$pdf->SetFont('Helvetica', '', 7);
	$pdf->SetXY(10, 109);
	$pdf->Cell(190, 4, pdftext('Alle Beträge in Euro'), 0, 1, 'R');
	$widths = array(80, 14, 22, 14, 27, 33);
	$heads = array('Beschreibung', 'USt.', 'EP (netto)', 'Anz.', 'Nettosumme', 'Gesamt (inkl. USt)');
	$top = 114;
	$bottom = 210;
	$pdf->SetFont('Helvetica', '', 8);
	$pdf->SetDrawColor(120, 120, 120);
	$pdf->SetXY(10, $top);
	foreach ($heads as $k => $head) $pdf->Cell($widths[$k] - ($k === 0 ? 0 : 1), 6, pdftext($head), 0, 0, $k === 0 ? 'L' : 'R');
	$pdf->Rect(10, $top, 190, $bottom - $top);
	$pdf->Line(10, $top + 6, 200, $top + 6);
	$x = 10;
	for ($k = 0; $k < 5; $k++) {
		$x += $widths[$k];
		$pdf->Line($x, $top, $x, $bottom);
	}
	$y = $top + 7;
	foreach ($inv['lines'] as $line) {
		$gross = round($line[5] * (1 + $line[4] / 100), 2);
		$pdf->SetXY(11, $y);
		$pdf->Cell($widths[0] - 2, 5, pdftext($line[0]));
		$pdf->Cell($widths[1], 5, $line[4].'%', 0, 0, 'R');
		$pdf->Cell($widths[2], 5, pdftext(money($line[3])), 0, 0, 'R');
		$pdf->Cell($widths[3], 5, pdftext((string) $line[1]), 0, 0, 'R');
		$pdf->Cell($widths[4], 5, pdftext(money($line[5])), 0, 0, 'R');
		$pdf->Cell($widths[5] - 1, 5, pdftext(money($gross)), 0, 0, 'R');
		$y += 5;
		if ($line[6] !== '') {
			$pdf->SetXY(11, $y);
			$pdf->Cell($widths[0] - 2, 5, pdftext($line[6]));
			$y += 5;
		}
		$y += 1;
	}

	// Terms and bank data (left), totals (right).
	$pdf->SetFont('Helvetica', '', 8);
	$pdf->SetXY(11, $bottom + 2);
	$pdf->Cell(40, 4, 'Zahlungsbedingungen:');
	$pdf->Cell(60, 4, pdftext($inv['days'] > 0 ? $inv['days'].' Tage netto' : 'Sofort nach Erhalt'), 0, 1);
	$pdf->SetXY(11, $bottom + 9);
	$pdf->SetFont('Helvetica', 'B', 7);
	$pdf->Cell(90, 4, pdftext('Zahlung per Überweisung bitte auf folgendes Konto:'), 0, 2);
	$pdf->SetFont('Helvetica', '', 6);
	$pdf->Cell(90, 3.5, pdftext('Bank: Beispielbank'), 0, 2);
	$pdf->Cell(90, 3.5, pdftext('Kontoinhaber: '.$inv['supplier'][0]), 0, 2);
	$pdf->SetFont('Helvetica', 'B', 6);
	$pdf->Cell(90, 3.5, 'IBAN: '.trim(chunk_split($inv['iban'], 4, ' ')), 0, 2);
	$pdf->Cell(90, 3.5, 'BIC / SWIFT-Code: COBADEFFXXX', 0, 2);

	$pdf->SetFont('Helvetica', '', 9);
	$pdf->SetXY(110, $bottom + 2);
	$pdf->Cell(60, 5, 'Nettosumme');
	$pdf->Cell(30, 5, pdftext(money($inv['totalNet'])), 0, 2, 'R');
	$pdf->SetX(110);
	$pdf->Cell(60, 5, pdftext('USt gesamt'));
	$pdf->Cell(30, 5, pdftext(money($inv['totalVat'])), 0, 2, 'R');
	$pdf->SetX(110);
	$pdf->SetFillColor(225, 225, 225);
	$pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
	$pdf->Cell(60, 5, 'Bruttosumme', 0, 0, 'L', true);
	$pdf->Cell(30, 5, pdftext(money($inv['gross'])), 0, 1, 'R', true);

	// Footer.
	$pdf->SetTextColor(0, 0, 0);
	$pdf->SetFont('Helvetica', 'B', 6);
	$pdf->SetXY(10, 272);
	$pdf->Cell(190, 3.5, pdftext('Firmensitz: '.$inv['supplier'][0].' - '.$inv['supplier'][1].' - '.$inv['supplier'][2].', Deutschland'), 0, 2, 'C');
	$pdf->SetFont('Helvetica', '', 6);
	$pdf->Cell(190, 3.5, pdftext('Steuernummer: '.$inv['taxNumber'].' - USt-IdNr.: '.$inv['vatId']), 0, 2, 'C');
}

$suppliers = array(
	array('Beispiel Bürobedarf GmbH', 'Musterweg 12', '10115 Berlin'),
	array('Testwerk Elektro KG', 'Probestraße 7', '80331 München'),
	array('Demo Druck & Papier GmbH', 'Beispielallee 3', '20095 Hamburg'),
	array('Platzhalter IT-Service GmbH', 'Entwurfsring 21', '50667 Köln'),
	array('Muster Gartenbau e.K.', 'Versuchsgasse 5', '70173 Stuttgart'),
);
$items = array(
	array('Kopierpapier A4, 500 Blatt', 'Pkt', 4.20, 19, ''),
	array('Toner schwarz', 'Stk', 79.90, 19, ''),
	array('Wartung Server (pro Stunde)', 'h', 85.00, 19, ''),
	array('Netzwerkkabel 5 m', 'Stk', 6.50, 19, ''),
	array('Fachbuch Buchhaltung', 'Stk', 34.00, 7, ''),
	array('Zeitschriften-Abo, Quartal', 'Stk', 48.60, 7, '(Von 01.10.2026 bis 31.12.2026)'),
	array('Lieferung', 'Pausch.', 5.90, 19, ''),
	array('Beratung Einrichtung', 'h', 95.00, 19, ''),
	array('Mitgliedsbeitrag', 'Stk', 48.00, 0, '(Von 01.01.2026 bis 31.12.2026)'),
);

$manifest = array();
for ($n = 1; $n <= $count; $n++) {
	$layout = $layoutArg === 'mixed' ? array('simple', 'dolibarr')[mt_rand(0, 1)] : $layoutArg;
	$supplier = $suppliers[mt_rand(0, count($suppliers) - 1)];
	$date = strtotime('-'.mt_rand(1, 40).' days');
	$days = array(0, 14, 30)[mt_rand(0, 2)];
	$number = $layout === 'dolibarr'
		? 'IN'.date('ym', $date).'-'.str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT)
		: 'RE-2026-'.str_pad((string) mt_rand(1, 99999), 5, '0', STR_PAD_LEFT);

	$lines = array();
	$net = array();
	foreach ((array) array_rand($items, mt_rand(1, 4)) as $index) {
		$item = $items[$index];
		$qty = $item[1] === 'h' ? mt_rand(1, 8) : mt_rand(1, 10);
		$amount = round($qty * $item[2], 2);
		$lines[] = array($item[0], $qty, $item[1], $item[2], $item[3], $amount, $item[4]);
		$net[$item[3]] = ($net[$item[3]] ?? 0) + $amount;
	}
	$totalNet = array_sum($net);
	$totalVat = 0;
	foreach ($net as $rate => $amount) $totalVat += round($amount * $rate / 100, 2);
	$inv = array(
		'supplier' => $supplier,
		'number' => $number,
		'date' => $date,
		'due' => strtotime('+'.$days.' days', $date),
		'days' => $days,
		'vatId' => 'DE'.str_pad((string) mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
		'taxNumber' => mt_rand(10, 99).'/'.mt_rand(100, 999).'/'.mt_rand(10000, 99999),
		'iban' => fake_iban(),
		'lines' => $lines,
		'net' => $net,
		'totalNet' => $totalNet,
		'totalVat' => $totalVat,
		'gross' => $totalNet + $totalVat,
	);

	$pdf = new FPDF('P', 'mm', 'A4');
	$pdf->SetAutoPageBreak(false);
	$pdf->AddPage();
	if ($layout === 'dolibarr') draw_dolibarr($pdf, $inv);
	else draw_simple($pdf, $inv);

	$file = $outDir.DIRECTORY_SEPARATOR.sprintf('rechnung-%02d-%s.pdf', $n, $number);
	$pdf->Output('F', $file);
	$manifest[] = array('file' => basename($file), 'layout' => $layout, 'number' => $number, 'supplier' => $supplier[0], 'vat_id' => $inv['vatId'], 'net' => round($totalNet, 2), 'gross' => round($inv['gross'], 2), 'lines' => count($lines));
	echo sprintf("%s  %-9s %s  netto %s  brutto %s EUR\n", basename($file), $layout, $supplier[0], money($totalNet), money($inv['gross']));
}
file_put_contents($outDir.DIRECTORY_SEPARATOR.'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "\n$count Rechnung(en) in $outDir (Seed $seed)\n";
