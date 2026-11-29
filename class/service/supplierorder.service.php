<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Coordinates the optional supplier-order workflow after invoice creation.
 * The order has its own transaction so order failures cannot roll back an invoice.
 */
class AuvoRechnungsimportSupplierOrderService
{
	/**
	 * Create a supplier order for goods receipt and report the outcome.
	 *
	 * @param DoliDB $db
	 * @param User $user
	 * @param FactureFournisseur $invoice
	 * @return array{order_id:int,url:string,warnings:array<int,string>,errors:array<int,string>}
	 */
	public static function create($db, $user, $invoice)
	{
		$warnings = array();
		$db->begin();
		$orderId = auvorechnungsimport_create_supplier_order($db, $user, $invoice, $warnings);
		if ($orderId > 0) {
			$db->commit();
			$order = new CommandeFournisseur($db);
			$order->fetch($orderId);
			return array('order_id' => (int) $orderId, 'url' => $order->getNomUrl(1), 'warnings' => $warnings, 'errors' => array());
		} else {
			$db->rollback();
			return array('order_id' => 0, 'url' => '', 'warnings' => array(), 'errors' => array_filter($invoice->errors));
		}
	}

	/**
	 * Release a linked supplier order while leaving the user on the import card.
	 *
	 * @param DoliDB $db
	 * @param User $user
	 * @param Translate $langs
	 * @param int $orderId
	 * @return array{done:bool,messages:array<int,string>,errors:array<int,string>}
	 */
	public static function release($db, $user, $langs, $orderId)
	{
		$order = new CommandeFournisseur($db);
		if ($order->fetch($orderId) <= 0) return array('done' => false, 'messages' => array(), 'errors' => array($langs->trans('AuvoRechnungsimportOrderNotFound')));

		$warnings = array();
		$done = auvorechnungsimport_release_supplier_order($order, $user, $warnings) === 1;
		return array('done' => $done, 'messages' => array_filter($warnings), 'errors' => array());
	}
}
