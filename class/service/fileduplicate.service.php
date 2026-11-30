<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Duplicate check by file content: finds an earlier file with exactly the same bytes among the module's own
 * imports and Dolibarr's ECM, and describes the original for the user. The pure helpers (hashes, path safety,
 * stored data) live in core/lib/auvorechnungsimport_filehash.php so the CLI tests can load them without Dolibarr.
 */
class AuvoRechnungsimportFileDuplicateService
{
	/**
	 * Earlier file with exactly the same content: first among the module's own imports, then among the files
	 * Dolibarr's ECM knows. Only imports received after file hashes were introduced carry a hash; older ones are
	 * not found. An import already linked to a supplier invoice is preferred, and An ECM candidate (found by the MD5 Dolibarr keeps) counts only
	 * when the real file still lies inside the data directory and has the same SHA-256.
	 *
	 * @param DoliDB $db
	 * @param string $sha256 SHA-256 of the new file
	 * @param string $md5 MD5 of the new file (the ECM index only knows MD5)
	 * @param int $excludeId Import id to ignore (the record being checked)
	 * @return array{source:string,id:int,ref:string,fk_facture_fourn:int,ecm_id?:int,filename?:string,filepath?:string,object_type?:string,object_id?:int}|null The best match
	 */
	public static function find($db, $sha256, $md5, $excludeId = 0)
	{
		$all = self::findAll($db, $sha256, $md5, $excludeId, 1);
		return $all ? $all[0] : null;
	}

	/**
	 * Every earlier file with exactly the same content, best first: the imports (each one, not only the first) and the
	 * ECM files. Which one comes first: one tied to a supplier invoice, then an ECM file attached to any document, then
	 * an earlier import, then a bare ECM file; on a tie the import wins. See find() for how a match is made.
	 *
	 * @param DoliDB $db
	 * @param string $sha256 SHA-256 of the new file
	 * @param string $md5 MD5 of the new file
	 * @param int $excludeId Import id to ignore (the record being checked)
	 * @param int $limit Most matches to return
	 * @return array<int,array<string,mixed>> Matches in the same form as find() returns
	 */
	public static function findAll($db, $sha256, $md5, $excludeId = 0, $limit = 8)
	{
		$sha256 = strtolower(trim((string) $sha256));
		$md5 = strtolower(trim((string) $md5));
		if (!auvorechnungsimport_is_hex_hash($sha256, 64)) return array();

		// The admin can switch either source off (both on by default); with both off there is no check.
		$candidates = array_merge(
			getDolGlobalInt('AUVORECHNUNGSIMPORT_HASHCHECK_IMPORTS', 1) ? self::findImports($db, $sha256, $excludeId) : array(),
			getDolGlobalInt('AUVORECHNUNGSIMPORT_HASHCHECK_ECM', 1) ? self::findEcm($db, $sha256, $md5) : array()
		);
		usort($candidates, function ($a, $b) { return auvorechnungsimport_duplicate_rank($a) <=> auvorechnungsimport_duplicate_rank($b); });
		return array_slice($candidates, 0, max(1, (int) $limit));
	}

