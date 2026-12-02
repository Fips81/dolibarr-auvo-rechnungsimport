(function () {
	"use strict";

	// Dolibarr's Select2 widgets announce changes via jQuery .trigger("change"), which does
	// not reach native addEventListener handlers. jQuery .on("change") sees both native and
	// triggered events, so bind SELECTs through jQuery when available (native as fallback).
	function onSelectChange(select, handler) {
		if (window.jQuery) {
			jQuery(select).on("change", handler);
		} else {
			select.addEventListener("change", handler);
		}
	}
	// null = not looked up yet (use the server-rendered value), else the AJAX result.
	var selectedOwnCompany = null;
	function setSelectedOwnCompany(value) {
		selectedOwnCompany = value;
		syncOwnCompanyGuard();
	}
	function onFieldChange(field, handler) {
		if (field.tagName === "SELECT") onSelectChange(field, handler);
		else field.addEventListener(field.type === "radio" || field.type === "checkbox" ? "change" : "input", handler);
	}

	// Detach large previews into a reusable second-screen window while preserving an inline restore path.
	function setStructuredLinkState(link, detached) {
		if (!link.dataset.showLabel) return;
		var icon = document.createElement("span");
		icon.className = "fas " + (detached ? "fa-eye" : "fa-external-link-alt");
		icon.setAttribute("aria-hidden", "true");
		// Icon-only links carry their text in title/aria-label only (set below).
		if (link.dataset.iconOnly === "1") link.replaceChildren(icon);
		else link.replaceChildren(icon, document.createTextNode(" " + (detached ? link.dataset.showLabel : link.dataset.openLabel)));
		if (detached) {
			link.dataset.restoreTarget = link.dataset.detachTarget;
			delete link.dataset.detachTarget;
			link.href = "#";
			link.removeAttribute("target");
			link.removeAttribute("rel");
			link.title = link.dataset.showLabel;
			link.setAttribute("aria-label", link.dataset.showLabel);
		} else {
			link.dataset.detachTarget = link.dataset.restoreTarget;
			delete link.dataset.restoreTarget;
			link.href = link.dataset.detachUrl;
			link.target = "auvorechnungsimport-viewer";
			link.rel = "noopener";
			link.title = link.dataset.openLabel;
			link.setAttribute("aria-label", link.dataset.openLabel);
		}
	}
	function syncDetachedViewState() {
		var layout = document.getElementById("auvorechnungsimport-review-layout");
		var preview = document.getElementById("auvorechnungsimport-review-preview");
		var splitter = document.getElementById("auvorechnungsimport-review-splitter");
		if (!layout || !preview) return;
		var viewerNodes = preview.querySelectorAll("#auvorechnungsimport-structured-viewer, #auvorechnungsimport-pdf-viewer");
		var hasVisibleViewer = Array.prototype.some.call(viewerNodes, function (viewer) { return !viewer.hidden && !viewer.closest("[hidden]"); });
		var hasInlineRestoreLink = Array.prototype.some.call(preview.querySelectorAll(".auvorechnungsimport-detach-viewer[data-restore-target]"), function (link) { return !link.closest("[hidden]"); });
		var hasDetachedViewer = Array.prototype.some.call(viewerNodes, function (viewer) { return viewer.hidden; });
		preview.hidden = !hasVisibleViewer && !hasInlineRestoreLink;
		layout.classList.toggle("is-detached", !hasVisibleViewer);
		if (splitter) splitter.hidden = !hasVisibleViewer;
		var restore = document.getElementById("auvorechnungsimport-viewer-restore");
		if (restore) {
			restore.classList.toggle("is-split", hasVisibleViewer);
			restore.classList.toggle("is-form-only", !hasVisibleViewer);
			restore.style.display = hasDetachedViewer ? "flex" : "none";
		}
	}
	document.querySelectorAll(".auvorechnungsimport-detach-viewer").forEach(function (link) {
		link.addEventListener("click", function (event) {
			if (link.dataset.restoreTarget) {
				event.stopPropagation();
				event.preventDefault();
				var restoreTarget = document.getElementById(link.dataset.restoreTarget);
				if (restoreTarget) restoreTarget.hidden = false;
				setStructuredLinkState(link, false);
				syncDetachedViewState();
				return;
			}
			if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
			event.stopPropagation();
			var targetId = link.dataset.detachTarget;
			if (!targetId) return;
			event.preventDefault();
			var detachedWindow = window.open(link.href, "auvorechnungsimport-viewer");
			if (!detachedWindow) return;
			try { detachedWindow.opener = null; } catch (ignore) {}
			window.setTimeout(function () {
				var target = document.getElementById(targetId);
				if (target) target.hidden = true;
				setStructuredLinkState(link, true);
				syncDetachedViewState();
			}, 0);
		});
	});
	var restoreViewer = document.getElementById("auvorechnungsimport-viewer-restore-button");
	if (restoreViewer) {
		restoreViewer.addEventListener("click", function () {
			var preview = document.getElementById("auvorechnungsimport-review-preview");
			var layout = document.getElementById("auvorechnungsimport-review-layout");
			var splitter = document.getElementById("auvorechnungsimport-review-splitter");
			if (preview) preview.querySelectorAll("#auvorechnungsimport-structured-viewer, #auvorechnungsimport-pdf-viewer").forEach(function (viewer) { viewer.hidden = false; });
			document.querySelectorAll(".auvorechnungsimport-detach-viewer[data-restore-target]").forEach(function (link) { setStructuredLinkState(link, false); });
			if (preview) preview.hidden = false;
			if (splitter) splitter.hidden = false;
			if (layout) layout.classList.remove("is-detached");
			var restore = document.getElementById("auvorechnungsimport-viewer-restore");
			if (restore) {
				restore.classList.remove("is-split", "is-form-only");
				restore.style.display = "none";
			}
		});
	}

	var reviewFormContainer = document.getElementById("auvorechnungsimport-review-form");
	var dueDateInput = document.getElementById("auvorechnungsimport-due-date");
	var dueDateManuallyChanged = false;
	if (dueDateInput) dueDateInput.addEventListener("input", function () { dueDateManuallyChanged = true; });
	// Ask the server to apply Dolibarr's payment-term rules whenever the invoice date or term changes.
	if (reviewFormContainer && dueDateInput && window.jQuery) {
		var dueRequest = 0;
		jQuery(document).on("change", "#cond_reglement_id, #auvorechnungsimport-invoice-date", function () {
			if (dueDateManuallyChanged) return;
			var requestId = ++dueRequest;
			var invoiceDate = jQuery("#auvorechnungsimport-invoice-date").val();
			var conditionId = jQuery("#cond_reglement_id").val();
			var form = reviewFormContainer.querySelector("form");
			var token = form ? form.querySelector('input[name="token"]') : null;
			if (!invoiceDate || !conditionId) { dueDateInput.value = ""; return; }
			dueDateInput.value = "";
			jQuery.ajax({
				url: reviewFormContainer.dataset.dueDateUrl,
				method: "POST",
				dataType: "json",
				data: { token: token ? token.value : "", invoice_date: invoiceDate, cond_reglement_id: conditionId }
			}).done(function (data) {
				if (requestId === dueRequest && !dueDateManuallyChanged) dueDateInput.value = data.due_date || "";
			}).fail(function (xhr) {
				if (window.console) console.error("AuVo due-date request failed", xhr.status, xhr.responseText);
			});
		});
	}

	// Optional bank lookup (only rendered when the admin enabled it): fills the bank name for the IBAN in the form, and the BIC if that field is empty.
	var bankLookupButton = document.querySelector(".auvorechnungsimport-bank-lookup");
	if (bankLookupButton && reviewFormContainer && reviewFormContainer.dataset.bankLookupUrl && window.jQuery) {
		bankLookupButton.addEventListener("click", function () {
			var form = reviewFormContainer.querySelector("form");
			var token = form ? form.querySelector('input[name="token"]') : null;
			var ibanInput = document.querySelector('[name="bank_iban"]');
			var nameInput = document.querySelector('[name="bank_name"]');
			var status = document.getElementById("auvorechnungsimport-bank-lookup-status");
			if (!ibanInput || !nameInput) return;
			if (status) { status.textContent = ""; status.classList.remove("is-invalid", "is-valid"); }
			bankLookupButton.disabled = true;
			jQuery.ajax({
				url: reviewFormContainer.dataset.bankLookupUrl,
				method: "POST",
				dataType: "json",
				data: { token: token ? token.value : "", bank_iban: ibanInput.value }
			}).done(function (data) {
				var found = data && data.bank_name ? String(data.bank_name) : "";
				var foundBic = data && data.bic ? String(data.bic) : "";
				if (found) {
					nameInput.value = found;
					nameInput.dispatchEvent(new Event("input", { bubbles: true }));
					nameInput.dispatchEvent(new Event("change", { bubbles: true }));
				}
				// The BIC of the invoice (or one typed by the user) is not overwritten.
				var bicInput = document.querySelector('[name="bank_bic"]');
				if (foundBic && bicInput && bicInput.value.trim() === "") {
					bicInput.value = foundBic;
					bicInput.dispatchEvent(new Event("input", { bubbles: true }));
					bicInput.dispatchEvent(new Event("change", { bubbles: true }));
					found = found || foundBic;
				}
				if (status) {
					status.textContent = found ? "" : (bankLookupButton.dataset.none || "");
					status.classList.toggle("is-invalid", !found);
				}
			}).fail(function (xhr) {
				if (window.console) console.error("AuVo bank lookup failed", xhr.status, xhr.responseText);
				if (status) { status.textContent = bankLookupButton.dataset.none || ""; status.classList.add("is-invalid"); }
			}).always(function () { bankLookupButton.disabled = false; });
		});
	}

	// One-click payment terms: pick the dictionary term, then the change handler above lets
	// Dolibarr compute the due date. A click is an explicit choice, so it overrides a manual date.
	var quickTermButtons = document.querySelectorAll(".auvorechnungsimport-quick-term");
	function syncQuickTerms() {
		var conditionSelect = document.getElementById("cond_reglement_id");
		var current = conditionSelect ? String(conditionSelect.value) : "";
		quickTermButtons.forEach(function (button) {
			var active = button.dataset.conditionId === current;
			button.classList.toggle("is-active", active);
			button.setAttribute("aria-pressed", active ? "true" : "false");
		});
	}
	quickTermButtons.forEach(function (button) {
		button.addEventListener("click", function () {
			var conditionSelect = document.getElementById("cond_reglement_id");
			if (!conditionSelect) return;
			dueDateManuallyChanged = false;
			if (window.jQuery) jQuery(conditionSelect).val(button.dataset.conditionId).trigger("change");
			else { conditionSelect.value = button.dataset.conditionId; conditionSelect.dispatchEvent(new Event("change", { bubbles: true })); }
			syncQuickTerms();
		});
	});
	if (quickTermButtons.length && window.jQuery) jQuery(document).on("change", "#cond_reglement_id", syncQuickTerms);

	// Live duplicate check of the supplier invoice reference (same lookup as the server check on submit).
	// Re-runs when the reference, the selected supplier or the supplier mode changes; debounced while typing.
	var refInput = document.querySelector('input[name="ref_supplier"]');
	var refNote = document.getElementById("auvorechnungsimport-ref-duplicate");
	if (refInput && refNote && reviewFormContainer && reviewFormContainer.dataset.invoiceRefUrl) {
		var refRequest = 0;
		var refTimer = null;
		var lastRefKey = null;
		var showRefDuplicate = function (data) {
			refNote.replaceChildren();
			if (!data || !data.exists) { refNote.hidden = true; return; }
			var template = refNote.dataset.template || "%s";
			var parts = template.split("%s");
			// The icon markup comes from Dolibarr's img_warning() rendered server-side, not from the response.
			var icon = document.createElement("span");
			icon.innerHTML = refNote.dataset.warningIcon || "";
			refNote.appendChild(icon);
			refNote.appendChild(document.createTextNode(" " + parts[0]));
			var link = document.createElement("a");
			link.href = data.url;
			link.textContent = data.ref;
			refNote.appendChild(link);
			if (parts.length > 1) refNote.appendChild(document.createTextNode(parts.slice(1).join("%s")));
			refNote.hidden = false;
		};
		var checkInvoiceRef = function () {
			var mode = (document.querySelector('input[name="supplier_mode"]:checked') || {}).value || "existing";
			var supplierSelectEl = document.getElementById("fk_soc");
			var supplierId = mode === "existing" && supplierSelectEl ? parseInt(supplierSelectEl.value, 10) || 0 : 0;
			var ref = refInput.value.trim();
			var key = supplierId + "|" + ref;
			if (key === lastRefKey) return;
			lastRefKey = key;
			var requestId = ++refRequest;
			// A new supplier cannot have existing invoices; an empty reference has nothing to compare.
			if (supplierId <= 0 || ref === "") { showRefDuplicate(null); return; }
			var form = refInput.form;
			var token = form ? form.querySelector('input[name="token"]') : null;
			var payload = new URLSearchParams();
			payload.set("token", token ? token.value : "");
			payload.set("fk_soc", String(supplierId));
			payload.set("ref_supplier", ref);
			window.fetch(reviewFormContainer.dataset.invoiceRefUrl, {
				method: "POST",
				headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
				body: payload.toString(),
				credentials: "same-origin"
			}).then(function (response) {
				if (!response.ok) throw new Error("HTTP " + response.status);
				return response.json();
			}).then(function (data) {
				if (requestId === refRequest) showRefDuplicate(data);
			}).catch(function (error) {
				// Keep the current note; the server re-checks duplicates when the invoice is created.
				if (requestId === refRequest) lastRefKey = null;
				if (window.console) console.error("AuVo invoice-ref check failed", error);
			});
		};
		refInput.addEventListener("input", function () {
			clearTimeout(refTimer);
			refTimer = setTimeout(checkInvoiceRef, 400);
		});
		refInput.addEventListener("change", function () { clearTimeout(refTimer); checkInvoiceRef(); });
		var refSupplierSelect = document.getElementById("fk_soc");
		if (refSupplierSelect) onSelectChange(refSupplierSelect, checkInvoiceRef);
		document.querySelectorAll('input[name="supplier_mode"]').forEach(function (radio) { radio.addEventListener("change", checkInvoiceRef); });
		// The page load already rendered the server result for the initial values.
		var initialMode = (document.querySelector('input[name="supplier_mode"]:checked') || {}).value || "existing";
		var initialSupplier = document.getElementById("fk_soc");
		lastRefKey = (initialMode === "existing" && initialSupplier ? parseInt(initialSupplier.value, 10) || 0 : 0) + "|" + refInput.value.trim();
	}

	var supplierRadios = document.querySelectorAll("input[name=supplier_mode]");
	var existingSupplier = document.getElementById("auvorechnungsimport-existing-supplier-row");
	var supplierName = document.getElementById("auvorechnungsimport-supplier-name");
	var supplierCountryInput = document.querySelector('[name="supplier_value_country"]');
	var supplierDetailsRequest = 0;
	var reviewCalculationsReady = false;
	var updateTotals = function () {};
	var validateIdentifiers = function () {};
	var initialSupplierMode = document.querySelector("input[name=supplier_mode]:checked");
	var initialSupplierSelect = document.getElementById("fk_soc");
	var lastSupplierMode = initialSupplierMode ? initialSupplierMode.value : "";
	var lastSupplierId = initialSupplierSelect ? initialSupplierSelect.value : "";
	// Keep supplier/bank comparisons and required conflict choices in sync with the selected master records.
	function updateDataDifferenceRows() {
		document.querySelectorAll("tr[data-compare-field]").forEach(function (row) {
			var field = row.getAttribute("data-compare-field") || "";
			var current = row.querySelector("[data-supplier-current-field], [data-bank-current-field]");
			var recognized = field.indexOf("supplier:") === 0
				? row.querySelector('[name="supplier_value_' + field.substring(9) + '"]')
				: row.querySelector("[data-bank-recognized-field]");
			var currentValue = current ? current.textContent : "";
			var recognizedValue = recognized ? recognized.value : "";
			var normalize = function (value) { return String(value || "").replace(/\s+/g, " ").trim().toLowerCase(); };
			var compareExisting = field.indexOf("supplier:") === 0
				? (document.querySelector('input[name="supplier_mode"]:checked') || {}).value === "existing"
				: (document.querySelector('input[name="bank_mode"]:checked') || {}).value === "existing";
			var requiredValue = ["supplier:name", "supplier:country", "supplier:address", "supplier:zip", "supplier:town"].indexOf(field) >= 0
				|| (field === "bank:iban" && (document.querySelector('input[name="bank_mode"]:checked') || {}).value !== "skip");
			// VAT ID / tax number of an e-invoice without matching partner: compared like the identifier search.
			var identifierGuard = row.getAttribute("data-identifier-guard") || "";
			if (identifierGuard) {
				normalize = identifierGuard === "tax_id"
					? function (value) { return String(value || "").replace(/[^0-9]/g, ""); }
					: function (value) { return String(value || "").replace(/[\s.\-]/g, "").toUpperCase(); };
			}
			var currentNormalized = normalize(currentValue);
			var recognizedNormalized = normalize(recognizedValue);
			var valuesEqual = currentNormalized === recognizedNormalized;
			var onlyNonEmptyChoice = requiredValue && !recognizedNormalized;
			var hasConflict = compareExisting && !valuesEqual && !onlyNonEmptyChoice;
			// Never overwrite a different identifier of the chosen partner; without the right to change partners keep everything.
			var identifierConflict = !!identifierGuard && compareExisting && currentNormalized !== "" && recognizedNormalized !== "" && !valuesEqual;
			var takeBlocked = compareExisting && (row.getAttribute("data-take-allowed") === "0" || identifierConflict);
			var conflictNote = row.querySelector(".auvorechnungsimport-identifier-conflict");
			if (conflictNote) conflictNote.hidden = !identifierConflict;
			if (takeBlocked) hasConflict = false;
			var action = row.querySelector("[data-compare-action]");
			if (action && takeBlocked) {
				action.value = "skip";
				action.hidden = true;
				action.dataset.requiresChoice = "0";
				delete action.dataset.userSelected;
			} else if (action) {
				action.dataset.requiresChoice = hasConflict ? "1" : "0";
				if (!action.dataset.userSelected) action.value = hasConflict ? "" : ((requiredValue && currentNormalized === "") || (currentNormalized === "" && recognizedNormalized !== "") ? "take" : "skip");
				// Bank: take/skip only exists for changing an existing account.
				var bankWithoutDecision = field.indexOf("bank:") === 0 && !compareExisting;
				if (bankWithoutDecision) action.value = "take";
				action.hidden = onlyNonEmptyChoice || bankWithoutDecision || (compareExisting && valuesEqual);
			}
			var actionResolved = compareExisting && action && (action.value === "take" || action.value === "skip")
				&& (!hasConflict || action.dataset.userSelected === "1");
			row.classList.toggle("auvorechnungsimport-value-diff", hasConflict && !actionResolved);
			if (current) {
				current.classList.toggle("auvorechnungsimport-value-overridden", !!actionResolved && action.value === "take" && !!recognizedNormalized);
				current.classList.toggle("auvorechnungsimport-value-selected-old", !!actionResolved && action.value === "skip" && !!currentNormalized);
			}
		var recognizedCell = recognized ? recognized.closest("td") : null;
		// Green marks what is taken over. With an existing supplier or bank account that is the resolved choice; for a new supplier
		// (no comparison, the take/skip choice is still shown) every value set to "take" is green, so take and skip are easy to tell apart.
		var showAsTaken = compareExisting ? (!!actionResolved && action.value === "take") : (!!action && !action.hidden && action.value === "take");
		if (recognizedCell) recognizedCell.classList.toggle("auvorechnungsimport-value-selected-new", showAsTaken && !!recognizedNormalized);
		});
	}
	// Fetch the selected partner through Dolibarr so the review compares against current database values.
	function loadSelectedSupplierDetails() {
		var supplierSelect = document.getElementById("fk_soc");
		var selectedMode = document.querySelector("input[name=supplier_mode]:checked");
		var cells = document.querySelectorAll("[data-supplier-current-field]");
		var requestId = ++supplierDetailsRequest;
		var currentMode = selectedMode ? selectedMode.value : "";
		var currentSupplierId = supplierSelect ? supplierSelect.value : "";
		var selectionChanged = lastSupplierMode !== currentMode || (currentMode === "existing" && lastSupplierId !== currentSupplierId);
		if (selectionChanged && lastSupplierMode !== "") {
			document.querySelectorAll('tr[data-compare-field^="supplier:"] [data-compare-action]').forEach(function (action) { delete action.dataset.userSelected; });
		}
		lastSupplierMode = currentMode;
		lastSupplierId = currentSupplierId;
		if (!selectedMode || selectedMode.value !== "existing" || !supplierSelect || parseInt(supplierSelect.value, 10) <= 0) {
			cells.forEach(function (cell) { cell.textContent = ""; });
			if (selectionChanged) setSelectedOwnCompany(false);
			updateDataDifferenceRows();
			if (reviewCalculationsReady) updateTotals();
			return;
		}
		// PHP already rendered the initially selected partner; only fetch when the selection changes.
		if (!selectionChanged && Array.prototype.some.call(cells, function (cell) { return cell.textContent.trim() !== ""; })) return;
		var form = supplierSelect.form;
		var token = form ? form.querySelector('input[name="token"]') : null;
		var payload = new URLSearchParams();
		payload.set("fk_soc", supplierSelect.value);
		payload.set("token", token ? token.value : "");
		cells.forEach(function (cell) { cell.textContent = ""; });
		updateDataDifferenceRows();
		window.fetch(reviewFormContainer.dataset.supplierDetailsUrl, {
			method: "POST",
			headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
			body: payload.toString(),
			credentials: "same-origin"
		}).then(function (response) {
			if (!response.ok) throw new Error("HTTP " + response.status);
			return response.json();
		}).then(function (details) {
			if (requestId !== supplierDetailsRequest) return;
			cells.forEach(function (cell) {
				var key = cell.getAttribute("data-supplier-current-field");
				cell.textContent = details[key] || "";
			});
			setSelectedOwnCompany(!!details.is_own_company);
			reviewFormContainer.dataset.selectedSupplierIsSupplier = details.is_supplier ? "1" : "0";
			updateDataDifferenceRows();
			if (reviewCalculationsReady) updateTotals();
			validateIdentifiers();
		}).catch(function (error) {
			if (requestId !== supplierDetailsRequest) return;
			cells.forEach(function (cell) { cell.textContent = ""; });
			// Unknown after a failed lookup; the server re-checks the own-company rule on submit.
			setSelectedOwnCompany(false);
			delete reviewFormContainer.dataset.selectedSupplierIsSupplier;
			updateDataDifferenceRows();
			if (reviewCalculationsReady) updateTotals();
			if (window.console) console.error("AuVo supplier details request failed", error);
		});
	}
	function syncSupplierMode() {
		var selected = document.querySelector("input[name=supplier_mode]:checked");
		var isNew = selected && selected.value === "new";
		if (existingSupplier) existingSupplier.style.display = isNew ? "none" : "";
		var supplierCodeRow = document.getElementById("auvorechnungsimport-supplier-code-row");
		if (supplierCodeRow) supplierCodeRow.style.display = isNew ? "" : "none";
		if (supplierName) supplierName.required = !!isNew;
		if (supplierCountryInput) supplierCountryInput.required = !!isNew;
		loadSelectedSupplierDetails();
	}
	supplierRadios.forEach(function (radio) { radio.addEventListener("change", syncSupplierMode); });
	var supplierSelect = document.getElementById("fk_soc");
	if (supplierSelect) {
		onSelectChange(supplierSelect, loadSelectedSupplierDetails);
	}
	var existingBankSelect = document.querySelector('[name="existing_bank_id"]');
	if (existingBankSelect) {
		onSelectChange(existingBankSelect, function () {
			var option = existingBankSelect.options[existingBankSelect.selectedIndex];
			var values = option ? {
				iban: option.dataset.iban || "",
				account_holder: option.dataset.accountHolder || "",
				bic: option.dataset.bic || "",
				bank_name: option.dataset.bankName || ""
			} : {};
			document.querySelectorAll("tr[data-compare-field^='bank:']").forEach(function (row) {
				var field = (row.getAttribute("data-compare-field") || "").substring(5);
				var current = row.querySelector("[data-bank-current-field]");
				if (current) current.textContent = values[field] || "";
				var action = row.querySelector("[data-compare-action]");
				if (action) delete action.dataset.userSelected;
			});
			updateDataDifferenceRows();
			updateTotals();
		});
	}
	document.querySelectorAll("tr[data-compare-field] input, tr[data-compare-field] select").forEach(function (field) {
		var updateComparison = function () {
			if (field.matches("[data-compare-action]")) {
				field.dataset.userSelected = "1";
			} else {
				var row = field.closest("tr[data-compare-field]");
				var action = row ? row.querySelector("[data-compare-action]") : null;
				if (action) delete action.dataset.userSelected;
			}
			updateDataDifferenceRows();
			updateTotals();
		};
		if (field.tagName === "SELECT") onSelectChange(field, updateComparison);
		else field.addEventListener("input", updateComparison);
	});
	updateDataDifferenceRows();
	syncSupplierMode();

	var ownCompanyOverrideLink = document.getElementById("auvorechnungsimport-own-company-override-link");
	var ownCompanyOverrideField = document.getElementById("supplier_self_guard_override_name");
	var ownCompanyOverrideStatus = document.getElementById("auvorechnungsimport-own-company-override-status");
	var ownCompanyGuard = document.getElementById("auvorechnungsimport-own-company-guard");
	var ownCompanyGuardMessage = document.getElementById("auvorechnungsimport-own-company-guard-message");
	var ownCompanyErrorIcon = document.getElementById("auvorechnungsimport-own-company-error-icon");
	var ownCompanyWarningIcon = document.getElementById("auvorechnungsimport-own-company-warning-icon");
	var ownCompanyGuardConfig = document.getElementById("auvorechnungsimport-own-company-guard-config");
	var ownCompanyGuardData = ownCompanyGuardConfig ? ownCompanyGuardConfig.dataset : {};
	var ownCompanyNames = [];
	try { ownCompanyNames = JSON.parse(ownCompanyGuardData.ownNames || "[]"); } catch (error) { ownCompanyNames = []; }
	function companyNameParts(value) {
		var normalized = String(value || "").replace(/[Ä]/g, "Ae").replace(/[Ö]/g, "Oe").replace(/[Ü]/g, "Ue")
			.replace(/[ä]/g, "ae").replace(/[ö]/g, "oe").replace(/[ü]/g, "ue").replace(/[ß]/g, "ss")
			.toLowerCase().replace(/[^a-z0-9]+/g, " ").trim();
		var ignored = ["e", "v", "ev", "gmbh", "ug", "ag", "kg", "ohg", "kgaa", "ltd", "inc", "llc", "sarl", "sasu", "sa", "sv", "fv", "der", "die", "das", "und", "von", "zu"];
		return normalized ? normalized.split(/\s+/).filter(function (token) { return token && !/^\d+$/.test(token) && ignored.indexOf(token) < 0; }) : [];
	}
	function companyNameTokens(parts) {
		var tokens = parts.slice();
		for (var start = 0; start < parts.length; start++) {
			for (var count = 2; count <= 4 && start + count <= parts.length; count++) {
				var joined = parts.slice(start, start + count).join("");
				if (joined.length >= 5) tokens.push(joined);
			}
		}
		return tokens.filter(function (token, index, list) { return list.indexOf(token) === index; });
	}
	function matchesOwnCompanyName(value) {
		var candidateParts = companyNameParts(value);
		if (!candidateParts.length) return false;
		var candidateKey = candidateParts.join("");
		var candidateTokens = companyNameTokens(candidateParts);
		return ownCompanyNames.some(function (name) {
			var ownParts = companyNameParts(name);
			if (!ownParts.length) return false;
			var ownKey = ownParts.join("");
			if (candidateKey.length >= 10 && ownKey.length >= 10 && candidateKey === ownKey) return true;
			var ownTokens = companyNameTokens(ownParts);
			var common = ownTokens.filter(function (token) { return candidateTokens.indexOf(token) >= 0; }).length;
			var smaller = Math.min(ownTokens.length, candidateTokens.length);
			return (common > 0 && common === ownTokens.length && common === candidateTokens.length) || (common >= 2 && common / Math.max(1, smaller) >= 0.8);
		});
	}
	function markOwnCompanyCause(row, isCause) {
		if (row) row.classList.toggle("auvorechnungsimport-own-company-cause", !!isCause);
	}
	function syncOwnCompanyGuard() {
		if (!ownCompanyGuard || !supplierName) return;
		// Structured e-invoice: nothing can be edited, so the server-rendered decision and message stand.
		if (ownCompanyGuardData.structured === "1") return;
		var currentMode = (document.querySelector('input[name="supplier_mode"]:checked') || {}).value || "existing";
		var vatInput = document.querySelector('[name="supplier_value_vat"]');
		var normalizedVat = String(vatInput ? vatInput.value : "").replace(/[\s.\-]/g, "").toUpperCase();
		var nameMatchesOwn = matchesOwnCompanyName(supplierName.value);
		var vatMatchesOwn = !!ownCompanyGuardData.ownVat && normalizedVat === ownCompanyGuardData.ownVat;
		var taxInput = document.querySelector('[name="supplier_value_tax_id"]');
		var normalizedTaxId = String(taxInput ? taxInput.value : "").replace(/[\s.\-\/]/g, "").toUpperCase();
		var taxMatchesOwn = !!ownCompanyGuardData.ownTaxId && normalizedTaxId === ownCompanyGuardData.ownTaxId;
		var matchesOwn = nameMatchesOwn || vatMatchesOwn || taxMatchesOwn;
		// The selected partner may change after page load; use the AJAX result once available.
		var selectedOwn = currentMode === "existing" && (selectedOwnCompany !== null ? selectedOwnCompany : ownCompanyGuardData.selectedOwn === "1");
		var normalizeName = function (value) { return String(value || "").trim().replace(/\s+/g, " ").toLowerCase(); };
		var currentName = normalizeName(supplierName.value);
		var savedOverride = normalizeName(ownCompanyGuardData.savedOverride);
		var savedOverrideMatches = !!savedOverride && savedOverride === currentName;
		var hasSelectedSupplier = !!supplierSelect && parseInt(supplierSelect.value, 10) > 0;
		// Mirrors AuvoRechnungsimportSupplierReviewService::selfSupplierGuard(): an override
		// only counts once saved, and a detected own name also blocks when no partner is selected.
		var blocked = selectedOwn || (matchesOwn && (currentMode === "new" || !hasSelectedSupplier) && !savedOverrideMatches);
		var visible = selectedOwn || matchesOwn;
		ownCompanyGuard.style.display = visible ? "" : "none";
		ownCompanyGuard.classList.toggle("error", blocked);
		ownCompanyGuard.classList.toggle("warning", !blocked);
		// Name which input causes the block and tint exactly those rows, so the user sees what to change.
		var detectedBlocks = blocked && !savedOverrideMatches && (currentMode === "new" || !hasSelectedSupplier);
		var structuredGuard = ownCompanyGuardData.structured === "1";
		var causes = [];
		if (blocked && selectedOwn && !structuredGuard) causes.push(ownCompanyGuardData.causeSelected);
		if (detectedBlocks && nameMatchesOwn) causes.push(ownCompanyGuardData.causeName);
		if (detectedBlocks && vatMatchesOwn) causes.push(ownCompanyGuardData.causeVat);
		if (detectedBlocks && taxMatchesOwn) causes.push(ownCompanyGuardData.causeTaxId);
		markOwnCompanyCause(document.getElementById("auvorechnungsimport-existing-supplier-row"), blocked && selectedOwn);
		markOwnCompanyCause(document.querySelector('tr[data-compare-field="supplier:name"]'), detectedBlocks && nameMatchesOwn);
		markOwnCompanyCause(document.querySelector('tr[data-compare-field="supplier:vat"]'), detectedBlocks && vatMatchesOwn);
		markOwnCompanyCause(document.querySelector('tr[data-compare-field="supplier:tax_id"]'), detectedBlocks && taxMatchesOwn);
		if (ownCompanyGuardMessage) ownCompanyGuardMessage.textContent = blocked
			? [ownCompanyGuardData.blockedText].concat(causes.filter(Boolean)).join(" ")
			: ownCompanyGuardData.warningText;
		if (ownCompanyErrorIcon) ownCompanyErrorIcon.style.display = blocked ? "" : "none";
		if (ownCompanyWarningIcon) ownCompanyWarningIcon.style.display = blocked ? "none" : "";
		// As before the refactor: the release link is offered whenever the guard blocks.
		// The dialog switches to "new supplier" with the typed name, which also resolves a selected own partner.
		// Structured e-invoice: the block cannot be lifted (the XML seller is fixed); point to rejecting instead.
		if (blocked && structuredGuard && ownCompanyGuardMessage) ownCompanyGuardMessage.textContent += " " + (ownCompanyGuardData.causeStructured || "");
		if (ownCompanyOverrideLink) ownCompanyOverrideLink.hidden = !blocked || structuredGuard;
	}
	if (supplierName && ownCompanyOverrideField) {
		supplierName.addEventListener("input", function () {
			ownCompanyOverrideField.value = "";
			if (ownCompanyOverrideStatus) {
				ownCompanyOverrideStatus.textContent = "";
				ownCompanyOverrideStatus.style.display = "none";
			}
			syncOwnCompanyGuard();
		});
	}
	document.querySelectorAll('input[name="supplier_mode"], [name="supplier_value_vat"]').forEach(function (input) {
		input.addEventListener(input.type === "radio" ? "change" : "input", syncOwnCompanyGuard);
	});
	syncOwnCompanyGuard();
	if (ownCompanyOverrideLink && ownCompanyOverrideField) {
		ownCompanyOverrideLink.addEventListener("click", function (event) {
			event.preventDefault();
			if (!supplierName || !supplierName.value.trim()) return;
			var data = ownCompanyOverrideLink.dataset;
			function acceptTypedName(input, errorNode, dialogNode) {
				var confirmedName = String(input.value || "").trim().replace(/\s+/g, " ");
				if (!confirmedName) {
					if (errorNode) { errorNode.textContent = data.nameRequired; errorNode.style.display = ""; }
					else window.alert(data.nameRequired);
					return false;
				}
				supplierName.value = confirmedName;
				var newSupplierRadio = document.querySelector('input[name="supplier_mode"][value="new"]');
				if (!newSupplierRadio) {
					if (errorNode) { errorNode.textContent = data.saveUnavailable; errorNode.style.display = ""; }
					else window.alert(data.saveUnavailable);
					return false;
				}
				newSupplierRadio.checked = true;
				newSupplierRadio.dispatchEvent(new Event("change", { bubbles: true }));
				supplierName.dispatchEvent(new Event("input", { bubbles: true }));
				ownCompanyOverrideField.value = confirmedName;
				syncOwnCompanyGuard();
				var form = ownCompanyOverrideField.form;
				var saveButton = form ? form.querySelector('button[name="action"][value="savereview"]') : null;
				if (!form || !saveButton) {
					if (errorNode) { errorNode.textContent = data.saveUnavailable; errorNode.style.display = ""; }
					else window.alert(data.saveUnavailable);
					return false;
				}
				if (!form.checkValidity()) {
					form.reportValidity();
					return false;
				}
				if (dialogNode && window.jQuery) jQuery(dialogNode).dialog("close");
				if (typeof form.requestSubmit === "function") form.requestSubmit(saveButton);
				else saveButton.click();
				return true;
			}
			if (!window.jQuery || !jQuery.fn.dialog) {
				var typed = window.prompt(data.detectedLabel + ": " + (data.detectedName || supplierName.value) + "\n\n" + data.instructions, "");
				if (typed === null) return;
				acceptTypedName({ value: typed }, null, null);
				return;
			}
			var content = document.createElement("div");
			var instructions = document.createElement("p");
			instructions.textContent = data.instructions;
			content.appendChild(instructions);
			var detected = document.createElement("p");
			var detectedLabel = document.createElement("strong");
			detectedLabel.textContent = data.detectedLabel + ": ";
			detected.appendChild(detectedLabel);
			detected.appendChild(document.createTextNode(data.detectedName || supplierName.value));
			content.appendChild(detected);
			var input = document.createElement("input");
			input.type = "text";
			input.className = "flat centpercent";
			input.autocomplete = "off";
			input.placeholder = data.placeholder;
			content.appendChild(input);
			var error = document.createElement("div");
			error.className = "error small";
			error.style.display = "none";
			content.appendChild(error);
			jQuery(content).dialog({
				modal: true,
				title: data.title,
				width: Math.min(520, Math.max(320, window.innerWidth - 40)),
				open: function () { input.focus(); },
				close: function () { jQuery(this).dialog("destroy").remove(); },
				buttons: [
					{ text: data.cancel, click: function () { jQuery(this).dialog("close"); } },
					{ text: data.confirm, click: function () { acceptTypedName(input, error, content); } }
				]
			});
		});
	}

	var bankRadios = document.querySelectorAll("input[name=bank_mode]");
	var existingBank = document.getElementById("auvorechnungsimport-existing-bank-row");
	var bankReviewRows = document.querySelectorAll(".auvorechnungsimport-bank-review-row");
	var bankPreview = document.getElementById("auvorechnungsimport-bank-preview");
	var bankIban = document.querySelector("input[name=bank_iban]");
	var bankPreviewIban = document.getElementById("auvorechnungsimport-bank-preview-iban");
	function syncBankMode(resetActions) {
		var selected = document.querySelector("input[name=bank_mode]:checked");
		var mode = selected ? selected.value : "skip";
		if (existingBank) existingBank.style.display = mode === "existing" ? "" : "none";
		var selectedAccount = existingBankSelect && existingBankSelect.selectedIndex >= 0 ? existingBankSelect.options[existingBankSelect.selectedIndex] : null;
		bankReviewRows.forEach(function (row) {
			row.style.display = mode === "skip" ? "none" : "table-row";
			var current = row.querySelector("[data-bank-current-field]");
			if (current) {
				var field = current.getAttribute("data-bank-current-field");
				var dataKey = field === "account_holder" ? "accountHolder" : (field === "bank_name" ? "bankName" : field);
				current.textContent = mode !== "skip" && selectedAccount && parseInt(selectedAccount.value, 10) > 0 ? (selectedAccount.dataset[dataKey] || "") : "";
			}
			var action = row.querySelector("[data-compare-action]");
			if (action && resetActions) delete action.dataset.userSelected;
		});
		if (bankPreview) bankPreview.style.display = mode === "new" ? "" : "none";
		var bankDefaultRow = document.getElementById("auvorechnungsimport-bank-default-row");
		var hasBankAccounts = !!existingBankSelect && Array.prototype.some.call(existingBankSelect.options, function (option) { return parseInt(option.value, 10) > 0; });
		if (bankDefaultRow) bankDefaultRow.style.display = mode === "new" && hasBankAccounts ? "" : "none";
		if (bankIban && bankPreviewIban) bankPreviewIban.textContent = bankIban.value;
		updateDataDifferenceRows();
	}
	bankRadios.forEach(function (radio) {
		radio.addEventListener("change", function () {
			syncBankMode(true);
			updateTotals();
		});
	});
	if (bankIban) bankIban.addEventListener("input", function () { syncBankMode(false); });
	syncBankMode();

	var paymentModeRow = document.getElementById("auvorechnungsimport-payment-mode-row");
	var paymentModeSelect = document.querySelector('[name="mode_reglement_id"]');
	var paymentModeNote = document.getElementById("auvorechnungsimport-payment-mode-note");
	if (paymentModeRow && paymentModeSelect && paymentModeRow.classList.contains("auvorechnungsimport-row-warning")) {
		onSelectChange(paymentModeSelect, function () {
			var chosen = parseInt(paymentModeSelect.value, 10) > 0;
			paymentModeRow.classList.toggle("auvorechnungsimport-row-warning", !chosen);
			if (paymentModeNote) paymentModeNote.hidden = chosen;
		});
	}

	var menuToggle = document.getElementById("auvorechnungsimport-menu-toggle");
	var menu = document.getElementById("id-left");
	if (menuToggle) {
		var body = document.body;
		// Pinned stays pinned across pages (per browser), like the preview width.
		var pinStorageKey = "auvorechnungsimport.reviewMenuPinned";
		var pinned = false;
		try { pinned = localStorage.getItem(pinStorageKey) === "1"; } catch (e) {}
		body.classList.add("auvorechnungsimport-menu-hidden");
		if (pinned) body.classList.add("auvorechnungsimport-menu-peek");
		function storePinned() {
			try { localStorage.setItem(pinStorageKey, pinned ? "1" : "0"); } catch (e) {}
		}
		function syncMenu() {
			var peek = body.classList.contains("auvorechnungsimport-menu-peek");
			// Pinned docks the menu: the content makes room instead of being covered.
			body.classList.toggle("auvorechnungsimport-menu-pinned", peek && pinned);
			menuToggle.style.left = peek && menu ? Math.max(0, menu.getBoundingClientRect().right - 25) + "px" : "0px";
			menuToggle.classList.toggle("is-pinned", peek && pinned);
			menuToggle.innerHTML = peek
				? '<span class="fas fa-thumbtack" aria-hidden="true"></span>'
				: '<span class="fas fa-angle-right" aria-hidden="true"></span>';
		}
		function showMenu() { if (!pinned) body.classList.add("auvorechnungsimport-menu-peek"); syncMenu(); }
		function hideMenu() { if (!pinned) body.classList.remove("auvorechnungsimport-menu-peek"); syncMenu(); }
		menuToggle.addEventListener("mouseenter", showMenu);
		menuToggle.addEventListener("focus", showMenu);
		menuToggle.addEventListener("click", function () {
			if (body.classList.contains("auvorechnungsimport-menu-peek")) {
				pinned = !pinned;
				if (!pinned) body.classList.remove("auvorechnungsimport-menu-peek");
			} else {
				pinned = true;
				body.classList.add("auvorechnungsimport-menu-peek");
			}
			storePinned();
			syncMenu();
		});
		if (menu) {
			menu.addEventListener("mouseenter", showMenu);
			menu.addEventListener("mouseleave", function () { if (!menuToggle.matches(":hover")) hideMenu(); });
		}
		menuToggle.addEventListener("mouseleave", function () { if (!menu || !menu.matches(":hover")) hideMenu(); });
		menuToggle.addEventListener("blur", hideMenu);
		window.addEventListener("resize", syncMenu);
		syncMenu();
	}

	var reviewShell = document.getElementById("auvorechnungsimport-review-shell");
	var reviewWidthToggle = document.getElementById("auvorechnungsimport-review-width-toggle");
	if (reviewShell && reviewWidthToggle) {
		var ficheReference = document.querySelector("#id-right > .fiche");
		// How far the expanded shell must reach beyond the .fiche container: its margin plus its padding.
		function syncFicheOffsets() {
			if (!ficheReference) return;
			var ficheStyle = window.getComputedStyle(ficheReference);
			var left = (parseFloat(ficheStyle.marginLeft) || 0) + (parseFloat(ficheStyle.paddingLeft) || 0);
			var right = (parseFloat(ficheStyle.marginRight) || 0) + (parseFloat(ficheStyle.paddingRight) || 0);
			reviewShell.style.setProperty("--auvorechnungsimport-fiche-offset-left", left + "px");
			reviewShell.style.setProperty("--auvorechnungsimport-fiche-offset-right", right + "px");
		}
		syncFicheOffsets();
		window.addEventListener("resize", syncFicheOffsets);
		var widthStorageKey = "auvorechnungsimport-review-wide";
		try { reviewShell.classList.toggle("is-wide", localStorage.getItem(widthStorageKey) === "1"); } catch (e) {}
		function updateWidthToggle() {
			var wide = reviewShell.classList.contains("is-wide");
			var icon = reviewWidthToggle.querySelector(".fas");
			if (icon) icon.className = "fas " + (wide ? "fa-compress" : "fa-expand");
			reviewWidthToggle.setAttribute("aria-pressed", wide ? "true" : "false");
		}
		reviewWidthToggle.addEventListener("click", function () {
			var wide = reviewShell.classList.toggle("is-wide");
			try { localStorage.setItem(widthStorageKey, wide ? "1" : "0"); } catch (e) {}
			updateWidthToggle();
			window.dispatchEvent(new Event("resize"));
		});
		updateWidthToggle();
	}

	var layout = document.getElementById("auvorechnungsimport-review-layout");
	var splitter = document.getElementById("auvorechnungsimport-review-splitter");
	// Persist the reviewer's preview/form split while constraining it to usable minimum widths.
	if (layout && splitter) {
		var storageKey = "auvorechnungsimport-review-preview-ratio";
		var ratio = 0.4;
		var resizing = false;
		try {
			var storedRatio = parseFloat(localStorage.getItem(storageKey));
			if (isFinite(storedRatio) && storedRatio >= 0.25 && storedRatio <= 0.65) ratio = storedRatio;
		} catch (e) {}
		function bounds() {
			var available = Math.max(1, layout.clientWidth - splitter.offsetWidth);
			var min = Math.min(280, available * 0.3);
			return { available: available, min: min, max: Math.max(min, Math.min(available * 0.65, available - 420)) };
		}
		function applyRatio(save) {
			if (window.matchMedia("(max-width:1100px)").matches) return;
			var limits = bounds();
			var width = Math.max(limits.min, Math.min(limits.max, limits.available * ratio));
			ratio = width / limits.available;
			layout.style.setProperty("--auvorechnungsimport-preview-width", width + "px");
			splitter.setAttribute("aria-valuenow", String(Math.round(ratio * 100)));
			if (save) try { localStorage.setItem(storageKey, String(ratio)); } catch (e) {}
		}
		function moveSplitter(event) {
			var limits = bounds();
			ratio = (event.clientX - layout.getBoundingClientRect().left) / limits.available;
			applyRatio(false);
		}
		splitter.addEventListener("pointerdown", function (event) {
			if (window.matchMedia("(max-width:1100px)").matches) return;
			resizing = true;
			layout.classList.add("is-resizing");
			document.body.classList.add("auvorechnungsimport-resizing");
			splitter.setPointerCapture(event.pointerId);
			moveSplitter(event);
			event.preventDefault();
		});
		splitter.addEventListener("pointermove", function (event) { if (resizing) moveSplitter(event); });
		function stopResize(event) {
			if (!resizing) return;
			resizing = false;
			layout.classList.remove("is-resizing");
			document.body.classList.remove("auvorechnungsimport-resizing");
			applyRatio(true);
			if (splitter.hasPointerCapture(event.pointerId)) splitter.releasePointerCapture(event.pointerId);
		}
		splitter.addEventListener("pointerup", stopResize);
		splitter.addEventListener("pointercancel", stopResize);
		splitter.addEventListener("keydown", function (event) {
			if (event.key !== "ArrowLeft" && event.key !== "ArrowRight") return;
			event.preventDefault();
			ratio += event.key === "ArrowRight" ? (event.shiftKey ? 0.05 : 0.02) : -(event.shiftKey ? 0.05 : 0.02);
			applyRatio(true);
		});
		window.addEventListener("resize", function () { applyRatio(false); });
		applyRatio(false);
	}

	var feedback = document.getElementById("auvorechnungsimport-lines-total-feedback");
	var lineTable = document.getElementById("auvorechnungsimport-lines-table");
	if (feedback && lineTable) {
	lineTable.addEventListener("change", function (event) {
		var product = event.target;
		if (!product.id || product.id.indexOf("lineprod_") !== 0) return;
		var picker = product.closest(".auvorechnungsimport-product-picker");
		if (!picker) return;
		var productId = picker.querySelector(".auvorechnungsimport-product-id");
		var lineIndex = product.id.substring(9);
		var touched = picker.querySelector('input[name="line_product_touched_' + lineIndex + '"]');
		var value = window.jQuery ? jQuery(product).val() : product.value;
		if (productId) productId.value = String(parseInt(value, 10) || 0);
		if (touched) touched.value = "1";
	});
	var decimal = feedback.dataset.decimal || ",";
	var thousands = feedback.dataset.thousands || ".";
	var expectedNet = feedback.dataset.expectedNet === "" ? null : parseFloat(feedback.dataset.expectedNet);
	var expectedGross = feedback.dataset.expectedGross === "" ? null : parseFloat(feedback.dataset.expectedGross);
	var totalMismatch = feedback.dataset.totalMismatch || "";
	var mismatchGrossText = feedback.dataset.mismatchGross || "";
	var mismatchNetText = feedback.dataset.mismatchNet || "";
	var mismatchNoLinesText = feedback.dataset.mismatchNoLines || "";
	var mismatchAdviceText = feedback.dataset.mismatchAdvice || "";
	var mismatchDraftDeniedText = feedback.dataset.mismatchDraftDenied || "";
	var mismatchDraftAllowedText = feedback.dataset.mismatchDraftAllowed || "";
	var allowDraftMismatch = feedback.dataset.allowDraftMismatch === "1";
	var noDetectedLines = feedback.dataset.noDetectedLines === "1";
	var skipWarning = feedback.dataset.skipWarning || "";
	var requiredFields = document.getElementById("auvorechnungsimport-required-fields");
	var missingFieldsText = feedback.dataset.missingFields || "";
	var conflictChoiceRequired = document.getElementById("auvorechnungsimport-conflict-choice-text");
	var conflictChoiceRequiredText = conflictChoiceRequired ? conflictChoiceRequired.textContent : "Resolve supplier and bank data differences.";
	var supplierLabel = feedback.dataset.fieldSupplier || "Supplier";
	var referenceLabel = feedback.dataset.fieldReference || "Supplier reference";
	var dateLabel = feedback.dataset.fieldDate || "Date";
	var germanTaxIdRequired = feedback.dataset.germanTaxIdRequired || "German suppliers should have a VAT ID or a tax number.";
	var germanTaxCheck = feedback.dataset.germanTaxCheck !== "0";
	// Warnings shown in the confirmation dialog; refreshed on every recalculation.
	var reviewWarnings = [];
	var germanTaxRequire = feedback.dataset.germanTaxRequire === "1";
	var germanTaxIdLabel = feedback.dataset.fieldTaxId || "VAT ID or tax number";
	var germanTaxDraftBlocked = feedback.dataset.germanTaxDraftBlocked || "Creating is not possible: the supplier's VAT ID or tax number is missing.";
	var germanTaxValidateBlocked = feedback.dataset.germanTaxValidateBlocked || "Direct validation is not possible: the supplier's VAT ID or tax number is missing.";
	var bankIbanRequiredNode = document.getElementById("auvorechnungsimport-bank-iban-required-text");
	var bankAccountRequiredNode = document.getElementById("auvorechnungsimport-bank-account-required-text");
	var bankIbanRequiredText = bankIbanRequiredNode ? bankIbanRequiredNode.textContent : "Enter an IBAN for the selected bank-account action.";
	var bankAccountRequiredText = bankAccountRequiredNode ? bankAccountRequiredNode.textContent : "Select an existing bank account.";
	var bankLabelTakenNode = document.getElementById("auvorechnungsimport-bank-label-taken-text");
	var bankLabelTakenText = bankLabelTakenNode ? bankLabelTakenNode.textContent : "The supplier already has a bank account with this bank name.";
	// Dolibarr allows a bank-account label once per supplier. Same rule as auvorechnungsimport_supplier_bank_label()
	// and the check in auvorechnungsimport_card.php; the server decides with the database collation, this compares
	// case- and accent-insensitively as an approximation of it.
	function bankLabelKey(label) {
		var key = String(label || "").trim().toLowerCase();
		return key.normalize ? key.normalize("NFD").replace(/[\u0300-\u036f]/g, "") : key;
	}
	function compactIban(value) {
		return String(value || "").replace(/\s+/g, "").toUpperCase();
	}
	function bankLabelTaken(bankMode) {
		var nameInput = document.querySelector('[name="bank_name"]');
		var accountSelect = document.querySelector('[name="existing_bank_id"]');
		if (!nameInput || !bankMode || bankMode === "skip") return false;
		// Refused by the server (e.g. a "new" supplier that matched an existing one, whose accounts the page does not list).
		if (nameInput.dataset.labelTaken !== undefined && bankLabelKey(nameInput.value) === bankLabelKey(nameInput.dataset.labelTaken)) return true;
		// The account list still belongs to the supplier recognized before; for a new supplier only the server knows its accounts.
		if ((document.querySelector('input[name="supplier_mode"]:checked') || {}).value === "new") return false;
		if (!accountSelect) return false;
		var options = Array.prototype.filter.call(accountSelect.options, function (option) { return option.value && option.value !== "0"; });
		var iban = compactIban((document.querySelector('[name="bank_iban"]') || {}).value);
		var label = nameInput.value.trim();
		var excludeId = "";
		if (bankMode === "existing") {
			var nameAction = document.querySelector('[name="bank_action_bank_name"]');
			if (!nameAction || nameAction.value !== "take" || label === "") return false;
			excludeId = accountSelect.value;
		} else {
			// A new account is not created when its IBAN is already on file, so its label cannot clash.
			if (iban === "" || options.some(function (option) { return compactIban(option.dataset.iban) === iban; })) return false;
			if (label === "") label = "IBAN " + iban.substring(0, 4) + "…" + iban.slice(-4);
		}
		var key = bankLabelKey(label);
		return options.some(function (option) {
			return option.value !== excludeId && option.dataset.label && bankLabelKey(option.dataset.label) === key;
		});
	}
	function markBankLabel(taken) {
		var nameInput = document.querySelector('[name="bank_name"]');
		if (!nameInput) return;
		nameInput.classList.toggle("auvorechnungsimport-input-invalid", taken);
		if (taken) nameInput.setAttribute("aria-invalid", "true");
		else nameInput.removeAttribute("aria-invalid");
		nameInput.title = taken ? bankLabelTakenText : "";
		var errorRow = document.getElementById("auvorechnungsimport-bank-label-error-row");
		var errorText = document.getElementById("auvorechnungsimport-bank-label-error");
		if (errorRow) errorRow.style.display = taken ? "" : "none";
		if (errorText) errorText.textContent = taken ? bankLabelTakenText : "";
	}
	var fieldLabels = {
		description: feedback.dataset.fieldDescription || "Description",
		quantity: feedback.dataset.fieldQuantity || "Quantity",
		price: feedback.dataset.fieldPrice || "Price",
		vat: feedback.dataset.fieldVat || "VAT",
		reason: feedback.dataset.fieldReason || "Reason",
		product: feedback.dataset.fieldProduct || "Product",
		account: feedback.dataset.fieldAccount || "Accounting code (purchase)",
		ref: feedback.dataset.fieldRef || "Ref.",
		newLabel: feedback.dataset.fieldLabel || "Label",
		name: feedback.dataset.fieldName || "Name",
		address: feedback.dataset.fieldAddress || "Address",
		zip: feedback.dataset.fieldZip || "Postal code",
		town: feedback.dataset.fieldTown || "City",
		country: feedback.dataset.fieldCountry || "Country",
		line: feedback.dataset.fieldLine || "Line"
	};
	var identifierValidationText = document.getElementById("auvorechnungsimport-identifier-validation-text");
	var ibanValidationStatus = document.getElementById("auvorechnungsimport-iban-live-status");
	var vatValidationStatus = document.getElementById("auvorechnungsimport-vat-id-live-status");
	var identifierValidationTimer = null;
	var identifierValidationSequence = 0;
	function setIdentifierStatus(status, input, isValid, validText, invalidText, noteText) {
		if (!status || !input) return;
		status.classList.remove("is-valid", "is-invalid", "is-unavailable");
		input.classList.remove("auvorechnungsimport-input-valid", "auvorechnungsimport-input-invalid");
		if (isValid === null || isValid === undefined) {
			status.textContent = "";
			status.removeAttribute("title");
			status.removeAttribute("aria-label");
			input.removeAttribute("aria-invalid");
			return;
		}
		status.classList.add(isValid ? "is-valid" : "is-invalid");
		input.classList.add(isValid ? "auvorechnungsimport-input-valid" : "auvorechnungsimport-input-invalid");
		status.textContent = isValid ? validText : invalidText;
		if (noteText) status.title = noteText;
		else status.removeAttribute("title");
		status.removeAttribute("aria-label");
		input.setAttribute("aria-invalid", isValid ? "false" : "true");
	}
	validateIdentifiers = function () {
		// Debounce live checks; the server repeats them on submit, so this feedback is not a security boundary.
		if (identifierValidationTimer) window.clearTimeout(identifierValidationTimer);
		var sequence = ++identifierValidationSequence;
		var vatInput = document.querySelector('[name="supplier_value_vat"]');
		var countryInput = document.querySelector('[name="supplier_value_country"]');
		var bankIbanInput = document.querySelector('[name="bank_iban"]');
		if (!identifierValidationText || (!vatInput && !bankIbanInput)) return;
		var vatValue = vatInput ? String(vatInput.value || "").trim() : "";
		var countryValue = countryInput ? String(countryInput.value || "").trim() : "";
		var supplierMode = document.querySelector('input[name="supplier_mode"]:checked');
		var countryRow = countryInput ? countryInput.closest('tr[data-compare-field]') : null;
		var countryAction = countryRow ? countryRow.querySelector('[data-compare-action]') : null;
		var countryCurrent = countryRow ? countryRow.querySelector('[data-supplier-current-field]') : null;
		if (countryAction && countryAction.value === "skip" && supplierMode && supplierMode.value === "existing" && countryCurrent) countryValue = countryCurrent.textContent.trim();
		var bankMode = document.querySelector('input[name="bank_mode"]:checked');
		var bankRow = bankIbanInput ? bankIbanInput.closest('tr[data-compare-field]') : null;
		var bankAction = bankRow ? bankRow.querySelector('[data-compare-action]') : null;
		var bankCurrent = bankRow ? bankRow.querySelector('[data-bank-current-field]') : null;
		var ibanValue = bankIbanInput ? String(bankIbanInput.value || "").trim() : "";
		if (bankAction && bankAction.value === "skip" && bankMode && bankMode.value === "existing" && bankCurrent) ibanValue = bankCurrent.textContent.trim();
		if (!vatValue) setIdentifierStatus(vatValidationStatus, vatInput, null, "", "");
		if (!ibanValue) setIdentifierStatus(ibanValidationStatus, bankIbanInput, null, "", "");
		if (!vatValue && !ibanValue) return;
		var form = (vatInput && vatInput.form) || (bankIbanInput && bankIbanInput.form);
		var token = form && form.querySelector('[name="token"]');
		if (!token) return;
		identifierValidationTimer = window.setTimeout(function () {
			var body = new URLSearchParams();
			body.set("token", token.value);
			body.set("supplier_value_vat", vatValue);
			body.set("supplier_value_country", countryValue);
			body.set("bank_iban", ibanValue);
			fetch(reviewFormContainer.dataset.identifierUrl, { method: "POST", credentials: "same-origin", headers: { "Accept": "application/json", "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" }, body: body.toString() })
				.then(function (response) { if (!response.ok) throw new Error("Identifier check failed"); return response.json(); })
				.then(function (result) {
					if (sequence !== identifierValidationSequence) return;
					setIdentifierStatus(ibanValidationStatus, bankIbanInput, result.iban_valid, identifierValidationText.dataset.ibanValid || "Valid IBAN", identifierValidationText.dataset.ibanInvalid || "Invalid IBAN");
					setIdentifierStatus(vatValidationStatus, vatInput, result.vat_id_valid, identifierValidationText.dataset.vatValid || "VAT ID format accepted", identifierValidationText.dataset.vatInvalid || "Invalid VAT ID format", identifierValidationText.dataset.vatNote || "");
				})
				.catch(function (error) {
					if (sequence !== identifierValidationSequence) return;
					setIdentifierStatus(ibanValidationStatus, bankIbanInput, null, "", "");
					if (vatValue && vatValidationStatus) {
						vatValidationStatus.classList.remove("is-valid");
						vatValidationStatus.classList.add("is-unavailable");
						vatValidationStatus.textContent = identifierValidationText.dataset.vatUnavailable || "VAT ID format check unavailable";
						vatInput.classList.remove("auvorechnungsimport-input-valid", "auvorechnungsimport-input-invalid");
						vatInput.removeAttribute("aria-invalid");
					}
					if (window.console) console.warn("AuVo VAT ID format check failed", error);
				});
		}, 400);
		};
	reviewCalculationsReady = true;
	function formatAmount(value) {
		var parts = Math.abs(value).toFixed(2).split(".");
		return (value < 0 ? "-" : "") + parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousands) + decimal + parts[1];
	}
	function mismatchDetail(template, expected, actual) {
		return template.replace("__EXPECTED__", formatAmount(expected)).replace("__ACTUAL__", formatAmount(actual));
	}
	// Yellow frame on one control of the new-article line (not on the whole cell, which would frame every field in it).
	function markNewProductField(control, missing) {
		if (!control) return;
		var target = control.tagName === "SELECT" ? control.closest(".auvorechnungsimport-new-product-account") : control;
		if (target) target.classList.toggle("auvorechnungsimport-field-missing", !!missing);
	}
	function markRequiredCell(control, missing, required) {
		if (!control) return;
		var cell = control.closest("td");
		if (!cell) return;
		var compareRow = cell.closest("tr[data-compare-field]");
		if (missing && compareRow) {
			var choice = compareRow.querySelector("[data-compare-action]");
			if (compareRow.classList.contains("auvorechnungsimport-value-diff") || (choice && choice.dataset.requiresChoice === "1")) {
				missing = false;
				required = false;
			}
		}
		cell.classList.toggle("auvorechnungsimport-required-missing", !!missing);
		cell.classList.toggle("auvorechnungsimport-required-indicator", !!required);
	}
	function parseAmount(value) {
		value = (value || "").replace(/\s/g, "");
		if (thousands) value = value.split(thousands).join("");
		if (decimal && decimal !== ".") value = value.replace(decimal, ".");
		var amount = parseFloat(value);
		return Number.isFinite(amount) ? amount : null;
	}
	// Whether a line row has an amount (quantity × price not 0). An info line without one needs no VAT rate and no
	// reason. Mirrors AuvoRechnungsimportLeftOutLinesService::hasAmount().
	function lineHasAmount(row) {
		if (!row) return true;
		var qtyField = row.querySelector(".auvorechnungsimport-line-qty");
		var priceField = row.querySelector(".auvorechnungsimport-line-price");
		var amount = (qtyField ? parseAmount(qtyField.value) || 0 : 0) * (priceField ? parseAmount(priceField.value) || 0 : 0);
		return Math.abs(amount) >= 0.005;
	}
	// Amounts of lines the user deleted: taken off the expected totals like omitted lines.
	// Lines deleted before the review was saved are no longer on the page; the server hands in their sum.
	var deletedNet = parseFloat(feedback.dataset.deletedNet) || 0, deletedGross = parseFloat(feedback.dataset.deletedGross) || 0;
	updateTotals = function () {
		// Mirror server-side line, required-field and tax-country checks to explain blockers before submission.
		var sumNet = 0, sumGross = 0, booked = 0, skipped = 0, skippedNet = 0, skippedGross = 0, count = 0, valid = true, hasPositiveVat = false;
		var missing = [];
		var lineNumber = 0;
		document.querySelectorAll("tr.auvorechnungsimport-line").forEach(function (row) {
			lineNumber++;
			var modeSelect = row.querySelector("select.auvorechnungsimport-mode");
			if (!modeSelect) return;
			var mode = modeSelect.value;
			var reasonField = row.querySelector(".auvorechnungsimport-line-reason");
			var reasonWrap = reasonField ? reasonField.parentNode : null;
			if (reasonWrap) reasonWrap.style.display = mode === "skip" ? "" : "none";
			// Mirrors AuvoRechnungsimportInvoiceValidationService::validateLines() (left-out line with an amount under "required").
			var rowHasAmount = lineHasAmount(row);
			var reasonRequired = mode === "skip" && feedback.dataset.reasonMode === "required" && rowHasAmount;
			var reasonMissing = reasonRequired && !!reasonField && !reasonField.value.trim();
			// Same yellow frame and star as the other required values (the class is on the wrapper of the field).
			if (reasonWrap) {
				reasonWrap.classList.toggle("auvorechnungsimport-required-missing", reasonMissing);
				reasonWrap.classList.toggle("auvorechnungsimport-required-indicator", reasonRequired);
			}
			// The star of the placeholder follows the same rule (the template sets it for every line under "required").
			if (reasonField) {
				if (reasonField.dataset.placeholderBase === undefined) reasonField.dataset.placeholderBase = reasonField.placeholder.replace(/ \*$/, "");
				reasonField.placeholder = reasonField.dataset.placeholderBase + (feedback.dataset.reasonMode === "required" && rowHasAmount ? " *" : "");
			}
			// Leaving out or deleting a line takes its gross amount off the expected totals, which needs the VAT rate.
			// An info line without an amount (quantity 0 or price 0) needs none. Mirrors validateLines() and AuvoRechnungsimportLeftOutLinesService::deletionAllowed().
			var vatField = row.querySelector(".auvorechnungsimport-line-vat");
			if (vatField) {
				var noVat = vatField.value.trim() === "" && rowHasAmount;
				Array.prototype.forEach.call(modeSelect.options, function (option) {
					if (option.value === "skip" || option.value === "delete") {
						option.disabled = noVat;
						option.title = noVat ? (modeSelect.dataset.needVat || "") : "";
					}
				});
			}
			var qtyInput = row.querySelector(".auvorechnungsimport-line-qty");
			var priceInput = row.querySelector(".auvorechnungsimport-line-price");
			var vatInput = row.querySelector(".auvorechnungsimport-line-vat");
			var labelInput = row.querySelector("input[name^=line_label_]");
			if (!qtyInput || !priceInput || !vatInput || !labelInput) return;
			var qty = parseAmount(qtyInput.value);
			var unit = parseAmount(priceInput.value);
			var vat = parseAmount(vatInput.value);
			var product = document.getElementById("lineprod_" + modeSelect.name.replace("line_mode_", ""));
			var variant = row.querySelector("input[name^=create_variant_]");
			// A new product to be created counts like a selected one (it gets created with the invoice).
			var newProduct = row.querySelector("input.auvorechnungsimport-create-product");
			if (newProduct && newProduct.checked) variant = newProduct;
			var refInput = row.querySelector("input[name^=line_ref_supplier_]");
			var hasLineInput = labelInput.value.trim() || (refInput && refInput.value.trim()) || qtyInput.value.trim() || priceInput.value.trim() || vatInput.value.trim() || (product && parseInt(product.value, 10) > 0) || (variant && variant.checked);
			if (!hasLineInput) {
				[labelInput, qtyInput, priceInput, vatInput, row.querySelector(".auvorechnungsimport-product-picker")].forEach(function (control) { markRequiredCell(control, false, false); });
				return;
			}
			if (reasonMissing) { missing.push(fieldLabels.reason + " (" + fieldLabels.line + " " + lineNumber + ")"); valid = false; }
			markRequiredCell(labelInput, mode !== "skip" && !labelInput.value.trim(), mode !== "skip");
			markRequiredCell(qtyInput, mode !== "skip" && (!qtyInput.value.trim() || qty === null || qty === 0), mode !== "skip");
			markRequiredCell(priceInput, mode !== "skip" && (!priceInput.value.trim() || unit === null), mode !== "skip");
			markRequiredCell(vatInput, mode !== "skip" && (!vatInput.value.trim() || vat === null || vat < 0 || vat > 100), mode !== "skip");
			markRequiredCell(row.querySelector(".auvorechnungsimport-product-picker"), mode === "book" && (!product || parseInt(product.value, 10) <= 0) && !(variant && variant.checked), mode === "book");
			if (mode !== "skip") {
				if (vat !== null && vat > 0) hasPositiveVat = true;
				if (!labelInput.value.trim()) missing.push(fieldLabels.description + " (" + fieldLabels.line + " " + lineNumber + ")");
				if (!qtyInput.value.trim() || qty === null || qty === 0) missing.push(fieldLabels.quantity + " (" + fieldLabels.line + " " + lineNumber + ")");
				if (!priceInput.value.trim() || unit === null) missing.push(fieldLabels.price + " (" + fieldLabels.line + " " + lineNumber + ")");
				if (!vatInput.value.trim() || vat === null || vat < 0 || vat > 100) missing.push(fieldLabels.vat + " (" + fieldLabels.line + " " + lineNumber + ")");
				if (mode === "book" && (!product || parseInt(product.value, 10) <= 0) && !(variant && variant.checked)) missing.push(fieldLabels.product + " (" + fieldLabels.line + " " + lineNumber + ")");
			}
			if (mode !== "skip" && (!labelInput.value.trim() || !qtyInput.value.trim() || qty === 0 || !priceInput.value.trim() || !vatInput.value.trim())) valid = false;
			if (mode === "book" && (!product || parseInt(product.value, 10) <= 0) && !(variant && variant.checked)) valid = false;
			if (mode !== "skip" && (qty === null || unit === null || vat === null || vat < 0 || vat > 100)) valid = false;
			// A new article needs its reference, and its purchase account when the setting says so: yellow frame and an entry
			// in the list of missing values, like every other required value (the server checks both again).
			var creatingProduct = mode === "book" && !!newProduct && newProduct.checked && (!product || parseInt(product.value, 10) <= 0);
			var newRefInput = row.querySelector('[name^="new_product_ref_"]');
			var newAccountInput = row.querySelector('[name^="new_product_account_"]');
			var newRefMissing = creatingProduct && feedback.dataset.refRequired === "1" && !!newRefInput && !String(newRefInput.value || "").trim();
			var newAccountMissing = creatingProduct && feedback.dataset.accountRequired === "1" && !!newAccountInput && ["", "-1"].indexOf(String(newAccountInput.value || "").trim()) >= 0;
			var newLabelInput = row.querySelector('[name^="new_product_label_"]');
			var newLabelMissing = creatingProduct && !!newLabelInput && !String(newLabelInput.value || "").trim();
			markNewProductField(newLabelInput, newLabelMissing);
			if (newLabelMissing) { missing.push(fieldLabels.newLabel + " (" + fieldLabels.line + " " + lineNumber + ")"); valid = false; }
			markNewProductField(newRefInput, newRefMissing);
			markNewProductField(newAccountInput, newAccountMissing);
			if (newRefMissing) { missing.push(fieldLabels.ref + " (" + fieldLabels.line + " " + lineNumber + ")"); valid = false; }
			if (newAccountMissing) { missing.push(fieldLabels.account + " (" + fieldLabels.line + " " + lineNumber + ")"); valid = false; }
			var base = (qty || 0) * (unit || 0), net, gross;
			if (row.dataset.priceBase === "TTC") { gross = base; net = vat > 0 ? base / (1 + vat / 100) : base; }
			else { net = base; gross = base * (1 + vat / 100); }
			net = Math.round(net * 100) / 100;
			gross = Math.round(gross * 100) / 100;
			row.dataset.netValue = net;
			row.dataset.grossValue = gross;
			var lineTotal = row.querySelector(".auvorechnungsimport-line-total");
			if (lineTotal) lineTotal.textContent = formatAmount(base);
			row.classList.toggle("opacitymedium", mode === "skip");
			if (mode === "skip") { skipped += gross; skippedNet += net; skippedGross += gross; }
			else { sumNet += net; sumGross += gross; booked += row.dataset.priceBase === "TTC" ? gross : net; count++; }
		});
		var tolerance = Math.max(0.02, 0.01 * count);
		var netMismatch = count > 0 && expectedNet !== null && Math.abs(sumNet - (expectedNet - skippedNet - deletedNet)) > tolerance;
		var grossMismatch = count > 0 && expectedGross !== null && Math.abs(sumGross - (expectedGross - skippedGross - deletedGross)) > tolerance;
		var supplierMode = document.querySelector("input[name=supplier_mode]:checked");
		var supplierSelect = document.getElementById("fk_soc");
		var effectiveSupplierValue = function (field) {
			var row = document.querySelector('tr[data-compare-field="supplier:' + field + '"]');
			var input = row ? row.querySelector('[name="supplier_value_' + field + '"]') : null;
			var action = row ? row.querySelector("[data-compare-action]") : null;
			var current = row ? row.querySelector("[data-supplier-current-field]") : null;
			if (action && action.value === "skip") return supplierMode && supplierMode.value === "existing" && current ? current.textContent.trim() : "";
			return input ? String(input.value || "").trim() : "";
		};
		var effectiveSupplierName = effectiveSupplierValue("name");
		var effectiveSupplierCountry = effectiveSupplierValue("country");
		markRequiredCell(document.querySelector('[name="supplier_value_name"]'), !effectiveSupplierName, true);
		var effectiveSupplierAddress = effectiveSupplierValue("address");
		var effectiveSupplierZip = effectiveSupplierValue("zip");
		var effectiveSupplierTown = effectiveSupplierValue("town");
		markRequiredCell(document.querySelector('[name="supplier_value_address"]'), !effectiveSupplierAddress, true);
		markRequiredCell(document.querySelector('[name="supplier_value_zip"]'), !effectiveSupplierZip, true);
		markRequiredCell(document.querySelector('[name="supplier_value_town"]'), !effectiveSupplierTown, true);
		markRequiredCell(document.querySelector('[name="supplier_value_country"]'), !effectiveSupplierCountry, true);
		if (!effectiveSupplierName) { missing.push(fieldLabels.name); valid = false; }
		if (!effectiveSupplierAddress) { missing.push(fieldLabels.address); valid = false; }
		if (!effectiveSupplierZip) { missing.push(fieldLabels.zip); valid = false; }
		if (!effectiveSupplierTown) { missing.push(fieldLabels.town); valid = false; }
		if (!effectiveSupplierCountry) { missing.push(fieldLabels.country); valid = false; }
		var effectiveSupplierVat = effectiveSupplierValue("vat");
		var effectiveSupplierTaxId = effectiveSupplierValue("tax_id");
		var taxCountryConfig = document.getElementById("auvorechnungsimport-tax-country-config");
		var taxCountryError = document.getElementById("auvorechnungsimport-tax-country-error");
		var tenantCountry = taxCountryConfig ? String(taxCountryConfig.dataset.tenantCountry || "").trim().toUpperCase() : "";
		var tenantUsesVat = taxCountryConfig && taxCountryConfig.dataset.tenantUsesVat === "1";
		var supplierCountryCode = effectiveSupplierCountry.trim().toUpperCase();
		var supplierVatPrefix = effectiveSupplierVat.toUpperCase().replace(/\s/g, "").replace(/[.-]/g, "").substring(0, 2);
		var taxCountryMismatch = false;
		var germanTaxIdWarned = false;
		var germanTaxIdBlocksValidate = false;
		var germanTaxIdBlocksDraft = false;
		var taxCountryErrorMessage = "";
		if (tenantUsesVat && hasPositiveVat) {
			if (!tenantCountry) taxCountryErrorMessage = taxCountryConfig.dataset.tenantMissing || "";
			else if (supplierCountryCode !== tenantCountry && supplierVatPrefix !== tenantCountry) {
				taxCountryMismatch = true;
				taxCountryErrorMessage = taxCountryConfig.dataset.mismatch || "";
			}
		}
		if (taxCountryError) {
			taxCountryError.textContent = taxCountryErrorMessage;
			taxCountryError.style.display = taxCountryErrorMessage ? "" : "none";
		}
		if (taxCountryMismatch || (tenantUsesVat && hasPositiveVat && !tenantCountry)) valid = false;
		if (effectiveSupplierCountry.toUpperCase() === "DE" && !effectiveSupplierVat && !effectiveSupplierTaxId) {
			// Invoices up to 250 EUR gross (§ 33 UStDV) need neither. Above that the row is flagged and, if the check is
			// on, only the direct-validation button is blocked; saving a draft stays possible.
			var taxIdGross = expectedGross !== null ? expectedGross : sumGross;
			// Above the limit; the strict setting additionally blocks the draft.
			germanTaxIdWarned = (germanTaxCheck || germanTaxRequire) && Math.abs(taxIdGross) > 250;
			germanTaxIdBlocksValidate = germanTaxIdWarned;
			germanTaxIdBlocksDraft = germanTaxRequire && germanTaxIdWarned;
			// Strict: a missing mandatory value like any other, listed in the required-fields box and blocking creation.
			if (germanTaxIdWarned && germanTaxRequire) { missing.push(germanTaxIdLabel); valid = false; }
		}
		if (!germanTaxIdWarned) {
			markRequiredCell(document.querySelector('[name="supplier_value_vat"]'), false, effectiveSupplierCountry.toUpperCase() === "DE" && !!effectiveSupplierVat);
			markRequiredCell(document.querySelector('[name="supplier_value_tax_id"]'), false, effectiveSupplierCountry.toUpperCase() === "DE" && !effectiveSupplierVat && !!effectiveSupplierTaxId);
		}
		["supplier_value_vat", "supplier_value_tax_id"].forEach(function (fieldName) {
			var control = document.querySelector('[name="' + fieldName + '"]');
			var row = control ? control.closest("tr") : null;
			if (!row) return;
			row.classList.toggle("auvorechnungsimport-row-warning", germanTaxIdWarned);
			if (germanTaxIdWarned) row.title = germanTaxIdRequired;
			else row.removeAttribute("title");
		});
		if (!supplierMode || supplierMode.value !== "new") {
			markRequiredCell(supplierSelect, !supplierSelect || parseInt(supplierSelect.value, 10) <= 0, true);
			if (!supplierSelect || parseInt(supplierSelect.value, 10) <= 0) {
				missing.push(supplierLabel);
				valid = false;
			}
		} else {
			markRequiredCell(document.getElementById("fk_soc"), false, false);
		}
		var supplierReference = document.querySelector("input[name=ref_supplier]");
		var invoiceDate = document.getElementById("auvorechnungsimport-invoice-date");
		markRequiredCell(supplierReference, !supplierReference || !supplierReference.value.trim(), true);
		markRequiredCell(invoiceDate, !invoiceDate || !invoiceDate.value.trim(), true);
		if (!supplierReference || !supplierReference.value.trim()) { missing.push(referenceLabel); valid = false; }
		if (!invoiceDate || !invoiceDate.value.trim()) { missing.push(dateLabel); valid = false; }
		var bankModeSelection = document.querySelector('input[name="bank_mode"]:checked');
		if (bankModeSelection && bankModeSelection.value !== "skip") {
			var bankIbanInput = document.querySelector('[name="bank_iban"]');
			var bankIbanRow = document.querySelector('tr[data-compare-field="bank:iban"]');
			var bankIbanAction = bankIbanRow ? bankIbanRow.querySelector("[data-compare-action]") : null;
			var bankIbanCurrent = bankIbanRow ? bankIbanRow.querySelector("[data-bank-current-field]") : null;
			var effectiveBankIban = bankIbanAction && bankIbanAction.value === "skip"
				? (bankModeSelection.value === "existing" && bankIbanCurrent ? bankIbanCurrent.textContent.trim() : "")
				: (bankIbanInput ? bankIbanInput.value.trim() : "");
			markRequiredCell(bankIbanInput, !effectiveBankIban, true);
			if (!effectiveBankIban) { missing.push(bankIbanRequiredText); valid = false; }
			if (bankModeSelection.value === "existing") {
				var existingBankId = document.querySelector('[name="existing_bank_id"]');
				markRequiredCell(existingBankId, !existingBankId || parseInt(existingBankId.value, 10) <= 0, true);
				if (!existingBankId || parseInt(existingBankId.value, 10) <= 0) { missing.push(bankAccountRequiredText); valid = false; }
			} else {
				markRequiredCell(document.querySelector('[name="existing_bank_id"]'), false, false);
			}
		} else {
			document.querySelectorAll('[name="bank_iban"], [name="existing_bank_id"]').forEach(function (control) { markRequiredCell(control, false, false); });
		}
		var bankLabelIsTaken = bankLabelTaken(bankModeSelection ? bankModeSelection.value : "");
		markBankLabel(bankLabelIsTaken);
		if (bankLabelIsTaken) valid = false;
		var unresolvedChoice = Array.prototype.some.call(document.querySelectorAll("[data-compare-action][data-requires-choice='1']"), function (select) {
			var row = select.closest("[data-compare-field]");
			var isBankRow = row && (row.getAttribute("data-compare-field") || "").indexOf("bank:") === 0;
			return !select.value && (!isBankRow || (bankModeSelection && bankModeSelection.value !== "skip"));
		});
		if (unresolvedChoice) { missing.push(conflictChoiceRequiredText); valid = false; }
		reviewWarnings = germanTaxIdWarned && !germanTaxRequire ? [germanTaxIdRequired] : [];
		if (requiredFields) {
			var requirements = [];
			if (missing.length) requirements.push(missingFieldsText.replace("__FIELDS__", missing.join(", ")));
			if (bankLabelIsTaken) requirements.push(bankLabelTakenText);
			// Not strict: visible hint (the direct-validation button is blocked, drafts stay possible).
			if (germanTaxIdWarned && !germanTaxRequire) requirements.push(germanTaxIdRequired);
			requiredFields.style.display = requirements.length ? "" : "none";
			requiredFields.textContent = requirements.join(" ");
		}
		feedback.style.display = netMismatch || grossMismatch ? "" : "none";
		if (netMismatch || grossMismatch) {
			var mismatchDetails = [];
			if (grossMismatch) mismatchDetails.push(mismatchDetail(mismatchGrossText, expectedGross - skippedGross - deletedGross, sumGross));
			if (netMismatch) mismatchDetails.push(mismatchDetail(mismatchNetText, expectedNet - skippedNet - deletedNet, sumNet));
			if (noDetectedLines) mismatchDetails.push(mismatchNoLinesText);
			mismatchDetails.push(mismatchAdviceText || totalMismatch);
			mismatchDetails.push(allowDraftMismatch ? mismatchDraftAllowedText : mismatchDraftDeniedText);
			feedback.textContent = mismatchDetails.join(" ");
		} else feedback.textContent = "";
		var netTotal = document.getElementById("auvorechnungsimport-sum-net");
		var grossTotal = document.getElementById("auvorechnungsimport-sum-gross");
		var toBook = document.getElementById("auvorechnungsimport-tobook");
		var skipFeedback = document.getElementById("auvorechnungsimport-skipwarn");
		if (netTotal) netTotal.textContent = formatAmount(sumNet);
		if (grossTotal) grossTotal.textContent = formatAmount(sumGross);
		if (toBook) toBook.textContent = formatAmount(booked);
		if (skipFeedback) {
			var leftOut = skipped + deletedGross;
			var skipText = Math.abs(leftOut) > 0.005 ? skipWarning.replace("__AMOUNT__", formatAmount(leftOut)) : "";
			skipFeedback.textContent = skipText;
			skipFeedback.style.display = skipText ? "" : "none";
		}
		var createButton = document.getElementById("auvorechnungsimport-create-invoice");
		if (createButton) {
			createButton.disabled = !valid || ((netMismatch || grossMismatch) && !allowDraftMismatch) || germanTaxIdBlocksDraft;
			if (germanTaxIdBlocksDraft) createButton.title = germanTaxDraftBlocked;
			else createButton.removeAttribute("title");
		}
		var validateInvoiceButton = document.getElementById("auvorechnungsimport-create-invoice-validate");
		if (validateInvoiceButton) {
			validateInvoiceButton.disabled = !valid || count === 0 || netMismatch || grossMismatch || germanTaxIdBlocksValidate;
			if (germanTaxIdBlocksValidate) validateInvoiceButton.title = germanTaxIdBlocksDraft ? germanTaxDraftBlocked : germanTaxValidateBlocked;
			else validateInvoiceButton.removeAttribute("title");
		}
	};

	// Asks for the reason of a deleted line in a dialog of the page (not a browser dialog, which may be blocked). done(null) = cancelled.
	function askDeleteReason(select, done) {
		var reasonMode = feedback.dataset.reasonMode || "optional";
		// A line without an amount needs no reason (an optional one can still be given). Mirrors deletionAllowed().
		if (reasonMode === "required" && !lineHasAmount(select.closest("tr"))) reasonMode = "optional";
		// A reason already typed for the line (while it was left out) is the starting value.
		var lineReasonField = select.closest("tr") ? select.closest("tr").querySelector(".auvorechnungsimport-line-reason") : null;
		var presetReason = lineReasonField ? lineReasonField.value.trim() : "";
		if (typeof HTMLDialogElement === "undefined") {
			// Old browser without <dialog>: same rules with the browser's own dialogs.
			if (reasonMode === "off") { done(window.confirm(select.dataset.deleteConfirm || "") ? "" : null); return; }
			var answer = window.prompt((select.dataset.deleteConfirm || "") + "\n" + (select.dataset.reasonPrompt || ""), presetReason);
			while (answer !== null && reasonMode === "required" && !answer.trim()) {
				answer = window.prompt((select.dataset.deleteConfirm || "") + "\n" + (select.dataset.reasonPrompt || "") + " *", "");
			}
			done(answer);
			return;
		}
		var dialog = document.createElement("dialog");
		dialog.className = "auvorechnungsimport-delete-dialog";
		var text = document.createElement("p");
		text.textContent = select.dataset.deleteConfirm || "Delete this invoice line?";
		dialog.appendChild(text);
		var input = null;
		if (reasonMode !== "off") {
			input = document.createElement("input");
			input.type = "text";
			input.maxLength = 200;
			input.placeholder = (select.dataset.reasonPrompt || "") + (reasonMode === "required" ? " *" : "");
			input.value = presetReason.slice(0, 200);
			dialog.appendChild(input);
		}
		var buttons = document.createElement("div");
		buttons.className = "center";
		var cancel = document.createElement("button");
		cancel.type = "button";
		cancel.className = "button button-cancel";
		cancel.textContent = select.dataset.cancelLabel || "Cancel";
		var ok = document.createElement("button");
		ok.type = "button";
		ok.className = "button";
		ok.textContent = select.dataset.deleteLabel || "Delete";
		ok.disabled = reasonMode === "required" && !presetReason;
		buttons.appendChild(ok);
		buttons.appendChild(document.createTextNode(" "));
		buttons.appendChild(cancel);
		dialog.appendChild(buttons);
		var result = null;
		if (input) input.addEventListener("input", function () { ok.disabled = reasonMode === "required" && !input.value.trim(); });
		cancel.addEventListener("click", function () { dialog.close(); });
		ok.addEventListener("click", function () { result = input ? input.value : ""; dialog.close(); });
		dialog.addEventListener("close", function () { dialog.remove(); done(result); });
		document.body.appendChild(dialog);
		dialog.showModal();
		// Focus: the reason field, or "Cancel" when there is none, so that Enter cannot delete by accident.
		if (input) input.focus();
		else cancel.focus();
	}
	document.querySelectorAll("select.auvorechnungsimport-mode").forEach(function (select) {
		var previousMode = select.value;
		select.addEventListener("change", function () {
			if (select.value === "delete") {
				askDeleteReason(select, function (deleteReason) {
					if (deleteReason === null) {
						select.value = previousMode;
						var restoredIcon = select.parentElement.querySelector(".auvorechnungsimport-mode-code");
						if (restoredIcon) restoredIcon.textContent = { book: "➕", cost: "➖", skip: "✖️" }[previousMode] || "?";
						return;
					}
					var lineRow = select.closest("tr.auvorechnungsimport-line");
					var match = select.name.match(/^line_mode_(\d+)$/);
					var form = lineTable.closest("form");
					if (lineRow && match && form) {
						var deletedField = document.createElement("input");
						deletedField.type = "hidden";
						deletedField.name = "line_deleted_" + match[1];
						deletedField.value = "1";
						form.appendChild(deletedField);
						// The amounts of the line stay in the form (the row is removed): the server takes them off the expected totals.
						lineRow.querySelectorAll("input[name^=line_qty_], input[name^=line_price_], input[name^=line_label_]").forEach(function (field) {
							var keep = document.createElement("input");
							keep.type = "hidden";
							keep.name = field.name;
							keep.value = field.value;
							form.appendChild(keep);
						});
						var reasonKeep = document.createElement("input");
						reasonKeep.type = "hidden";
						reasonKeep.name = "line_reason_" + match[1];
						reasonKeep.value = deleteReason.trim().slice(0, 200);
						form.appendChild(reasonKeep);
						var keepVat = lineRow.querySelector(".auvorechnungsimport-line-vat");
						if (keepVat) {
							var vatKeep = document.createElement("input");
							vatKeep.type = "hidden";
							vatKeep.name = keepVat.name;
							vatKeep.value = keepVat.value;
							form.appendChild(vatKeep);
						}
						deletedNet += parseFloat(lineRow.dataset.netValue) || 0;
						deletedGross += parseFloat(lineRow.dataset.grossValue) || 0;
						lineRow.remove();
						updateTotals();
					}
				});
				return;
			}
			previousMode = select.value;
			var icon = select.parentElement.querySelector(".auvorechnungsimport-mode-code");
			if (icon) icon.textContent = { book: "➕", cost: "➖", skip: "✖️" }[select.value] || "?";
			updateTotals();
		});
	});
	document.querySelectorAll(".auvorechnungsimport-product-search").forEach(function (button) {
		// Keep Dolibarr's product selector compact until requested and mirror its selected ID into the submitted form.
		var search = document.getElementById("search_" + button.dataset.select);
		var product = document.getElementById(button.dataset.select);
		var picker = button.closest(".auvorechnungsimport-product-picker");
		if (!product || !picker) return;
		function productValue() {
			var value = product.value;
			if (window.jQuery) value = jQuery(product).val();
			return parseInt(value, 10) || 0;
		}
		function closePicker() {
			picker.classList.remove("is-open");
			if (search && window.jQuery && jQuery.fn.autocomplete) {
				try { jQuery(search).autocomplete("close"); } catch (e) {}
			}
		}
		button.addEventListener("click", function () {
			// Focusing the opened list can make the browser scroll the page by a few pixels, which also moves the sticky
			// preview. Remember the position and put it back.
			var scrollX = window.pageXOffset, scrollY = window.pageYOffset;
			picker.classList.add("is-open");
			if (search) { search.focus({ preventScroll: true }); search.select(); }
			else if (window.jQuery && jQuery.fn.select2) jQuery(product).select2("open");
			else product.focus({ preventScroll: true });
			var restoreScroll = function () { if (window.pageXOffset !== scrollX || window.pageYOffset !== scrollY) window.scrollTo(scrollX, scrollY); };
			restoreScroll();
			window.requestAnimationFrame(restoreScroll);
			setTimeout(restoreScroll, 50);
		});
		var preview = picker.querySelector(".auvorechnungsimport-product-preview");
		var clear = picker.querySelector(".auvorechnungsimport-product-clear");
		var productId = picker.querySelector(".auvorechnungsimport-product-id");
		function syncSelected() {
			var selected = productValue() > 0;
			picker.classList.toggle("is-selected", !!selected);
			if (selected && preview) {
				var cardBase = preview.dataset.productCardBase || "";
				if (cardBase && productValue() > 0) preview.href = cardBase + encodeURIComponent(productValue());
				if (search && search.value) preview.title = search.value;
				else if (product.tagName === "SELECT" && product.selectedIndex >= 0) preview.title = product.options[product.selectedIndex].text;
			}
		}
		if (search) {
			search.addEventListener("input", function () { if (productValue() <= 0) picker.classList.remove("is-selected"); });
			search.addEventListener("blur", function () { setTimeout(function () { closePicker(); syncSelected(); }, 250); });
			if (window.jQuery) jQuery(search).on("autocompleteselect", function (event, ui) {
				if (ui && ui.item && ui.item.id) product.value = ui.item.id;
				setTimeout(function () { syncSelected(); closePicker(); updateTotals(); }, 0);
			});
		}
		// List mode (no search input): hide the compact select again as soon as its list closes, whether or not a product was chosen.
		if (!search && window.jQuery) jQuery(product).on("select2:close", function () { setTimeout(function () { closePicker(); syncSelected(); }, 100); });
		var onProductChange = function () { syncSelected(); if (productValue() > 0) setTimeout(closePicker, 100); updateTotals(); };
		if (window.jQuery) jQuery(product).on("change", onProductChange);
		else product.addEventListener("change", onProductChange);
		if (clear) clear.addEventListener("click", function () {
			product.value = product.tagName === "SELECT" ? "-1" : "0";
			if (search) search.value = "";
			if (window.jQuery) jQuery(product).val(product.value).trigger("change");
			else product.dispatchEvent(new Event("change", { bubbles: true }));
			picker.classList.remove("is-selected", "is-open");
			if (search) search.focus();
			updateTotals();
		});
		syncSelected();
	});
	// Purchase account of a new article: the closed field shows only the account number (everything before " - "), five digits wide;
	// the open list keeps the full text. Runs after Dolibarr's own select2 setup of these fields (jQuery ready handlers run in order).
	if (window.jQuery && jQuery.fn.select2) {
		jQuery(function () {
			lineTable.querySelectorAll(".auvorechnungsimport-new-product-account select").forEach(function (accountSelect) {
				var $account = jQuery(accountSelect);
				if ($account.data("select2")) $account.select2("destroy");
				$account.select2({
					width: "7em",
					dropdownAutoWidth: true,
					templateSelection: function (item) { return String(item.text || "").split(" - ")[0]; }
				});
				$account.on("change select2:select select2:clear", function () { updateTotals(); });
			});
			updateTotals();
		});
	}
	var lineForm = lineTable.closest("form");
	// Control characters (e.g. pasted from a PDF) make Dolibarr refuse the whole form with a 403 before the module
	// sees it, and the entries are lost. Same set as auvorechnungsimport_clean_text() on the server (#26).
	var unsafeChars = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F-\u009F\u202A-\u202E\u2066-\u2069\uFDD0-\uFDEF\uFFFE\uFFFF]/g;
	function cleanTextField(field) {
		if (!field || (field.tagName !== "TEXTAREA" && field.type !== "text" && !(field.type === "hidden" && /^line_reason_/.test(field.name)))) return;
		var cleaned = field.value.replace(/[\t\r\n]/g, " ").replace(unsafeChars, "");
		if (cleaned !== field.value) field.value = cleaned;
	}
	if (lineForm) lineForm.addEventListener("input", function (event) { cleanTextField(event.target); });
	if (lineForm) lineForm.addEventListener("submit", function () {
		lineForm.querySelectorAll('input[type="text"], input[type="hidden"][name^="line_reason_"], textarea').forEach(cleanTextField);
		lineForm.querySelectorAll(".auvorechnungsimport-product-picker").forEach(function (picker) {
			var button = picker.querySelector(".auvorechnungsimport-product-search");
			var selected = button ? document.getElementById(button.dataset.select) : null;
			var productId = picker.querySelector(".auvorechnungsimport-product-id");
			if (!selected || !productId) return;
			var value = selected.value;
			if (window.jQuery) value = jQuery(selected).val();
			productId.value = String(parseInt(value, 10) || 0);
		});
	});
	var addLineButton = document.getElementById("auvorechnungsimport-add-line");
	if (addLineButton) addLineButton.addEventListener("click", function () {
		var row = document.querySelector("tr.auvorechnungsimport-line-template");
		if (!row) { addLineButton.disabled = true; return; }
		row.classList.remove("auvorechnungsimport-line-template");
		row.classList.add("auvorechnungsimport-line");
		row.querySelectorAll(":disabled").forEach(function (field) { field.disabled = false; });
		var count = document.getElementById("auvorechnungsimport-line-count");
		if (count) count.value = String((parseInt(count.value, 10) || 0) + 1);
		if (!document.querySelector("tr.auvorechnungsimport-line-template")) addLineButton.disabled = true;
		updateTotals();
		var label = row.querySelector("input[name^=line_label_]");
		if (label) label.focus();
	});
	lineTable.querySelectorAll("input").forEach(function (input) { input.addEventListener("input", updateTotals); });
	document.querySelectorAll('input[name="supplier_mode"], input[name="ref_supplier"], #auvorechnungsimport-invoice-date, [name="bank_name"], [name="bank_iban"], [name="bank_action_bank_name"], input[name="bank_mode"], [name="existing_bank_id"]').forEach(function (input) {
		onFieldChange(input, updateTotals);
	});
	document.querySelectorAll('[name="supplier_value_vat"], [name="supplier_value_country"], [name="supplier_action_vat"], [name="supplier_mode"], [name="bank_iban"], [name="bank_action_iban"], [name="bank_mode"], [name="existing_bank_id"]').forEach(function (input) {
		onFieldChange(input, validateIdentifiers);
	});
	validateIdentifiers();
	// Summary dialog before creating: for the draft button and for the validate (orange) button.
	function setupConfirmation(validateInvoiceButton, isValidate) {
		// Show the exact invoice and side effects for confirmation before creating or invoking Core validation.
		var confirmationText = {};
		try { confirmationText = JSON.parse(validateInvoiceButton.dataset.confirm || "{}"); } catch (error) { confirmationText = {}; }
		var skipReleaseConfirmation = false;
		var dialogPending = false;
		function submitInvoiceValidation() {
			var form = validateInvoiceButton.form;
			if (!form) return;
			if (typeof form.requestSubmit === "function") {
				form.requestSubmit(validateInvoiceButton);
			} else {
				skipReleaseConfirmation = true;
				validateInvoiceButton.click();
			}
		}
		function releaseSummary() {
			var form = validateInvoiceButton.form;
			var data = confirmationText;
			var supplierMode = form.querySelector('input[name="supplier_mode"]:checked');
			var supplierName = "";
			if (supplierMode && supplierMode.value === "new") {
				var newName = form.querySelector('[name="supplier_value_name"]');
				supplierName = newName ? newName.value.trim() : "";
			} else {
				var supplierSelect = form.querySelector("#fk_soc");
				// Locked supplier of an e-invoice: a hidden field carrying the name in data-name.
				if (supplierSelect && supplierSelect.tagName !== "SELECT") supplierName = (supplierSelect.getAttribute("data-name") || "").trim();
				else if (supplierSelect && supplierSelect.selectedIndex >= 0) supplierName = supplierSelect.options[supplierSelect.selectedIndex].textContent.trim();
			}
			var reference = form.querySelector('[name="ref_supplier"]');
			var invoiceDate = form.querySelector("#auvorechnungsimport-invoice-date");
			var dueDate = form.querySelector("#auvorechnungsimport-due-date");
			var bankMode = form.querySelector('input[name="bank_mode"]:checked');
			var bankIban = form.querySelector('[name="bank_iban"]');
			var currency = data.confirmCurrency || "EUR";
			var detectedGross = feedback && feedback.dataset.expectedGross !== "" ? formatAmount(parseFloat(feedback.dataset.expectedGross)) + " " + currency : "—";
			var linesGross = document.getElementById("auvorechnungsimport-sum-gross");
			var lineCount = 0;
			var taxBreakdown = Object.create(null);
			lineTable.querySelectorAll("tr.auvorechnungsimport-line").forEach(function (row) {
				var mode = row.querySelector("select.auvorechnungsimport-mode");
				var label = row.querySelector("input[name^=line_label_]");
				var ref = row.querySelector("input[name^=line_ref_supplier_]");
				var qty = row.querySelector(".auvorechnungsimport-line-qty");
				var price = row.querySelector(".auvorechnungsimport-line-price");
				var vatInput = row.querySelector(".auvorechnungsimport-line-vat");
				var product = row.querySelector(".auvorechnungsimport-product-id");
				var hasInput = (label && label.value.trim()) || (ref && ref.value.trim()) || (qty && qty.value.trim()) || (price && price.value.trim()) || (product && parseInt(product.value, 10) > 0);
				if (mode && mode.value !== "skip" && hasInput) {
					lineCount++;
					var vatRate = vatInput && vatInput.value.trim() !== "" ? parseAmount(vatInput.value) : null;
					if (vatRate !== null) {
						var vatKey = String(vatRate);
						taxBreakdown[vatKey] = (taxBreakdown[vatKey] || 0) + 1;
					}
				}
			});
			var taxSummary = Object.keys(taxBreakdown).sort(function (a, b) { return parseFloat(b) - parseFloat(a); }).map(function (rate) {
				var numericRate = parseFloat(rate);
				var formattedRate = Number.isInteger(numericRate) ? String(numericRate) : formatAmount(numericRate).replace(/([,.])?0+$/, "");
				return formattedRate + " % (" + taxBreakdown[rate] + ")";
			}).join(", ") || "—";
			var rows = [
				[data.confirmSupplier, supplierName || "—"],
				[data.confirmReference, reference ? reference.value.trim() || "—" : "—"],
				[data.confirmDate, invoiceDate ? invoiceDate.value || "—" : "—"],
				[data.confirmDueDate, dueDate ? dueDate.value || "—" : "—"],
				[data.confirmDetected, detectedGross],
				[data.confirmLinesTotal, (linesGross ? linesGross.textContent.trim() : "—") + " " + currency],
				[data.confirmLinesCount, String(lineCount) + " · " + taxSummary]
			];
			if (bankMode && bankMode.value === "new") rows.push([data.confirmIban, bankIban ? bankIban.value.trim() || "—" : "—"]);
			// Attributes of the existing supplier/bank account that will be overwritten (field, old value, new value).
			var changedAttributes = function (prefix) {
				var list = [];
				document.querySelectorAll('tr[data-compare-field^="' + prefix + ':"]').forEach(function (row) {
					var action = row.querySelector("[data-compare-action]");
					if (!action || action.hidden || action.value !== "take") return;
					var current = row.querySelector("[data-supplier-current-field], [data-bank-current-field]");
					var recognized = prefix === "supplier"
						? row.querySelector('[name="supplier_value_' + row.getAttribute("data-compare-field").substring(9) + '"]')
						: row.querySelector("[data-bank-recognized-field]");
					var oldValue = current ? current.textContent.trim() : "";
					var newValue = recognized ? String(recognized.value || "").trim() : "";
					if (oldValue === newValue) return;
					var labelCell = row.querySelector("td");
					var label = labelCell ? labelCell.textContent.replace(/[\s*]+$/, "").trim() : "";
					list.push({ label: label, oldValue: oldValue, newValue: newValue });
				});
				return list;
			};
			var effects = [];
			if (supplierMode && supplierMode.value === "new") effects.push(data.confirmSupplierCreate);
			else {
				var supplierActions = form.querySelectorAll('select[name^="supplier_action_"]');
				var supplierChanges = changedAttributes("supplier");
				if (supplierChanges.length) effects.push({ text: data.confirmSupplierUpdate, items: supplierChanges });
				else if (Array.prototype.some.call(supplierActions, function (action) { return action.value === "take"; })) effects.push(data.confirmSupplierUpdate);
				// Invoice creation gives the partner supplier status. Say so only when it really changes (known from the page or the lookup).
				if (reviewFormContainer && reviewFormContainer.dataset.selectedSupplierIsSupplier === "0") effects.push(String(data.confirmSupplierPromotion).replace("%s", supplierName || ""));
			}
			if (bankMode && bankMode.value === "new") {
				// The default-account tick is only offered (and only counts) when the supplier already has accounts.
				var setDefaultRow = document.getElementById("auvorechnungsimport-bank-default-row");
				var setDefault = setDefaultRow && setDefaultRow.style.display !== "none" ? setDefaultRow.querySelector('input[type="checkbox"][name="bank_set_default"]') : null;
				effects.push(setDefault && setDefault.checked && data.confirmBankCreateDefault ? data.confirmBankCreateDefault : data.confirmBankCreate);
			}
			else if (bankMode && bankMode.value === "existing") {
				var bankActions = form.querySelectorAll('select[name^="bank_action_"]');
				var bankChanges = changedAttributes("bank");
				if (bankChanges.length) effects.push({ text: data.confirmBankUpdate, items: bankChanges });
				else if (Array.prototype.some.call(bankActions, function (action) { return action.value === "take"; })) effects.push(data.confirmBankUpdate);
			}
			var updatePrice = form.querySelector('input[name="update_buyprice"]');
			if (updatePrice && updatePrice.checked) effects.push(data.confirmPriceUpdate);
			// Articles that will be created with the invoice (a line to book, no article chosen, "create new article" ticked).
			lineTable.querySelectorAll("tr.auvorechnungsimport-line").forEach(function (row) {
				var lineMode = row.querySelector("select.auvorechnungsimport-mode");
				var createProduct = row.querySelector("input.auvorechnungsimport-create-product");
				if (!lineMode || lineMode.value !== "book" || !createProduct || !createProduct.checked) return;
				var chosen = document.getElementById("lineprod_" + lineMode.name.replace("line_mode_", ""));
				var chosenId = chosen ? parseInt(window.jQuery ? jQuery(chosen).val() : chosen.value, 10) : 0;
				if (chosenId > 0) return;
				var newRef = row.querySelector('[name^="new_product_ref_"]');
				var newLabel = row.querySelector('[name^="new_product_label_"]');
				var newType = row.querySelector('[name^="new_product_type_"]');
				var newAccount = row.querySelector('[name^="new_product_account_"]');
				var parts = [(newRef && newRef.value.trim()) || data.confirmProductAutoRef || "", (newLabel && newLabel.value.trim()) || ""].filter(Boolean).join(" – ");
				var typeText = newType && newType.selectedIndex >= 0 ? newType.options[newType.selectedIndex].textContent.trim() : "";
				var accountValue = newAccount ? String(newAccount.value || "").trim() : "";
				if (typeText) parts += " (" + typeText + ")";
				if (accountValue && accountValue !== "-1") parts += ", " + accountValue;
				effects.push(String(data.confirmProductCreate || "%s").replace("%s", parts));
			});
			effects.push(isValidate ? data.confirmInvoiceValidate : data.confirmInvoiceDraft);
			var createOrder = form.querySelector('input[name="create_order"]');
			if (createOrder && createOrder.checked) effects.push(data.confirmOrder);
			return { rows: rows, effects: effects, warnings: reviewWarnings.slice(), warningsLabel: data.confirmWarnings, intro: data.confirmIntro, effectsLabel: data.confirmEffects,
				columns: { field: data.confirmColumnField || "", old: data.confirmColumnOld || "", current: data.confirmColumnNew || "" } };
		}
		function confirmRelease() {
			if (dialogPending) return;
			var summary = releaseSummary();
			var lines = summary.rows.map(function (row) { return row[0] + ": " + row[1]; }).join("\n");
			var effectText = function (effect) { return typeof effect === "string" ? effect : effect.text + (effect.items || []).map(function (item) { return "\n   - " + item.label + ": " + (item.oldValue || "—") + " → " + (item.newValue || "—"); }).join(""); };
			var effects = summary.effects.map(effectText).join("\n• ");
			if (summary.warnings.length) effects += "\n\n" + summary.warningsLabel + ":\n• " + summary.warnings.join("\n• ");
			if (!window.jQuery || !jQuery.fn.dialog) {
				if (window.confirm(summary.intro + "\n\n" + lines + "\n\n" + summary.effectsLabel + ":\n• " + effects)) {
					submitInvoiceValidation();
				}
				return;
			}
			var content = document.createElement("div");
			var intro = document.createElement("p");
			intro.textContent = summary.intro;
			content.appendChild(intro);
			var table = document.createElement("table");
			table.className = "noborder centpercent";
			summary.rows.forEach(function (row) {
				var tr = document.createElement("tr");
				var label = document.createElement("td");
				var value = document.createElement("td");
				label.className = "titlefield";
				label.textContent = row[0];
				value.textContent = row[1];
				tr.appendChild(label);
				tr.appendChild(value);
				table.appendChild(tr);
			});
			content.appendChild(table);
			var effectsTitle = document.createElement("p");
			effectsTitle.className = "margin top";
			effectsTitle.textContent = summary.effectsLabel;
			content.appendChild(effectsTitle);
			var effectsList = document.createElement("ul");
			summary.effects.forEach(function (effect) {
				var item = document.createElement("li");
				item.textContent = typeof effect === "string" ? effect : effect.text;
				if (typeof effect !== "string" && effect.items && effect.items.length) {
					// A small table: field, current value, new value.
					var details = document.createElement("table");
					details.className = "auvorechnungsimport-release-changes";
					var head = document.createElement("tr");
					[summary.columns.field, summary.columns.old, summary.columns.current].forEach(function (title) {
						var th = document.createElement("th");
						th.textContent = title;
						head.appendChild(th);
					});
					details.appendChild(head);
					effect.items.forEach(function (change) {
						var tr = document.createElement("tr");
						[[change.label, ""], [change.oldValue || "—", "auvorechnungsimport-release-old"], [change.newValue || "—", "auvorechnungsimport-release-new"]].forEach(function (cell) {
							var td = document.createElement("td");
							td.textContent = cell[0];
							if (cell[1]) td.className = cell[1];
							tr.appendChild(td);
						});
						details.appendChild(tr);
					});
					item.appendChild(details);
				}
				effectsList.appendChild(item);
			});
			content.appendChild(effectsList);
			if (summary.warnings.length) {
				var warningBox = document.createElement("div");
				warningBox.className = "warning";
				var warningTitle = document.createElement("strong");
				warningTitle.textContent = summary.warningsLabel;
				warningBox.appendChild(warningTitle);
				summary.warnings.forEach(function (text) {
					var line = document.createElement("div");
					line.textContent = text;
					warningBox.appendChild(line);
				});
				content.appendChild(warningBox);
			}
			dialogPending = true;
			jQuery(content).dialog({
				modal: true,
				title: isValidate ? confirmationText.confirmTitle : (confirmationText.confirmTitleDraft || confirmationText.confirmTitle),
				dialogClass: "auvorechnungsimport-release-dialog",
				width: Math.min(920, Math.max(320, window.innerWidth - 40)),
				// Keep it inside the window: the content scrolls instead of the whole page.
				maxHeight: Math.max(300, window.innerHeight - 120),
				position: { my: "center top", at: "center top+90", of: window },
				close: function () {
					dialogPending = false;
					jQuery(this).dialog("destroy").remove();
				},
				buttons: [
					{ text: confirmationText.confirmCancel, click: function () { jQuery(this).dialog("close"); } },
					{ text: confirmationText.confirmContinue, click: function () {
						jQuery(this).dialog("close");
						submitInvoiceValidation();
					} }
				]
			});
		}
		validateInvoiceButton.addEventListener("click", function (event) {
			if (skipReleaseConfirmation) { skipReleaseConfirmation = false; return; }
			event.preventDefault();
			confirmRelease();
		});
	}
	var validateButtonForConfirm = document.getElementById("auvorechnungsimport-create-invoice-validate");
	if (validateButtonForConfirm) setupConfirmation(validateButtonForConfirm, true);
	var draftButtonForConfirm = document.getElementById("auvorechnungsimport-create-invoice");
	if (draftButtonForConfirm && draftButtonForConfirm.dataset.confirm) setupConfirmation(draftButtonForConfirm, false);
	updateTotals();
	} else if (window.console) {
		console.error("AuVo review table initialization skipped: required totals feedback or line table is missing.");
	}
})();

// Back-to-top button and in-page jumps (e.g. structured data -> PDF): smooth unless reduced motion is preferred.
(function () {
	"use strict";
	var reduceMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
	var behavior = reduceMotion ? "auto" : "smooth";
	var topButton = document.getElementById("auvorechnungsimport-back-to-top");
	if (topButton) {
		var syncTopButton = function () { topButton.hidden = window.scrollY < 400; };
		window.addEventListener("scroll", syncTopButton, { passive: true });
		syncTopButton();
		topButton.addEventListener("click", function () {
			window.scrollTo({ top: 0, behavior: behavior });
			var target = document.querySelector("#id-right") || document.body;
			if (target && target.focus) { target.setAttribute("tabindex", "-1"); target.focus({ preventScroll: true }); }
		});
	}
	document.querySelectorAll(".auvorechnungsimport-jump").forEach(function (link) {
		link.addEventListener("click", function (event) {
			var target = document.getElementById((link.getAttribute("href") || "").replace(/^#/, ""));
			if (!target) return;
			event.preventDefault();
			target.scrollIntoView({ behavior: behavior, block: "start" });
		});
	});
})();
