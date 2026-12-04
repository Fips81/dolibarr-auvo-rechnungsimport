# AuVo Rechnungsimport – Dolibarr Supplier Invoice Import

[![Neueste Version](https://img.shields.io/github/v/release/auvo-erp/dolibarr-auvo-rechnungsimport?label=version&sort=semver)](https://github.com/auvo-erp/dolibarr-auvo-rechnungsimport/releases/latest)

**Lieferantenrechnungen in Dolibarr importieren und prüfen:** PDF-Rechnungen,
gescannte Belege sowie E-Rechnungen als XRechnung, ZUGFeRD oder Factur-X
hochladen. Das Modul erkennt Rechnungs- und Lieferantendaten, schlägt passende
Geschäftspartner und Produkte vor und erstellt die Lieferantenrechnung erst
nach der Prüfung.

**AuVo Rechnungsimport** is an open-source Dolibarr supplier invoice import
module. It supports incoming invoice review from PDF and OCR, plus structured
e-invoice formats including XRechnung, ZUGFeRD and Factur-X. Review extracted
supplier details, bank data and invoice lines in one UI before creating a
Dolibarr supplier invoice.

- **Strukturierte E-Rechnungen:** XRechnung (CII und UBL), Peppol BIS, ZUGFeRD /
  Factur-X – als XML-Datei oder in der PDF eingebettet. XML-Daten werden nach
  EN 16931 ausgelesen; das Modul ist kein Validator für die formale Konformität.
- **Normale PDFs und Scans:** Textlayer der PDF, sonst Texterkennung (OCR)
  mit Tesseract – lokal auf dem Server.
- **Lernt mit:** Artikelzuordnung pro Lieferant, Produktvarianten sowie die
  Behandlung von Kosten- und Weglass-Positionen werden gemerkt.
- **Viele Rechnungen auf einmal:** Mehrfach-Upload, Analyse im Hintergrund,
  danach eine Rechnung nach der anderen prüfen.

Gegenstück zu [AuVo E-Rechnung](https://github.com/auvo-erp/dolibarr-auvo-erechnung)
(Ausgangsrechnungen als ZUGFeRD und XRechnung).

**Suchbegriffe:** Dolibarr supplier invoice import, incoming invoice review,
accounts payable, PDF invoice OCR, XRechnung, ZUGFeRD, Factur-X, Peppol BIS.

> [!WARNING]
> **In aktiver Entwicklung – keine Gewähr, keine Haftung.**
> Dieses Modul kann Fehler enthalten. Es wird **ohne jede Gewährleistung für die Korrektheit und
> Vollständigkeit** der erkannten Daten bereitgestellt. Eine **Haftung für Schäden** aus der Nutzung –
> insbesondere für falsch erfasste Rechnungen, Zahlungen, Stammdaten oder Steuerbeträge – ist **ausgeschlossen,
> soweit gesetzlich zulässig**; es gelten die Gewährleistungs- und Haftungsausschlüsse der GPL-3.0
> (Abschnitte 15 und 16).
>
> Das Modul ersetzt keine Steuerberatung. Jede Rechnung vor dem Anlegen auf der Prüfseite kontrollieren; die
> Verantwortung für die Buchhaltung liegt beim Nutzer.

## Motivation und UX-Prinzip

Wer regelmäßig Eingangsrechnungen prüft, soll diesen Ablauf möglichst vollständig
auf **einer Review-Seite** erledigen können. Ziel ist, dass die prüfende Person
erkannte Daten kontrolliert, fehlende Angaben ergänzt und die vorgesehenen
Aktionen ausführt, ohne dafür durch mehrere Dolibarr-Karten, Entwurfsansichten
und Stammdatenmasken springen zu müssen.

Das spart viele kleine Arbeitsschritte, zum Beispiel:

- Lieferant, Rechnungsnummer, Datum und erkannte Rechnungsdaten direkt im Review
  prüfen und korrigieren.
- Lieferantenstammdaten und Bankdaten dort ergänzen oder einen neuen Lieferanten
  beziehungsweise ein Bankkonto anlegen. Bei einer deutschen IBAN kann die
  Bank anhand der BLZ vorgeschlagen werden.
- Positionen, Artikelzuordnung, Preise und Summen gemeinsam kontrollieren,
  ergänzen und korrigieren.
- Die Lieferantenrechnung erstellen und – wenn gewünscht und erlaubt – die
  zugehörige Lieferantenbestellung im selben Ablauf anlegen oder freigeben.

Für diese einfache Bedienung nimmt das Modul bewusst in Kauf, Teile der
Dolibarr-Eingabemasken und der dazugehörigen Prüfregeln in der Review-Oberfläche
abzubilden. Das kann ähnliche Felder oder Prüfungen an mehreren Stellen
bedeuten. Die eigentlichen Geschäftsvorgänge sollen, soweit möglich, weiterhin
über Dolibarr-Klassen und deren Methoden laufen; die zusätzliche Oberfläche
führt die dafür nötigen Angaben und Aktionen jedoch an einem Ort zusammen.

**Leitlinie für Wartung und Weiterentwicklung:** Eine Änderung soll nicht
allein deshalb auf einen anderen Dolibarr-Bildschirm verweisen, weil es dort
bereits eine Standardmaske oder ähnliche Geschäftslogik gibt. Wenn ein
zusätzlicher Schritt für den Review nötig ist, darf das Modul die passende
Eingabe und Prüfung bewusst in seiner Review-Seite bereitstellen. Komfort darf
dabei die Sicherheits- und Buchungsprüfungen nicht umgehen: wichtige Regeln
müssen serverseitig gelten; clientseitige Prüfungen dienen zusätzlich der
direkten Rückmeldung.

> AuVo Rechnungsimport ist ein unabhängiges Modul für Dolibarr und kein
> offizielles Produkt der Dolibarr Foundation, der KoSIT oder des FeRD.
> ZUGFeRD, Factur-X, XRechnung, Peppol und Dolibarr sind Namen bzw. Marken
> ihrer jeweiligen Inhaber.

## Voraussetzungen

- **Dolibarr** ab 19.0 (bei Aktivierung geprüft), entwickelt und im Einsatz
  mit 24.0
- **PHP** 8.1+ mit der Erweiterung `dom`
- Dolibarr-Module **Lieferanten** und **Geschäftspartner** (werden bei
  Aktivierung mit eingeschaltet); für Produktvarianten das Modul **Varianten**
- Für PDFs ohne E-Rechnung und für Scans die Systempakete:

  ```
  apt install poppler-utils tesseract-ocr tesseract-ocr-deu tesseract-ocr-fra tesseract-ocr-eng
  ```

  Ohne diese Pakete funktionieren XRechnung und ZUGFeRD trotzdem.

## Installation

1. `module_auvorechnungsimport-X.Y.Z.zip` aus den
   [Releases](https://github.com/auvo-erp/dolibarr-auvo-rechnungsimport/releases)
   herunterladen.
2. Entpacken und den Ordner `auvorechnungsimport/` nach `htdocs/custom/`
   kopieren (Besitzer: Webserver-Benutzer, z. B. `www-data`). Alternativ in
   Dolibarr unter *Einstellungen → Module → Externes Modul hochladen*.
3. Unter *Einstellungen → Module* **AuVo Rechnungsimport** aktivieren und den
   Benutzern die Rechte „Eingangsrechnungs-Importe einsehen“ bzw. „Rechnungen
   hochladen und daraus Lieferantenrechnungen anlegen“ geben.
4. Optional in den Moduleinstellungen: OCR-Sprachen und -Seitenzahl,
   Stichwörter für Kosten- und Weglass-Positionen.

### Optional: E-Mail-Sammler

Wenn das Dolibarr-Modul **E-Mail-Sammler** aktiviert ist, füge bei den
Aktionen eines Sammlers **In Rechnungsimport übernehmen** hinzu. Dadurch werden
nicht leere PDF- und XML-Anhänge als Rechnungsimporte eingereiht. Das Modul
startet seinen vorhandenen Hintergrundprozess, nachdem der Sammler seine
Datenbanktransaktion abgeschlossen hat. Das Cron-Modul ist dafür nicht
erforderlich. Kann der Prozess nicht gestartet werden, bleiben die
Anhänge in der Warteschlange und der Fehler wird im Dolibarr-Log vermerkt.
Nach dem Update auf diese Version AuVo Rechnungsimport einmal deaktivieren und
wieder aktivieren, damit Dolibarr den Hook registriert und die neue Spalte
`source` anlegt.

Der E-Mail-Sammler verbindet sich mit dem vom Administrator eingerichteten
IMAP-Dienst. Die Anhänge werden im Dokumentenverzeichnis von Dolibarr für die
Prüfung gespeichert und durchlaufen die konfigurierten Datei-Checks,
einschließlich eines aktivierten Virenscanners. Für den Umgang mit Daten durch
einen solchen Scanner gelten dessen eigene Einstellungen. In den
Moduleinstellungen kann optional ein Spam-Header mit erwartetem Wert
konfiguriert werden. Passende Anhänge werden vor der Analyse zur Prüfung
zurückgehalten und können freigegeben oder als Spam bestätigt werden.
Vorhandene Hinweise auf gleiche Rechnungsnummer und gleichen Betrag können auf
der Importkarte als Duplikat bestätigt werden. Bestätigte Spam-Eingänge und
Duplikate erscheinen unter **Spam & Duplikate**; fachlich zurückgewiesene
Importe haben einen eigenen Menüpunkt **Zurückgewiesen**.

Danach gibt es im Hauptmenü den Eintrag **Eingangsrechnungen**.

**Update:** Ordner `custom/auvorechnungsimport` durch den neuen ersetzen
(alten Ordner vorher **außerhalb** von `custom/` sichern, sonst lädt Dolibarr
beide). Neue Versionen können neue Einstellungen oder Tabellen mitbringen –
dann das Modul einmal deaktivieren und wieder aktivieren; die Daten bleiben
dabei erhalten.

### Umstieg von InvoiceImport (0.2.x)

Bis 0.2.x hieß das Modul InvoiceImport (Ordner `invoiceimport`, Modulnummer
500410). Beim ersten Aktivieren übernimmt AuVo Rechnungsimport (Modulnummer
194203) Einstellungen (`INVOICEIMPORT_*` → `AUVORECHNUNGSIMPORT_*`), Importe
und gelernte Zuordnungen (`llx_invoiceimport_*` → `llx_auvorechnungsimport_*`),
die hochgeladenen Dateien (`documents/invoiceimport` →
`documents/auvorechnungsimport`) und die Benutzerrechte. Es wird nur kopiert;
die alten Daten bleiben für einen Rückweg erhalten.

1. InvoiceImport deaktivieren und den Ordner `custom/invoiceimport`
   **außerhalb** von `custom/` sichern.
2. `auvorechnungsimport` nach `custom/` kopieren und aktivieren.

## Erkennung (in dieser Reihenfolge, erster Treffer gewinnt)

0. **XRechnung / E-Rechnung als XML** – XRechnung, Peppol BIS oder
   ZUGFeRD/Factur-X-XML in beiden Syntaxen (UN/CEFACT **CII** und OASIS
   **UBL 2.1**, Rechnung und Gutschrift). Exakt; siehe Abschnitt XRechnung.
1. **Factur-X / ZUGFeRD** – eingebettetes CII-XML im PDF (`atgp/factur-x`
   Reader). Exakt, kein Rätselraten, kein OCR nötig.
2. **Digitaler Textlayer** – `smalot/pdfparser`, für normale (nicht gescannte)
   PDF-Rechnungen. Felder per Regex-Heuristik (Label-Erkennung für
   USt-IdNr./Rechnungsnummer/Datum/Gesamtbetrag in DE/FR/EN).
3. **OCR** – `tesseract` über `pdftoppm`-gerenderte Seiten (erste 2 Seiten),
   nur wenn Schritt 2 weder USt-IdNr. noch Betrag liefert. Sprachen über
   `AUVORECHNUNGSIMPORT_OCR_LANGS` (Default `deu+fra+eng`).

Der Lieferant wird zuerst exakt über die USt-IdNr. (`llx_societe.tva_intra`)
gesucht, bei E-Rechnungen ohne USt-IdNr. über die Steuernummer (Prof-ID 1),
sonst per Namens-Fuzzy-Match (nur bei eindeutigem Treffer).

## XRechnung und andere E-Rechnungen (XML)

Das Modul nimmt E-Rechnungen direkt als XML-Datei an (Upload wie PDFs, auch mehrere auf
einmal):

- **Formate:** XRechnung (CII und UBL), Peppol BIS Billing 3.0, ZUGFeRD /
  Factur-X als XML; ZUGFeRD-/Factur-X-PDFs wie bisher. Gelesen wird nach dem
  semantischen Modell der EN 16931 (`core/lib/auvorechnungsimport_einvoice.php`),
  unabhängig von der Syntax.
- **Übernommen:** Lieferant (USt-IdNr., Steuernummer, Name), Rechnungsnummer,
  Datum, Beträge, alle Positionen mit Artikelnummer, GTIN, Einheit, Netto-
  Einzelpreis (Preis je Basismenge umgerechnet) und Steuersatz, Nachlässe und
  Zuschläge auf Belegebene als eigene Zeilen – danach wie gewohnt Prüfen,
  Artikel zuordnen, Lieferantenrechnung anlegen.
- **Lesbare Ansicht:** Eine XML-Rechnung hat kein Bild. Die Seite des Imports
  zeigt stattdessen den Inhalt als Dokument (`core/lib/auvorechnungsimport_view.php`):
  Kopfdaten, Verkäufer und Käufer, Positionen, Steueraufteilung, Summen,
  Zahlung (Skonto im KoSIT-Format als Text), Lieferung, Hinweise, Anlagen.
  Bei ZUGFeRD-PDFs steht dieselbe Ansicht aufklappbar unter der PDF.
- **Anlagen** der E-Rechnung (BG-24, z. B. die Rechnung als PDF oder
  Stundennachweise) lassen sich herunterladen und werden beim Anlegen der
  Lieferantenrechnung zusammen mit der XML-Datei an sie angehängt.
- **Kopfdaten** der E-Rechnung kommen mit in die Lieferantenrechnung: Fälligkeitsdatum,
  Zahlungsart (aus dem Zahlungsmittelcode, z. B. 58 → Überweisung) und
  Zahlungsbedingung (Vorschlag aus den Lieferanten-Stammdaten, im Formular
  änderbar). Ist die IBAN beim Lieferanten noch nicht hinterlegt, legt eine
  Checkbox sie als zusätzliches Bankkonto an (nur gültige IBAN, das Standardkonto
  wird nie ersetzt). Die IBAN wird vor der Anlage mit Dolibarrs eigener
  IBAN-Prüfung validiert. Bestell-, Vertrags- und Käuferreferenz, Verwendungszweck,
  Leistungszeitraum und Zahlungsbedingungstext (inkl. Skonto) stehen in der
  privaten Notiz.
- **Artikelzuordnung** bei E-Rechnungen, in dieser Reihenfolge: Lieferanten-Artikelnummer
  (BT-155) aus den Einkaufspreisen, gelernte Zuordnung, GTIN/EAN (BT-157, auch als
  GTIN-14 mit führender Null; Barcode des Artikels, dann der Barcode im
  Lieferantenpreis), unsere eigene Artikelnummer (BT-156) als Artikelreferenz.
  Die **Einheit** (BT-130, z. B. HUR, KGM) wird in die Dolibarr-Einheit der Zeile
  übernommen, wenn „Einheiten“ in den Produkteinstellungen aktiv ist.
- **Gutschriften** (Typ 381, UBL CreditNote) werden als Lieferanten-Gutschrift angelegt.
  Im Prüfformular wählt man die Ursprungsrechnung; steht ihre Nummer in der
  Gutschrift (BT-25), ist sie vorausgewählt. Zur Auswahl stehen die validierten
  Rechnungen des Lieferanten. Ohne Ursprungsrechnung geht es nur, wenn Dolibarr
  eigenständige Gutschriften erlaubt (`INVOICE_CREDIT_NOTE_STANDALONE`). Die
  Beträge bleiben positiv, Dolibarr führt sie negativ. Positionen mit negativem
  Betrag (Nachlass innerhalb der Gutschrift) lassen sich nicht abbilden und
  blockieren das Anlegen, bis sie übersprungen werden. Einkaufspreise und
  Wareneingangs-Bestellung gibt es bei Gutschriften nicht.
- **Prüfhinweise** im Prüfformular, keine Formalprüfung: Rechnen die Summen (Positionen,
  Nachlässe/Zuschläge, Steuer, Gesamt- und Zahlbetrag) auf? Passen Steuerkategorie und
  Steuersatz zusammen (z. B. S mit 0 %, oder Z/E/AE/K/G mit Satz)? Fehlen Pflichtangaben
  (Verkäufername, Rechnungsnummer, Datum, Währung, USt-ID/Steuernummer, Fälligkeit)?
  Außerdem der Hinweis, wenn dieselbe Rechnung (Nummer, Betrag, ggf. USt-ID) schon als
  Import vorliegt. Diese Hinweise ersetzen keine Formalprüfung gegen die
  Geschäftsregeln; dafür den KoSIT-Validator nutzen.
- **Steuerland-Sperre vor der Anlage:** Das Lieferantenland muss beim neuen Lieferanten
  ausgewählt sein beziehungsweise beim vorhandenen Geschäftspartner gepflegt sein. Wenn
  Dolibarr für den Mandanten Umsatzsteuer verwendet (`FACTURE_TVAOPTION`) und mindestens
  eine übernommene Position mehr als 0 % Steuer hat, wird die Anlage nur gesperrt, wenn
  **sowohl** das Lieferantenland vom Mandantenland abweicht **als auch** das Präfix der
  Lieferanten-USt-ID nicht zum ISO-2-Ländercode des Mandanten passt. Eine fehlende USt-ID
  zählt dabei als nicht passendes Präfix. Ein passendes Lieferantenland **oder** ein
  passendes USt-ID-Präfix verhindert die Sperre. Bei umsatzsteuerbefreitem Mandanten
  entfällt diese Prüfung.
  Die Meldung verlangt für den Beleg 0 % Steuer und Netto gleich dem erkannten Brutto;
  Werte werden nicht automatisch geändert.

## Positionen, Artikelzuordnung und Ablauf

- **Rechnungspositionen**
  - aus **Factur-X/ZUGFeRD** exakt (Profile ab BASIC; MINIMUM/BASIC WL
    enthalten keine Positionen). Kopfzuschläge und -nachlässe (Versand,
    Rabatt...) werden als eigene Zeilen übernommen.
  - aus **normalen PDFs** über `pdftotext -layout`, aus **Scans** über ein aus
    den tesseract-Wortkoordinaten (TSV) rekonstruiertes Spaltenlayout. Eine
    Zeile wird an ihrer Rechnung erkannt, nicht am Layout: Menge × Einzelpreis
    = Gesamt (auf den Cent, optional mit Rabatt-%), Preis und Gesamt mit
    Nachkommastellen. Fehlt die Menge (OCR verschluckt einzelne Ziffern) und
    Gesamt/Einzel ist ganzzahlig, gilt das als Menge. Eingerückte Folgezeilen
    (Farbe, Variante) werden an die Bezeichnung angehängt, Summen-/Steuer-/
    Zahlungszeilen per Stichwort übersprungen.
  - Abgleich mit dem Rechnungsbetrag: stimmt die Summe mit netto überein →
    Nettopreise, mit brutto → Bruttopreise (Zeilen werden dann als TTC
    angelegt). Nennt die Rechnung genau einen USt-Satz, gilt er für Zeilen ohne
    eigene USt-Spalte; sonst Dolibarr-Standardsatz des Lieferanten.
  - OCR liest bis `AUVORECHNUNGSIMPORT_OCR_MAXPAGES` Seiten (Default 5, Setup-Seite).
  - Abweichungen von ein paar Cent bei vielen Zeilen sind Dolibarrs USt-Rundung
    pro Zeile; `MAIN_ROUNDOFTOTAL_NOT_TOTALOFROUND_SUPPLIER` hilft nur bei
    Netto-Rechnungen und verschlechtert Brutto-Rechnungen, daher nicht gesetzt.
- **Artikelzuordnung** pro Position, erster eindeutiger Treffer gewinnt:
  1. Lieferanten-Artikelnummer in den Lieferantenpreisen (`product_fournisseur_price.ref_fourn`)
  2. Gelernte Zuordnung (`llx_auvorechnungsimport_linemap`) per normalisierter
     Bezeichnung (Kleinschreibung, ohne Datum/Satzzeichen). Eine
     Lieferanten-Artikelnummer, die beim Lernen auf
     verschiedene Artikel zeigt (eine Nummer für alle Größen/Farben), wird als
     mehrdeutig gesperrt.
  3. **Produktvarianten** (Modul „Varianten“): Elternprodukt über gelernte
     Zuordnung (Lieferanten-Art.-Nr. → Elternprodukt, entsteht automatisch,
     sobald einmal eine Variante von Hand gewählt wird) oder über die Nummer
     („4233K“/„4233“ → `J4233`, eindeutig, sonst nur unter den mit dem
     Lieferanten verknüpften). Die Variante wird über die Attributwerte in der
     Bezeichnung gewählt – Ref und/oder Text („825/grau“, „M“); es muss genau
     eine Kombination übrig bleiben. Ein Treffer auf ein Elternprodukt (z.B.
     Lieferantenpreis am Elternprodukt) wird nie direkt gebucht, sondern immer
     über die Variante aufgelöst; bleibt sie unklar, zeigt das Formular das
     Elternprodukt als Hinweis. Ausnahme: von Hand gelernte Zuordnungen.
  4. Gelernte Zuordnung per Lieferanten-Artikelnummer (nicht bei unklarer
     Variante – das wäre geraten)
  5. EAN/GTIN gegen den Produkt-Barcode
  6. Produkt-Ref = Lieferanten-Artikelnummer bzw. gleiche Bezeichnung (nur
     „Vorschlag“)
- **Variante aus Rechnungszeile anlegen**: Ist das Elternprodukt bekannt, die
  Variante aber noch nicht angelegt, bietet das Prüfformular eine Checkbox
  „Variante anlegen: J6100-XL-999 – Jako T-Shirt One (XL, pink)“ an:
  - alle Attributwerte stehen in der Bezeichnung, nur die Kombination fehlt
    (z.B. 5XL in grau), oder
  - ein Attribut hat einen neuen Wert in der Lieferanten-Schreibweise
    „Code/Name“ („999/pink“) – der Wert wird dann im Attribut angelegt. Der
    Code muss wie die vorhandenen Refs des Attributs aussehen (Ziffern), ein
    vorhandener Code mit anderem Namen gilt als Konflikt, nicht als neu.
  Angelegt wird über das Modul *powervariantes*, falls aktiv (dessen Ref-/
  Namensschema), sonst über Dolibarrs eigene Variantenerzeugung; Preis,
  Gewicht usw. werden danach wie bei Dolibarr aus Elternprodukt + Aufschlag
  synchronisiert. Geplant wird beim Absenden aus der (ggf. korrigierten)
  Bezeichnung neu. Neue Elternprodukte/Modelle werden bewusst nicht angelegt.
- **Behandlung pro Position**: *Übernehmen* (mit Artikel, sonst Freitext),
  *Ohne Artikel buchen* (Kostenzeile, z.B. Versand – der Rechnungsbetrag
  stimmt) oder *Weglassen* (z.B. Werbematerial; bei Positionen mit Betrag wird
  die Lieferantenrechnung niedriger als das PDF – das Formular zeigt live, was
  gebucht wird, und warnt). Vorbelegung: gelernte Wahl pro Lieferant und
  Bezeichnung → zugeordneter Artikel → Stichwörter aus dem Setup
  (`AUVORECHNUNGSIMPORT_KEYWORDS_COST`, `AUVORECHNUNGSIMPORT_KEYWORDS_SKIP`, kommagetrennt,
  Wortanfang, „weglassen“ vor „ohne Artikel“). Gelernt wird in
  `llx_auvorechnungsimport_linemap` mit `key_type` `mode_cost`/`mode_skip` und
  `fk_product = 0`; wird eine Position wieder normal übernommen, wird die Wahl
  vergessen.
- **Grund beim Weglassen oder Löschen**: Weggelassene und gelöschte Positionen
  stehen beim Anlegen in der privaten Notiz der Lieferantenrechnung (Position,
  Bezeichnung, Bruttobetrag, darunter der Grund), damit später nachvollziehbar ist, warum
  sie fehlen. Die private Notiz erscheint nicht auf Dokumenten für Dritte. Beim
  Weglassen gibt es in der Zeile ein Feld „Grund“, beim Löschen fragt ein
  Dialog danach (freier Text, höchstens 200 Zeichen; Emojis nur, wenn die
  Datenbankverbindung in `conf.php` `utf8mb4` nutzt, bei `utf8` werden sie
  entfernt). Einstellung
  `AUVORECHNUNGSIMPORT_LEFT_OUT_REASON`: `optional` (Standard), `required` (ohne
  Grund lässt sich die Rechnung nicht anlegen) oder `off` (die Notiz nennt nur
  die Position). Positionen ohne Betrag (Menge oder Preis 0, z. B. Infozeilen
  „Lieferschein … vom …“, die automatisch weggelassen werden) brauchen keinen
  Grund und stehen nur dann in der Notiz, wenn einer eingetragen ist.
  Eine gelöschte Position bleibt mit ihrem Grund erhalten, auch wenn die
  Prüfung zwischendurch gespeichert wird.
- **Mitlernen**: Beim Anlegen wird der gewählte Artikel pro Lieferant gemerkt;
  wird ein Vorschlag geleert, wird die Zuordnung wieder vergessen. Optional
  (Checkbox) werden Einkaufspreis und Lieferanten-Artikelnummer der Menge-1-
  Preiszeile aktualisiert bzw. angelegt; Staffelpreise bleiben unberührt.
- Positionen werden **nur nach Prüfung** im Formular angelegt. Weicht die Summe
  vom Rechnungsbetrag ab, gibt es eine Warnung.
- **Unbekannte Lieferanten** können anhand erkannter XML-, PDF-Text- oder
  OCR-Daten vorgeschlagen und nach Prüfung angelegt werden. Die Review-Maske
  zeigt die erkannten Stammdaten; vor dem Anlegen wird erneut nach einem
  vorhandenen Geschäftspartner gesucht. Die globale Einstellung
  `AUVORECHNUNGSIMPORT_AUTOCREATE_SUPPLIER` erlaubt oder sperrt die Neuanlage
  von Lieferanten und Bankkonten (Standard: aus, bewusst einzuschalten). Zusätzlich
  ist die Dolibarr-Berechtigung zum Anlegen von Geschäftspartnern erforderlich.
- **Eigene Kundennummer beim Lieferanten** (E-Rechnung BT-46, sonst „Kunden-Nr.“
  im Text): Das Modul legt dafür beim Geschäftspartner das Zusatzfeld „Unsere
  Kundennummer beim Lieferanten (BT-46)“ an. Die Prüfseite trägt die erkannte
  Nummer bei einem neuen Lieferanten ein und schlägt sie einem bestehenden vor,
  der noch keine hat; eine andere gespeicherte Nummer bleibt, solange man nicht
  „Übernehmen“ wählt. Die Einstellung „Eigene Kundennummer beim Lieferanten“
  (`AUVORECHNUNGSIMPORT_CUSTOMER_NO_TARGET`) wählt das Ziel: Zusatzfeld
  (Standard), Lieferantennummer (Verhalten bis 1.0.0) oder nicht übernehmen. Im
  Zusatzfeld dürfen mehrere Lieferanten dieselbe Nummer haben, die
  Lieferantennummer ist dagegen eindeutig und wird je nach Nummernmodul von
  Dolibarr vergeben.
- **Mehrfach-Upload mit Hintergrundanalyse**: Beliebig viele PDFs und XML-Dateien
  auf einmal hochladen (Server-Grenzen `max_file_uploads`, `upload_max_filesize`,
  `post_max_size` werden im Formular angezeigt). Die Dateien werden nur
  gespeichert und als „In Warteschlange“ markiert; ein losgelöster PHP-CLI-
  Prozess (`scripts/process_queue.php`, gestartet per `setsid`) analysiert sie
  nacheinander – ohne das 30-s-Zeitlimit des Webservers, wichtig für OCR
  mehrseitiger Scans. Eine Sperrdatei (`documents/auvorechnungsimport/temp/
  queue.lock`) verhindert parallele Läufe; ein vom abgestürzten Prozess auf
  „Wird verarbeitet“ hinterlassener Import wird beim nächsten Lauf als Fehler
  markiert, statt die Warteschlange zu blockieren. Die Liste aktualisiert sich
  selbst, solange analysiert wird, und bietet „Analyse starten“, falls kein
  Prozess läuft. PHP-CLI-Pfad optional über `AUVORECHNUNGSIMPORT_PHP_CLI_PATH`
  (Standard: `PHP_BINDIR/php`). Manuell/per Cron: `php scripts/process_queue.php [entity]`
  (als Webserver-Benutzer ausführen, damit Dateien und Sperre ihm gehören).
- **Geplanter Job „Rechnungsimport: Warteschlange analysieren“**: arbeitet die
  Warteschlange alle 5 Minuten ab, falls der Hintergrundprozess nicht direkt
  starten kann, z. B. unter Windows/DoliWamp, bei gesperrtem `exec()` oder
  ohne gefundenes PHP-CLI. Der Job wird bei der Aktivierung angelegt und ist
  eingeschaltet. Er nutzt dieselbe Sperrdatei, läuft also nie parallel zum
  Hintergrundprozess. Voraussetzung ist der Dolibarr-Cron (*Start →
  Einstellungen → Geplante Jobs*; das Dolibarr-Skript
  `scripts/cron/cron_run_jobs.php` unter Linux per Crontab, unter Windows per
  Aufgabenplanung regelmäßig aufrufen).
- **Erinnerung zu offenen Importen** (E-Mail): Ein weiterer geplanter Job
  („Rechnungsimport: Erinnerung zu offenen Importen“, täglich) sendet **eine** Mail
  mit den Importen, die noch auf jemanden warten (in Warteschlange, zu prüfen,
  bereit zum Anlegen, Spam-Prüfung, Auswertung fehlgeschlagen). Ein Import wird nach
  `AUVORECHNUNGSIMPORT_REMINDER_PERIOD_DAYS` Tagen (Standard 2) genannt, danach nach
  der doppelten, vierfachen Zeit usw. (höchstens 2^8), damit ein vergessener Import
  das Postfach nicht füllt. Empfänger ist `AUVORECHNUNGSIMPORT_REMINDER_EMAIL`
  (eine oder mehrere Adressen, durch Komma getrennt); **leer heißt: es wird keine
  Mail gesendet** (Standard). Absender ist `MAIN_MAIL_EMAIL_FROM` aus Dolibarrs
  Mail-Einstellungen, versendet wird mit Dolibarrs `CMailFile`. In den
  Einstellungen des Moduls gibt es einen Knopf „Test-Mail senden“: er schickt sofort
  eine Mail mit allem, was gerade offen ist, und zählt nichts mit. Die Zähler
  (`reminder_count`, `last_reminder`) liegen in zwei neuen Spalten der Importtabelle.
- **Durchgehen**: Filter „Zu prüfen“, Button „Prüfen starten“, auf der Karte
  „Nächste prüfen“ und nach dem Anlegen ein Link zur nächsten Rechnung.
  „Erneut erkennen“ läuft ebenfalls im Hintergrund.
- Regex-Heuristiken in Schritt 2/3 sind best effort und decken nicht jedes
  Rechnungslayout ab – deshalb immer ein Prüfschritt vor dem Anlegen der
  Lieferantenrechnung.

## Spesenbelege (Mitarbeiter)

Ab 1.1.0, eingeschaltet über die Einstellung „Spesenbelege“ (`AUVORECHNUNGSIMPORT_EXPENSE_ENABLED`, ab Werk aus). Belege, die ein Mitarbeiter selbst bezahlt hat, laufen durch dieselbe Erkennung wie Rechnungen, werden aber nicht als Lieferantenrechnung gebucht, sondern in eine Dolibarr-Spesenabrechnung übernommen.

- **Wege zum Mitarbeiter:** Die Buchhaltung leitet einen Import auf der Prüfseite an einen Mitarbeiter weiter, oder der Mitarbeiter lädt seine Belege unter „Meine Belege“ selbst hoch. Weitergeleitete Belege bleiben in der Importliste sichtbar (grau, „Spesenbeleg“ mit Mitarbeiter); das Auge in der Titelleiste blendet sie aus. „Zurück in die Rechnungsprüfung“ stellt den Stand vor der Weiterleitung wieder her.
- **Belegseite:** Der Mitarbeiter sieht die Prüfseite mit gesperrtem Kopf und Lieferanten. Er korrigiert Datum, Bewirtung (Geschäftsessen mit Gästen: Anlass und Teilnehmer sind dann Pflicht und stehen einmal in der öffentlichen Notiz der Spesenabrechnung, nicht in jeder Position) und die Positionen (weglassen mit Grund, Beträge, Steuersatz, Spesenart je Position); Artikel kann er nicht ändern oder anlegen. Mit „Positionen zusammenfassen“ wird der Beleg in der Spesenabrechnung zu einer Position je Steuersatz (z. B. Restaurantbon: „Bewirtung 7 %“ und „Bewirtung 19 %“) mit wählbarer Spesenart; bleibt die Spesenart „wie die Positionen“, werden Positionen verschiedener Spesenart getrennt zusammengefasst; bei Bewirtung stehen Anlass und Teilnehmer dann auch in diesen Positionen. Der Beleg selbst behält seine Positionen. Der Mitarbeiter kann seinen offenen Beleg auch „Neu erkennen“ lassen (seine Eingaben werden dabei ersetzt).
- **Spesenabrechnung:** Oben auf der Belegseite wählt er einen eigenen offenen Entwurf oder eine neue Spesenabrechnung. „In Spesenabrechnung übernehmen“ legt je gebuchter Position eine Zeile an (Menge 1, Bruttobetrag, Spesenart, Steuersatz), hängt den Beleg als Datei an alle Zeilen und setzt den Beleg auf „Importiert“. Wird die Spesenabrechnung später gelöscht, ist der Beleg wieder offen.
- **Zusatzfelder an der Spesenabrechnung** (legt das Modul beim Aktivieren an, sichtbar in Dolibarrs Liste): Art (Dienstreise oder Auslagenersatz), Titel, Geschäftspartner, Projekt, Kontakt, Reiseziel. Das Reiseziel einer neuen Dienstreise wird mit dem Ort des Kontakts vorbelegt, sonst mit dem des Geschäftspartners, und ist überschreibbar. Eine Dienstreise braucht einen Titel und einen Geschäftspartner oder ein Projekt; das prüft das Modul beim Anlegen und bei der Freigabe in Dolibarr. Das Projekt des Kopfes wird in jede neue Zeile übernommen. Der Titel einer neuen Abrechnung wird vorbelegt und beginnt mit dem Zeitraum, damit die Liste danach sortiert: „2026-12-01 - 2026-12-31 - Auslagenersatz“ bzw. „2026-12-03 - 2026-12-03 - Dienstreise - Kunde - Projekt“.
- **Gleicher Zeitraum:** Dolibarr erlaubt ab Werk keine zweite Spesenabrechnung, deren Zeitraum sich mit einer anderen desselben Mitarbeiters überschneidet. Das Modul hält sich daran für einen neuen Auslagenersatz (der Beleg gehört dann in den offenen); Dienstreisen dürfen sich überschneiden (zwei Kunden auf einer Reise). Wer mehrere Dienstreisen im selben Zeitraum auch direkt in Dolibarr anlegen will, setzt unter Einstellungen → Sonstiges `EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS` = `1`.
- **Nachreichen:** Liegt das Belegdatum im Zeitraum eines genehmigten oder bezahlten Auslagenersatzes, wird der Beleg nachgereicht: in den offenen Auslagenersatz, dessen Zeitraum das heutige Datum enthält, oder einen neuen für den aktuellen Monat (alte Entwürfe nicht). Die Position behält das Belegdatum, der Zeitraum wird nicht erweitert. Die Seite zeigt einen Hinweis, die Position bekommt „[Notiz]“, die private Notiz nennt die abgerechnete Spesenabrechnung. Mit `EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES` lehnt das Modul das Nachreichen ab. Wartet die Spesenabrechnung des Zeitraums noch auf Genehmigung, muss sie erst auf Entwurf zurückgesetzt werden; die Seite weist darauf hin.
- **Notiz:** Jede Übernahme hängt einen Absatz an die private Notiz der Spesenabrechnung an (Herkunft, ausgelassene Positionen mit Grund). Mit WYSIWYG-Editor für private Notizen sind Import und abgerechnete Spesenabrechnung verlinkt, ebenso der Import in der Notiz der Lieferantenrechnung.
- **Rechte:** Mitarbeiter brauchen „Eigene Spesenbelege sehen und hochladen“ dieses Moduls, für die Übernahme zusätzlich Dolibarrs Rechte „Spesenabrechnungen einsehen“ und „erstellen/bearbeiten“. Weiterleiten und Zurückholen dürfen alle, die Rechnungsimporte bearbeiten dürfen.
- **Grenzen:** Kassenbons werden mit den Rechnungsregeln ausgewertet und oft nur teilweise erkannt (dann von Hand ergänzen); Fotos (JPG/PNG) werden noch nicht angenommen.

## REST-API

Rechnungen lassen sich auch von außen einliefern, zum Beispiel aus einem Skript oder einer
Scanner-Software. Dafür muss das Dolibarr-Modul „API/Web-Services (REST)“ aktiv sein. Der
Benutzer des API-Schlüssels braucht Rechte des Moduls:

- „Importe einsehen“ und „Rechnungen hochladen …“: wie in der Oberfläche, alle Importe sichtbar, Hochladen und
  Löschen erlaubt.
- „Über die API nur eigene Rechnungen einliefern und deren Status abfragen“: für externe Aufrufer. Mit nur
  diesem Recht darf der Benutzer einliefern (`POST`) und den Status und die Werte seiner **eigenen** Importe
  abfragen (`GET`, Liste); fremde Importe sind für ihn „nicht gefunden“, löschen darf er nicht (`403`). Da ein
  API-Schlüssel alles darf, was sein Benutzer darf, sollte er sonst keine Rechte haben und kein Administrator
  sein; dann liefern auch die anderen Dolibarr-Endpunkte (zum Beispiel Rechnungen) für ihn `403`. Das Recht liegt
  bewusst in einer eigenen Gruppe, denn Dolibarr schaltet mit jedem Recht einer Gruppe auch deren „Lesen“-Recht
  mit. Es erscheint erst, nachdem das Modul einmal deaktiviert und wieder aktiviert wurde.

Die Endpunkte stehen im API-Explorer von Dolibarr unter `auvorechnungsimport`:

- `POST /auvorechnungsimport/imports` mit `{"filename": "rechnung.pdf", "filecontent": "<base64>"}`:
  legt einen Import an und stellt ihn in die Warteschlange (PDF oder XML, bis 20 MB). Antwort:
  `id`, `status`, `queue_started`. Gibt es dieselbe Datei (gleicher Inhalt) schon als Import oder im ECM, wird sie wie beim
  Hochladen im Browser nicht gespeichert: `409` mit den Fundstellen in `error.duplicates`, zum Beispiel
  `{"error":{"code":409,"message":"Conflict: File already exists","duplicates":[{"type":"import","id":7,"ref":"AI-0007","supplier_invoice_id":12},{"type":"supplier_invoice","id":12},{"type":"document","path":"pfad/datei.pdf"}]}}`.
  Import und Rechnung haben dort auch eine `url` (Karte in Dolibarr), ein Import zusätzlich `file` (der Aufruf für die Datei, `GET imports/{id}/file`, an die API-Basisadresse angehängt), Ein Aufrufer mit nur „eigene“ bekommt nur seine eigenen Importe mit `id` und `ref` genannt, alles andere ohne Angaben als `{"type":"other"}` (fremde Importe sind für ihn ja auch „nicht gefunden“).
  Die Statusliste der Einstellung `AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES` gilt auch hier.
- `GET /auvorechnungsimport/imports/{id}`: Status (`queued`, `processing`, `needs_review`, `matched`,
  `imported`, `duplicate`, `spam_review`, `spam_confirmed`, `rejected`, `error`) und die erkannten
  Werte in einem festen Modell: `invoice_ref`, `invoice_date`, `due_date`, `currency`, `amount_ht`,
  `amount_ttc`, `payment_means_hint`, `supplier` (Name, USt-IdNr., Steuernummer, IBAN, BIC) und
  `lines` (Bezeichnung, Menge, Preis, Preisbasis, Steuersatz, Summe). Mit `properties=invoice_ref,amount_ttc`
  wählt man Felder der obersten Ebene aus; ein unbekannter Name ergibt `400`. Die interne Rohform der
  Auswertung gibt es nur mit `full=1` (`extracted`); sie ist nicht stabil und kann sich ändern.
- `GET /auvorechnungsimport/imports/{id}/file`: die Originaldatei (Base64, wie die Dokumenten-API von Dolibarr).
- `GET /auvorechnungsimport/imports?status=needs_review&limit=25&page=0&properties=...`: Liste, neueste zuerst,
  standardmäßig eine schlanke Zeile je Import (ohne Lieferant und Positionen).
- `DELETE /auvorechnungsimport/imports/{id}`: löscht den Import samt Datei; für Status, die der
  Administrator gegen Löschen gesperrt hat, kommt `409`.

Die Rechnung selbst legt weiterhin eine Person auf der Prüfseite an; die API erzeugt keine
Lieferantenrechnungen. Bei Erfolg antwortet die API immer mit `200`, auch bei `POST` und `DELETE`
(wie die anderen Dolibarr-Endpunkte).

### Testlauf gegen eine Testinstanz

`tests/tools/api-roundtrip.php` erzeugt erfundene Rechnungen (mit `tests/tools/generate-invoices.php`, in einem
temporären Ordner), liefert sie über die API ein, wartet auf die Auswertung und gibt einen Testbericht aus:
je Rechnung "OK" oder die Abweichungen (Nummer, Netto, Brutto, Positionen: erwartet gegen gefunden). Danach
löscht es die Importe wieder und entfernt den temporären Ordner mit den PDFs; es bleibt nur der Bericht. Der
Lauf schreibt in die Datenbank der Testinstanz; Lieferanten, Rechnungen oder Bestellungen legt er nicht an.

```powershell
$env:DOLAPIKEY = "<API-Schlüssel>"
php tests/tools/api-roundtrip.php http://localhost/dolibarr/htdocs/api/index.php -n3
```

- `-n3`: Anzahl der Rechnungen (`-n1`, `-n5`, …), ohne die Angabe zwei. Der Bericht nennt den Startwert
  (Seed); mit `php tests/tools/generate-invoices.php 3 <Ordner> <Seed>` lassen sich dieselben PDFs nachbauen.
- `--keep`: nur einliefern, kein Bericht und kein Löschen der Importe. Man kann sie in der Prüfansicht
  durchklicken und muss sie dann von Hand löschen. Die temporären PDFs werden auch hier entfernt.
- Der Schlüssel kommt aus der Umgebung, nicht aus der Kommandozeile (in der Eingabeaufforderung
  `set DOLAPIKEY=…`, unter Linux `DOLAPIKEY=… php …`). Sein Benutzer braucht die Rechte „Importe einsehen“ und
  „Rechnungen hochladen“.

## Datenschutz und Grenzen

PDF-/XML-Auswertung, OCR und Lieferantenzuordnung laufen lokal auf dem
Dolibarr-Server; Rechnungsdateien werden dafür nicht an einen Cloud-OCR- oder
KI-Dienst übertragen. Wenn eine deutsche IBAN erkannt wird, kann das Modul
optional die Bank anhand der BLZ über einen externen Bankdaten-Webservice
ermitteln (`fintechtoolbox.com`). Das ist standardmäßig aus und muss in den
Moduleinstellungen ausdrücklich eingeschaltet werden; ohne Zustimmung fragt das
Modul keinen externen Dienst an. Dabei wird die BLZ abgefragt, nicht der
Rechnungsinhalt. Diese Anreicherung ist unverbindlich und kann fehlschlagen.

Erkennungsergebnisse sind Vorschläge und müssen geprüft werden. Das Modul ist
weder ein Steuerberater noch ein Validator für die formale E-Rechnungskonformität
und zertifiziert keine GoBD- oder DSGVO-Konformität. Die Verantwortung für
Prüfung, Buchung und Aufbewahrung bleibt beim betreibenden Unternehmen.

## FAQ – Häufige Fragen

### Welche Rechnungsformate werden unterstützt?

PDF-Dateien mit digitalem Text oder Scan sowie XML-E-Rechnungen. Unterstützt
werden unter anderem XRechnung (CII und UBL), Peppol BIS Billing und
ZUGFeRD/Factur-X, einschließlich eingebettetem XML in PDF-Dateien.

### Funktioniert die Erkennung bei gescannten Rechnungen?

Ja. Für PDFs ohne Textschicht kann das Modul OCR mit Tesseract und Poppler
verwenden. Diese Programme müssen auf dem Server installiert sein; die
Texterkennung läuft lokal. OCR-Ergebnisse können unvollständig sein und müssen
in der Review-Ansicht geprüft werden.

### Wird die Lieferantenrechnung automatisch gebucht?

Nein. Erkannte Lieferanten-, Rechnungs- und Positionsdaten werden zunächst zur
Prüfung angezeigt. Erst eine Person löst die Anlage aus. Die normale
Schaltfläche legt eine Lieferantenrechnung als Entwurf an. Die
optionale orange Schaltfläche ist nur mit aktivierter Moduleinstellung und
Dolibarr-Berechtigung verfügbar. Sie legt die Rechnung an und ruft anschließend
Dolibarrs Core-Validierung auf. Damit laufen auch dessen Prüfungen und Trigger;
konfigurierte Lagerbewegungen können bei der Validierung ausgeführt werden.
Scheitert die Core-Validierung, bleibt die Rechnung als Entwurf bestehen und der
Grund wird angezeigt. Wenn die optionale Checkbox aktiviert und erlaubt ist,
wird zusätzlich eine Lieferantenbestellung angelegt und bis zum Status
„genehmigt“ geführt (validieren und genehmigen, sofern die Berechtigung
reicht) – sowohl beim Entwurf als auch nach erfolgreicher direkter
Core-Validierung. Die Bestellung wird dabei nicht als „bestellt“ markiert und
nicht als abgerechnet gesetzt; das geschieht weiterhin in Dolibarr. Ein Fehler
beim Erstellen der Bestellung macht die bereits angelegte Rechnung nicht
rückgängig. Eine Zahlung wird dabei nicht gebucht.

### Kann das Modul einen neuen Lieferanten aus einer Rechnung anlegen?

Ja. Erkannte Daten aus E-Rechnungs-XML, PDF-Text und OCR können in der
Review-Ansicht geprüft und für eine Neuanlage verwendet werden. Die globale
Moduleinstellung und die Dolibarr-Berechtigung zum Anlegen von Geschäftspartnern
müssen dies erlauben. Bei deutschen Lieferanten sollte eine USt-ID oder
Steuernummer vorliegen; fehlt beides und liegt die Rechnung über 250 € brutto, ist die
direkte Freigabe gesperrt (die Option „Streng“ sperrt auch den Entwurf, siehe
Changelog). Für die Rechnungsanlage müssen außerdem Lieferantenname,
Straße, Postleitzahl, Ort und Land vorhanden sein. Fehlende Lieferantenangaben
können in der Review-Maske ergänzt werden; beim bestehenden Lieferanten werden
sie nur entsprechend der ausgewählten Übernahme gespeichert.

Findet die Suche anhand einer Kennung einen Geschäftspartner, der noch nicht als
Lieferant markiert ist, kann er im Review verwendet werden. Beim Anlegen der
Lieferantenrechnung aktiviert das Modul den Lieferantenstatus, sofern Einstellung
und Berechtigung dies erlauben. „Speichern“ allein ändert den Geschäftspartner
nicht.

Bei einer neu angelegten oder ausdrücklich zu übernehmenden USt-ID prüft das
Modul das länderspezifische Format für unterstützte EU-Länder und Nordirland
(`XI`). Leerzeichen einschließlich Unicode-Abständen, Punkte und Bindestriche
werden vor der Prüfung entfernt; Buchstaben müssen großgeschrieben sein. Das ist
eine Formatprüfung, keine Prüfung von Prüfziffern oder Echtheit über BZSt/VIES.
Andere Länderpräfixe werden nicht durch diese Formatprüfung blockiert.

### Lernt das Modul aus meinen Korrekturen?

Ja. Die Zuordnung von Rechnungspositionen zu Produkten wird pro Lieferant
gespeichert und bei passenden späteren Rechnungen wieder vorgeschlagen. Auch
Produktvarianten sowie die Behandlung als Kosten- oder Weglass-Position können
gelernt werden. Vorschläge bleiben überprüfbar.

### Wie werden Duplikate erkannt?

Das Modul weist auf bereits importierte Rechnungen mit gleicher
Lieferanten-Rechnungsnummer und gleichem Betrag hin; bekannte, abweichende
USt-IDs werden dabei berücksichtigt.

Importe in manchen Status zählen dabei nicht, damit sich eine solche Datei erneut hochladen
lässt: in den Einstellungen wählbar (`AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES`), Standard
„Fehler“ (Auswertung gescheitert) und „Zurückgewiesen“. Leer heißt: alle Status zählen.

Zusätzlich wird beim Eingang der Dateiinhalt verglichen (SHA-256). Ist dieselbe
Datei schon als Import vorhanden oder in Dolibarrs Dokumentenmanager (ECM)
abgelegt, wird sie nicht noch einmal analysiert. Beim manuellen Upload wird sie
nicht gespeichert, und die Meldung nennt das Original; der E-Mail-Sammler legt
sie als „Duplikat“ ab und verweist auf das Original.

Im ECM zählt jede Datei, nicht nur Lieferantenrechnungen. Das Original wird mit
seiner Art genannt (zum Beispiel „Lieferantenrechnung SI2611-0001“, „Kundenrechnung“,
„Lieferantenbestellung“, „Angebot“ oder „Import“). Gibt es mehrere Treffer, werden alle genannt, durch Komma getrennt und jeder für sich (bis zu 8; jeder
Import einzeln, eine ECM-Datei als Beleg); der beste steht zuerst: der zu einer
Lieferantenrechnung gehört, dann eine ECM-Datei an einem Beleg, dann ein früherer
Import, zuletzt eine ECM-Datei ohne Beleg. Eine Zuordnung von Import zu
Lieferantenrechnung wird dabei nicht abgeleitet (auch nicht aus der Notiz der
Rechnung). Den Beleg einer ECM-Datei liest das Modul aus ihrem
ECM-Eintrag und, wenn dort nichts steht, wie Dolibarrs ECM-Liste aus der Nummer
im Ordnernamen; ist der Beleg umbenannt oder gelöscht, steht nur der Dateiname
(nur für Benutzer mit ECM-Leserecht).

Legt das Modul eine Lieferantenrechnung an, trägt es die angehängte Originaldatei
sofort in den ECM-Index ein (mit Verweis auf die Rechnung). Sonst würde Dolibarr sie
erst indizieren, wenn jemand den ECM öffnet, und eine zweite Mail mit derselben
Datei bliebe bis dahin unerkannt.

Für ECM-Treffer dient der dort gespeicherte MD5 nur zur Vorauswahl; entscheidend
ist der Vergleich der echten Datei (SHA-256), und nur Dateien unterhalb des
Dolibarr-Datenverzeichnisses zählen. Der Abgleich kennt nur Importe, die nach
dieser Version eingegangen sind; ältere haben keinen Hash. Ein gleicher Hash
heißt nur „gleiche Bytes“, nicht „gleiche Rechnung gebucht“; die Prüfung nach
Rechnungsnummer und Betrag bleibt zusätzlich bestehen.

### Werden Rechnungsdaten an externe KI- oder OCR-Dienste gesendet?

Nein. PDF-/XML-Auswertung, OCR und Lieferantenzuordnung erfolgen lokal auf dem
Dolibarr-Server. Nur wenn in den Einstellungen die optionale Bankdaten-Anreicherung
eingeschaltet wird (Standard: aus), wird die BLZ einer deutschen IBAN an
`fintechtoolbox.com` übermittelt; der Rechnungsinhalt wird dafür nicht übertragen.

### Ist das Modul ein GoBD-Archiv oder ein Steuer-/E-Rechnungsvalidator?

Nein. Das Modul unterstützt den Import und die Prüfung, ersetzt aber weder ein
Archivierungs- und Aufbewahrungskonzept noch eine steuerliche Prüfung oder den
formalen Validator für E-Rechnungen.

## Tests

`php tests/einvoice-tests.php` prüft den E-Rechnungs-Leser mit eigenen
Beispieldateien. `bash tests/kosit-testsuite.sh` lädt zusätzlich die
offizielle Testsuite der KoSIT und liest alle 86 Beispielrechnungen: jede wird
gelesen, die Positionen ergeben die Nettosumme, CII- und UBL-Fassung desselben
Falls liefern dieselben Daten. Beides läuft bei jedem Push und vor jedem
Release in der GitHub-CI.

`php tests/invoice-calculation-tests.php` ist ein zusätzlicher eigenständiger
Regressionstest für die HT-/TTC-Zeilenberechnung. Er vergleicht ausgewählte
Fälle mit Dolibarrs `calcul_price_total()` und deckt unter anderem gemischte
Steuersätze, Rundung, kleine Preise, große Mengen und negative Zeilen ab. Dieser
Test ist derzeit nicht in den CI-Workflow eingebunden.

`php tests/invoice-validation-tests.php` prüft die serverseitige Validierung der
Review-Positionen: Pflichtfelder, Produktzuordnung, ausgelassene Zeilen,
Netto-/Bruttosummen und die §-19-Bruttopreisbehandlung. Der Test läuft im CI.

`php tests/invoice-workflow-tests.php` prüft die Reihenfolge im Anlage-Workflow
mit Platzhaltern für die Dolibarr-Klassen: Entwurf, direkte Freigabe,
fehlgeschlagene Freigabe (Entwurf bleibt erhalten, keine Bestellung) und
optionale Lieferantenbestellung (Fehler rollt die Rechnung nicht zurück). Der
Test läuft im CI; Dolibarrs eigene Validierung wird dabei nicht ausgeführt.

Weitere eigenständige Skripte ohne Testframework (jedes beendet sich mit
Fehlercode, wenn eine Prüfung scheitert):

- `php tests/structured-lock-tests.php` (CI): Sperre der Pflichtfelder bei
  strukturierten E-Rechnungen und Lieferantenzuordnung über USt-ID/Steuernummer.
- `php tests/tax-id-check-tests.php` (CI): Regel „deutscher Lieferant ohne
  USt-IdNr./Steuernummer über 250 € brutto“.
- `php tests/reminder-tests.php` (CI): Empfängerliste, wachsende Erinnerungsabstände
  und der Aufbau der Mail (mit Platzhaltern für die Dolibarr-Funktionen).
- `php tests/new-product-tests.php` (CI): Referenz und Buchungskonto (Einkauf) eines neuen Artikels.
- `php tests/supplier-code-tests.php` (CI): Lieferantennummer eines neuen Lieferanten gegen das
  Nummernmodul und das Ziel der eigenen Kundennummer beim Lieferanten.
- `php tests/attachment-name-tests.php` (CI): Dekodierung von Anhangsnamen aus E-Mails.
- `php tests/hash-duplicate-tests.php` (CI): Datei-Hashes, Pfadprüfung für ECM-Dateien
  und die gespeicherten Duplikatdaten (die Datenbanksuche selbst braucht Dolibarr).
- `php tests/own-company-tests.php`: Erkennung der eigenen Firma (USt-ID,
  Steuernummer, Name; bei E-Rechnungen entscheiden die Kennungen).
- `php tests/text-recognition-tests.php`: Kopfdaten-Erkennung im PDF-Text
  (Rechnungsnummer, Bruttosumme, Fälligkeit, Zahlungsart, Land).

Die beiden letzten laden den Dolibarr-Kern aus `../../` und laufen deshalb nicht
in der CI. Die Tests deklarieren kleine Platzhalter für Modul- und
Dolibarr-Funktionen; wer einen echten Helfer ändert, passt den Platzhalter an.

### Testrechnungen erzeugen

`php tests/tools/generate-invoices.php [Anzahl] [Ordner] [Seed] [Layout]` schreibt erfundene Lieferantenrechnungen
als PDF mit Textlayer, um die Prüfseite und das Anlegen von Hand auszuprobieren (Firmen, Adressen,
Steuernummern und IBANs sind frei erfunden). Layout `dolibarr` (Gittertabelle, Summenblock, Fußzeile, wie die
Dolibarr-Vorlagen), `simple` oder `mixed` (Standard, beide gemischt). Derselbe Seed ergibt dieselben Rechnungen.
Ohne Ordner landen die Dateien in `auvo-test-invoices` im Temp-Ordner. Zusätzlich entsteht eine `manifest.json`
mit Nummer, Netto, Brutto und Anzahl der Positionen je Datei, zum Vergleichen mit der Auswertung. Die PDFs lassen
sich normal im Rechnungsimport hochladen.

## Hinweise für Entwickler

- **Ablauf der Prüfseite:** `auvorechnungsimport_card.php` ist nur der Einstieg
  (Rechte, Token, Weiterleitung). Formulardaten liest `ReviewRequest` genau einmal;
  `class/service/` arbeitet mit DTOs und benannten Argumenten, nie mit
  `GETPOST`/`$_POST` oder HTML. Die Anzeige kommt aus `class/dto/*viewmodel*` und
  `tpl/card.*.php` (keine Abfragen oder Änderungen in den Templates). Neue
  Klassen werden in `core/lib/bootstrap.inc.php` eingebunden.
- **Speichern, Anlegen, Freigeben sind drei Schritte:** Entwurf (eine Transaktion),
  danach optional `FactureFournisseur::validate()`, danach optional die
  Lieferantenbestellung (eigene Transaktion). Spätere Schritte rollen frühere nie
  zurück. Änderungen daran brauchen Tests für Entwurf, direkte Freigabe,
  fehlgeschlagene Freigabe und Bestellung (`tests/invoice-workflow-tests.php`).
- **Der Server prüft alles:** Die JavaScript-Hinweise sind nur Komfort. Positionen,
  Summen, Lieferant und Bankdaten werden beim Absenden serverseitig geprüft
  (`invoicevalidation.service.php`, `supplierreview.service.php`).
- **Strukturierte E-Rechnungen:** Pflichtwerte kommen aus dem XML und sind
  gesperrt; der Lieferant wird nur über USt-ID (BT-31) oder Steuernummer (BT-32)
  gefunden. Der Leser `auvorechnungsimport_einvoice.php` ist unabhängig von Dolibarr,
  damit die Tests ihn laden können.
- **Keine externen Dienste ohne Zustimmung:** Neue Anfragen nach außen nur
  hinter einer Einstellung, Standard aus.
- **Sicherheit:** Aktionen, die etwas ändern, nur per POST mit Token und
  Berechtigungsprüfung; Datenbankwerte mit `$db->escape()`/`(int)`, Ausgaben mit
  `dol_escape_htmltag()`. Texte in `langs/de_DE` und `langs/en_US` pflegen.
- **Vor einem Pull Request:** `php -l` auf alle PHP-Dateien, alle Skripte in
  `tests/` laufen lassen, den Diff gegen den Zielbranch auf Fehler prüfen, bei
  Änderungen an Rechten, AJAX, Dateizugriff, SQL oder Befehlsaufrufen zusätzlich auf
  Sicherheit.

Das Release-ZIP entsteht automatisch, sobald ein Tag `vX.Y.Z` gepusht wird
(`.github/workflows/release-zip.yml`: Tag muss zur Modulversion passen, Tests
laufen, das ZIP ohne `tests/` und `.github/` hängt am Release).

## Eingebettete Bibliotheken

`vendor/` ist mitgeliefert, das Modul braucht kein `composer install`. Bewusst
keine Abhängigkeit zu AuVo E-Rechnung, obwohl beide `atgp/factur-x` nutzen:
jedes Modul bleibt einzeln installier- und entfernbar.

| Bibliothek | Zweck | Lizenz |
|---|---|---|
| `atgp/factur-x` (mit `setasign/fpdi`, `setasign/fpdf`) | eingebettetes XML aus ZUGFeRD-/Factur-X-PDFs | MIT |
| `smalot/pdfparser` | Textlayer digitaler PDFs | LGPL-3.0 |
| `symfony/polyfill-mbstring` | Kompatibilität | MIT |

## Changelog

### 1.1.0 (in Arbeit)

- Neu: Spesenbelege von Mitarbeitern (#29), siehe „Spesenbelege (Mitarbeiter)“: Weiterleiten an Mitarbeiter, „Meine Belege“ mit eigenem Upload, Belegseite mit Spesenart je Position, Übernahme in eine Dolibarr-Spesenabrechnung mit Zusatzfeldern (Art, Titel, Geschäftspartner, Projekt) und Regeln per Trigger. Beide Listen nutzen jetzt das Upload-Formular von Dolibarr. Nach dem Update das Modul einmal deaktivieren und wieder aktivieren.

### 1.0.3 (in Arbeit)

- Liste der Importe: Die Lieferantensuche findet ein nicht ausgewertetes Duplikat auch über den Lieferanten des Originals (#36).

### 1.0.2 — Überarbeitete Importliste, Einstellungen an einer Stelle (Dezember 2026)

- Neu: Liste der Importe überarbeitet. Spalten lassen sich je Benutzer ein- und ausblenden (Dolibarr-Spaltenmenü). Neue Spalten: ID, letzte Änderung (Standardsortierung, neueste oben), Rechnungsdatum, Fälligkeit, Lieferantenrechnung mit Link; ausgeblendet ab Werk: Erstellt durch, Geändert von, Treffergenauigkeit, Erinnerungen, Referenz, Dateiname, Erkennungsmethode, Quelle. Ohne zugeordneten Lieferanten steht der auf der Rechnung erkannte Name da, bei einem nicht ausgewerteten Duplikat der Lieferant des Originals. Filter mit Dolibarr-Datumsauswahl, Status-Mehrfachauswahl und Benutzerauswahl; „Filter zurücksetzen“ funktioniert jetzt. Die Filter-Buttons stehen links oder rechts, wie in Dolibarr eingestellt.
- Intern: Jeder Import hat einen Belegtyp (Spalte `doc_type`, bisher immer „Lieferantenrechnung“) als Vorbereitung für Spesenbelege (#29). Liste, Prüfseite, Erinnerungs-Mail und REST-API zeigen nur Lieferantenrechnungen. Die Spalte wird beim erneuten Aktivieren des Moduls angelegt; bis dahin läuft alles wie bisher.
- Intern: Der Code liest alle Einstellungen `AUVORECHNUNGSIMPORT_*` über eine Datei (`core/lib/auvorechnungsimport_settings.php`). Die Standardwerte stehen nur noch dort, die Status- und Namenslisten werden dort bereinigt. Ein Test vergleicht die Standardwerte mit dem Modul-Deskriptor und schlägt fehl, wenn eine Einstellung des Deskriptors dort fehlt. Das Verhalten ändert sich nicht (#17).

### 1.0.1 — Kundennummer beim Lieferanten, Notiz zu weggelassenen Positionen, Korrekturen (Dezember 2026)

- Neu: Das Objekt eines Imports hat die Eigenschaft `date` (Zeitpunkt des Eingangs, wie `date_creation`; nicht gespeichert, nicht das Rechnungsdatum), gesetzt vor dem Trigger `IMPORTEDINVOICE_CREATE` und nach dem Laden. So können andere Module, die auf die Trigger hören (zum Beispiel für ein Protokoll), den Eingangszeitpunkt lesen.
- Behoben: Die Nettosumme aus der Steuertabelle der Rechnung („MwSt von …“) rechnet jetzt auch eine negative Bemessungsgrundlage mit ein (zum Beispiel eine Gutschriftzeile in einer eigenen Steuergruppe). Vorher wurde sie ausgelassen, die Summenprüfung meldete eine Abweichung.
- Behoben: Eine auf der Prüfseite gelöschte Position wird bei der Summenprüfung wie eine weggelassene von den erwarteten Summen abgezogen, im Browser und auf dem Server (#16).
- Weglassen oder Löschen einer Position braucht deren Steuersatz nur, wenn sie einen Betrag hat. Infozeilen („Lieferschein … vom …“) und Positionen zu 0,00 gehen auch ohne Steuersatz.
- Behoben: Unterpositionen mit verschachtelter Nummer („1.1“, zum Beispiel Teile eines Bundles zu 0,00) werden im Text als eigene Positionen erkannt. Vorher fielen sie weg und ihre Artikelnummer landete in der Bezeichnung der Position darüber.
- Behoben: „Ungültige Syntax für Lieferantennummer“ beim Anlegen eines neuen Lieferanten, wenn Dolibarr die Lieferantennummern selbst vergibt (Nummernmodul Monkey, Elephant o. ä.). Die eigene Kundennummer beim Lieferanten wird dann nicht mehr als Lieferantennummer vorbelegt, und eine eingetragene Nummer wird schon auf der Prüfseite mit dem Nummernmodul geprüft (#24).
- Neu: Zusatzfeld „Unsere Kundennummer beim Lieferanten (BT-46)“ beim Geschäftspartner. Die erkannte Kundennummer landet standardmäßig dort statt in der Lieferantennummer, die eindeutig ist und je nach Nummernmodul von Dolibarr vergeben wird. Bei bestehenden Lieferanten ohne Kundennummer wird sie zur Übernahme vorgeschlagen. Die Einstellung „Eigene Kundennummer beim Lieferanten“ wählt Zusatzfeld, Lieferantennummer (wie bis 1.0.0) oder nichts. **Nach dem Update das Modul einmal deaktivieren und wieder aktivieren**, damit das Zusatzfeld angelegt wird (#24).
- Neu: Weggelassene und gelöschte Positionen stehen in der privaten Notiz der Lieferantenrechnung (Position, Bezeichnung, Bruttobetrag, Grund). Beim Weglassen gibt es ein Feld „Grund“, beim Löschen fragt ein Dialog danach. Einstellung `AUVORECHNUNGSIMPORT_LEFT_OUT_REASON` (Setup): `optional` (Standard), `required` (ohne Grund geht es nicht weiter) oder `off` (kein Grund, die Notiz nennt nur die Position).
- Behoben: Hat der Lieferant schon ein Bankkonto mit derselben Bezeichnung (z. B. „Commerzbank Köln“) und kommt eine andere IBAN, scheiterte das Anlegen mit nur einer Warnung, und beim Lieferanten blieb eine leere Bankverbindung zurück. Dolibarr erlaubt eine Bezeichnung nur einmal pro Lieferant. Jetzt markiert die Prüfseite die Bankbezeichnung rot, zeigt den Grund an und sperrt das Anlegen, bis eine andere Bezeichnung eingetragen ist; der Server prüft das auch, ebenso bei „Neuer Lieferant“, wenn dieser einem bestehenden Lieferanten zugeordnet wird. Scheitert das Anlegen trotzdem, wird die leere Zeile wieder entfernt (#27).
- Behoben: Ein Emoji (z. B. in einer Positionsbezeichnung) ließ das Speichern der Prüfung bei einer Datenbankverbindung mit `utf8` scheitern. Texteingaben der Prüfseite und erkannte Daten aus PDF/OCR/E-Rechnung werden jetzt vor dem Speichern bereinigt: Emojis nur bei `utf8mb4`, Steuerzeichen und Bidi-Steuerzeichen werden entfernt, ungültige UTF-8-Bytes werden zu „?“, statt den ganzen Wert oder die erkannten Daten zu verwerfen (#26).
- Behoben: „Neuer Lieferant“ wurde still einem bestehenden Lieferanten mit gleichem Namen zugeordnet, auch wenn dessen USt-IdNr. oder Steuernummer eine andere war. Rechnung und Bankkonto landeten dann beim falschen Lieferanten, oder das Bankkonto wurde nicht angelegt (IBAN dort schon vorhanden bzw. Bezeichnung vergeben). Ein Treffer nur über den Namen gilt jetzt nicht mehr, wenn Rechnung und Lieferant beide eine USt-IdNr. bzw. Steuernummer haben und diese sich unterscheiden; das gilt beim Import, beim Anlegen und bei der Bankprüfung (#24).
- Behoben: Bei „Duplikatprüfung: Status, die nicht zählen“ ließ sich keine leere Auswahl speichern. Dolibarr löscht eine leer gespeicherte Einstellung, danach galten wieder „Zurückgewiesen“ und „Fehler“. Eine leere Auswahl wird jetzt als `none` gespeichert, dann zählen alle Status (#33).

### 1.0.0 — Prüfseite, Lieferanten und Artikel aus der Rechnung, REST-API (November 2026)

- Geändert: Ist die Neuanlage von Lieferanten und Bankkonten ausgeschaltet (Einstellung
  oder fehlendes Recht), zeigt die Prüfseite „Neuen Lieferanten anlegen“ und „Neues
  Bankkonto anlegen“ ausgegraut mit dem Grund an (für Admins mit Link zur Einstellung),
  statt sie wegzulassen. Bei den Bankdaten steht dann auch, wenn die IBAN der Rechnung
  beim Lieferanten noch nicht hinterlegt ist.
- Geändert: E-Rechnung, deren USt-IdNr. bzw. Steuernummer bei keinem Geschäftspartner
  hinterlegt ist: Der Lieferant ist nicht mehr fest auf „neu anlegen“ gesetzt, sondern
  frei wählbar (vorhandener Lieferant oder, wenn erlaubt, neu), mit Hinweis. Fehlt die
  Angabe beim gewählten Lieferanten, wird sie zur Übernahme vorgeschlagen (dafür reicht das
  Dolibarr-Recht, Geschäftspartner zu bearbeiten); ab der nächsten Rechnung wird er dann
  automatisch erkannt. Einen abweichenden Wert überschreibt das Modul nie, die Rechnung
  bekommt dann einen Hinweis in der internen Notiz. Ohne Recht zur Änderung von
  Lieferanten werden dessen Daten nicht mehr zur Übernahme angeboten. Ein Treffer und
  mehrere Treffer bleiben wie bisher (fest bzw. gesperrt).
- Geändert: Die Bankdaten-Abfrage übernimmt neben dem Banknamen auch die BIC des Dienstes, wenn die
  Rechnung keine BIC nennt (bei der Analyse im Hintergrund und bei der Lupe im Prüfformular). Eine BIC
  von der Rechnung oder eine eingetippte wird nicht überschrieben.
- Neu: Recht „Über die API nur eigene Rechnungen einliefern und deren Status abfragen“ für externe Aufrufer der
  REST-API (einliefern, Status der eigenen Importe, kein Löschen, nichts von anderen).
- Neu: REST-API zum Einliefern von Rechnungen (`POST /auvorechnungsimport/imports`), zum Abfragen
  des Status und der erkannten Werte, zum Auflisten und zum Löschen von Importen (siehe Abschnitt
  „REST-API“).
- Geändert: Bei einem neuen Lieferanten ist ein erkannter Wert grün hinterlegt, wenn
  „Übernehmen“ gewählt ist (wie beim vorhandenen Lieferanten); das Länderfeld ist in
  dieser Zelle durchsichtig. Die Warnung zu weggelassenen Positionen steht jetzt als
  gelber Hinweis über der Positionstabelle und sagt „… niedriger als die eingelesene
  Rechnung“. Die Zeile „Lieferantennummer“ erscheint auch, wenn man erst nach dem Laden
  auf „Neuen Lieferanten anlegen“ umschaltet.
- Neu: Erinnerung zu offenen Importen per E-Mail (täglicher geplanter Job, eine Mail
  mit allen, die an der Reihe sind; wachsende Abstände; Empfänger in den
  Einstellungen, leer = aus; Knopf „Test-Mail senden“). Nach dem Update das Modul
  einmal deaktivieren und aktivieren, damit die zwei neuen Spalten und der Job angelegt
  werden.
- Geändert: Ein aus einer Position neu angelegter Artikel ist nur noch **beziehbar**
  (nicht mehr zusätzlich verkaufbar). Verkäuflich kann man ihn bei Bedarf im Artikel
  einschalten.
- Neu: Einstellung `AUVORECHNUNGSIMPORT_NEW_PRODUCT_TYPE` für den vorgewählten Typ eines neuen
  Artikels: `auto` (Standard: Dienstleistung bei Zeiteinheiten wie Stunde oder Tag, sonst
  Produkt), `product` oder `service`. Auf der Prüfseite lässt er sich weiter ändern.
- Geändert: Die Referenz eines neuen Artikels (`Neuen Artikel anlegen` auf der Prüfseite)
  ist nur dann ein Pflichtfeld, wenn `AUVORECHNUNGSIMPORT_NEW_PRODUCT_REF_REQUIRED` an ist
  (Standard: aus). Sonst vergibt Dolibarr die Referenz nach der Nummerierungsmaske
  (Einstellungen Produkte, zum Beispiel „Elephant“ mit Maske), wenn das Feld leer
  bleibt. Kann die Nummerierung keine Referenz selbst vergeben („Leopard“), bleibt sie
  ein Pflichtfeld.
- Neu: Einstellung `AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT` für das
  Buchungskonto (Einkauf) eines neuen Artikels, der aus einer Position angelegt wird:
  `hide` (Standard, Feld nicht da), `show` (Feld da, darf leer bleiben) oder
  `required` (muss ausgefüllt sein; steht dann in der Liste der fehlenden Angaben und
  sperrt das Anlegen). Der Wert wird im Artikel gespeichert (`accountancy_code_buy`).
  Mit aktiviertem Modul Buchhaltung kommt die Auswahl aus dem Kontenplan, sonst ist es
  ein Textfeld.
- Neu: Fehlende Angaben eines neuen Artikels (Referenz, falls Pflicht; Buchungskonto, falls
  Pflicht) bekommen einen gelben Rahmen und stehen in der Liste „Zum Erstellen fehlen
  noch“. Das Bestätigungsfenster vor dem Anlegen nennt die Artikel, die mit der Rechnung
  angelegt werden (Referenz, Bezeichnung, Typ, Konto).
- Geändert: „Neuen Artikel anlegen“ auf der Prüfseite steht in einer eigenen Zeile unter
  der Position, rechtsbündig unter der Spalte „Produkt“: Ankreuzfeld mit sichtbarem
  Text, dann (wenn angekreuzt) Referenz, Bezeichnung und Typ nebeneinander. Vorher
  waren die Felder in die schmale Produktspalte gequetscht.
- Neu: Die Duplikatprüfung nach Dateiinhalt hat zwei Einstellungen (beide Standard an):
  gegen frühere Importe (`AUVORECHNUNGSIMPORT_HASHCHECK_IMPORTS`) und gegen den ECM
  (`AUVORECHNUNGSIMPORT_HASHCHECK_ECM`; dazu gehört auch, die Originaldatei einer
  angelegten Rechnung sofort in den ECM-Index einzutragen). Sind beide aus, wird nicht
  auf gleiche Dateien geprüft; der Hash der Datei wird trotzdem gespeichert.
- Fix: Der E-Mail-Sammler erkennt auch PDFs, deren Dateiname einen Umlaut enthält
  (der Name kommt dann MIME-kodiert an und wurde nicht als PDF erkannt; „In dieser
  E-Mail wurden keine nichtleeren PDF- oder XML-Anhänge gefunden“). Es wird nur die
  Endung geprüft, nicht „PDF/A“.
- Neu: Dateien mit gleichem Inhalt (SHA-256) wie ein früherer Import oder eine
  ECM-Datei werden erkannt: nicht erneut gespeichert (manueller Upload) bzw. als
  Duplikat abgelegt (E-Mail-Sammler). Die an eine angelegte Rechnung angehängte
  Originaldatei wird sofort in den ECM-Index eingetragen. Nach dem Update das Modul einmal
  deaktivieren und aktivieren, damit die neue Spalte `file_hash` angelegt wird.
- Fix: In der Produktsuche der Prüfseite wird ein einzelner Treffer nicht mehr sofort
  übernommen (bei „Te“ wurde „Telefon“ gewählt, bevor man fertig getippt hatte). Man
  wählt selbst; die Dolibarr-Einstellung bleibt für andere Seiten unverändert.
- Geändert: Die Lieferantenbestellung wird nur noch bis „genehmigt“ geführt (vorher
  bis „bestellt“ und als abgerechnet markiert). Das ändert den Ablauf für
  bestehende Nutzer.
- Geändert: `AUVORECHNUNGSIMPORT_AUTOCREATE_SUPPLIER` steht standardmäßig auf 0;
  die Neuanlage von Lieferanten und Bankkonten muss bewusst eingeschaltet werden.
- Neu: Auch „Als Entwurf anlegen“ zeigt vorher die Zusammenfassung (Lieferant, Beträge, Stammdatenänderungen, Hinweise), wie die Freigabe.
- Neu: Die Bankdaten-Abfrage bei `fintechtoolbox.com` ist eine Einstellung
  (`AUVORECHNUNGSIMPORT_BANK_LOOKUP`), Standard aus. Ist sie an, gibt es neben dem
  Banknamen im Prüfformular eine Lupe, die die Abfrage für die eingetragene IBAN
  von Hand auslöst.
- Neu: Fehlen bei einem deutschen Lieferanten USt-IdNr. und Steuernummer und liegt
  die Rechnung über 250 € brutto (§ 14 Abs. 4 Nr. 2 UStG; bis 250 € brauchen
  Kleinbetragsrechnungen keine, § 33 UStDV), wird nur die direkte Freigabe
  gesperrt. Speichern und Anlegen als Entwurf bleiben möglich; der Entwurf erhält
  einen Hinweis in der internen Notiz. Die Prüfung gilt nur für Lieferanten mit Land
  Deutschland (andere Länder haben eigene Regeln und werden nicht geprüft) und lässt
  sich in den Einstellungen abschalten (`AUVORECHNUNGSIMPORT_CHECK_DE_TAX_ID`,
  Standard an). Wer es strenger will, schaltet zusätzlich
  `AUVORECHNUNGSIMPORT_REQUIRE_DE_TAX_ID` ein (Standard aus): Dann sind bei deutschen
  Lieferanten ohne beide Angaben bei Rechnungen über 250 € brutto auch das Anlegen als
  Entwurf gesperrt, nicht nur die Freigabe; nur Speichern bleibt möglich. Bis 250 € ändert sich nichts.
- Neu: Geplanter Job „Rechnungsimport: Warteschlange analysieren“ (alle 5 Minuten)
  als Ersatzweg, wenn der Hintergrundprozess nicht starten kann, z. B. unter
  Windows (#5). Nach dem Update das Modul einmal deaktivieren und wieder
  aktivieren, damit Dolibarr den Job anlegt.
- Neu: „Neuen Artikel anlegen“ auf der Prüfseite für Positionen ohne passenden
  Artikel (Referenz, Bezeichnung, Produkt oder Dienstleistung). Der Artikel wird
  mit der Rechnung angelegt, bekommt Lieferantenpreis und Lieferanten-
  Artikelnummer, und die Zuordnung wird für die nächste Rechnung gelernt.
- Fix: Neuanlage eines Lieferanten scheiterte mit „Lieferantennummer notwendig“,
  wenn Dolibarr eine Lieferantennummer verlangt, aber keine automatisch vergibt.
  Die Prüfseite hat dafür ein Feld „Lieferantennummer“, vorbelegt mit der eigenen
  Kundennummer beim Lieferanten (E-Rechnung BT-46, sonst „Kunden-Nr.“ im Text).
- Neu: Ansprechpartner der E-Rechnung (BG-6: Name, Telefon, E-Mail) werden mit
  den Kontakten des Lieferanten abgeglichen oder dort angelegt und an der
  Lieferantenrechnung als Rechnungskontakt eingetragen. Sie überschreiben nicht
  mehr E-Mail und Telefon der Firma; deren E-Mail kommt aus der elektronischen
  Adresse (BT-34), eine Firmen-Telefonnummer kennt EN 16931 nicht.
- Fix: Mengen und Steuersätze mit Nachkommastellen (z. B. 31,5 m) standen mit
  Punkt im Formular und wurden im deutschen Zahlenformat als Tausender gelesen
  (315); die Summenprüfung sperrte dann das Anlegen.
- Fix: Rechnungsnummer aus PDF-Text: Ein Label im Fließtext („unter Angabe der
  Rechnungsnummer innerhalb von 10 Tagen“) wurde als Nummer gelesen, und nach der
  Nummer folgende Angaben („vom 27.11.2026 Seite 2“) wurden angehängt.
- Fix: Geschützte und andere Unicode-Leerzeichen im PDF-Text (manche Rechnungs-
  programme setzen sie zwischen alle Wörter) verhinderten die Erkennung von
  Rechnungsnummer, Beträgen und weiteren Angaben.
- Fix: E-Rechnungs-Positionen mit Menge 0 und Preis 0 (etwa „Lieferschein … vom …“)
  galten als fehlende Menge (BT-129) und sperrten die Rechnung. Sie gelten jetzt
  als Infozeile und sind auf „Überspringen“ vorbelegt.
- Fix: Mit „Lieferant anlegen“ ohne ausgewählten Lieferanten wurde die Rechnung
  mit Lieferant -1 angelegt und von der Datenbank abgelehnt; jetzt wird der
  Lieferant angelegt bzw. „Bitte einen Lieferanten auswählen“ gemeldet (#6).
- Neu: Lieferantenrechnungsprüfung mit Stammdaten-, Bankdaten- und
  Positionsbearbeitung in einer Review-Ansicht; neue Lieferanten können nach
  Prüfung auch aus PDF-Text und OCR angelegt werden.
- Neu: Rechnung speichern, als Entwurf anlegen oder – wenn erlaubt – über die
  Dolibarr-Core-Validierung direkt freigeben. Die optionale Lieferantenbestellung
  kann bei beiden Anlagewegen zusätzlich gewählt werden.
- Neu: Bei der Rechnungsanlage kann ein anhand einer Kennung gefundener
  Geschäftspartner ohne Lieferantenstatus mit Berechtigung als Lieferant
  aktiviert werden; bloßes Speichern ändert den Stammdatensatz nicht.
- Neu: Zurückweisungen mit eigenem Status und Menüpunkt; Spam und Duplikate
  bleiben in einer separaten Liste.
- Neu: Administrierbare Regeln für Lieferanten-/Bankkontoanlage,
  Bestellaktionen und Löschsperren nach Status.
- Neu: Kopfdaten aus der E-Rechnung werden in die Lieferantenrechnung übernommen
  (Fälligkeit, Zahlungsart, Zahlungsbedingung, Referenzen und Leistungszeitraum
  als Notiz); IBAN optional als Bankkonto des Lieferanten.
- Neu: Unbekannte Lieferanten aus den Verkäuferdaten der E-Rechnung anlegen
  (Checkbox im Prüfformular, vorher erneute Dublettensuche).
- Neu: Gutschriften werden als Lieferanten-Gutschrift zur gewählten Ursprungsrechnung
  angelegt (BT-25 wird vorausgewählt).
- Neu: Artikelzuordnung über GTIN (auch mit führender Null, auch Lieferanten-Barcode) und
  die eigene Artikelnummer des Käufers (BT-156); Einheiten (BT-130) werden in die
  Zeilen übernommen.
- Neu: Prüfhinweise im Prüfformular (Summen, Steuerkategorie gegen Satz, Pflichtangaben,
  doppelt hochgeladene Rechnung).

### 0.3.0 (Oktober 2026)

Erste öffentliche Version.

- Umbenannt von InvoiceImport in **AuVo Rechnungsimport** (Ordner
  `auvorechnungsimport`, Modulnummer 194203) mit automatischer Übernahme der
  bisherigen Daten.
- **XRechnung-Import:** XRechnung, Peppol BIS und ZUGFeRD/Factur-X als XML in
  CII und UBL, Rechnung und Gutschrift, mit allen Positionen.
- Lesbare Ansicht für XML-Rechnungen, aufklappbar auch unter ZUGFeRD-PDFs.
- Anlagen der E-Rechnung (BG-24) herunterladbar und an die
  Lieferantenrechnung angehängt.
- Lieferantensuche zusätzlich über die Steuernummer.
- Tests mit der offiziellen KoSIT-Testsuite, GitHub-CI und Release-Workflow.

### 0.2.x und früher (intern, als InvoiceImport)

PDF-Import mit Factur-X/ZUGFeRD, Textlayer und OCR; Positionserkennung mit
lernender Artikel- und Variantenzuordnung; Varianten aus Rechnungszeilen
anlegen; Behandlung pro Position; Mehrfach-Upload mit Hintergrundanalyse.

## Lizenz

[GPLv3](LICENSE) (oder später) – Copyright (C) 2026
[auvo-design](https://auvo-design.de).

## Über dieses Projekt

AuVo Rechnungsimport wird von auvo-design gepflegt und steht allen
Dolibarr-Nutzern frei zur Verfügung. Fehler und Wünsche bitte als
[GitHub-Issue](https://github.com/auvo-erp/dolibarr-auvo-rechnungsimport/issues)
melden. Sicherheitslücken bitte nicht als Issue, sondern an
r.vogel@auvo-design.de.
