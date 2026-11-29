<?php
/* Live duplicate check for the supplier invoice reference while the user types (read-only). */
require_once __DIR__.'/bootstrap.php';

// Revealing that a supplier invoice exists requires Dolibarr's supplier-invoice read permission.
if (!$user->hasRight('fournisseur', 'facture', 'lire') && !$user->hasRight('supplier_invoice', 'lire')) accessforbidden();

$supplierId = GETPOSTINT('fk_soc');
$refSupplier = trim((string) GETPOST('ref_supplier', 'alphanohtml'));
// Same lookup as the page load and the server-side check on submit.
$invoice = auvorechnungsimport_find_existing_invoice($db, $supplierId, $refSupplier);
print json_encode(array(
	'exists' => $invoice ? true : false,
	'ref' => $invoice ? (string) $invoice->ref : '',
	'url' => $invoice ? DOL_URL_ROOT.'/fourn/facture/card.php?facid='.((int) $invoice->id) : '',
), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
