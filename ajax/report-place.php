<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Business partner of a new business trip on the receipt page (#29): its town and its contacts with their town, for
 * the destination of the trip. For employees taking receipts into expense reports, who may not read imports (so not
 * ajax/bootstrap.php). Dolibarr's third-party access rules apply (restrictedArea, and partnerPlaces() returns nothing
 * for a partner the user may not see).
 */
$res = 0;
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die('main.inc.php not found');

require_once dirname(__DIR__).'/core/lib/bootstrap.inc.php';

if (!isModEnabled('auvorechnungsimport') || AuvoRechnungsimportExpenseReportService::refusal($user) !== '') accessforbidden();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') accessforbidden('POST required');
auvorechnungsimport_check_token();

header('Content-Type: application/json; charset=UTF-8');
$socId = GETPOSTINT('socid');
if ($socId > 0) restrictedArea($user, 'societe', $socId, '&societe');
print json_encode(AuvoRechnungsimportExpenseReportService::partnerPlaces($db, $user, $socId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