	/**
	 * Every earlier import with the same file hash (see find()), each one once. A duplicate that was stored as such is
	 * listed too: the user wants to see all the places the file is already. Imports in the statuses chosen in the settings
	 * (default: error and rejected) are left out, so such a file can be uploaded again.
	 *
	 * @param DoliDB $db
	 * @param string $sha256
	 * @param int $excludeId
	 * @return array<int,array<string,mixed>>
	 */
	private static function findImports($db, $sha256, $excludeId)
	{
		$sql = "SELECT rowid, ref, fk_facture_fourn FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice";
		$sql .= " WHERE file_hash = '".$db->escape($sha256)."' AND entity IN (".getEntity('importedinvoice').")";
		// Imports in some statuses do not count as "already there", so such a file can be uploaded again. Setting
		// AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES; by default a failed analysis (error) and a rejected import.
		$validStatuses = array(
			ImportedInvoice::STATUS_PROCESSING, ImportedInvoice::STATUS_NEEDS_REVIEW, ImportedInvoice::STATUS_IMPORTED, ImportedInvoice::STATUS_MATCHED,
			ImportedInvoice::STATUS_QUEUED, ImportedInvoice::STATUS_SPAM_REVIEW, ImportedInvoice::STATUS_DUPLICATE, ImportedInvoice::STATUS_SPAM_CONFIRMED,
			ImportedInvoice::STATUS_REJECTED, ImportedInvoice::STATUS_ERROR,
		);
		$ignored = auvorechnungsimport_parse_status_list(getDolGlobalString('AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES', ImportedInvoice::STATUS_REJECTED.','.ImportedInvoice::STATUS_ERROR), $validStatuses);
		if ($ignored) $sql .= " AND status NOT IN (".implode(', ', $ignored).")";
		if ((int) $excludeId > 0) $sql .= " AND rowid <> ".((int) $excludeId);
		$sql .= " ORDER BY CASE WHEN status = ".((int) ImportedInvoice::STATUS_IMPORTED)." AND fk_facture_fourn > 0 THEN 0 WHEN fk_facture_fourn > 0 THEN 1 ELSE 2 END, date_creation ASC, rowid ASC".$db->plimit(10);
		$resql = $db->query($sql);
		$matches = array();
		while ($resql && ($row = $db->fetch_object($resql))) {
			$match = array('source' => 'import', 'id' => (int) $row->rowid, 'ref' => (string) $row->ref, 'fk_facture_fourn' => (int) $row->fk_facture_fourn);
			$matches[(int) $match['id']] = $match;
		}
		return array_values($matches);
	}

	/**
	 * Files in Dolibarr's ECM with the same content, each verified by SHA-256 (see find()).
	 *
	 * @param DoliDB $db
	 * @param string $sha256
	 * @param string $md5
	 * @return array<int,array<string,mixed>>
	 */
	private static function findEcm($db, $sha256, $md5)
	{
		$matches = array();
		// Dolibarr's ECM keeps the MD5 of each indexed file in ecm_files.label.
		if (auvorechnungsimport_is_hex_hash($md5, 32) && isModEnabled('ecm')) {
			$sqlEcm = "SELECT rowid, filepath, filename, src_object_type, src_object_id FROM ".MAIN_DB_PREFIX."ecm_files";
			$sqlEcm .= " WHERE label = '".$db->escape($md5)."' AND entity IN (".getEntity('ecmfiles').") ORDER BY rowid ASC".$db->plimit(20);
			$resEcm = $db->query($sqlEcm);
			while ($resEcm && ($ecm = $db->fetch_object($resEcm))) {
				$path = auvorechnungsimport_ecm_safe_path(DOL_DATA_ROOT, (string) $ecm->filepath, (string) $ecm->filename);
				if ($path === '') continue;
				$hashes = auvorechnungsimport_file_hashes(dol_osencode($path));
				if ($hashes === null || $hashes['sha256'] !== $sha256) continue;
				$ecmMatch = array('source' => 'ecm', 'id' => 0, 'ref' => '', 'fk_facture_fourn' => 0, 'ecm_id' => (int) $ecm->rowid, 'filename' => (string) $ecm->filename, 'filepath' => (string) $ecm->filepath);
				// The document the file is attached to (a supplier invoice, an order, ...): that is what the user wants to see.
				if (!empty($ecm->src_object_type) && (int) $ecm->src_object_id > 0) {
					$ecmMatch['object_type'] = (string) $ecm->src_object_type;
					$ecmMatch['object_id'] = (int) $ecm->src_object_id;
					if (in_array((string) $ecm->src_object_type, array('invoice_supplier', 'facture_fourn', 'supplier_invoice'), true)) $ecmMatch['fk_facture_fourn'] = (int) $ecm->src_object_id;
				}
				// A file indexed without a source object is usually still kept in the folder of its document: Dolibarr's own
				// directories end with the document reference (facture/<ref>, fournisseur/facture/<path>/<ref>, ...).
				if (empty($ecmMatch['object_type'])) {
					$folderObject = self::objectFromFolder($db, (string) $ecm->filepath);
					if ($folderObject) {
						$ecmMatch['object_type'] = $folderObject['type'];
						$ecmMatch['object_id'] = $folderObject['id'];
						if ($folderObject['type'] === 'invoice_supplier') $ecmMatch['fk_facture_fourn'] = $folderObject['id'];
					}
				}
				$matches[] = $ecmMatch;
			}
		}
		return $matches;
	}

