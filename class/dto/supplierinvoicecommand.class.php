<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/** Explicit input contract for creating an invoice from the review form. */
class AuvoRechnungsimportSupplierInvoiceCommand
{
	/** @var ImportedInvoice */ public $import;
	/** @var array<string,mixed> */ public $extracted = array();
	/** @var AuvoRechnungsimportReviewRequest */ public $request;
	/** @var int */ public $supplierId = 0;
	/** @var string */ public $supplierMode = 'existing';
	/** @var array<string,mixed> */ public $supplierDetails = array();
	/** @var bool */ public $allowSupplierChanges = false;
	/** @var bool Take our customer number into the extrafield of an existing supplier */ public $customerNoTake = false;
	/** @var string */ public $bankMode = 'skip';
	/** @var int */ public $bankId = 0;
	/** @var bool Make a newly created bank account the supplier's default account */ public $bankSetDefault = true;
	/** @var array<string,string> */ public $bankActions = array();
	/** @var array<string,mixed> */ public $bankDetails = array();
	/** @var bool */ public $canUpdateBuyprice = false;
	/** @var string */ public $updateBuypriceMode = 'deny';
	/** @var bool */ public $updateBuyprice = false;
	/** @var bool */ public $canCreateProduct = false;
	/** @var bool New simple products may be created from lines */ public $canCreateNewProduct = false;
	/** @var string hide, show or required: whether a new product gets a purchase accounting account */ public $newProductBuyAccountMode = 'hide';
	/** @var bool */ public $isCreditNote = false;
	/** @var int Source invoice id validated by the card; only used for credit notes */ public $sourceInvoiceId = 0;
	/** @var bool */ public $smallBusiness19 = false;
	/** @var array<int,string> E-invoice without matching partner: notes about a VAT ID / tax number that differs from the chosen partner */ public $identifierMismatches = array();
	/** @var bool German supplier without VAT ID and tax number on an invoice above the small-amount limit: add a note to the draft */ public $taxIdMissing = false;
	/** @var bool */ public $totalMismatchDetected = false;
	/** @var string */ public $action = 'createinvoice';
	/** @var string */ public $lineInputErrorMessage = '';
	/** @var array<int,array<string,mixed>> */ public $lines = array();
	/** @var string optional, required or off: with off the invoice note names no reason */ public $leftOutReasonMode = 'optional';
	/** @var float Gross of the left-out and deleted lines from the validated review (taken off the PDF total in the check after creating) */ public $skippedGross = 0.0;
	/** @var array{name?:string,email?:string,phone?:string} Seller contact of the e-invoice (BG-6) */ public $sellerContact = array();
	/** @var bool Match or add the seller contact at the supplier and link it to the invoice */ public $syncSellerContact = false;
}
