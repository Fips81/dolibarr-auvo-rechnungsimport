<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var DoliDB $db */
/** @var User $user */
/** @var Translate $langs */
/** @var Form $form */
/** @var array<string,mixed> $extracted */
/** @var string $reportPart top (kind, header of a new trip) or bottom (the report choice and the script) */
// Expense report of an expense receipt (#29), rows of the receipt block (tpl/receipt.fields.php, action attachreport):
// first the kind, at the bottom an open draft of that kind whose period holds the receipt date, or a new one. A business
// trip needs a title and a business partner or project; a reimbursement nothing. Rendering only;
// AuvoRechnungsimportExpenseReportService checks everything again.
if ($reportPart === 'top') {

$reportDrafts = AuvoRechnungsimportExpenseReportService::ownDrafts($db, (int) $user->id, $langs);
// Without EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS an open reimbursement takes the receipt; no second one is offered.
$reportAllowOverlapping = (bool) getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS');
// Reimbursements past draft: a validated one (waiting for approval) holding the date must be set back to draft; an
// approved or paid one makes the receipt late, into the current open reimbursement or a new one for the current month.
$reportSettled = array();
foreach (AuvoRechnungsimportExpenseReportService::ownSettled($db, (int) $user->id) as $settled) $reportSettled[] = $settled;
// The choice saved with the receipt (AuvoRechnungsimportExpenseReceiptService::apply()).
$reportChoice = is_array($extracted['expense_report_choice'] ?? null) ? $extracted['expense_report_choice'] : array();
$reportId = (int) ($reportChoice['report_id'] ?? 0);
if ($reportId > 0 && !isset($reportDrafts[$reportId])) $reportId = 0; // no longer an open draft
$reportKind = (string) ($reportChoice['kind'] ?? '');
if ($reportId > 0 && $reportDrafts[$reportId]['kind'] !== '') $reportKind = $reportDrafts[$reportId]['kind'];

// First the kind, then the report: open drafts of that kind (and drafts made in Dolibarr without kind), or a new one.
print '<tr><td class="titlefield fieldrequired">'.$langs->trans('AuvoRechnungsimportEfReportKind').'</td><td><select name="report_kind" id="auvorechnungsimport-report-kind">';
print '<option value=""></option>';
foreach (array(AuvoRechnungsimportExpenseReportService::KIND_TRIP => 'AuvoRechnungsimportReportKindTrip', AuvoRechnungsimportExpenseReportService::KIND_REIMBURSEMENT => 'AuvoRechnungsimportReportKindReimbursement') as $kind => $kindLabel) {
	print '<option value="'.$kind.'"'.($reportKind === $kind ? ' selected' : '').'>'.$langs->trans($kindLabel).'</option>';
}
print '</select></td></tr>';
// Header of a new report: its title (set by the module); start, end, business partner, project, contact and destination for a trip.
print '<tr class="auvorechnungsimport-report-new"><td>'.$langs->trans('AuvoRechnungsimportEfReportTitle').'</td><td>';
// The title is set by the module from period, kind, partner and project; shown as it will be.
print '<span id="auvorechnungsimport-report-title"></span></td></tr>';
// Start and end of a new business trip (the receipt date by default).
$receiptDay = (string) ($extracted['invoice_date'] ?? '');
foreach (array('trip_start' => 'DateStart', 'trip_end' => 'DateEnd') as $tripField => $tripLabel) {
	print '<tr class="auvorechnungsimport-report-trip"><td class="fieldrequired">'.$langs->trans($tripLabel).'</td><td>';
	print '<input type="date" name="report_'.$tripField.'" value="'.dol_escape_htmltag((string) ($reportChoice[$tripField] ?? '') !== '' ? (string) $reportChoice[$tripField] : $receiptDay).'"></td></tr>';
}
print '<tr class="auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportSoc').'</td><td class="nowraponall">';
print $form->select_company((int) ($reportChoice['soc_id'] ?? 0), 'report_socid', '', 1, 0, 0, array(), 0, 'minwidth300 maxwidth500 widthcentpercentminusx');
print '</td></tr>';
// Contact of the partner and destination of the trip: the destination is the contact's town, else the partner's, and
// stays as typed once changed by hand. Another partner loads its contacts and town (ajax/report-place.php, with
// Dolibarr's third-party access rules); only a partner the user may see, see partnerPlaces().
$reportPlaces = (int) ($reportChoice['soc_id'] ?? 0) > 0 ? AuvoRechnungsimportExpenseReportService::partnerPlaces($db, $user, (int) $reportChoice['soc_id']) : array('town' => '', 'contacts' => array());
$reportContactId = (int) ($reportChoice['contact_id'] ?? 0);
print '<tr class="auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportContact').'</td><td>';
print '<select name="report_contactid" id="auvorechnungsimport-report-contact" class="minwidth300 maxwidth500" data-town="'.dol_escape_htmltag($reportPlaces['town']).'" data-socid="'.((int) ($reportChoice['soc_id'] ?? 0)).'"'
	.' data-url="'.dol_escape_htmltag(dol_buildpath('/auvorechnungsimport/ajax/report-place.php', 1)).'" data-token="'.newToken().'"><option value="0"></option>';
