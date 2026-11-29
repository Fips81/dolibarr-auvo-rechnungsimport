<?php
/* Shared Dolibarr bootstrap and authorization for AuVo AJAX endpoints. */
$res = 0;
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die('main.inc.php not found');

require_once dirname(__DIR__).'/core/lib/bootstrap.inc.php';

if (!isModEnabled('auvorechnungsimport') || !$user->hasRight('auvorechnungsimport', 'imports', 'read')) accessforbidden();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') accessforbidden('POST required');
auvorechnungsimport_check_token();

header('Content-Type: application/json; charset=UTF-8');
