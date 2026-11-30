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
 * CLI test of the API access rules (module rights read, write and api own). Needs no Dolibarr.
 * Run: php tests/api-access-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_apiaccess.php';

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

// [action, read, write, own] => [allowed, own_only]
$cases = array(
	array('upload', false, false, false, false, false, 'no right: no upload'),
	array('read', false, false, false, false, false, 'no right: no reading'),
	array('delete', false, false, false, false, false, 'no right: no delete'),
	array('upload', false, false, true, true, false, 'the own-imports right allows the upload'),
	array('read', false, false, true, true, true, 'the own-imports right reads, but only own imports'),
	array('delete', false, false, true, false, false, 'the own-imports right does not allow delete'),
	array('upload', true, false, false, false, false, 'read alone does not allow the upload'),
	array('read', true, false, false, true, false, 'read shows all imports'),
	array('delete', true, false, false, false, false, 'read alone does not allow delete'),
	array('upload', false, true, false, true, false, 'write allows the upload'),
	array('read', false, true, false, true, false, 'write alone also shows all imports (as before)'),
	array('delete', false, true, false, true, false, 'write allows delete'),
	array('read', true, false, true, true, false, 'read plus own-imports: all imports'),
	array('delete', false, true, true, true, false, 'write plus own-imports may delete'),
	array('unknown', true, true, true, false, false, 'an unknown action is never allowed'),
);
foreach ($cases as $c) {
	$result = auvorechnungsimport_api_access($c[0], $c[1], $c[2], $c[3]);
	check($result['allowed'] === $c[4] && ($result['own_only'] === $c[5] || !$c[4]), $c[6]);
}

check(strpos(auvorechnungsimport_api_access('upload', false, false, false)['missing'], 'imports write') !== false, 'the answer names the missing right');

echo "OK: $checks API access checks passed.\n";