	/**
	 * The document whose folder holds an ECM file, found from the folder name: the last folder of the path is the
	 * document reference for Dolibarr's standard document directories.
	 *
	 * @param DoliDB $db
	 * @param string $filepath ecm_files.filepath (relative to the data directory)
	 * @return array{type:string,id:int}|null
	 */
	private static function objectFromFolder($db, $filepath)
	{
		$filepath = trim($filepath, '/');
		$folderRef = basename($filepath);
		if ($folderRef === '' || $folderRef === $filepath) return null;
		// Directory prefix => element type understood by fetchObjectByElement().
		$prefixes = array(
			'fournisseur/facture/' => 'invoice_supplier',
			'fournisseur/commande/' => 'order_supplier',
			'facture/' => 'facture',
			'commande/' => 'commande',
			'propale/' => 'propal',
		);
		foreach ($prefixes as $prefix => $type) {
			if (strpos($filepath.'/', $prefix) !== 0) continue;
			try {
				$object = fetchObjectByElement(0, $type, $folderRef);
			} catch (Throwable $e) {
				dol_syslog('AuvoRechnungsimport: could not load '.$type.' '.$folderRef.': '.$e->getMessage(), LOG_WARNING);
				return null;
			}
			if (!is_object($object) || (int) $object->id <= 0) return null;
			// A reference can be used again after its document was deleted or renamed, so the folder name alone may point to an
			// unrelated document that merely has the same number now. A supplier invoice's own folder is fully known
			// (fournisseur/facture/<last two id digits>/<ref>): accept the match only if the file really lies there.
			if ($type === 'invoice_supplier' && function_exists('get_exdir')) {
				$ownFolder = 'fournisseur/facture/'.trim(get_exdir($object->id, 2, 0, 0, $object, 'invoice_supplier'), '/').'/'.dol_sanitizeFileName((string) $object->ref);
				if ($filepath !== $ownFolder) return null;
			}
			return array('type' => $type, 'id' => (int) $object->id);
		}
		return null;
	}

	/**
	 * Translation key (existing Dolibarr keys) naming the kind of document, for the element types an ECM file can belong to.
	 *
	 * @param string $type Element type as stored in ecm_files.src_object_type or found from the folder
	 * @return string Key, or '' if unknown
	 */
	private static function typeKey($type)
	{
		$keys = array(
			'invoice_supplier' => 'SupplierInvoice', 'facture_fourn' => 'SupplierInvoice', 'supplier_invoice' => 'SupplierInvoice',
			'facture' => 'CustomerInvoice', 'invoice' => 'CustomerInvoice',
			'order_supplier' => 'SupplierOrder', 'commande_fournisseur' => 'SupplierOrder', 'supplier_order' => 'SupplierOrder',
			'commande' => 'Order', 'order' => 'Order',
			'propal' => 'Proposal', 'societe' => 'ThirdParty', 'product' => 'Product',
		);
		return $keys[strtolower(trim((string) $type))] ?? '';
	}