foreach ($reportPlaces['contacts'] as $contact) {
	print '<option value="'.((int) $contact['id']).'" data-town="'.dol_escape_htmltag($contact['town']).'"'.($contact['id'] === $reportContactId ? ' selected' : '').'>'.dol_escape_htmltag($contact['name'].($contact['town'] !== '' ? ' ('.$contact['town'].')' : '')).'</option>';
}
print '</select></td></tr>';
print '<tr class="auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportDestination').'</td><td>';
print '<input type="text" name="report_destination" class="minwidth300 maxwidth500" maxlength="'.AuvoRechnungsimportExpenseReportService::DESTINATION_MAX_LENGTH.'" value="'.dol_escape_htmltag((string) ($reportChoice['destination'] ?? '')).'"></td></tr>';
if (isModEnabled('project')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
	$reportFormProject = new FormProjets($db);
	print '<tr class="auvorechnungsimport-report-trip"><td>'.$langs->trans('AuvoRechnungsimportEfReportProject').'</td><td class="nowraponall">';
	print $reportFormProject->select_projects(-1, (int) ($reportChoice['project_id'] ?? 0), 'report_projectid', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'minwidth300 maxwidth500 widthcentpercentminusx');
	print '</td></tr>';
}
print '<tr class="auvorechnungsimport-report-trip"><td></td><td class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportReportTripHint').'</td></tr>';
} else {
print '<tr class="auvorechnungsimport-report-kinded"><td>'.$langs->trans('AuvoRechnungsimportReportChoice').'</td><td><select name="report_id" id="auvorechnungsimport-report-id" class="minwidth300" data-overlapping="'.($reportAllowOverlapping ? '1' : '0').'" data-settled="'.dol_escape_htmltag(json_encode($reportSettled)).'" data-today="'.dol_print_date(dol_now(), '%Y-%m-%d').'" data-prefill="'.(getDolGlobalString('EXPENSEREPORT_PREFILL_DATES_WITH_CURRENT_MONTH') ? '1' : '0').'">';
print '<option value="0" data-kind="new"'.($reportId === 0 ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportReportNew').'</option>';
foreach ($reportDrafts as $draftId => $draft) {
	print '<option value="'.((int) $draftId).'" data-title="'.dol_escape_htmltag($draft['title']).'" data-kind="'.dol_escape_htmltag($draft['kind']).'" data-start="'.dol_escape_htmltag($draft['start']).'" data-end="'.dol_escape_htmltag($draft['end']).'"'.($reportId === (int) $draftId ? ' selected' : '').'>'.dol_escape_htmltag($draft['label']).'</option>';
}
print '</select></td></tr>';
print '<tr id="auvorechnungsimport-report-late" hidden><td></td><td class="warning small" data-late="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReportLateHint', '__REF__')).'" data-pending="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportReportPendingHint', '__REF__')).'"></td></tr>';
// The report choice offers drafts of the kind (a reimbursement also drafts without kind, the usual monthly report made
// in Dolibarr) whose period holds the receipt date, and a new one;
// no new reimbursement while an open one (or one without kind) holds the date, unless overlapping periods are allowed
// (the server checks the same). A reimbursement of an approved or paid period is submitted late: only an open
// reimbursement holding today, or a new one for the current month; a validated one holding the date has to be set back
// to draft. A hint names it. The title of a new report: "start - end - kind [- partner] [- project]" (the period of
// the new report, as the server sets it, so the report list sorts by it); it follows them while empty or still the
// text set here. The destination follows the contact's (else the partner's) town the same way. jQuery: select2 fires its change events there.
print '<script>jQuery(function ($) {'
	.' var id = $("#auvorechnungsimport-report-id"), kind = $("#auvorechnungsimport-report-kind"), title = $("#auvorechnungsimport-report-title"), date = $("input[name=invoice_date]");'
	.' var settled = JSON.parse(id.attr("data-settled") || "[]"), late = $("#auvorechnungsimport-report-late"), lateNow = false;'
	.' var text = function (sel) { var o = $(sel).find("option:selected"); return o.length && o.val() > 0 ? $.trim(o.text()) : ""; };'
	.' var period = function (k, d) { if (k === "reimbursement" && lateNow) d = id.attr("data-today");'
	.' if (k === "trip") return [$("input[name=report_trip_start]").val() || d, $("input[name=report_trip_end]").val() || d];'
	.' if (d === "" || k !== "reimbursement" || id.attr("data-prefill") !== "1") return [d, d];'
	.' var y = +d.substring(0, 4), m = +d.substring(5, 7); return [d.substring(0, 8) + "01", d.substring(0, 8) + String(new Date(y, m, 0).getDate()).padStart(2, "0")]; };'
	.' var compose = function () { var k = kind.val(), o = id.find("option:selected"), p = id.val() > 0 ? [o.attr("data-start") || "", o.attr("data-end") || ""] : period(k, date.val() || ""); if (k === "") return "";'
	.' var parts = [p[0], p[1], $.trim(kind.find("option:selected").text())];'
	.' if (k === "trip") parts.push(text("[name=report_socid]"), text("[name=report_projectid]"));'
	.' return parts.filter(function (x) { return x !== ""; }).join(" - "); };'
	.' var filter = function () { var k = kind.val(), d = date.val() || "", openReimbursement = false;'
	.' var at = function (x, pending) { return k === "reimbursement" && x !== "" ? settled.filter(function (s) { return (s.status === 2) === pending && s.start <= x && x <= s.end; })[0] : null; };'
	.' var lateTo = at(d, false), pending = at(d, true); lateNow = !!lateTo;'
	.' var day = lateTo ? id.attr("data-today") : d;'
	.' var within = function (o, x) { return x === "" || (o.getAttribute("data-start") <= x && x <= o.getAttribute("data-end")); };'
	.' var holds = function (o) { return lateTo ? o.getAttribute("data-kind") !== "trip" && within(o, day) : within(o, d); };'
	.' var hint = late.find("td").last(), shown = pending || lateTo; late[0].hidden = !shown;'
	.' if (shown) hint.text(hint.attr(pending ? "data-pending" : "data-late").replace("__REF__", shown.ref));'
	.' id.find("option").each(function () { var dk = this.getAttribute("data-kind");'
	.' if ((dk === "reimbursement" || dk === "") && within(this, day)) openReimbursement = true;'
	.' if (pending || (lateTo && settled.some(function (s) { return s.start <= day && day <= s.end; }))) openReimbursement = true;'
	.' this.hidden = this.disabled = !(k !== "" && dk !== "new" && (dk === k || (dk === "" && k === "reimbursement")) && holds(this)); });'
	.' var newOption = id.find("option[data-kind=new]")[0];'
	.' newOption.hidden = newOption.disabled = k === "" || (k === "reimbursement" && openReimbursement && id.attr("data-overlapping") !== "1");'
	.' if (id.find("option:selected").prop("disabled")) id.val(id.find("option:not(:disabled)").first().val() || "0"); };'
	.' var update = function () { var none = id.find("option:not(:disabled)").length === 0, isNew = !none && id.val() === "0", trip = kind.val() === "trip";'
	.' id.toggle(!none);'
	.' $("#auvorechnungsimport-report .auvorechnungsimport-report-kinded").each(function () { this.hidden = kind.val() === ""; });'
	.' $("#auvorechnungsimport-report .auvorechnungsimport-report-new").each(function () { this.hidden = kind.val() === "" || none; });'
	.' var current = isNew ? "" : (id.find("option:selected").attr("data-title") || ""); title.text(current !== "" ? current : compose());'
	.' $("#auvorechnungsimport-report .auvorechnungsimport-report-trip").each(function () { this.hidden = !isNew || !trip; });'
	.' };'
	.' var contact = $("#auvorechnungsimport-report-contact"), destination = $("input[name=report_destination]");'
	.' var town = function () { var o = contact.find("option:selected"); return (o.val() > 0 && o.attr("data-town")) || contact.attr("data-town") || ""; };'
	.' var autoDestination = town();'
	.' var place = function () { if (destination.val() !== "" && destination.val() !== autoDestination) return; autoDestination = town(); destination.val(autoDestination); };'
	.' contact.on("change", place); place();'
	.' $("[name=report_socid]").on("change", function () { if (String($(this).val() || 0) === contact.attr("data-socid")) return;'
.' contact.attr("data-socid", String($(this).val() || 0));'
	.' $.post(contact.attr("data-url"), { token: contact.attr("data-token"), socid: $(this).val() || 0 }, function (data) {'
	.' contact.attr("data-town", data.town || "").find("option").not("[value=0]").remove(); contact.val("0");'
	.' $.each(data.contacts || [], function (i, c) { contact.append($("<option>").val(c.id).attr("data-town", c.town).text(c.name + (c.town ? " (" + c.town + ")" : ""))); });'
	.' place(); }, "json"); });'
	.' kind.add(date).on("change", function () { filter(); update(); }); id.add("[name=report_socid], [name=report_projectid]").on("change", update);'
	.' $("input[name=report_trip_start], input[name=report_trip_end]").on("change", update);'
	.' filter(); update();'
	.' });</script>';
}
