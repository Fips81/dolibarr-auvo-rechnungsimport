<?php
/*
 * Round trip through the REST API: makes invented invoices (generate-invoices.php) in a temporary folder, hands them in,
 * waits for the analysis, prints a report of expected values against deviations and deletes the imports again.
 * The temporary folder with the PDFs is removed at the end; only the report stays.
 *
 * Usage:  DOLAPIKEY=<key> php tests/tools/api-roundtrip.php <api url> [-nN] [--keep]
 *   api url  e.g. http://localhost/dolibarr/htdocs/api/index.php
 *   -nN      number of invoices (-n1, -n3), default 2
 *   --keep   only hand the invoices in and keep the imports (no report, no delete), to look at them in the review page
 * The key comes from the environment, not from the command line (process list, shell history).
 */

if (PHP_SAPI !== 'cli') exit(1);

$args = array_values(array_filter(array_slice($argv, 1), function ($arg) { return $arg !== '--keep' && !preg_match('/^-n\d+$/', $arg); }));
$keep = in_array('--keep', $argv, true);
$count = 2;
foreach ($argv as $arg) if (preg_match('/^-n(\d+)$/', $arg, $m)) $count = max(1, min(50, (int) $m[1]));
$apiKey = (string) getenv('DOLAPIKEY');
if (count($args) < 1 || $apiKey === '') {
	fwrite(STDERR, "Usage: DOLAPIKEY=<key> php tests/tools/api-roundtrip.php <api url> [-nN] [--keep]\n");
	exit(2);
}
$base = rtrim($args[0], '/').'/auvorechnungsimport';

// Invented invoices in a folder of their own, removed again at the end.
$seed = random_int(1, 999999);
$dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'auvo-roundtrip-'.getmypid();
$generator = __DIR__.'/generate-invoices.php';
if (!is_file($generator)) {
	fwrite(STDERR, "generate-invoices.php is missing next to this script.\n");
	exit(2);
}
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($generator).' '.$count.' '.escapeshellarg($dir).' '.$seed, $output, $code);
$manifest = $code === 0 && is_file($dir.'/manifest.json') ? json_decode((string) file_get_contents($dir.'/manifest.json'), true) : null;
if (!is_array($manifest) || !$manifest) {
	fwrite(STDERR, "The generator failed:\n".implode("\n", $output)."\n");
	exit(2);
}

/**
 * One call of the API.
 *
 * @param string $method GET, POST or DELETE
 * @param string $url Full URL
 * @param array<string,mixed>|null $body JSON body
 * @return array{code:int,data:mixed}
 */
function api_call($method, $url, $body = null)
{
	global $apiKey;
	$ch = curl_init($url);
	$headers = array('DOLAPIKEY: '.$apiKey, 'Accept: application/json');
	curl_setopt_array($ch, array(CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60));
	if ($body !== null) {
		$headers[] = 'Content-Type: application/json';
		curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
	}
	curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
	$response = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	curl_close($ch);
	return array('code' => $code, 'data' => $response === false ? null : json_decode((string) $response, true));
}

$created = array(); // import id => manifest entry
$deviations = 0;
$problems = 0; // calls that failed (upload, delete)
try {
	foreach ($manifest as $entry) {
		$answer = api_call('POST', $base.'/imports', array('filename' => $entry['file'], 'filecontent' => base64_encode((string) file_get_contents($dir.'/'.$entry['file']))));
		if ($answer['code'] !== 200 || empty($answer['data']['id'])) {
			echo $entry['number'].': upload answered '.$answer['code'].' '.json_encode($answer['data'])."\n";
			$problems++;
			if ($answer['code'] === 401 || $answer['code'] === 403) break;
			continue;
		}
		$created[(int) $answer['data']['id']] = $entry;
		if (empty($answer['data']['queue_started'])) {
			echo "Note: the background worker was not started; run  php scripts/process_queue.php  or wait for the scheduled job.\n";
		}
	}

	if (!$keep) {
		// Wait until every import is analysed (at most 3 minutes).
		$deadline = time() + 180;
		$results = array();
		$lastAnswer = array(); // last answer per import, to say why there was no result
		while ($created && time() < $deadline) {
			$pending = 0;
			foreach ($created as $id => $entry) {
				if (isset($results[$id])) continue;
				$answer = api_call('GET', $base.'/imports/'.$id);
				$lastAnswer[$id] = $answer;
				if ($answer['code'] === 200 && !in_array($answer['data']['status'] ?? '', array('queued', 'processing'), true)) $results[$id] = $answer['data'];
				else $pending++;
			}
			if (!$pending) break;
			sleep(2);
		}

		// Report: expected values against what the analysis found; only deviations are listed.
		echo "Test report (seed $seed)\n";
		foreach ($created as $id => $entry) {
			$data = $results[$id] ?? null;
			$found = array();
			if ($data === null) {
				$last = $lastAnswer[$id] ?? array('code' => 0, 'data' => null);
				$found[] = 'no result in time (last answer '.$last['code'].($last['code'] === 200 ? ', status '.($last['data']['status'] ?? '?') : ' '.json_encode($last['data'])).')';
			} else {
				if ($data['status'] === 'error') $found[] = 'status error';
				if (($data['invoice_ref'] ?? '') !== $entry['number']) $found[] = 'number: expected '.$entry['number'].', got "'.($data['invoice_ref'] ?? '').'"';
				if (abs((float) ($data['amount_ttc'] ?? 0) - $entry['gross']) > 0.005) $found[] = 'gross: expected '.$entry['gross'].', got '.($data['amount_ttc'] ?? '-');
				if (abs((float) ($data['amount_ht'] ?? 0) - $entry['net']) > 0.005) $found[] = 'net: expected '.$entry['net'].', got '.($data['amount_ht'] ?? '-');
				$lines = count($data['lines'] ?? array());
				if ($lines !== $entry['lines']) $found[] = 'lines: expected '.$entry['lines'].', got '.$lines;
			}
			echo ($found ? 'DEVIATION' : 'OK       ').'  '.$entry['number'].' ('.$entry['supplier'].', '.$entry['layout'].")\n";
			foreach ($found as $line) echo '           '.$line."\n";
			if ($found) $deviations++;
		}
		echo count($created).' checked, '.(count($created) - $deviations).' without deviation, '.$deviations." with deviations.\n";
	}
} finally {
	if ($keep) {
		echo "\nKept ".count($created)." import(s) (ids ".implode(', ', array_keys($created)).").\n";
	} else {
		$removed = 0;
		foreach (array_keys($created) as $id) {
			$answer = api_call('DELETE', $base.'/imports/'.$id);
			if ($answer['code'] === 200) $removed++;
			else echo 'Could not delete import #'.$id.': '.$answer['code'].' '.json_encode($answer['data'])."\n";
		}
		echo 'Deleted '.$removed.' of '.count($created)." import(s).\n";
		if ($removed < count($created)) $problems++;
	}
	// The folder was made by this run and holds only generated files.
	foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: array() as $file) if (is_file($file)) unlink($file);
	@rmdir($dir);
}
exit($deviations || $problems ? 1 : 0);