	/**
	 * HTML naming the original of a file duplicate with its kind, e.g. "Lieferantenrechnung SI2611-0001": the supplier
	 * invoice if there is one, otherwise the earlier import, otherwise the document an ECM file is attached to (or whose
	 * folder it is in). A bare ECM file has no card Dolibarr can open without a directory id, so it is named, and only
	 * for users who may read ECM.
	 *
	 * @param DoliDB $db
	 * @param User $user
	 * @param Translate $langs
	 * @param array<string,mixed> $match Result of find(), or the same keys read back from the stored duplicate data
	 * @return string HTML (every value is escaped here)
	 */
	public static function link($db, $user, $langs, array $match)
	{
		$langs->loadLangs(array('bills', 'orders', 'propal', 'companies', 'products', 'auvorechnungsimport@auvorechnungsimport'));
		$typed = function ($key, $html) use ($langs) {
			return ($key !== '' ? dol_escape_htmltag($langs->transnoentities($key)).' ' : '').$html;
		};
		$invoiceHtml = '';
		if (!empty($match['fk_facture_fourn'])) {
			require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
			$invoice = new FactureFournisseur($db);
			if ($invoice->fetch((int) $match['fk_facture_fourn']) > 0) $invoiceHtml = $typed('SupplierInvoice', $invoice->getNomUrl(1));
		}
		if (!empty($match['id'])) {
			// An import is named as an import, on its own (several imports can lead to the same invoice).
			return $typed('AuvoRechnungsimportHashDuplicateTypeImport', '<a href="'.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.(int) $match['id'].'">'.dol_escape_htmltag((string) $match['ref']).'</a>');
		}
		if ($invoiceHtml !== '') return $invoiceHtml;
		if (!empty($match['ecm_id'])) {
			// Older stored duplicates know only the ECM id: look the document up now.
			if (empty($match['object_type']) && (int) $match['ecm_id'] > 0) {
				$sqlRow = "SELECT filepath, src_object_type, src_object_id FROM ".MAIN_DB_PREFIX."ecm_files WHERE rowid = ".((int) $match['ecm_id'])." AND entity IN (".getEntity('ecmfiles').")".$db->plimit(1);
				$resRow = $db->query($sqlRow);
				if ($resRow && ($row = $db->fetch_object($resRow))) {
					if (empty($match['filepath'])) $match['filepath'] = (string) $row->filepath;
					if (!empty($row->src_object_type) && (int) $row->src_object_id > 0) {
						$match['object_type'] = (string) $row->src_object_type;
						$match['object_id'] = (int) $row->src_object_id;
					} elseif ($folderObject = self::objectFromFolder($db, (string) $row->filepath)) {
						$match['object_type'] = $folderObject['type'];
						$match['object_id'] = $folderObject['id'];
					}
				}
			}
			if (!empty($match['object_type']) && !empty($match['object_id'])) {
				try {
					$attachedTo = fetchObjectByElement((int) $match['object_id'], (string) $match['object_type']);
					if (is_object($attachedTo) && method_exists($attachedTo, 'getNomUrl')) return $typed(self::typeKey((string) $match['object_type']), $attachedTo->getNomUrl(1));
				} catch (Throwable $e) {
					dol_syslog('AuvoRechnungsimport: could not load ECM source object '.$match['object_type'].': '.$e->getMessage(), LOG_WARNING);
				}
			}
			if (is_object($user) && $user->hasRight('ecm', 'read') && !empty($match['filename'])) {
				// Open the file itself through Dolibarr's document download (it checks the user's rights); a PDF opens in the
				// browser's viewer. Only for Dolibarr's standard folders; elsewhere the name is shown without a link.
				$fileHtml = dol_escape_htmltag((string) $match['filename']);
				$target = auvorechnungsimport_ecm_download_target((string) ($match['filepath'] ?? ''), (string) $match['filename']);
				if ($target) {
					// Same form as Dolibarr's own document links: attachment=0 shows the file in the viewer instead of downloading it.
					global $conf;
					$fileHtml = '<a href="'.DOL_URL_ROOT.'/document.php?modulepart='.urlencode($target['modulepart']).'&amp;attachment=0&amp;file='.urlencode($target['file']).'&amp;entity='.((int) (!empty($conf->entity) ? $conf->entity : 1)).'" target="_blank" rel="noopener">'.$fileHtml.'</a>';
				}
				return $langs->transnoentities('AuvoRechnungsimportHashDuplicateEcmFile', $fileHtml, dol_escape_htmltag((string) ($match['filepath'] ?? '')));
			}
			return dol_escape_htmltag($langs->transnoentities('AuvoRechnungsimportHashDuplicateEcm'));
		}
		return '';
	}
}
