<?php
require_once __DIR__.'/bootstrap.php';

$iban = strtoupper(preg_replace('/\s+/', '', trim((string) GETPOST('bank_iban', 'alphanohtml'))));
$vatId = strtoupper(trim((string) GETPOST('supplier_value_vat', 'restricthtml')));
print json_encode(array(
	'iban_valid' => $iban !== '' ? (bool) checkIbanForAccount(null, $iban) : null,
	'vat_id_valid' => $vatId !== '' ? auvorechnungsimport_vat_id_format_is_valid($vatId) : null,
));
