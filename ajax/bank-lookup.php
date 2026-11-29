<?php
require_once __DIR__.'/bootstrap.php';

// Manual trigger of the optional bank-name lookup. The lookup function itself returns '' (and makes no
// external request) unless the admin enabled AUVORECHNUNGSIMPORT_BANK_LOOKUP.
$iban = strtoupper(preg_replace('/\s+/', '', trim((string) GETPOST('bank_iban', 'alphanohtml'))));
print json_encode(array(
	'enabled' => getDolGlobalInt('AUVORECHNUNGSIMPORT_BANK_LOOKUP') ? true : false,
	'bank_name' => $iban !== '' ? auvorechnungsimport_lookup_bank_name_from_iban($iban) : '',
));
