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
 * What a user may do through the REST API, from the module rights. Standalone, loaded by tests/api-access-tests.php.
 *
 * Rights: "write" (upload and delete), "read" (all imports) and "own" (only upload and the status of one's own imports).
 */

/**
 * Whether an action is allowed, and whether it is limited to the imports the user handed in.
 *
 * @param string $action 'upload', 'read' or 'delete'
 * @param bool $canRead Right imports read
 * @param bool $canWrite Right imports write
 * @param bool $canOwn Right api own (own imports only)
 * @return array{allowed:bool,own_only:bool,missing:string} missing names the right to give when not allowed
 */
function auvorechnungsimport_api_access($action, $canRead, $canWrite, $canOwn)
{
	if ($action === 'upload') {
		return array('allowed' => $canWrite || $canOwn, 'own_only' => false, 'missing' => 'imports write (or api own)');
	}
	if ($action === 'read') {
		return array('allowed' => $canRead || $canWrite || $canOwn, 'own_only' => !$canRead && !$canWrite, 'missing' => 'imports read (or api own)');
	}
	// Deleting needs the full right: "own" does not include it.
	return array('allowed' => $action === 'delete' && $canWrite, 'own_only' => false, 'missing' => 'imports write');
}
