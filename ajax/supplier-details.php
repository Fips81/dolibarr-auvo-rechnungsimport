<?php
require_once __DIR__.'/bootstrap.php';

$supplierId = GETPOSTINT('fk_soc');
// Import-read allows the review screen, but third-party fields need Dolibarr's third-party access rules too
// (read right, sales-representative scope, external users).
restrictedArea($user, 'societe', $supplierId, '&societe');
$details = $supplierId > 0 ? AuvoRechnungsimportSupplierReviewService::loadSupplierFields($db, $supplierId) : array();
if (empty($details)) {
	http_response_code(404);
	print json_encode(array());
	exit;
}
// Same check as selfSupplierGuard() 'selected', so the review JS can refresh its own-company hint.
$details['is_own_company'] = auvorechnungsimport_is_own_company_supplier($db, array(), $supplierId) ? 1 : 0;
// Whether the partner already has supplier status; invoice creation promotes it otherwise (shown in the release dialog).
$partner = new Societe($db);
$details['is_supplier'] = $partner->fetch($supplierId) > 0 && !empty($partner->fournisseur) ? 1 : 0;
print json_encode($details,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
