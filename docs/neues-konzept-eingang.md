# Eingang für das neue Konzept

**Angelegt 2026-09-01, unmittelbar nach [D-568](NewConcept/90-decision-log.md).**

Mit D-568 gilt `docs/NewConcept/` als veraltet und wird **nicht mehr erweitert** — auch nicht um
offene Fragen. Der Aufbau des neuen Konzepts ist noch nicht festgelegt. Bis dahin sammelt dieses
Blatt, was sonst verloren ginge.

**Das ist ein Eingangskanal, keine Entscheidung** (Arbeitsmodell v1.2 §7.1). Nichts hier ist
`ACTIVE`. Ein Eintrag wird später geprüft und eingeordnet.

---

## INF-001 · Der geteilte Id-Raum als mögliche Wurzel

**Typ:** `HYPOTHESE` · **Status:** `INFERRED` — **vom Eigentümer**, ausdrücklich als Vermutung
formuliert

**Seine Worte, 2026-09-01:**

> *«Ich glaube ehrlich gesagt, dass viele Probleme daraus entstanden sind, dass wir einen gemeinsamen
> Id-Bereich für Knoten und Kanten haben und daraus der Wunsch eines Pfades entstanden ist. Aber das
> ändern wir im neuen Konzept.»*

**Was daran gemessen ist:**

| | |
|---|---|
| Der geteilte Id-Raum **existiert** | [D-339](NewConcept/90-decision-log.md): *«identities(id), append-only … nodes and relations take the number and use it as their own primary key»* |
| Er wird **massiv** verbraucht | 64 703 vergebene Identitäten für **680** lebende Zeilen — **1,1 %**; 53 561 gehören zu gar keiner Tabelle |
| Alle Fremdschlüssel zeigen auf `identities.id` | genau das trägt den Schattentabellen-Entwurf: mehrere Zeilen mit derselben Id brechen keinen davon |

**Was der zweiten Hälfte der Hypothese widerspricht — und es ist eine echte Einschränkung:**

[D-082](NewConcept/90-decision-log.md) nennt als Grund für `nodes.path` **nicht** den Id-Raum,
sondern:

> *«`path` is the **materialised ancestor path — derived and rebuildable**»*

**Der Pfad entstand also aus dem Wunsch nach einer vorgerechneten Vorfahrensuche, nicht aus dem
geteilten Id-Raum.** ⚠️ *Und der Wunsch war meiner, nie seiner — sein Wort, 2026-09-11: «der pfad war
nie mein wunsch, ganz im gegenteil, ist im hintergrund entstanden und war nur sehr schwer wieder zu
entfernen».* Und D-082 steht bis heute auf `agreed (proposal)` — **die Abkürzung wurde nie
bestätigt**, und `50-wordpress-persistence.md` zitiert für sie ausserdem die falsche Nummer (`D-014`).

⚠️ *Beides kann nebeneinander wahr sein: der Id-Raum ist ein eigenes Thema, der Pfad ein anderes. Ich
löse das nicht auf — es gehört in das neue Konzept, und er hat es dort ausdrücklich hingelegt.*

**Für das neue Konzept zu entscheiden:**

1. Teilen sich Knoten und Kanten weiterhin einen Id-Raum?
2. Wenn ja: wann wird eine Identität vergeben — beim Anfordern oder beim Schreiben der Zeile?
3. Braucht es eine vorgerechnete Vorfahrensuche überhaupt, und wenn ja, in welcher Form?

---

## INF-002 · Das Tabellen-Review liegt vor

**Typ:** `MATERIAL` · **Status:** `FACT` — an der laufenden Datenbank gemessen

[`docs/review-tabellen.md`](review-tabellen.md), 2026-09-01. **Eingangsmaterial für das neue Konzept,
kein Flickwerk am alten.** Die Kernpunkte:

- **`path` steht in vier Tabellen.** `labels.path` und `settings.path` sind **leer** (0 von 47, 0 von 3). `record_values.path` ist der **Spiegel** von `edge_id` (je 12 verschiedene Werte bei 183 Zeilen). `nodes.path` trägt punktseparierte Id-Ketten und ist in **127 von 127** Fällen aus `relations` herleitbar, ohne eine einzige Abweichung.
- **18 Knoten haben mehr als eine eingehende Kante** — ein einzelner Pfad je Knoten kann davon nur einen Weg nennen und ist dort **verlustbehaftet**.
- **Zwei beschlossene Mechanismen kommen in den Daten nicht vor:** [D-530](NewConcept/90-decision-log.md)s `position` ist in **0 von 183** Zeilen gefüllt; [D-536](NewConcept/90-decision-log.md)s Journalversion in **25 von 23 229**.
- **Neun Spalten** tragen keine oder nur eine einzige Ausprägung; drei davon sind echte Kandidaten (`nodes.kind`, `labels.number`, die `records_history`-Spalten).

---

## INF-003 · Was das neue Konzept vor seinem Inhalt braucht

**Typ:** `QUESTION` · **Status:** `OPEN`

D-568 sagt: **wie das neue Konzept aufgebaut wird, ist vor seinem Inhalt festzulegen.** Offen ist
damit:

1. **Welche Pakete**, und wo verlaufen ihre Grenzen? (Arbeitsmodell v1.2 §2)
2. **Was verhindert, dass es wieder 2688 KB werden?** [D-566](NewConcept/90-decision-log.md) gibt den Maßstab — *prüfbar durch einen Menschen* —, aber keine Grenze. Ein messbarer Deckel wäre ein Wächter; ohne einen ist es eine Absicht.
3. **Was wird aus den 307 Regeln** des alten Bestandes — je Paket verteilt, oder als Historie geschlossen?
4. **Was wird aus den 562 Entscheidungen?** Nach v1.2 §6.1 sind sie `LEGACY`, bis geprüft. Bisher sind acht geklärt.

---

## INF-004 · Ein Feld, das den Knotennamen benutzt, folgt ihm — statt ihn zu kopieren

**Typ:** `DECISION` · **Status:** `CONFIRMED`, aber **zurückgestellt** — vom Eigentümer, 2026-09-04:
*«vergiss bitte den Vorschlag mit der Id, das werde ich später angehen, vielleicht könnte man das
auf den Parkplatz schieben für spätere Releases»*. Die Entscheidung steht; der Zeitpunkt ist offen.
Ein erster Bauversuch (Schema-Spalte, `Relation`-Modell, Wanderung) wurde noch am selben Tag
zurückgenommen, bevor er fertig war — nichts davon ist im Code.

**Sein Wort:** *«wenn use the node name gewählt ist sollte eigentlich die node_labels_id an das
Feld gehängt werden, nur wenn später ein Name eingegeben wird soll ein eigenes Label gewählt
werden»* — und auf Rückfrage: Basisname des Knotens (nicht eine Rolle/Locale-Label); bestehende,
bereits kopierte Feldnamen werden umgestellt statt nur künftige; der Eintrag hier steht auf sein
Geheiss.

**Der gemessene Ist-Zustand, vor der Änderung:** [`ModelEditor::addField()`](../src/Core/Service/ModelEditor.php)
nimmt einen reinen `string $name`. Beim Anlegen mit angehaktem "Use the node name" kopiert
[`NodesScreen`](../src/WordPress/Admin/NodesScreen.php) einmalig den **damaligen** Basisnamen des
Zielknotens in `relations.name`. Wird der Knoten später umbenannt, läuft die Kopie auseinander —
niemand aktualisiert sie nach.

**Die Entscheidung:** Ein Feld, das "use node name" trägt, zeigt den **aktuellen** Basisnamen
seines Zielknotens, nicht eine eingefrorene Kopie. Erst ein eigener, ausdrücklich eingegebener
Name löst die Kopplung — dann bekommt die Kante ihren eigenen Text, wie heute.

**Was das berührt (Datenmodell, deshalb hier und nicht stillschweigend gebaut, Arbeitsmodell v1.2
§4.1):** eine neue Spalte auf `relations` (Schema-Version, `dbDelta`), das `Relation`-Modell, die
Zeile in [`FieldRowRenderer`](../src/Core/Renderer/FieldRowRenderer.php), und eine rückwirkende
Wanderung für bestehende Kanten, deren Name heute zufällig mit dem Namen ihres Zielknotens
übereinstimmt (das einzige Erkennungsmerkmal, das es rückwirkend gibt — echte Verwechslungen mit
einem absichtlich gleichlautenden eigenen Namen sind eine bekannte, hingenommene Unschärfe dieser
Wanderung).

**Nicht umgesetzt — Parkplatz für ein späteres Release**, auf sein Wort.

---

## INF-005 · Beschriftungsrollen als Zeilen statt als Spalten — auf dem Parkplatz

**Typ:** `IDEA` · **Status:** `PARKED` — vom Eigentümer, 2026-09-04

**Sein Wort:** *«zu 2: ich glaube, Rollen sind was Programmiertechnisches. Aber wenn ich überlege,
dass ich die im Renderer auswählen kann, brauche ich evtl. dann und wann neue, wenn die alten nicht
reichen. Würde das mal auf den Parkplatz für mögliche spätere Entwicklungen schieben und bei vier
Spalten bleiben.»*

**Es bleibt bei vier Spalten** in `label_texts`: `form`, `table`, `select`, `help`
([D-580](NewConcept/90-decision-log.md), [D-598](NewConcept/90-decision-log.md)).

**Was den Parkplatz begründet, ist sein eigener Einwand gegen sich selbst.** *Eine Rolle sieht nach
Programmierung aus — bis man merkt, dass **er** sie im Renderer auswählt. Damit ist sie eine
Angabe des Modellierers, und Angaben des Modellierers wachsen. **Vier Spalten heisst: eine fünfte
Rolle ist eine Schemaänderung**; Zeilen mit `role_id` hiesse: eine fünfte Rolle ist eine neue Zeile.*

⚠️ *Woran man merken wird, dass der Parkplatz zu verlassen ist: **wenn zum ersten Mal eine Rolle
fehlt.** Solange die vier reichen, wäre die Zeilenform eine Tabelle mehr für einen Fall, den es
nicht gibt.*

---

## INF-006 · Labels tragen keine Version — und die Chronik merkt es

**Typ:** `QUESTION` · **Status:** `OPEN` — beim Bau von TASK-056 gefunden, 2026-09-05

⚠️ **Gemessen am Schema, nicht vermutet:** *`nodes`, `relations`, `records` und `record_values`
haben je eine Spalte `version`; **`labels` hat keine.** Damit ist eine Beschriftungsänderung die
einzige Modelländerung, die im Änderungsbuch **ohne** Version steht — seit
[D-634](NewConcept/90-decision-log.md) nicht mehr aus Versehen, sondern sichtbar als `null`.*

**Die Frage, und sie ist nicht hier zu beantworten:** *werden Labels versioniert wie alles andere —
mit Schattentabelle, `(id, version)` und Rückgängig ([D-536](NewConcept/90-decision-log.md),
[D-537](NewConcept/90-decision-log.md)) — oder sind sie ausdrücklich etwas anderes?*

⚠️ **Was für «versionieren» spricht:** *Eine Umbenennung ist für den Benutzer dasselbe Ereignis,
egal ob sie den Knotennamen oder seinen Text in einer Sprache trifft. Heute ist das eine
zurückholbar und das andere nicht.*

⚠️ **Was dagegen spricht und ehrlich benannt gehört:** *Labels sind die einzige Tabelle, in die ein
Seitenspeichern **viele** Zeilen schreibt — vier Rollen mal Sprachen. Eine Schattentabelle wächst
dort schneller als überall sonst.*

*Solange es unentschieden ist, steht `null` in der Spalte und
[`version-check.php`](../scripts/dev/version-check.php) kennt die drei Verben namentlich. **Wird
entschieden, fällt die Ausnahme aus dem Wächter** — das ist der Ort, an dem es auffällt.*

---

## INF-038 · Der Ast bestimmt weiter die Ablage — und D-622 sagt, dass er es nicht mehr sollte

**Typ:** `QUESTION` · **Status:** `OPEN` — beim Bau von TASK-032 gefunden, 2026-09-05

⚠️ **[D-622](NewConcept/90-decision-log.md), sein Wort:** *«Datensatz wird immer wie Aggregation
gespeichert (ausser simple Typen), aber beim Löschen wird auf das Flag geschaut.»* Also **eine
Angabe mit zwei Fällen** — einfacher Typ oder nicht — **an der Kante**.

⚠️ **Gebaut ist das nicht, und zwar mit Absicht.** *Die Frage stellt heute
`DataEntry::ownsItsRecord()`, und sie stellt sie über `Branch::storage()`: **`Compositions` bekommt
einen eigenen Satz, `Model` und `Constants` nicht.** Hängt man das auf «alles ausser einfachen
Typen» um, bekommen Ziele in `Model` und `Constants` plötzlich eigene Sätze — **eine Änderung an den
Daten, nicht am Code.** Wie viele Zeilen das trifft, ist nicht gemessen, und wer sie will, hat es
nicht gesagt.*

⚠️ **[D-621](NewConcept/90-decision-log.md) hat genau diese beiden schon einmal geparkt:** *«ob die
beiden anderen denselben Weg gehen, hat er nicht gesagt und wird nicht geraten (`PR-4`)» — gemessen
an 9 Stellen in vier Dateien. **D-622 beantwortet die Frage im Grundsatz, aber nicht den Umzug.***

⚠️ *Dazu gehört die dritte Ast-Auskunft, die D-621 ausdrücklich streicht:
`Branch::relationKind()` bestimmt weiter die Art aus dem Ort des Ziels. **Sie fällt erst, wenn der
Benutzer die Art an der Kante wählen kann** — und das ist eine Maske, keine Tabellenarbeit.*

---

## INF-039 · Sagt eine gesammelte Hilfe, zu welchem Feld sie gehört?

**Typ:** `QUESTION` · **Status:** `OPEN` — beim Bau von [D-662](NewConcept/90-decision-log.md)
gefunden, 2026-09-06

⚠️ **Sein Wort in [D-662](NewConcept/90-decision-log.md):** *«Bei compact horizontal würde ich die
Texte sammeln und in ein Fragezeichen am Ende kombinieren.»* **Gebaut ist genau das:** die Sätze der
Felder einer waagerechten `compact`-Zeile stehen hintereinander in **einem** Fragezeichen am Ende,
getrennt durch ein Trennzeichen.

⚠️ **Offen ist, was dabei nicht dasteht: der Name des Feldes.** *Bei einem Feld ist das gleichgültig
— das Zeichen steht neben ihm. **Bei dreien ist es das nicht:** drei Sätze hintereinander sagen
nicht, welcher zu welchem Feld gehört, und die Zeile zeigt die Namen zwar an, aber der Leser muss
sie selbst zuordnen. **Der naheliegende Ausweg — «Name: Satz» je Eintrag — steht so nicht in D-662**,
und ihn hier zu wählen, hiesse eine Entscheidung im Vorbeigehen treffen (`PR-4`).*

⚠️ *Heute betrifft es niemanden: gemessen tragen **4** Beschriftungen im ganzen Modell einen
`help`-Text, und keine zwei davon stehen in derselben `compact`-Zeile. **Die Frage wird an dem Tag
akut, an dem er anfängt, Hilfen zu schreiben** — und dann ist sie eine Zeile Code.*

---

## INF-040 · Eine Einstellungskante auf einen Knoten ist ein Verweis — und geht heute einen eigenen Weg

**Typ:** `QUESTION` · **Status:** `OPEN` — von ihm gefunden an `Prefixes`, 2026-09-10

⚠️ **Sein Wort:** *«label role geändert symbol eingetragen fehler siehe bild. zusätzlich eigentlich
müsste man es hier genauso mit reference field machen oder ich glaube hier haben wir eine große lücke
und das ist der konzeptänderung geschuldet?»*

⚠️ **Der Fehler ist behoben, und er ist ein Symptom.** *`label_role` ist die Kante
`Renderer --label_role--> Label roles`, ihr Wert ist ein Verweis auf einen Rollenknoten. Der Schreiber
fragte für diesen Verweis die **Kette des Knotens** («gehört die Kante zu Prefixes?») statt die Kante
selbst — und die Kette kennt sie nicht, weil sie dem Renderer gehört. `with_label`, ein Schalter, ging
diesen Zweig nie. Gebaut: die Frage geht an die Kante ([D-667](NewConcept/90-decision-log.md)).*

⚠️ **Die Lücke, die er meint, gemessen:** *es gibt **zwei Mechanismen für dieselbe Sache**. Ein
**Feld**, das auf einen Knoten zeigt (`einheit → Base units`, `prefix → Prefixes`), wird über
`fieldsFor()` gezeichnet — Angebot aus den Kindern des Ziels, verengt durch `allowed`
([D-697](NewConcept/90-decision-log.md)), gespeichert als Verweis im Satz. Eine **Einstellungskante**,
die auf einen Knoten zeigt (`label_role → Label roles`, `converter → Converter`, `validator`,
`renderer → Renderer`), wird über `settingsFor()` und `drawChoice()` gezeichnet — ein eigener Wähler,
eigenes Angebot, kein `allowed`, eigener Schreibweg mit dem Fehler von heute. **Seit
[D-529](NewConcept/90-decision-log.md) ist eine Einstellung eine Kante, und seit
[D-621](NewConcept/90-decision-log.md) sagt die Kante, was etwas ist** — dann ist eine
Einstellungskante auf einen Knoten ein Verweisfeld, und der zweite Weg ist ein Rest der Zeit, als
Einstellungen noch Schlüssel in einer Tabelle waren. Insofern: ja, der Konzeptänderung geschuldet.*

⚠️ **Was zu entscheiden wäre, nicht hier (`PR-4`):** *(1) ob eine Einstellungskante mit Knotenziel
**denselben** Zeichner und Schreiber nimmt wie ein Verweisfeld — ein Angebot aus den Kindern des
Ziels, `allowed` auch dort («welche Rollen darf dieser Knoten wählen»), ein Schreibweg über die Kante;
(2) was mit den Sonderfällen wird, die der eigene Weg heute trägt: der Renderer bringt seinen
**Teil** mit ([D-583](NewConcept/90-decision-log.md), die Einstellungen des Renderers unter der
Zeile), der Konverter seine Registratur; (3) ob `renderer` selbst dazugehört oder wegen des Teils
eine eigene Sorte bleibt. **Es ist der grössere Umbau seit D-529**, und er fällt nicht nebenbei.*

---

## INF-041 · Wo eine Einstellung erklärt ist, sagt, wer sie hat — nichts sagt, wer sie braucht

**Typ:** `QUESTION` · **Status:** `OPEN` — von ihm gefunden an `Parts List`, 2026-09-10

⚠️ **Sein Wort:** *«form und table haben garkein label role und converter / validator eigentlich auch
nicht trotzdem werden sie angezeigt»* — *«es gibt keine converter für table und form, feld ist offen
weil falsche converter angezeigt werden, render with label ist ok, label_role ist an form und table,
eigentlich brauchen wir das aktuell soweit ich weiss nur bei der reference — ich glaube wir haben auch
hier eine konzeptlücke».*

⚠️ **Gemessen, wer heute was erklärt:** *`converter` und `label_role` am Behälter `Renderer` — also
erbt sie jeder Renderer, auch `form`, `table`, `compact`. `with_label` am Zwischenknoten
`render with label` (form, compact, table, reference, chooser-inline, chooser-dialog) — das ist
richtig, und er sagt es. `orientation` nur an `compact` und `table` — das Muster, das stimmt.
`validator` an der Wurzel — also an jedem Knoten, und die Auswahl bietet an `Parts List` «range» und
«shape» an, die zu einem zusammengesetzten Knoten nichts sagen.*

⚠️ **Die Lücke, in zwei Hälften:** *(1) **Die Erklärung ist zu weit.** [D-529](NewConcept/90-decision-log.md)
sagt, eine Einstellung ist eine Kante, und [D-621](NewConcept/90-decision-log.md), die Kante sagt,
was etwas ist — aber der Renderer-Ast gruppiert nur nach **einer** Eigenschaft (mit Beschriftung),
nicht nach den anderen: «zeichnet einen Wert» (dann Konverter) und «zeigt auf einen Knoten» (dann
Rolle der Beschriftung). Das Gerüst (`RenderingScaffold`) baut den Ast aus dem Kode, und der Kode
weiss je Renderer, was er kann — der Ast sagt es nicht. (2) **Das Angebot folgt nicht dem Passenden.**
Für `converter` fragt der Kode die Registratur («welche passen zu diesem Typ»), für `validator` nicht,
für `label_role` gibt es nichts zu fragen. Und ein leeres Angebot wird als **leeres Feld** gezeichnet —
«feld ist offen» —, was eine ältere Zusage sogar verlangte («eine Wahl ohne Inhalt ist ein totes
Steuerelement, kein leeres»; heute steht sie in `einstellungen-check`, Abschnitt 7).*

⚠️ **Was zu entscheiden wäre (`PR-4`), als Vorschlag:** *(a) Der Renderer-Ast bekommt seine Gruppen
**aus dem Kode**: unter `render with label` ein Zwischenknoten für die drei, die auf einen Knoten
zeigen (reference, chooser-inline, chooser-dialog) — dort wird `label_role` erklärt; neben ihm ein
Zwischenknoten für die, die einen Wert zeichnen (field, spinner, slider, textarea, …) — dort wird
`converter` erklärt. Die Kanten behalten ihre Nummern, gespeicherte Werte bleiben gültig; eine Fassung
hängt um. (b) Das Angebot jeder Einstellung mit Knotenziel folgt dem, was **an dieser Stelle passt** —
für `converter` und `validator` nach dem Typ, wie die Registraturen es heute schon wissen; das ist
derselbe Gedanke wie [D-697](NewConcept/90-decision-log.md), nur aus dem Kode statt aus einer Liste.
(c) **Ein leeres Angebot zeichnet keine Zeile** — statt eines toten oder offenen Feldes. Das nimmt die
ältere Zusage zurück und braucht deshalb sein Wort. (d) `validator` an der Wurzel oder am Ast der
Datentypen — hängt an (b): folgt das Angebot dem Typ, kann die Kante an der Wurzel bleiben und ist an
`Parts List` einfach leer, also nach (c) nicht da.*

⚠️ *Zusammen mit [INF-040](#inf-040--eine-einstellungskante-auf-einen-knoten-ist-ein-verweis--und-geht-heute-einen-eigenen-weg)
ist das **eine** Baureihe: dort, wie eine Einstellung mit Knotenziel gezeichnet und geschrieben wird;
hier, wo sie erklärt ist und was sie anbietet. Nichts davon ist gebaut.*

## INF-042 · Die Stelle geerbter Felder am Kind — die letzte Einstellungskante wartet auf Modell 2.4

**Stand 2026-09-11, Schritt 7 des [Bauplans](einstellungen-bauplan.md).** Alle Einstellungskanten sind in den Schatten
gewandert — bis auf eine: `position` an der Wurzel. Sie trägt mit ihren `settings`-Sätzen die Stelle geerbter Felder am
Kind ([Modell 2.2](modell-anforderungen.md): «Ein Kind darf geerbte Felder umstellen»). Wo das künftig gespeichert wird,
ist offen ([Modell 2.4](modell-anforderungen.md): «nicht in Einstellungszeilen»).

**Was deshalb steht, bis er entscheidet:** die Kante `position` mit ihren Sätzen; der Wert `setting` in der Kantenart
(nicht mehr wählbar, nicht mehr anlegbar) und der Wert `settings` in der Satzart; `FieldOrder` liest die Stelle von dort.
TASK-093 bleibt offen. **Zu entscheiden:** wo die Stelle eines geerbten Felds am Kind wohnt — eine Spalte an einer
eigenen Tabelle `Knoten × Kante`, oder etwas anderes. Nichts davon ist gebaut.

## INF-043 · Wie heisst der Typ mit gestuften Nummern?

**Stand 2026-09-12.** Der Typ «Version» hat seit [D-738](NewConcept/90-decision-log.md) die Einstellung `levels`
(1 → «1», 2 → «1.1»). Sein Wort: *«ich weiss aber nicht ob man das version nennen sollte kann auch für kapitel oder
andere beschreibungen verwendet werden».* **Zu entscheiden:** der Name des Typs — «Version», «Nummerierung»,
«Gliederung» oder ein anderes Wort. Bis dahin bleibt «Version».

---

## INF-044 · Datum/Zeit als zusammengesetzter Typ mit ausblendbaren Teilen?

**Stand 2026-09-12.** Seit [D-737](NewConcept/90-decision-log.md) hat das Datum Teile zum An- und Ausschalten. Sein Wort:
*«Einstellungen Teile an/aus ich nicht, aber ich überlege, ob wir das nicht als zusammengesetzten Typ machen, und bei
Verwendung können die Felder, die nicht gebraucht werden, als hidden deklariert werden. Müssen wir mal challengen.»*
**Zu entscheiden:** Datum bleibt ein simpler Typ mit Schaltern, oder wird ein zusammengesetzter Typ (Jahr, Monat, Tag,
Zeit als Felder), bei dem die Verwendung Felder versteckt.

## INF-045 · Braucht es «Reference» als Klasse noch, wo es den Feldtyp «Node reference» gibt?

**Stand 2026-09-12.** Sein Wort: *«brauchen wir reference an Kategorie? Für was brauchen wir reference als Kategorie
noch, wir haben ja jetzt den Feldtyp node_reference.»* **Zu entscheiden:** die Klasse «Reference» fällt, oder sie hat
eine Aufgabe, die der Feldtyp nicht hat.

## INF-046 · Wie heisst «Node reference»?

**Stand 2026-09-12.** Sein Wort: *«Sollte node reference nicht lieber label reference heissen. Oder besser: label is
input.»* **Zu entscheiden:** der Name des Typs — «Node reference», «Label reference» oder ein Schalter «label is input».
Bis dahin bleibt «Node reference».

## INF-047 · Telefonnummer: Typ, Validator, Konverter oder Renderer?

**Stand 2026-09-12.** Seine Fragen: *«type? Validator/Converter/Renderer?»* — Landeskennung, Ortsvorwahl, Nummer als
eigene Felder oder in der Form «+49 …»; die Art (Landline, Mobile, Fax …) *«hier würde ich glaube ich eine Konstante
(Knoten) bevorzugen»*; dazu *«eine oder mehrere Extensions mit einer Beschreibung, oder wäre das eine eigene
Datenstruktur, die man anhängen kann — Extension -01 Zentrale».* **Zu entscheiden:** ob Telefon ein simpler Typ, ein
zusammengesetzter Typ oder nur ein Validator am Text ist; ob Land und Ort eigene Felder sind; ob die Art eine Konstante
ist; ob Extensions eine anhängbare Struktur sind.

## INF-048 · «unique» wird zum Primärschlüssel aus mehreren Feldern?

**Stand 2026-09-12.** Sein Wort: *«Ich glaube, wir müssen unique in pk umwandeln, mehrere Felder zusammen ergeben den
unique Schlüssel für die Eingabe.»* «Eindeutig» ist seit [D-735](NewConcept/90-decision-log.md) eine Spalte je Feld.
**Zu entscheiden:** ob mehrere als «eindeutig» markierte Felder zusammen einen Schlüssel bilden, und ob der die Eingabe
identifiziert (Anlegen findet den Satz statt ihn zu verdoppeln).

## INF-049 · Festwert gegen Vorgabe plus «nur lesen»

**Stand 2026-09-12.** Sein Wort: *«Festwert: man wählt einen Knoten, der ist gesetzt. Das Gleiche ist möglich über
default und read only. Aber wenn read only gesetzt ist, kann keine Eingabe mehr gemacht werden, also müsste default immer
eingebbar sein … prüfen, was besser ist; readonly wird nicht angezeigt, wenn es gesetzt ist.»* **Zu entscheiden:** ob es
einen eigenen Festwert gibt, oder Vorgabe plus «nur lesen» ([D-739](NewConcept/90-decision-log.md)) ihn ersetzt — und ob
die Vorgabe bei «nur lesen» eingebbar bleibt.

## INF-050 · Wer liest «with_label» an der Konstante?

**Stand 2026-09-12.** [D-747](NewConcept/90-decision-log.md) hat den Schalter auf sein Wort in den Vertrag der Konstantenklasse
gesetzt, Standard aus. **Gebaut: der Schalter steht im Einstellungsbereich; beim Zeichnen liest ihn noch niemand.**
**Zu entscheiden:** was «mit Label» an einer Konstante bewirkt — der Name der Konstante neben ihrem Wert (etwa
«Kiloohm» neben «kΩ»), oder etwas anderes.

## INF-051 · Innere und äussere Werte eines Satzes tragen verschiedene Sprachangaben

**Stand 2026-09-12.** Gemessen beim Bau von [D-742](NewConcept/90-decision-log.md) am Hersteller-Satz: die Werte der
Adressfelder (innere Kanten) werden mit der Sprache der Seite gespeichert («en_US»), die Werte der äusseren Felder
desselben Satzes ohne Sprache (leere Spalte). Beide Wege lesen sich zurück, aber es sind zwei Regeln für eine Sache.
[D-645](NewConcept/90-decision-log.md) sagt: *es gibt keine sprachneutrale Zeile mehr, die Standardsprache steht als sie
selbst da* — danach wäre der äussere Weg der falsche. **Zu entscheiden:** welche der beiden Regeln gilt, dann wird der
andere Weg angeglichen und der Bestand umgeschrieben. Nichts davon ist gebaut.

## INF-052 · Wo liegen mehrere Werte eines zusammengesetzten Feldes — und wohin führt der Link?

**Stand 2026-09-13.** Beim Bau des Komplex-Renderers ([D-758](NewConcept/90-decision-log.md)). Sein Wort: *«bei
höherer Multiplizität Datensätze hinzufügen und entfernen»*. **Gemessen:** die Werte eines zusammengesetzten Feldes
liegen im Satz des Besitzers an der innersten Kante ([D-667](NewConcept/90-decision-log.md),
[D-742](NewConcept/90-decision-log.md)); zwei Adressen in einem Satz hätten dieselbe Kante für «Street», und das
Schreiben weist ein Feld mit mehreren Werten ab. ~~**Zu entscheiden:** (1) ob jede Zeile ein eigener Teil-Satz wird …~~
⚠️ **(1) war keine offene Frage, sondern mein Lesefehler** — *sein Wort: «ein komplexer Typ wird gruppiert gespeichert».*
[D-577](NewConcept/90-decision-log.md) hatte es entschieden: jeder Teil ein eigener Satz. Die Messung oben beschrieb den
flachen Weg aus D-741/D-742, nicht das Modell; gebaut nach D-577 in [D-759](NewConcept/90-decision-log.md).
**Offen bleibt nur (2):** wohin der «Link mit Summary» einer tieferen Stufe führt — bis dahin klappt er an Ort und Stelle auf.

## INF-053 · Der Typ `Link` (früher «Medium») im heutigen Modell

**Typ:** `VORSCHLAG` · **Status:** ~~`INFERRED`~~ **entschieden, L1–L4 wie empfohlen — [D-761](NewConcept/90-decision-log.md)** — *sein Auftrag 2026-09-13: «wir hatten mal einen media typ angedacht, wo ist der
geblieben?» und «pass das mal bitte ans neue Konzept an».* Beschlossen ist er seit August ([D-229](NewConcept/90-decision-log.md),
[D-230](NewConcept/90-decision-log.md), [D-287](NewConcept/90-decision-log.md), [D-294](NewConcept/90-decision-log.md),
[D-322](NewConcept/90-decision-log.md), [D-323](NewConcept/90-decision-log.md)); **gebaut: nein** — kein Typ, keine Klasse, kein
Renderer. Die Beschlüsse sprechen von `records`, `record_values` und Typen als Daten; das ist nicht mehr das Modell.

**Zu entscheiden, bevor etwas gebaut wird** — je mit meiner Empfehlung:

| # | Frage | Empfehlung | Warum |
|---|---|---|---|
| L1 | Eigene Knotenklasse `Link` oder ein gewöhnlicher Kategorieknoten mit Feldern? | **eigene Klasse** | Renderer, Prüfung und erlaubte Arten müssen einen Link erkennen; am Namen erkennen ist verboten (`CD`, keine Sonderfälle nach Namen). Wie `Einheitswert` ([D-719](NewConcept/90-decision-log.md)). |
| L2 | Die Id in der WordPress-Mediathek: eigener einfacher Typ oder Text? | **eigener einfacher Typ**, wie der Benutzerverweis ([D-649](NewConcept/90-decision-log.md)) | Der Rand löst ihn auf (Vorschaubild, Dateiname); [D-319](NewConcept/90-decision-log.md): ein Typ hat Platz, wo er anders gezeichnet wird. |
| L3 | Die erlaubten Dateiarten ([D-287](NewConcept/90-decision-log.md)): feste Aufzählung oder Konstanten unter einem Gerüstknoten? | **Konstanten unter einem Anker**, wie die Präfixe ([D-728](NewConcept/90-decision-log.md)) | Eine neue Art ist dann ein Knoten, keine Kodeänderung. |
| L4 | Eine leere Liste erlaubter Arten: alles erlaubt, oder ein Konflikt? | **alles erlaubt** | [D-287](NewConcept/90-decision-log.md) sagte «Konflikt»; dein Wort vom 2026-09-11 zu den Listen: *«im Grunde haben wir alle Möglichkeiten, einschränken können wir es immer noch.»* Das widerspricht sich — deine Wahl. |

**Die Übersetzung, wo nichts zu entscheiden ist** — alt gegen heute:

| Beschluss | damals | heute |
|---|---|---|
| [D-229](NewConcept/90-decision-log.md) Ablage | ein Typ unter `Model`, Satz in `records`, Attribute als Werte | ein Knoten unter `Model` (Ast `Model` = eigener Satz, geteilt); seine Angaben sind **Felder**: `url` (Text), Mediathek-Id (L2), `mime` (Text), `source` (Text), `licence` (Text). Ein Satz je Datei in `node_records`, die Werte in `relation_records` ([D-577](NewConcept/90-decision-log.md)). |
| [D-229](NewConcept/90-decision-log.md) geteilt | «aggregated by whoever uses it» | ein Feld auf `Link` ist eine **Aggregation** — «ob zwei Datensätze auf denselben zeigen dürfen» ([D-577](NewConcept/90-decision-log.md), [D-715](NewConcept/90-decision-log.md)); mehrere Datenblätter sind `0..*`. ⚠️ *«Welche Sätze benutzen diese Datei» ist **nicht gebaut**: «Used by» ([D-199](NewConcept/90-decision-log.md)) zeigt heute Knoten, die auf einen Knoten zeigen, nicht Sätze, die auf einen Satz zeigen.* |
| [D-323](NewConcept/90-decision-log.md) mindestens eine Adresse | Invariante | ein **Validator** am Knoten `Link`: `url` oder Mediathek-Id muss stehen. |
| [D-230](NewConcept/90-decision-log.md) Zeichnung | ein Renderer, Art aus MIME, Grad eingestellt | ein Renderer `link`, der ein Aggregationsfeld auf einen `Link` zeichnet; er erklärt sein Attribut **`presence`** (Symbol · Link · Vorschaubild · voll · eingebettet) selbst (Anforderung 3.6.3), Vorgabe am Knoten, **an der Kante überschreibbar** (Anforderung §5). Die Art liest er aus `mime`. Ohne ihn zeigt das Feld die Zusammenfassung ([D-753](NewConcept/90-decision-log.md)). |
| [D-287](NewConcept/90-decision-log.md) erlaubte Arten | Allow-List am Medienattribut | ein Listenattribut der Klasse `Link` (L3), an der Kante überschreibbar — wie `summary_fields`. |
| [D-294](NewConcept/90-decision-log.md), [D-316](NewConcept/90-decision-log.md) Kopie | einmal beim Speichern holen, keine Bytes in der Datenbank | unverändert: die Kopie liegt in der Mediathek, der **Rand** holt sie beim Speichern; der Kern hält nur die Id. |

*Nicht Teil dieses Vorschlags: das Hochladen selbst und der Block «alle Datenblätter einer Stückliste» aus
[D-230](NewConcept/90-decision-log.md) — beides kommt, wenn der Typ steht.*

## INF-054 · Eingabe und Änderung komplexer Daten — Entwurf für ein Konzept

**Typ:** `HYPOTHESE` · **Status:** `INFERRED` — auf sein Wort vom 2026-09-13: *«Eingabe von Daten: wir sollten mal
ein Konzept entwickeln, wie auch komplexe Daten gut eingegeben werden können bzw. geändert werden können.»*
Das hier ist der Entwurf dazu, kein Beschluss. Jede Zeile unter «Zu entscheiden» wartet auf sein Wort.

### Was schon steht, und was es trägt

| Beschluss | Was er für die Eingabe festlegt |
|---|---|
| [D-759](NewConcept/90-decision-log.md) | *«Ein zusammengesetzter Wert in einem Datensatz ist ein eigener Teil-Satz … die Maske spricht einen Teil über seine Satz-Id an … Bei einer Komposition mit mehreren Werten lassen sich Zeilen anhängen und entfernen.»* — Teile werden im Satz des Besitzers erfasst, nicht auf einer eigenen Seite. |
| [D-758](NewConcept/90-decision-log.md) | Der Komplex-Renderer ordnet die Eingabe: feste Angaben, einfache Felder, Teile mit höchstens einem Wert als Formular, mit mehreren als Tabelle, tiefere Teile als Zusammenfassung. |
| [D-753](NewConcept/90-decision-log.md) | Ein Verweis auf einen Satz zeigt seine Zusammenfassung; beim Bearbeiten ein Auswahlfeld über die Sätze des Ziels, in einer Abfrage je Block. |
| [D-540](NewConcept/90-decision-log.md) | *«hat es sichtbare, unmarkierte Kinder, wählt man aus ihnen — sonst gibt man einen Wert ein. Der Ast entscheidet das nicht.»* |
| [D-756](NewConcept/90-decision-log.md) | Ein Satz wandert in den Vater oder ein Kind, mit Ansage, was dabei fällt. |
| [D-760](NewConcept/90-decision-log.md) | Erst prüfen, dann schreiben: eine Beschwerde eines Validators, und nichts des Satzes wird gespeichert. |
| [D-730](NewConcept/90-decision-log.md) | Ein Akt, der etwas braucht, fragt erst — der Dialog vor dem Anlegen. |
| [D-392](NewConcept/90-decision-log.md), Zeile 11 | Das Speichern einer Seite ist gebaut; das automatische Speichern beim Verlassen eines Feldes ist beschlossen und wartet. |

### Was heute beim Aufbau der Betriebssysteme aufgefallen ist

1. Am Feld «Nachfolger» bietet der Wähler **Knoten** an, weil das Ziel «Software» Kinder hat (D-540) — gemeint ist aber ein **Satz**, eine OS-Version. Die Anzeige geht seit D-753, die Eingabe nicht.
2. Die Zusammenfassung eines Verweises reicht eine Stufe tief; wer tiefer will, sieht Nummern.
3. Ein neuer Satz, der noch nirgends passt — etwa ein Hersteller, den es noch nicht gibt —, muss auf der Seite des Ziels angelegt werden, bevor man ihn wählen kann. Sein Wort dazu: *«bei der Eingabe muss man den Satz auch auswählen oder eingeben können»* und Zeile 124: *«Eingabe von Daten sucht im Datensatz»*.
4. Zwei leere Sätze (Beispiel, leerer Benutzersatz) stehen im Angebot des Wählers als «#Nummer».
5. Der Satzblock zeichnet je Zeile zwei vollständige Baumwähler; bei zwanzig Zeilen wird die Seite schwer.
6. Was ein Speichern mit einem abgelehnten Wert von dreissig tut, ist für Validatoren entschieden (D-760: nichts), für den Kern-Fehler mitten im Satz nicht (Zeile 11).

### Zu entscheiden — je Zeile eine Frage, mit meiner Empfehlung

| # | Frage | Empfehlung |
|---|---|---|
| E1 | **Was wählt ein Feld an einer Aggregation in den Modellast: Knoten oder Sätze?** D-540 sagt Knoten, sobald das Ziel Kinder hat; der Nachfolger will Sätze. | D-540 verfeinern: an einer Aggregation in den Modellast werden **Sätze unter dem Ziel** gewählt; Knoten wählt man an Kanten in die Konstanten und an Verweistypen. |
| E2 | **Wie wird ein Satz gewählt, wenn es hundert sind?** Ein Auswahlfeld mit hundert Zeilen ist keine Eingabe. | Tippen sucht in den Zusammenfassungsfeldern des Ziels (das Renderer-Papier sagt schon: *«the visible fields are the default search fields»*) und bietet Treffer an; das Auswahlfeld bleibt für kleine Mengen. |
| E3 | **Darf man aus dem Feld heraus einen neuen Satz anlegen?** | Ja, als Dialog nach D-730: die Zusammenfassungsfelder des Ziels als Eingabe, «Anlegen und wählen». Kein Treffer beim Tippen bietet das an. |
| E4 | **Wie werden Teile mit mehreren Werten erfasst — Tabelle mit Zeilen (D-759) oder je Teil ein Formular?** | Tabelle bleibt die Vorgabe; ab drei Feldern je Teil ein aufklappbares Formular je Zeile, weil eine Tabelle mit acht Spalten nicht mehr lesbar ist. Das ist eine Einstellung am Renderer, keine neue Regel. |
| E5 | **Wie tief wird an Ort und Stelle erfasst?** D-758 sagt: tiefere Teile als Zusammenfassung. | Eine Stufe an Ort und Stelle; die Zusammenfassung einer tieferen Stufe ist ein Sprung auf den Satz, der sie hält (der «Link» aus seinem Wort zu D-758), nicht ein weiteres Aufklappen. |
| E6 | **Was tut ein Speichern, wenn der Kern einen Wert von dreissig ablehnt?** (Zeile 11) | Wie D-760: nichts wird geschrieben, alle Ablehnungen stehen in der Meldung, die eingegebenen Werte bleiben im Formular stehen. |
| E7 | **Automatisches Speichern beim Verlassen eines Feldes** — sein Wunsch aus D-392. | Erst, wenn E6 steht; dann je Feld ein Speichern des ganzen Satzes mit derselben Regel, und der Bearbeiter sieht, ob es gelang. |
| E8 | **Leere Sätze im Angebot** — zeigen, ausblenden, löschen? | Ausblenden: ein Satz ohne Wort ist keine Wahl. |
| E9 | **Wer ist Pflicht?** Zeile 31 (Pflichtfeld) wartete auf Zeile 8, die jetzt teils steht. | Ein Validator «required», gewählt wie «range», mit Beschwerde nach D-760. |
| E10 | **Die Last der Seite** — zwei Baumwähler je Satzzeile. | Der Wähler ist ein Dialog (D-727 hat den Schalter), der seinen Baum erst beim Öffnen holt — das ist Zeile 126 «nur laden, wenn es gebraucht wird», auf die Wähler übertragen. |

**Nicht gebaut, nichts davon.** Bis er entscheidet, gilt, was oben unter «Was schon steht» zitiert ist.

## INF-055 · Typ und Wert als ein Feld?

**Sein Wort (2026-09-15):** *«if type would be LM7905 as well as 33Kohm +-5% you could simply show the type/value when nothing is set. think about that type and value the same field is it currently even possible?»*

### Was heute steht (gemessen)

- Ein aktives Bauteil trägt «Typ» als **Text** am Knoten `Active` (LM7905).
- Ein Widerstand oder Kondensator trägt seinen Wert als **Teile vom Typ Einheitenwert** («Widerstandswert», «Toleranz») an seinem eigenen Knoten.
- Beides sind **verschiedene Kanten mit verschiedenen Typen**. Ein Feld kann heute nicht einmal Text und einmal Einheitenwert sein.
- Was eine Stückliste zeigt, sagt die Einstellung `summary_fields` je Kategorie; ohne sie das erste Textfeld, eine Stufe tief alle Werte (D-797, D-810).

### Zu entscheiden — mit meiner Empfehlung

| Frage | Möglichkeiten | Empfehlung |
|---|---|---|
| Braucht es ein gemeinsames Feld «Bezeichnung»? | a) nein — `summary_fields` je Kategorie legt fest, was «Typ/Wert» ist (Active: Typ; Resistor: Widerstandswert + Toleranz) · b) ein **abgeleitetes** Feld (wie ein Weg-Feld, D-755), das je Kategorie aus anderen Feldern gerechnet und gespeichert wird · c) ein echtes Feld, dessen Typ je Kind wechseln darf | **a** jetzt, **b** wenn gesucht/sortiert werden soll — c bricht «ein Feld, ein Typ». |

**Entschieden: a ([D-824](NewConcept/90-decision-log.md)), sein Wort «3 agreed».**

## INF-056 · Zusatzfunktionen: angeschaltetes Verhalten an Kante oder Knoten

**Sein Wort (2026-09-17):** *«eigentlich müssten wir dann an den konstanten sagen ist filter oder ist sort smd filter, tht filter, almost .. sort … wir haben hier so eine art "rankonfiguriertes verhalten" das hatte wir schon öfters eine art modul mit zusatz funktionen. hast du eine idee dafür wie wir das generalisieren könnten, ich denke da an sowas wie -> relation hat zusatz funktion filter/sort. das bedingt dass … meist sind es funktionen die nur an wenigen stellen benötigt werden, natürlich könne man das auch über ein feld dran konfigurieren kann aber noch nicht abschätzen ob das die richtig variante ist»*

### Was schon steht (gemessen)

| Art | Beispiele | Wie angehängt |
|---|---|---|
| Benannte Objekte aus einer Registratur, mit eigenen Feldern | Renderer (orientation, with_label …), Converter (Umrechnung: Faktor, Offset), Validator | Liste `renderer`/`converter`/`validator` an Knoten oder Kante; Kette Kante → Knoten → Vertrag |
| Felder einer Knotenklasse | Category: `summary_fields`, `preset_field`, `preset_source`, `preset_mode`, `pick_field` · Unit: `erlaubte_praefixe`, `mit_praefix` · UnitValue: `erlaubte_einheiten` | stehen an **jedem** Knoten der Klasse, auch wo niemand sie braucht |
| Kantenspalten | Anzahl, eindeutig, nur lesen, verborgen | an jeder Kante |
| Typen mit Verhalten | Sprung (Ziel, Filterfeld, Quellfeld), Weg (gerechnet), Medien | als Typ des Feldes |

Ausgedrückt «das bedingt, dass …» wird bisher **nirgends**: keine Funktion sagt, was sie an anderen Knoten braucht.

### Mein Vorschlag

Eine vierte Registratur neben Renderer, Converter und Validator: **Zusatzfunktion**. Jede Funktion ist eine Klasse und erklärt:

1. **wo** sie hängen darf (Kante auf Sätze, mehrfache Kante, Knotenklasse),
2. **ihre eigenen Felder** (für die Vorbelegung: die Vergleichspaare, D-844),
3. **was sie bedingt** — Felder, die sie an anderen Knoten verlangt und die nur dort erscheinen, wo sie benutzt wird (für die Vorbelegung: an den Werten der verglichenen Auswahl «filter» oder «sort», also SMD → filter, «hauptsächlich SMD» → sort),
4. **an welcher Stelle** sie eingreift (Angebot filtern/sortieren, Zeilen anlegen, Wert rechnen).

Gewählt wird wie ein Validator: eine Liste `functions` an Knoten oder Kante. Ohne Wahl erscheinen ihre Felder nicht — die Einstellungen der Kategorie werden kleiner.

| Heute | Als Zusatzfunktion |
|---|---|
| `preset_field`/`preset_source`/`preset_mode` | «Vorbelegung» an der Kante; bedingt filter/sort an den Werten |
| `pick_field` | «Mehrere hinzufügen» an der mehrfachen Kante |
| `summary_fields` | bleibt Feld der Klasse — jede Kategorie hat eine Zusammenfassung |
| Sprung, Weg, Medien | bleiben Typen |

### Gegenüber «über ein Feld dranhängen»

| | Zusatzfunktion (Registratur) | nur Felder |
|---|---|---|
| Verhalten im Code | ja, je Funktion eine Klasse | nein, der Code fragt Felder ab |
| «bedingt, dass …» | erklärbar und prüfbar | nicht ausdrückbar |
| sichtbar nur, wo gebraucht | ja | nein, an jedem Knoten der Klasse |
| neue Funktion | Klasse schreiben | Feld anlegen, Code anpassen |

### Zu entscheiden

1. Registratur «Zusatzfunktion» ja/nein?
2. Die Vorbelegung als erste Funktion — mit filter/sort an den Werten?
3. `pick_field` als zweite umziehen?

**Entschieden: alle drei ja, und der Validator zieht mit ein ([D-845](NewConcept/90-decision-log.md)).**

## INF-057 · Was deine Projektbeiträge tragen, und was davon ins Modell passt

**Typ:** `BEFUND` + `VORSCHLAG` · **Status:** `INFERRED` — sein Auftrag vom 2026-09-19: *«durchforste mal alle seiten es gibt auch test, firmware treiber ... und schau wie wir das noch erweitern können»*

### Was gemessen ist

96 Beiträge «Retro Projekt …» im lokalen WordPress (16 veröffentlicht, 80 Entwurf), alle aus einer Vorlage. Fünf Blöcke haben feste Form:

| Block | Beiträge mit echtem Inhalt | Beispiel |
|---|---|---|
| Platinenbestellung (Gerber vorhanden, bestellt wo, Stück, Preis, Farbe/Oberfläche) | 65 Tabellen, ~40 echt | «Enig, Grün», «12€ incl. Porto» |
| Bauteilliste (Referenz, Grösse, Anzahl, Beschreibung, Preis, Lager) | 42 gefüllt, 777 Zeilen | Summe «19,26€» |
| Fazit (Erfolgreich, Preis pro Stück, Lötdauer, Schwierigkeit, Funktion, Lohnt es sich, Einschränkungen) | 38 | «Nur 8 Bit» (7-mal) |
| Logbuch (Datum, Text) | 74, 232 Einträge | «PCB Eingetroffen», «Platine getestet» |
| Dateien (Bilder 327, PDF 102, ZIP 62, dazu bin/jed/uf2 als Firmware) | 50 | Schaltplan, Gerber, Datenblatt |

Firmware steht in 19, Treiber in 8, Probleme in 13 Beiträgen mit echtem Inhalt; **Tests** als eigene Rubrik nur in 2 — Testwissen steht verstreut unter Inbetriebnahme, Probleme und im Logbuch. Jumper-/DIP-Tabellen in etwa 14 Beiträgen. ⚠️ *Vorlagenwerte («1 Stunde», «10», «JLCPCB») sind von echten nicht zu unterscheiden.*

### Mein Vorschlag (nicht beschlossen)

Als Teile (wiederholbar, mit Unterfeldern) an einem Projekt: **Platinenbestellung**, **Bauteilposition**, **Firmware** (Name, Version, Datei, Zielchip, Programmiergerät), **Treiber** (Name, Datei, Betriebssystem, Aufrufzeile, Optionen), **Jumper-Einstellung** (gibt es am Mainboard schon), **Test** (Datum, Werkzeug, Schritt, Ergebnis), **Problem** (Fehlerbild, Ursache, Lösung, gelöst), **Logbuch-Eintrag** (Datum, Text). Als Felder: **Fazit** (Erfolgreich, Preis pro Stück, Lötdauer in Minuten, Schwierigkeit, Funktion, Lohnt es sich, Einschränkungen), **Schaltplan**, **Gerber-Datei**, **Gehäuse**. Der Status liesse sich aus dem Logbuch ableiten statt doppelt zu führen.

### Zu entscheiden

1. Welche dieser Teile zuerst — und ob Werkzeuge (T48, Terminalprogramm) und Rechner eigene Knoten werden.
2. Ob die Beiträge dann ins Modell übernommen werden (Skript wie bei den Quellen) — und was mit den Vorlagenwerten geschieht.
3. Wie das mit dem Aufbau der Seiten zusammengeht (Gutenberg, von ihm für den 2026-09-20 angekündigt).

---
## INF-058 · Hardware-Tabellen und Benchmarks: was darin steckt und was davon stimmt

**Typ:** `BEFUND` + `VORSCHLAG` · **Status:** `INFERRED` — sein Auftrag vom 2026-09-19: *«erst mal gucken, welche Tabellen gehören zusammen … stimmen die Einträge der Hardware … und danach gucken wir, wie wir die Benchmark-Tests aufbauen»*, und zu den Benchmarks: *«jeder Test hat einen Testaufbau»*, *«so ein Benchmark ist so eine eigene Softwarekategorie»*, Betriebssysteme *«nicht weiter als Windows 2000»*.

### Gruppen der TablePress-Tabellen (gemessen)

CPUs (#12, zwei Blöcke nebeneinander) · Mainboards (#16, 25 eigene Boards) · Benchmarks (#13, #14, #19, #20, #22 — eine Sammlung, nach Epochen geteilt; #14 und #19 teilen 7 Testsysteme) · Karten: Sound #17, Netzwerk #21, Grafik #23 (+ #24 leer), Controller #25 (leer) **und #27** — «Kopie von Netzwerk-Adapter» ist in Wahrheit die Multi-I/O-Karte Winbond W83757F · Laufwerke #26 (leer) · Komplettsysteme #28 · Wareneingang #15 (53 Käufe) · Maker, nicht Retro: #1, #5, #6, #7, #8, #10, #11.

### Stimmen die Einträge?

**CPU-Tabelle #12 — geprüft gegen Wikipedia EN/DE: nur Rohmaterial.** Rund 20 sichere Fehler, u. a. Pentium-Busbreite 32 statt 64 Bit, P120 Bustakt 50 statt 60, P150 Multiplikator 3,5 statt 2,5, P166/P200 Codename P55CS statt P54CS, drei Einführungsdaten; 386: SX/DX-Einführung vertauscht, «8,33 MHz» und «/2,/3,/4» als Platzhalter über alle Spalten, i386SL Busbreite, RapidCAD-1 «externer Koprozessor». Dazu verrutschte Zellen, gemischte Einheiten und Formate. Empfehlung: CPUs frisch aus Quellen übernehmen, je Wert die Quelle.

**Mainboards #16 (von mir gelesen, nicht gegen Quellen geprüft):** Werte in falschen Zeilen (JT-586IV4 «FDD = 2xIDE, 1xFDD», CPU-Takte unter «Bus»; GA-586S2 «RAM-Frequenz = 60ns»), zweifelhafte Werte (Dell E93839), M598 Rev 5.1 und 7.0A Feld für Feld gleich, Tippfehler, uneinheitliche Schreibweisen. **Karten:** «Marox», «Tiro32», «ET300AX», «Creativ»; Millennium «VGA / DVI» prüfen.

### Benchmarks (Recherche, Quellen im Befund)

- Sein Paket ist fast sicher **Phil's Computer Lab DOS Benchmark Pack 1.6** (https://www.philscomputerlab.com/dos-benchmark-pack.html).
- **Was seine Daten selbst zeigen:** Landmark CPU, Norton SI CPU und Speedsys CPU sind auf allen Socket-7-Boards mit derselben CPU gleich — sie messen die CPU, nicht das Board. Doom «Zeit» (immer 2134) und Quake «Frames» (immer 969) sind Konstanten, keine Messwerte; Chris-Score = FPS × 1,667; 3DBench liefert Stufenwerte; Landmark läuft ab etwa Pentium II über; Quake 640×480 bei den Celeron D vermutlich an 60 Hz gebunden.
- **Wofür welcher Test:** CPUs — Speedsys CPU, Doom, Quake 320×200, 3DBench 1.0c, TOPBENCH bis 486; Boards/Cache — Speedsys L1/L2/Durchsatz, Cachechk; Grafikkarten — PC Player 640×480, Chris 640×480, Doom max, Landmark Video, dazu VIDSPEED; Platten — Speedsys HDD, Norton SI.
- **Weitere DOS-Tests:** CACHECHK, VIDSPEED, VGAFPS, VESATEST, Wolf3D-timedemo, Memory Speed, MIPS u. a. **Windows 3.11–2000:** Ziff-Davis PC Benchmarks, WinBench/Winstone 99, WinTune 98, Final Reality, 3DMark99/2000/2001, PCMark 2002, Quake II/III-timedemo, Sandra.
- **Ein Test als Datensatz (Vorschlag):** Programm, Version, Paket, Betriebssystem, Szenario, Einstellung, Rohwert mit Einheit, abgeleiteter Wert mit Formel, Richtung, Messbereich/Grenzen, gemessene Komponenten mit Gewicht, Voraussetzungen (FPU, VESA 2.0). **Jede Messung** mit Testaufbau (Board, CPU, RAM, Karte, Platte, BIOS-Einstellungen, Treiber), Datum und Gültigkeit.

### Zu entscheiden

1. Eine vierte Stufe «Exemplar» unter der Revision — sein Stück mit BIOS-Stand, Kauf (aus #15) und Benchmarks?
2. Fehler beim Übernehmen berichtigen (mit Vermerk) oder erst übernehmen und getrennt abarbeiten?
3. Welche Tests gelten, welche fallen weg — und welche werden wiederholt (sein Wort: *«vielleicht müssen wir auch ein paar Tests wiederholen»*).

---
## INF-059 · Am Exemplar: Umbauten, Reparaturen, Fehlersuche — und Messwerte einlesen statt eintippen

**Typ:** `NOTIZ` · **Status:** `INFERRED` — seine Worte vom 2026-09-19, zum Behalten:

> *«Reparatur und Fehlersuche ist noch so ein Punkt, den du mal mit im Hinterkopf behalten könntest.»*
> *«auf den älteren Boards sind zum Beispiel auch Quarze verbaut, die man austauschen kann … man kann auch tunen oder den Cache erweitern. Das ergibt sich dann so ein bisschen auch aus den Einstellungen, die das Board bietet.»*
> *«wie ich das möglichst leicht eingeben kann, wenn ich solche Tests durchführe … vielleicht ein DOS-Programm schreiben, das alle Tests durchführt. Und dann irgendwie eine Tabelle extrahiert und die hochlädt … oder ich importiere sie … die erste Importfunktion.»*

### Was daraus folgt (Vorschlag, nicht beschlossen)

- Am Exemplar ([D-867](NewConcept/90-decision-log.md)) wiederholbare Teile **Umbau** (was, womit — Quarz, Cache, Spannung —, Datum) und **Reparatur** (Fehlerbild, Ursache, Massnahme, Datum, Ergebnis). Die möglichen Umbauten ergeben sich aus den Einstellungen des Boards (Jumper, Takt, Cache-Grössen) — die stehen am Modell.
- Messwerte gehören an ein Exemplar und einen Testaufbau (INF-058).
- **Einlesen statt eintippen:** ein DOS-Programm (Stapeldatei oder kleines Programm), das die Tests nacheinander startet und die Ergebnisse in eine Textdatei schreibt; das Plugin bekommt dafür seine erste Importfunktion.

---
## INF-060 · Beim Anlegen einer Seite gleich fragen

**Typ:** `IDEE` · **Status:** `INFERRED` — sein Wort vom 2026-09-19, ausdrücklich für später:

> *«wenn ich so eine Seite anlege, dann könnte ich ja gleich schon ein paar Fragen beantworten. Was möchte ich anlegen? Welche Prozessorfamilie geht es? … Aber das ist wahrscheinlich für die nächste Version eher dann gedacht.»*

**Was es heute gibt:** Startmuster aus den Seitenvorlagen ([D-870](NewConcept/90-decision-log.md)); seine wiederverwendbaren Blöcke (etwa für 386er und 486er) stehen darin als Verweise und bleiben überall gleich. **Was fehlt:** ein kurzer Fragedialog vor dem Muster, dessen Antworten Blöcke auswählen (etwa den Block der Prozessorfamilie) und den Beitrag mit einem Satz im Modell verbinden.

---
## INF-061 · Bezeichnung und Beschreibung an «Model» — für alles

**Typ:** `VORSCHLAG` · **Status:** `INFERRED` — seine Frage vom 2026-09-19, als die Bilder vor dem Projektnamen standen: *«Ich sehe es weil in modell die bildell jetzt die bilder hängen, hat nicht alles einen titel und beschreibung ?»*

**Gemessen am 2026-09-19** — Namensfelder (Text) unter «Model», mit gefüllten Werten: Hardware › Bezeichnung 213 · Quellenverzeichnis › Titel 203 · Kontact › Name 56 · Prozessor-Familien › Name 48 · Schnittstellen › Bezeichnung 32 · Projekte › Project Name 19 · Seitenvorlagen › Name 17 (vom Code gelesen, `StarterPattern::NAME`) · Platine › Name 6 · Formfaktoren › Bezeichnung 6. Beschreibungen: Electronic Parts 28 · Projekte 16 · Platine 4. Ohne Namen: Exemplare (heissen nach ihrem Modell).

**Vorschlag:** «Bezeichnung» (0..1, damit ein Exemplar ohne auskommt) und «Beschreibung» (0..1) als die ersten Felder an «Model»; die Kante Hardware › Bezeichnung wandert hinauf (Id, Werte und Einstellungen bleiben), die übrigen Namens- und Beschreibungsfelder gehen mit ihren Werten darin auf. Dann stehen Name und Beschreibung überall vorn, ohne Anordnung je Knoten.

**Zu entscheiden:** 1. So bauen? 2. Kontakt › Name dabei (Personen haben Vorname + Name)? 3. «Bezeichnung» an Hardware bleibt Pflicht (1..1) oder überall 0..1?

**Entschieden 2026-09-19 → [D-883](NewConcept/90-decision-log.md):** gebaut; Kontakt ohne; Bezeichnung Pflicht.

---
## INF-062 · Kompatibilität als Beziehung: die Form ist offen

**Typ:** `FRAGE` · **Status:** `INFERRED` — zu [D-886](NewConcept/90-decision-log.md), sein Wort: *«So haben wir vielleicht eine neue Art von Relationstyp, und dann sagen wir, A ist kompatibel zu B. Ja, finde ich gut.»*

Heute stehen 151 Sätze unter «Kompatibilität» mit «Art», «von», «zu» und «zu Familie»; keiner trägt einen Namen. Offen: wie eine solche Beziehung gespeichert wird (eigene Kante, eigener Satz mit zwei Enden, oder eine Kantenart), wie man sie **von beiden Seiten** sieht, und was mit den 151 Sätzen geschieht.

**Zweiter Fall, gemeldet am 2026-10-16:** seine Fragen *«haben wir bei graphikarten und sound karten sowas wie vorgänger nachfolger ?»* und *«ich frage mich auch ob wir das richtig modelliert haben als feld und nicht als relation»*. Gemessen: «Nachfolger» ist ein **Feld** an «Models» (Verweis auf ein Modell, 0..1), das alle Modelle erben, auch Grafik- und Soundkarten; gefüllt ist es 52-mal, nur bei Betriebssystemen. «Vorgänger» gibt es nicht — es wäre dieselbe Beziehung von der anderen Seite gelesen. Eine Entscheidung zum Feld habe ich im Log nicht gefunden. Ebenso ist «Kompatibel mit» an den Karten nach [D-897](NewConcept/90-decision-log.md) «vorerst Text». Beides gehört in dieselbe Antwort: Beziehungen zwischen zwei Sätzen, die man von beiden Seiten sieht.

---

## INF-063 · Eine Abfrage steht 27- bis 28-mal auf zwei Seiten

**Typ:** `BEFUND` · **Status:** `INFERRED` — gemessen am 2026-09-20 von mir, nicht von ihm gemeldet.

`seitenlast-check` ist auf «Kompatibilität» (28-mal) und «Parts List» (27-mal) rot: dieselbe Abfrage nach den Kanten eines Besitzers. Die Decke liegt bei 20 ([D-814](NewConcept/90-decision-log.md)). **Nicht von den Änderungen dieses Tages:** gemessen mit dem Stand vor D-888 und vor D-889 — dieselben Zahlen. Zu finden: wer die Kanten je Teil neu liest.

**Erledigt 2026-09-20:** gefunden in {@see SettingsResolver}: je **Feldverweis** einer Einstellung (`summary_fields`) eine eigene Kantenabfrage — 28 verschiedene Kanten, 28 Abfragen. Jetzt lädt die Vorladung sie in einer (`RelationRepository::byIds()`). Gemessen danach: «Kompatibilität» 138 → 114 Abfragen, häufigste 28 → 19; «Parts List» 116 → 93, häufigste 27 → 14.

---
## INF-064 · Serien sind Gruppen — und Gruppen gibt es auch für Links

**Typ:** `VORSCHLAG` · **Status:** `INFERRED` — seine Worte vom 2026-09-20: *«Serien scheinen eine Gruppierung zu sein, damit würde die Serie als eine Entität entstehen, mit zusätzlichen Infos. Und einen kurzen Titel, den wir wiederum verwenden könnten?»* und *«Hier kommen wir zu einem Thema, das ich auch schon für Links entdeckt habe: Gruppen, Gruppen von Links zum Beispiel Retro-Webshops, Retro-Software, Retro-Foren …»*

**Gemessen am 2026-09-20:** «Serie» ist heute ein **Text** am Teil, fünfmal gefüllt — und die Texte sind schon halbe Steckbriefe: *«90331 (Industry Standard Power Supply Housing); Gegenstück KK 396»*, *«Mini-Fit Jr. (Gehäuse 5557, Stiftleiste 5566)»*. Darum wurde die gerechnete Bezeichnung eines Steckers so lang. Links stehen an fünf Stellen als `Medium` (Adresse + Beschriftung), 28 Werte; eine Gruppe haben sie nicht.

**Vorschlag Serie:** ein Knoten «Bauteil-Serien» mit je einem Satz: **Bezeichnung** (kurz, «KK 396»), Hersteller, Beschreibung, Rastermaß, Links/Datenblätter. Das Feld «Serie» am Teil wird ein Verweis darauf statt Text; die fünf Texte wandern hinein (kurzer Name in die Bezeichnung, der Rest in die Beschreibung). Die Bezeichnung eines Steckers liest dann den **kurzen** Namen: «KK 396 · 6 St · männlich».

**Vorschlag Gruppe, allgemein:** eine Gruppe ist immer dasselbe — ein Satz mit Bezeichnung und Beschreibung, auf den andere zeigen. Für Links: ein Knoten «Linkgruppen» (Retro-Webshops, Retro-Software, Retro-Foren) und am Link ein Feld «Gruppe». Serien wären dann nichts anderes als Gruppen von Teilen, nur mit eigenen Feldern.

**Zu entscheiden:** 1. Serien zuerst bauen? 2. Sind «Gruppe» und «Serie» dasselbe Muster mit verschiedenen Feldern — oder zwei Sachen? 3. Gehört ein Link künftig in eine Gruppe **und** an sein Ding, oder nur in die Gruppe?

---
## INF-065 · Die Satzauswahl «Models» wächst mit jedem Satz

**Typ:** `BEFUND` · **Status:** `INFERRED` — gemessen am 2026-09-21 von mir.

Auf der CPU-Seite steht die Auswahl aller Sätze unter «Models» als geteilte Vorlage — 171 KB, bei rund 300 Sätzen. Jeder neue Satz (Mainboards, PC-Konfigurationen, CPUs, Karten) macht sie grösser; die Seite liegt jetzt bei 1010 KB gegen eine Decke von 1 MB ([D-818](NewConcept/90-decision-log.md)). Mit den Karten wird sie rot.

**Vorschlag:** die Vorlage einer Satzauswahl erst laden, wenn der Dialog aufgeht — derselbe Weg wie die geerbten Feldzeilen ([D-871](NewConcept/90-decision-log.md)). Bis dahin trägt die Seite nur, was sichtbar ist.

**Erledigt 2026-09-21 → [D-898](NewConcept/90-decision-log.md):** gebaut; CPU-Seite 1010 → 781 KB.

---
## INF-066 · Das Exemplar hat eigene Kauffelder, die den Kauf doppeln

**Typ:** `BEFUND` · **Status:** `INFERRED` — gemessen am 2026-09-22 von mir.

Das Exemplar trägt «Gekauft am», «Kaufpreis», «Währung» und «Händler»; seit D-897 hat ein Kauf dieselben Angaben und nennt seine Exemplare ([D-901](NewConcept/90-decision-log.md)). Eine Tatsache an zwei Orten widerspricht dem Code-Standard (*«One place owns each piece of state»*). Gefüllt sind die Felder bei 2 von 63 Exemplaren.

**Vorschlag:** die vier Felder am Exemplar streichen und die zwei Werte in je einen Kauf überführen; am Exemplar zeigt man den Kauf als Rückverweis. Offen, ob ein Exemplar ohne Kauf (geschenkt, gefunden) ein Feld «Herkunft des Stücks» braucht.

**Erledigt 2026-09-22 → [D-902](NewConcept/90-decision-log.md):** gebaut wie vorgeschlagen; offen bleibt nur das Feld für ein Stück ohne Kauf.

---
## INF-067 · Ein Block für Vergleichsstatistiken

**Typ:** `WUNSCH` · **Status:** `OPEN` — gemeldet am 2026-10-16 vom Eigentümer.

> *«mit diesen Prozenten, Abweichungen und so weiter, ähm, das würde ich mir für einen anderen Block später, wenn wir Vergleichsstatistiken darstellen, äh, aufheben wollen.»*

Im Muster zum Vergleich ([D-920](NewConcept/90-decision-log.md)) zeigte Variante C je Vergleichsspalte die Abweichung vom Hauptsatz in Prozent, grün oder rot nach der Richtung der Messgröße («höher/niedriger ist besser»). Das kommt nicht in die Anzeige «Vergleich» des Satz-Blocks.

Am selben Tag genauer:

> *«einen Block bauen können mit irgendwelchen Balkendiagrammen, der die einzelnen Resultate, ja, oder ähnliche Resultate vergleicht und dann praktisch den Satz in den Fokus stellt, der aktuell in diesem Block äh, bearbeitet wird. Und aber auch die Möglichkeit gibt, sich die anderen Daten anzuschauen. Also ähnlich wie auf einer Hardware-Testseite […] Das wäre aber, glaube ich, ein anderer Block einfach.»* — und gleich danach: *«oder aber eine umschaltung auf statistik im vorhandenen block»*

- **Gewünscht:** Balkendiagramme je Messgröße, der Hauptsatz des Blocks im Fokus, die übrigen Ergebnisse einsehbar — wie auf Hardware-Testseiten.
- **Offen:** eigener Block oder eine vierte Anzeige «Statistik» im Block `taxmod/record` ([D-916](NewConcept/90-decision-log.md)). *Mein Vorschlag (INFERRED): die vierte Anzeige, weil Hauptsatz ([D-920](NewConcept/90-decision-log.md)), Satzauswahl und Puffer ([D-919](NewConcept/90-decision-log.md)) dieselben sind.* Welche Sätze in die Balken kommen, ist entschieden: alle mit derselben Messgröße ([D-921](NewConcept/90-decision-log.md)).

---
## INF-068 · Benchmarks heissen «#36005» statt mit ihrem Namen

**Typ:** `BEFUND` · **Status:** `INFERRED` — gemessen am 2026-10-16 von mir, lokal an einer Kopie seiner Daten.

Ein Verweis auf einen Benchmark (Feld «Benchmark» an den Messgrössen) zeigt in der Anzeige und im Vergleich «#36005» statt «3D Bench». Die Benchmarks liegen unter «Software», und dort wählt `summary_fields` Hersteller und Version — beides hat ein Benchmark nicht, also bleibt die Nummer. Der Rückfall auf das erste Textfeld greift nur, wenn **keine** Feldwahl da ist, nicht wenn die gewählten Felder leer sind.

**Vorschlag:** am Knoten «Benchmarks» eine eigene Feldwahl «Bezeichnung» setzen (eine Datenänderung über den Upload, kein Code). Offen, ob der Rückfall allgemein auch bei leeren gewählten Feldern greifen soll.

**Für den Vergleich bis dahin:** als Zeilenbeschriftung die «Bezeichnung» der Messgrösse («3D Bench für langsame PCs») und die Einheit.

**Am 2026-10-16 bestätigt → [D-922](NewConcept/90-decision-log.md).** ⚠️ *Die Fähigkeit `taxmod/apply` konnte keine Einstellungen setzen; seit [D-923](NewConcept/90-decision-log.md) kann sie es (`set_list`).* Zweiter Befund dabei: bei Landmark, Speedsys und System Info steht der gemessene Teil (CPU, FPU, Video, RAM, HDD) nur in der Bezeichnung («Landmark [CPU]»), Szenario ist leer.

---
## INF-069 · Marktpreise mit Datum

**Typ:** `WUNSCH` · **Status:** `OPEN` — gemeldet am 2026-10-17 vom Eigentümer.

> *«historische preise mit datum erhalten»* — und gleich danach: *«wäre das ne eigene tabelle wie modellieren wir das ?»*

Bei den Mikrocontroller-Boards stehen Preise heute als Text in «Beschreibung» («Preise: 17.10.2026 ab 31,99 $ (Luckfox); 16.06.2025 16,99 $ (Waveshare)»). Ein Feld dafür gibt es nicht. Ein Marktpreis ist nicht dasselbe wie ein **Kauf** ([D-897](NewConcept/90-decision-log.md)): der Kauf hält fest, was er bezahlt hat, der Marktpreis, was ein Händler an einem Tag verlangt — auch für Dinge, die er nie kauft.

- **Gewünscht:** ältere Preise bleiben mit Datum erhalten, neue kommen dazu.
- **Offen:** (a) eigener Knoten «Preisangabe» (Datum, Betrag, Währung, Händler, Quelle) als Komposition 0..* am Satz, (b) ein Textfeld «Preis» mit mehreren Einträgen, (c) bleibt Text in «Beschreibung». *Mein Vorschlag (INFERRED): (a), weil jede Angabe Zeitpunkt und Quelle hat und sich dann sortieren und vergleichen lässt; offen dabei, ob «Preisangabe» und «Kauf» Betrag, Währung und Händler teilen.*
- **Bis zur Entscheidung:** Preise mit Datum im Text, in Beiträgen und in «Beschreibung».

**Entschieden 2026-10-17 → [D-926](NewConcept/90-decision-log.md):** Variante (a), *«preis gehört ja auch immer zu nem lieferanten oder auch druchschnitt also a is sowas wie bei einer bestellung»*. Offen: Ort des Knotens, gemeinsame Felder mit dem Kauf.

*Angelegt 2026-10-17 (INFERRED, meine Form, nicht von ihm entschieden):* Knoten «Preisangaben» unter «Model», neben «Käufe»; eigene Felder, keine mit dem Kauf geteilt: Modell (→ Models) und Bauteil (→ Electronic Parts) — wie «von»/«von Bauteil» an der Kompatibilität, weil «Model» als Rahmenknoten kein Ziel sein darf —, Datum, Art (Angebot, Durchschnitt, Listenpreis), Preis je Stück, Währung, Plattform, Händler; die Quelle steht im geerbten «Herkunftshinweis». Neue Währung «Australian Dollar». Ort und gemeinsame Felder bleiben offen. ⚠️ *Am selben Abend ersetzt durch [D-927](NewConcept/90-decision-log.md): Preis als Kombifeld «Geldbetrag», Lieferant als Verweis auf «Lieferant»; die getrennte Form ging nie online.*

*«Geldbetrag» war online (Käufe, Preisangaben) und wird ersetzt durch [D-929](NewConcept/90-decision-log.md): der Preis ist ein Einheitenwert, «Currency» hängt unter «Base units».*

## INF-070 · Preise in der Währung des Besuchers zeigen

**Typ:** `WUNSCH` · **Status:** `OPEN` — gemeldet am 2026-10-17 vom Eigentümer.

> *«es war ja mal eine speicherung der in wärung aber anzeige in der seiten einstellunge (sprache, wäreung im browser)»*

Gespeichert wird in der eigenen Währung ([D-064](NewConcept/90-decision-log.md): *«An amount is stored in its own currency; a frozen rate is stored beside it; the converted figure is derived.»*). Seit [D-929](NewConcept/90-decision-log.md) ist der Preis ein Einheitenwert mit einer Währung als Einheit.

- **Gewünscht:** Anzeige umgerechnet in die Währung, die Seite oder Besucher (Sprache, Browser) vorgeben.
- **Offen:** Woher die Kurse kommen (fest eingetragen, je Tag abgerufen), ob ein Kurs am Satz eingefroren wird ([D-064](NewConcept/90-decision-log.md)), wie die Zielwährung bestimmt wird (Seiteneinstellung, Sprache, Browser) und ob der Originalbetrag mit angezeigt wird.
- **Gebaut:** nein — es gibt weder Kurse noch Umrechnung; Preise erscheinen in ihrer gespeicherten Währung.

## INF-071 · Datum im Vergleich in der Genauigkeit des Felds zeigen

**Typ:** `BEFUND` · **Status:** `OPEN` — gemeldet am 2026-10-17 vom Eigentümer, später zu besprechen.

> *«datum sollten wir später drüber regeden aber dafür gibts einen type»*

Anlass: Im Vergleich der Netzwerkkarten steht «Erscheinungs Monat/Jahr» als «1994-01-01». Die Genauigkeit gibt es schon ([D-737](NewConcept/90-decision-log.md): *«Datum und Zeit kennen fünf Genauigkeiten: Jahr, Monat, Tag, Zeit, Tag und Zeit — gewählt am Renderer (`date_precision`).»*); [D-925](NewConcept/90-decision-log.md) liess das Datum im Vergleich unformatiert, *«offen, bis ein Datumsformat ein Merkmal des Felds ist»*.

- **Offen:** ob der Vergleich `date_precision` des Felds übernimmt, und wie die Reihenfolge Tag-Monat-Jahr je Sprache aussieht (D-737 lässt sie offen).
- **Entschieden am selben Abend:** die Genauigkeit gilt je Wert ([D-932](NewConcept/90-decision-log.md), seine Wahl *«Genauigkeit je Wert»*); gebaut in 0.1.17 — «1994», «1997-03».
- **Weiter offen:** die Schreibweise je Sprache («März 1997» statt «1997-03»).

## INF-072 · Daten schreiben ohne das Modell ändern zu dürfen

**Typ:** `VORSCHLAG` · **Status:** `DECIDED` — [D-936](NewConcept/90-decision-log.md), gebaut in 0.1.20 (2026-10-18), weil der Importer der Bestellmails schreiben soll.

> *«würde ich gerne erstmal offen starten und ohne diese Sicherheit […] Später, wenn wir vielleicht andere Tools haben, die nur auf die Daten zugreifen sollen, ähm, würde ich das ändern wollen»*

Anlass: ein geplanter Importer für Käufe (Bestellmails von eBay und AliExpress → «Käufe») soll Sätze anlegen, aber das Modell nicht ändern können. Heute verlangen alle drei Abilities `manage_options` (`ModelAbilities::allowed()`), und `taxmod/apply` nimmt Daten- und Modelländerungen in einer Liste ([D-911](NewConcept/90-decision-log.md)).

- **Vorgeschlagen, nicht entschieden:** eine eigene Ability nur für `create_record`, `set_values`, `remove_record`; eine eigene Berechtigung dafür und eine Rolle ohne Admin-Rechte; ein Wächter, der Modelländerungen über diesen Weg ablehnt.
- **Bis dahin:** ein Werkzeug, das schreibt, braucht einen Benutzer mit `manage_options`.
- **Wann:** *«wenn wir ihn brauchen implementieren wir inf-072»* (2026-10-18) — also bevor der Importer schreibt. Der Benutzer dafür ist angelegt: `auto_einkauf`, Rolle Redakteur, und soll es bleiben.
- **Gebaut:** ja, 0.1.20 — `taxmod/write-data`, Rolle `taxmod_data_writer` ([D-936](NewConcept/90-decision-log.md)).

## INF-073 · Bestand und Fertigung: vom Wareneingang über die Platine zum Verkauf

**Typ:** `WUNSCH` · **Status:** `OPEN` — gemeldet am 2026-10-18 vom Eigentümer, nicht besprochen.

> *«wir können nur verkaufen, was wir produziert haben. Ne? Das heißt, wir brauchen auch irgendwie äh, einen Bestand oder sowas. […] das sollten wir vielleicht noch als ja, dritte Ebene mit einführen. Ich meine auch die, wir haben ja so eine Art Produktion, ne? Also die Wareneingänge führen zu, werden verwendet, was weiß ich, wenn ich Widerstände kaufe, dann wieder für eine Platine und die Platine wird dann verkauft.»*

Anlass: Bestellungen ([D-933](NewConcept/90-decision-log.md)) und Verkäufe ([D-934](NewConcept/90-decision-log.md)) sind angelegt; dazwischen fehlt, was auf Lager ist und was daraus gebaut wurde. Der Einstandspreis eines Eigenbaus (Greaseweazle) ließe sich erst damit herleiten.

- **Vorhanden:** Stücklisten (`Part List Item`, [D-912](NewConcept/90-decision-log.md), [D-914](NewConcept/90-decision-log.md)), Projekte mit Platinen, Exemplare (Einzelstücke), Käufe mit Einstandspreis.
- **Offen:** Bestand als gepflegte Zahl je Artikel oder als Summe von Bewegungen (Zugang aus Kauf, Verbrauch und Zugang aus einem Baulauf, Abgang aus Verkauf); was ein Lagerartikel ist (Bauteil, Platine, Fertigprodukt — Exemplare sind schon Einzelstücke); wie die Selbstkosten eines Baulaufs aus den verbrauchten Teilen entstehen. Eine Summe über Bewegungen braucht Code im Plugin — das Modell rechnet heute nicht.
- **Ablauf, wie der Eigentümer ihn sieht (2026-10-18, noch unsicher, nicht entschieden):**
  > *«würde gerne auch den bestand den ich schon haben einbringen aber nur wenn ich was baue also ne platine kommt oder ich lege ein neues projek an, ich suche nach den teilen die schon da sind. dann trage ich einfach den katuellen bestand ein. später gehen wir dazu über was ist im bestand was muss ich bestellen wenn alles da ist fange ich an zu bauen wenn fertig kann man den verbrauch buchen, evtl ist es wichtig auch sowas darszustellen wir reserviert, ich habe meist mehrere projekte laufen wenn 10 widerstände da sind und diese sind schon reserviert muss ich welche fürs nächste projekt bestellen oder ich teile sie auf.»*
  1. **Anfangsbestand nach Bedarf:** kein Inventurlauf — erfasst wird, wenn ein Bau oder ein neues Projekt ansteht, und nur für dessen Teile.
  2. **Bedarf:** Stückliste des Projekts gegen Bestand → was fehlt, wird bestellt.
  3. **Reservierung:** Teile im Bestand sind einem laufenden Projekt zugeordnet; mehrere Projekte laufen gleichzeitig, frei ist Bestand minus reserviert. Aufteilen muss möglich sein.
  4. **Verbrauch buchen,** wenn der Bau fertig ist.
- **Gebaut:** nein. Die Erfassung braucht Formulare — [INF-075](#inf-075--prozesse-und-formulare-im-modell-anlegen).
- **Erster Schritt, sein Wort am 2026-10-19:** *«erstmal was einfaches ein wareneingang erhöht den bestand ein verbrauch mindert ihn»*. Anlass: zehn Bauteile mit gezähltem Bestand, auf seinen Vorschlag als Bestellung mit Händler «Bestand» erfasst (*«mach einfach eine bestellung mit den ganzen teilen Lieferant ist Bestand»*).
- **Vorschlag (meiner, nicht entschieden):**
  1. Der Bestand ist **keine gespeicherte Zahl**, sondern Zugänge minus Abgänge — sonst steht eine Tatsache an zwei Orten (Code-Standard, «One place owns each piece of state»).
  2. **Zugang** ist eine Kaufposition: ihre `Anzahl`. Dafür braucht der Kauf einen Verweis auf das Bauteil; `Modell` zeigt heute nur auf «Models», nicht auf «Electronic Parts» — also ein Feld `Bauteil` am Kauf, Satzverweis auf «Electronic Parts», `0..1`.
  3. **Abgang** ist ein Satz unter einem neuen Knoten `Verbrauch`: Bauteil, Anzahl, Datum, optional Projekt, Hinweis.
  4. **Anzeige:** am Bauteil eine gerechnete Zeile «Bestand» — eine Abfrage für alle Bauteile einer Seite (`CD-7`). Das braucht Code; das Modell rechnet heute nicht.
  - Später, nicht Teil des ersten Schritts: Verkäufe als Abgang, Reservierung, Bedarf aus der Stückliste.
- **Rückmeldung des Eigentümers zum Vorschlag, 2026-10-20 (nicht entschieden):**
  > *«habe mir das schon irgendwie mehr all umfassender vorgestellt. Verbrauchen und We als aktion prozess, ich überlege aber weil tax eigentlich nur datenstruktur ist ob es hier ein tax stock modul oder sowas braucht»*
  - Wareneingang und Verbrauch sind **Aktionen, ein Prozess** — nicht nur Sätze, die man von Hand anlegt.
  - Offen: ob der Bestand ein **eigenes Modul** wird, das das Modell als Datenstruktur nutzt, statt in den Modeller zu wandern.
- **Vorschlag dazu (meiner, nicht entschieden):** ein eigenes Modul («Taxmod Stock», eigenes Plugin oder abtrennbarer Teil). Der Modeller bleibt Datenstruktur (Bauteile, Händler, Käufe, Datenblätter) und wird vom Modul nur gelesen; das Modul besitzt die Vorgänge — Wareneingang (auch aus einer Bestellung), Verbrauch, Inventur, Umbuchung — als **Buchungen**, der Bestand ist deren Summe. Später Lagerorte, Mindestbestand, Reservierung je Projekt. Berührt [INF-075](#inf-075--prozesse-und-formulare-im-modell-anlegen): ein Prozess mit Schritten und Regeln ist dort als Daten oder als Code offen.
- **Konzeptentwurf «Taxmod Stock», 2026-10-20 (nicht entschieden):** [`pakete/lager/konzept.md`](pakete/lager/konzept.md) — Schnitt Daten/Vorgänge, Bestand als Summe der Bewegungen, Vorgänge, Lagerartikel per Zusatzfunktion, Bewertung, sechs Fragen an den Eigentümer.

## INF-075 · Prozesse und Formulare im Modell anlegen

**Typ:** `WUNSCH` · **Status:** `OPEN` — gemeldet am 2026-10-18 vom Eigentümer, nicht besprochen.

> *«Was wir noch gar nicht haben, sind irgendwelche Formulare, um das Ganze zu verarbeiten. Das wäre wahrscheinlich dann der nächste Schritt in der Taxonomie, dass wir Prozesse und Formulare anlegen. Auf eine möglichst einfache Art und Weise und aber auch modular, sodass man einfach neue erstellen kann, wenn man das braucht.»*

Anlass: [INF-073](#inf-073--bestand-und-fertigung-vom-wareneingang-über-die-platine-zum-verkauf) — Bestand erfassen, reservieren, Verbrauch buchen sind Abläufe über mehrere Sätze, keine Eingabe in einen einzelnen Satz.

- **Vorhanden:** Eingabe je Satz über den Komplex-Renderer ([D-758](NewConcept/90-decision-log.md)); Schreiben über `taxmod/apply` ([D-911](NewConcept/90-decision-log.md)).
- **Offen:** was ein Prozess ist (Schritte über mehrere Sätze?), ob ein Formular selbst im Modell steht (Daten) oder Code ist, wo es läuft (Admin, Beitrag, Block).
- **Seine Fragen, 2026-10-20:** *«Was macht ein tax projekt/modell aus? eigene datetypen, modelle, konstanten und nun auch prozesse.»* — *«die frage ist auch was ist ein prozess und kann man ihn im tax generell andenken und dann in den einzelnen modellen implementieren»* — *«Prozess abfolge von schritten ? Manipuliert/transformiert daten ?»*
- **Vorschlag (meiner, nicht entschieden):**
  - **Ein Prozess ist eine Abfolge von Schritten, die Sätze von einem Zustand in den nächsten bringt** (Bestellung «bestellt» → Wareneingang → Bestand +). Jeder Schritt **liest** eine Eingabe (ein Formular über einem Knoten), **prüft** Regeln und **schreibt** in einer Handlung — alles oder nichts, wie `taxmod/apply` ([D-911](NewConcept/90-decision-log.md)). Das **Ergebnis ist selbst ein Satz** (der Vorgang mit seinen Pos), damit nachvollziehbar bleibt, was geschah.
  - **Allgemein im Tax, umgesetzt im Modell — nach dem Muster der Zusatzfunktionen** ([D-845](NewConcept/90-decision-log.md), `src/Core/Addon/`): ein Verhalten wird im Code registriert, erklärt selbst, wo es hängen darf, und wird an einem Knoten angeschaltet, mit eigenen Feldern. Das Tax kennt die Hülle (Name, Auslöser, Eingabeknoten, Schritte, Ergebnisknoten), ein Modul wie das Lager liefert die Schritte. Einfache Schritte später als Daten.
  - Ein Tax-Modell bestünde dann aus: Datentypen, Modellen (Knoten mit Feldern), Konstanten, Sätzen — und Prozessen.
- **Ein Fall dafür, 2026-10-20 (nicht entschieden):** *«woher weiss ich denn das ein gerade bestelltes teil nun in der db ist»* — *«und evtl will ich ja nicht alle positonen in die db übernehmen»*. Der Mail-Import schreibt heute alles ohne Rückfrage und läuft nur von Hand. **Vorschlag (meiner):** der Import legt neue Bestellungen als **Vorschlag** ab; ein Formular «Eingang prüfen» zeigt sie, je Position übernehmen oder verwerfen, erst dann wird geschrieben. Bis das Formular steht: täglicher Lauf auf Earth, Liste der neuen Positionen im Chat, er antwortet, was übernommen wird.
- **Mail-Import in WordPress statt auf Earth, 2026-10-20 (nicht entschieden):** *«alleine in wp können wir das aber nicht machen wir brauche immer den python translator oder»* — *«angeblich geht imap auf starto es wird ein wp modul empfolen oder eigenes skript das bin ich unsclüssig was sinnvoller ist»*. **Vorschlag (meiner):** eigener Code im Lager-Modul (WP-Cron, IMAP per PHP-Bibliothek, Parser nach PHP übersetzt), kein fremdes Mail-Plugin und kein loses Skript — beide müssten trotzdem über `write-data` schreiben und lägen neben dem Prüfformular statt darin.
- **Seine Einordnung, 2026-10-20 (nicht entschieden):** *«für formulare und prozesser bräuchten wir glaube ich erstmal ein konzept formulare bauen sollte mit den richtigen renderen ja schon möglich sein prozesse ist was neues»*
  - **Formulare:** sieht er als Sache der Renderer, kein neuer Mechanismus.
  - **Prozesse:** neu, brauchen zuerst ein eigenes Konzept. Nachsatz: *«verwendet aber formulare»* — ein Prozess nutzt Formulare.
- **Seine Präzisierung, 2026-10-20 (nicht entschieden):** *«im grunde muss ich ein formular anlegen können, formulare erfassen daten, hierfür bräuchten wir ein neue modul tax_form. generell denke ich das wir in tax admin ein menüpunkt module vorsehen sollten und da reihen sich alle module ein»*
  - Formulare **legt der Eigentümer selbst an**; ein Formular erfasst Daten.
  - Dafür ein **eigenes Modul `tax_form`**.
  - Siehe [INF-078](#inf-078--model-in-module-umbenennen): Menüpunkt «Module».
- **Sein Einwand zum Entwurf, 2026-10-20 (nicht entschieden):** *«Ja das ist kein wirklicher konflikt bin mir aber unsicher ob wir formulare in den baum hängen sollen oder ob daten wie formulare zusammegesetzt sind dort abgelegt werden weil das ja nichts mit den datenbenstand zu tun hat sonder eher setup ist. Ja für formulare brauchen wir dann berechtigungen das daten geändert werden können somit sollten dedizierete rechte für formulare oder prozesse gibt, ich vermute mal gruppenrechte, darf lesen schreiben ...»* — eingearbeitet im Entwurf §2a, §5a.
- **Eigenes Modul für den Mail-Import, 2026-10-20 (nicht entschieden):** *«neuer thread neues modul können wir getrennt von allen andern implementieren oder tax_mail module»* — steht gegen F5 im Lager-Konzept. **Konzeptentwurf «tax_mail»:** [`pakete/mail/konzept.md`](pakete/mail/konzept.md) — IMAP per PHP-Bibliothek, WP-Cron, Parser nach PHP, Vorschläge in eigener Tabelle, Prüfseite je Position, Schreiben über `write-data`; acht Fragen M1–M8, **entschieden: [D-942](NewConcept/90-decision-log.md)**. Code: [`sfambach/wp_tax_mail`](https://github.com/sfambach/wp_tax_mail).
- **Konzeptentwurf «tax_form», 2026-10-20 (nicht entschieden):** [`pakete/formulare/konzept.md`](pakete/formulare/konzept.md) — Formular als gespeicherte Auswahl über einem Zielknoten, als Satz im Modell, Absenden über denselben Weg wie `write-data`, Widerspruch zu D-253, sechs Fragen an den Eigentümer.
- **Gebaut:** nein.

## INF-074 · Angebote bei eBay einstellen, Verkaufstexte, Link zum laufenden Angebot

**Typ:** `WUNSCH` · **Status:** `OPEN` — gemeldet am 2026-10-18 vom Eigentümer, ausdrücklich für später.

> *«gibt die [eBay] API her, dass man dann Verkäufer einstellen kann. Dann wäre es später natürlich auch interessant, Verkaufstexte irgendwie zu erstellen und vielleicht sogar einen Link äh, bei den Artikeln auf den aktuellen eBay-Verkauf, wenn da irgendwas vorhanden ist, zu machen.»*

- **Was eBay anbietet (nicht gemessen, aus allgemeinem Wissen):** Angebote einstellen über die Sell-APIs (Inventory API, oder die ältere Trading API mit `AddItem`); laufende eigene Angebote lesen, um von einem Satz auf das Angebot zu verlinken. Beides braucht einen eBay-Entwicklerzugang und die Zustimmung des Kontos (OAuth).
- **Verkaufstexte** kämen aus dem Modell (Projekt, Platine, Exemplar, Messwerte) — dafür braucht es keine eBay-API.
- **Eigenes Modul, sein Wort am 2026-10-20 (nicht entschieden):** *«wp_tax_ebay modul anbildung an ebay api»*. **Konzeptentwurf «tax_ebay»:** [`pakete/ebay/konzept.md`](pakete/ebay/konzept.md) — Verkäufe und Käufe über die eBay-API als Vorschläge, Prüfseite je Position, Schreiben über `write-data`, eBay nicht mehr über tax_mail; sieben Fragen E1–E7, entschieden in [D-943](NewConcept/90-decision-log.md). Code: [`sfambach/wp_tax_api_ebay`](https://github.com/sfambach/wp_tax_api_ebay).
- **2026-10-23, sein Wort:** Platinen nach dem Wochenende direkt bei eBay einstellen (Footer, Bilder aus dem Beitrag, Anzahl von Hand, Status geprüft/ungeprüft, Hinweis auf GitHub und Beitrag) und eingehende Verkäufe verpacken/versenden. **Konzeptentwurf:** [`pakete/ebay/verkauf.md`](pakete/ebay/verkauf.md), Fragen V1–V9. ⚠️ eBay verbietet Verweise auf fremde Seiten auch als nicht klickbaren Text.
- **Gebaut:** nein. Hängt an [INF-073](#inf-073--bestand-und-fertigung-vom-wareneingang-über-die-platine-zum-verkauf) (was ist verkaufbar) und an [D-934](NewConcept/90-decision-log.md) (Verkäufe).

## INF-076 · Ein Knoten verlässt den Bereich seiner geerbten Felder

**Typ:** `LÜCKE` · **Status:** `OPEN` — gefunden am 2026-10-20 beim Lager-Konzept ([`pakete/lager/konzept.md`](pakete/lager/konzept.md) §1).

> *«warum das sollte so nicht sein»* — der Eigentümer, auf meinen Satz, beim Verschieben von Bestellungen aus `Model` heraus gingen die geerbten Felder verloren.

- **Gelesen, nicht ausprobiert:** Verschieben schreibt nur Vater und Pfad um (`ModelEditor::move()` → `reparent()`); die Werte bleiben in ihren Zeilen, gebunden an die Kanten von `Model` («Bezeichnung», «Herkunftshinweis» …). Liegt der Knoten danach nicht mehr unter `Model`, gelten diese Kanten für ihn nicht — die Werte sind **nicht gelöscht, aber ohne Feld**: nicht sichtbar, nicht bearbeitbar, bis er zurückkommt.
- **Mein «gehen verloren» war darum falsch** — sie werden unsichtbar, nicht gelöscht.
- **Offen:** was beim Verschieben geschehen soll — warnen und fragen wie bei [D-701](NewConcept/90-decision-log.md) und [D-033](NewConcept/90-decision-log.md) (Felder mitnehmen als eigene Felder am Knoten / Werte verwerfen / abbrechen), oder verbieten. Für das Lager ist es nicht nötig, wenn «Stock» unter `Model` steht.
- **Gebaut:** nein.

## INF-077 · Der Ast `Compositions` entscheidet im Code noch, ob ein Wert ein eigener Teil wird

**Typ:** `LÜCKE` · **Status:** `DECIDED` ([D-938](NewConcept/90-decision-log.md)) — gefunden am 2026-10-20 auf seine Frage *«der knoten kompositionen hat er noch eine funktion oder haben wir die jetzt abgeschafft bitte geanau prüfen in dokumenation und code»*.

- **Beschluss:** [D-890](NewConcept/90-decision-log.md) — sein Wort *«vorgabe ist composition benutzer kann aggregation wählen. Den compositions ast gibts aus meiner sicht nur noch aus historischen gründen prüfe das mal bitte»*; die Messung damals: *«Im Kode kennen ihn nur zwei Gerüste und der Rückfall für die Art — er ist ein Ort, kein Zwang.»* Abgeschafft hat ihn kein Beschluss.
- **Gebaut (gelesen am 2026-10-20, nicht im Browser geprüft):** die Messung von D-890 war unvollständig. Ob ein Wert ein **eigener Teil** (Teilsatz, [D-577](NewConcept/90-decision-log.md)) wird, entscheidet nicht die Art der Kante, sondern der **Ast des Ziels**: `DataEntry::ownsItsRecord()` fragt `Branch::storage()`, und `OwnRecords` gilt nur für `Compositions` und `Combined`. `createPart()` und `attachPart()` lehnen sonst ab — *«does not point into Compositions, so its value lives in the record itself»*. Die Art der Kante (Komposition/Aggregation) steuert nur Darstellung und Auswahl.
- **Weitere Stellen:** Rückfall der Art, wenn keine genannt wird (`ModelEditor::fallbackKind()`); die Gerüste `CompositionScaffold` und `UnitScaffold`; Rahmenknoten, geschützt und gesät.
- **Folge:** eine Komposition auf einen Knoten ausserhalb von `Compositions` — etwa unter einem Hauptast wie «Kontact» oder einem künftigen «Stock» — bekommt keine Teile.
- **Offen:** soll die Art der Kante entscheiden, ob ein Teil entsteht (dann ist der Ast wirklich nur noch ein Ort), oder bleibt der Ast die Regel ([D-232](NewConcept/90-decision-log.md))?
- **Entschieden:** [D-938](NewConcept/90-decision-log.md) — die Kante entscheidet.
- **Gebaut:** ja, 0.1.25 (Schema 56), noch nicht live. `Storage::forField()` antwortet aus Kante und Ziel, `Branch::storage()` ist weg. Beim Upgrade werden Kompositionen, die auf Sätze ausserhalb von `Compositions` verweisen, zu Aggregationen (INFERRED, siehe D-938). Wächter `kante-entscheidet-check`: rot auf dem alten Stand, grün auf dem neuen. Im Browser nicht geprüft.

## INF-078 · «Model» in «Module» umbenennen

**Typ:** `IDEE` · **Status:** `OPEN` — 2026-10-20, beim Lager-Konzept.

> *«vielleicht sollten wir modelle in module umbenennen. Module sind dann Kontakt, Stock, Bauteile, Hardware, Sorftware genaue aufteilung ist mir noch nicht klar, die module könen andere module nutzen»*

- **Davor:** *«Was macht ein tax projekt/modell aus? eigene datetypen, modelle, konstanten und nun auch prozesse.»*
- **Mein Verständnis (INFERRED):** ein Modul bündelt eigene Knoten, Konstanten und Vorgänge ([INF-075](#inf-075--prozesse-und-formulare-im-modell-anlegen)); Kontakt käme wieder unter den gemeinsamen Ast ([D-884](NewConcept/90-decision-log.md) stellte ihn daneben); ein Modul nutzt ein anderes über Aggregationen, nie durch Kopie.
- **Offen:** Aufteilung der Module; nur ein Name oder auch eine Einheit, die Code mitbringt (Plugin wie `wp_tax_stock`); ob Sätze zwischen Modulen nur verwiesen werden dürfen.
- **Sein Wunsch, 2026-10-20 (nicht entschieden):** im Tax-Admin ein **Menüpunkt «Module»**, unter dem sich alle Module einreihen (Anlass: Modul `tax_form`, [INF-075](#inf-075--prozesse-und-formulare-im-modell-anlegen)).
- **Seine Frage, 2026-10-20:** *«wenn model in modul umbenannt wird wäre forms ein Modul oder»* — **Mein Vorschlag (nicht entschieden):** ja, `tax_form` ist ein Modul, aber eine zweite Art: **Datenmodule** (Kontakt, Stock, Bauteile, Hardware, Software) halten Bestand; **Funktionsmodule** (Formulare, später Prozesse) halten Setup und bringen Code mit. Beide stehen unter dem Menüpunkt «Module»; im Baum bleibt Setup getrennt vom Bestand ([`pakete/formulare/konzept.md`](pakete/formulare/konzept.md) §2a).
- **Gebaut:** nein.

## INF-079 · Die Äste «PC» und «Hardware Project» aufräumen

**Typ:** `WUNSCH` · **Status:** `DECIDED` ([D-940](NewConcept/90-decision-log.md)) — 2026-10-20, vor dem Lager-Modul.

> *«ok vielleicht sollten wir vorher etwas aufräumen die pc und bauteilspate sind etwas gewuchert»*

- **Befund und Vorschlag:** [`pakete/aufraeumen/baum.md`](pakete/aufraeumen/baum.md) — zwölf Befunde (drei Orte für Konstanten, doppelte Bauformen, zwei Chip-Kataloge, zwei Revisionswege …), Ziel-Baum nach Modulen ([INF-078](#inf-078--model-in-module-umbenennen)).
- **Entschieden:** [D-940](NewConcept/90-decision-log.md) — *«a1-a4 ja»*; Werkzeuge dafür [D-941](NewConcept/90-decision-log.md).
- **Gebaut:** `move_field` und `merge_field` in 0.1.26, nicht live. Der Umbau selbst: nein.

## INF-080 · Einstellungen der Module im Taxmod-Konfigurationsmenü

**Typ:** `VORSCHLAG` · **Status:** `DECIDED` ([D-945](NewConcept/90-decision-log.md)) — 2026-10-20.

> *«bezüglich tax configuration können wir entweder untermenüs unter config oder einfach tabs im config menü erstellen oder ne modul tab wo man die modul einstellungen vornehmen kann»*

- **Heute (gelesen in `Plugin::registerMenu()`):** Menü «Taxonomy Modeller» mit den Unterseiten Configuration (`taxmod-settings`), Cleanup, Backup; keine Schnittstelle für Module.
- **Vorschlag (INFERRED):** Tabs auf der Seite Configuration — «Allgemein» (heutiger Inhalt) plus je aktivem Modul ein Tab (Stock, Mail, eBay). Ein Modul meldet sich über den Filter `taxmod_config_tabs` mit `slug`, Titel, Ausgabe und Speichern; der Kern zeichnet die Reiter, prüft Berechtigung und Nonce (`CD-5`) und ruft das Speichern des Moduls auf. Adresse: `page=taxmod-settings&tab=<slug>`. Optionen des Moduls heißen `taxmod_<modul>_*`.
- **Warum nicht Untermenüs:** jedes Modul verlängert das WordPress-Menü; Tabs halten alles auf einer Seite.
- **Entschieden:** [D-945](NewConcept/90-decision-log.md) — *«Tabs in Configuration»*.
- **Gebaut:** 0.1.27, Wächter `config-tabs-check`; nicht live.

---
## Erledigte Eingänge

*(noch keine)*

## INF-081 · Gerechnete Felder im Modeller (abgeleitet, Summe)

**Typ:** `FRAGE` · **Status:** `TEILWEISE ENTSCHIEDEN` — 2026-10-21; gerechnete Felder seit [D-1022](NewConcept/90-decision-log.md) (Rechenschritte `+ − × ÷` über Felder desselben Satzes). Offen bleiben Summen über Verweise (Bestand je Modell) und «Noch nicht näher bestimmt» als abgeleitetes Feld.

> *«wenn wir das we buchen verliert der bestand dann seine zuordnung zu dem we. wir müssten sowas wie quanten einfügen»* — daraus im Konzept Wareneingang (`/mnt/project-files/konzept-wareneingang-quanten.md`) die Liste «Plugin-Erweiterungen, die dafür fehlen»: abgeleitetes Feld («Noch nicht näher bestimmt» = «Modell leer»), Summenfeld (Bestand je Modell), Prozess Wareneingang mit Sperre.

- **Heute (gelesen):** der Modeller speichert nur, was gesetzt wird; gerechnet wird einzig die Anzeige «Verwiesen von» ([D-902](NewConcept/90-decision-log.md)), kein Feld.
- **Lagerkonzept §1 (INFERRED, nicht entschieden):** der Modeller rechnet nicht, das Modul rechnet und zeigt ([`docs/pakete/lager/konzept.md`](pakete/lager/konzept.md) §3.5a, §3.7).
- **Frage:** bekommt der Modeller gerechnete Felder als eigenen Feldtyp (Formel/Summe über Verweise), oder bleibt Rechnen Sache der Module?
- **Vorschlag (INFERRED):** Module rechnen; ein gerechneter Feldtyp erst, wenn ein zweiter Fall ausserhalb des Lagers ihn braucht. Der Prozess Wareneingang mit Sperre gehört ohnehin ins Modul (§1).

---

## INF-082 · JLCPCB über die API anbinden

**Typ:** `VORSCHLAG` · **Status:** `OPEN` — 2026-10-21.

> *«habe jetzt jlc api key»*

- **Lesart (INFERRED):** JLCPCB-Bestellungen ins Modell bringen wie eBay ([`pakete/ebay/konzept.md`](pakete/ebay/konzept.md)).
- **Befund aus der Doku (nicht gemessen), ⚠️ korrigiert 2026-10-21:** ~~die PCB-API hat keine Bestellliste~~ — seine Konsolen-Doku nennt eine (`pageBatchInfoByOrderType`, nur Nummern); Preise kommen weiter nur aus den Details je Bestellnummer — darum ergänzt das Modul die Preise, die in den JLC-Mails fehlen, statt Bestellungen selbst zu finden.
- **Entwurf:** [`pakete/jlc/konzept.md`](pakete/jlc/konzept.md), Fragen J1–J6.

---

## INF-083 · Gemeinsame Schnittstelle für Import-Module

**Typ:** `VORSCHLAG` · **Status:** `OPEN` — 2026-10-21. Ort entschieden: [D-952](NewConcept/90-decision-log.md); Verschlüsselung: [D-951](NewConcept/90-decision-log.md); S3–S7: [D-953](NewConcept/90-decision-log.md).

> *«irgendwie sollten wir dafür einen standard etablieren um andere apis mit einzubinden gemeinsames interface»*

- **Befund (gelesen):** Tresor, Vorschlagsformat und Doppelten-Suche existieren in tax_mail und tax_ebay je einmal; JLC würde ein drittes Mal kopieren.
- **Konzept:** [`pakete/import/konzept.md`](pakete/import/konzept.md), alle Fragen entschieden; gebaut: nein.

---

## INF-084 · Stückliste: Bestell-Nr. des Bauteils als eigene Spalte

*Eingang 2026-10-21, aus [D-954](NewConcept/90-decision-log.md) (3).* Die Bestell-Nr. steht am Bauteil, die Stückliste zeigt aber nur die Felder der Position (Referenz, Part, Anzahl, Best., Hinweis). Eine Spalte aus einem Feld des **verwiesenen** Satzes kann die Tabelle heute nicht zeichnen. Offen: ob die Tabelle Felder des Ziels als Spalten bekommt (Einstellung an der Kante «Part»), oder ob die Bestell-Nr. anders erscheint. Bis dahin steht sie nur am Bauteil. *Nachtrag 2026-10-21: der Mechanismus ist seit [D-955](NewConcept/90-decision-log.md) da (`target_columns` an der Kante «Part»); offen bleibt nur, ob die Bestell-Nr. dort als Spalte erscheinen soll.*

---

## INF-085 · Fremdwährung zum Tageskurs in Euro

**Typ:** `VORSCHLAG` · **Status:** `DECIDED` — 2026-10-21, [D-966](NewConcept/90-decision-log.md) («Nur EZB»).

> *«dann müsste man mit dem tageskurs den euro betrag errechnen, das ist für mich wichtig für den wiederverkauf»* — *«das ist was generelles was wir in tax brauchen ein alleingang wäre glaube ich nicht sinnvoll»* — *«man könnte das natürlich einfach mit der paypal buchung abgleiche ... aber ... weiss nicht obd das wirklich so eine gute idee ist»*

- **Entschieden (gelesen):** [D-064](NewConcept/90-decision-log.md) «An amount is stored in its own currency; a frozen rate is stored beside it; the converted figure is derived.» [D-067](NewConcept/90-decision-log.md): eine Bezugswährung, der eingefrorene Kurs zeigt immer auf sie. [D-929](NewConcept/90-decision-log.md): ein Preis ist ein Einheitswert mit Währung als Einheit.
- **Gebaut:** nein — der Einheitswert hat Wert, Präfix, Einheit; kein Kursfeld, keine Kursquelle. [INF-070](#) (Anzeige in Besucherwährung) ist ein anderer Fall: Kurs von heute, nicht vom Kaufdatum.
- **Vorschlag (INFERRED):** der Modeller rechnet um, nicht das Modul. Module liefern Betrag + Währung + Datum, wie heute. Kursquelle: EZB-Referenzkurs, letzter Wert am oder vor dem Datum (Wochenende), im Modeller zwischengespeichert. Der Kurs wird am Wert eingefroren (D-064), der Euro-Betrag abgeleitet.
- **Offen für Stefan:** Kursquelle (EZB / tatsächlich gezahlter Euro-Betrag, z. B. PayPal-Buchung, vor EZB); welches Datum (Bestell- oder Zahlungsdatum).

## INF-086 · Material: Nummer statt Name

**Typ:** `IDEE` · **Status:** `DECIDED` ([D-967](NewConcept/90-decision-log.md)) — 2026-10-21, seine Wahl «Nummer» auf der Karte (mein erstes «nicht verfolgt» war eine Fehldeutung von «ok das passt vom konzept so»).

> *«ich frage mich ob wir als material nicht eine nummer vergeb en sollten und der link zur hardware zeigt was es ist, ist aber nur laut gedacht»*

- **Heute (gebaut, Stufe 1):** jedes Material trägt eine eigene «Bezeichnung» (z. B. «BC640») — bei einem Material mit «Bezug Ding» steht der Name damit **zweimal**: am Material und am Bauteil.
- **Für die Nummer:** keine Dublette; umbenennen am Bauteil wirkt sofort im Lager; die Anzeige holt den Namen über «Bezug Ding» (Zusammenfassung oder die Anzeige des Moduls).
- **Offen:** (a) welche Nummer — die Satz-Id gibt es schon und ist eindeutig, oder ein eigenes Schema wie «M-0001» fürs Etikett; (b) Material **ohne** Bezug (Lötzinn, Kartons) braucht dann trotzdem einen Namen — Bezeichnung nur dort.
- **Mein Vorschlag (INFERRED):** Nummer = Satz-Id, Bezeichnung nur bei Material ohne Bezug; Anzeige «Nummer · Name aus dem Bezug».

## INF-087 · Lieferereignisse als Vorgänge ohne Positionen

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1037](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, Prozesskonzept [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) LP3, LP7.

> *«ja bitte möchte die bewegungen tracken vielleicht kannst du das allemein als bewegungstabelle abliegen in die wir auch interne bewegungen schreiben ?»*

- **Vorschlag (INFERRED):** «Versendet» und «Zugestellt» werden neue Vorgangsarten; solche Vorgänge haben keine Positionen. Die Tabelle «Vorgänge» ist die eine Bewegungstabelle, keine zweite daneben.
- **Gebaut:** nein.

## INF-088 · Bestellstatus: gespeichert oder aus Vorgängen gerechnet

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1038](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) LP4.

- **Heute:** Feld «Status» (149000110134) an «Bestellungen», gesetzt vom Wareneingang des Moduls.
- **Vorschlag (INFERRED):** gespeichert lassen, nur ein Vorgang setzt es, im selben Akt; Werte «versendet» und «zugestellt» ergänzen. Rechnen bräuchte gerechnete Felder ([INF-081](#)).

## INF-089 · Umbuchung immer als Vorgang

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1039](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) LP5.

- **Heute (Konzept §4):** ganzer Posten → nur Lagerort ändern, ohne Vorgang; so wanderten am 2026-10-22 die 83 JLC-Posten nach «Platinen».
- **Vorschlag (INFERRED):** jede Umbuchung ist ein Vorgang mit −n am alten und +n an einem neuen Posten, damit die Bewegung im Verlauf steht.

## INF-090 · Teilmenge innerhalb eines Kaufs

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1040](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) LP6.

- **Entschieden:** Teil-Wareneingang über Käufe ([D-956](NewConcept/90-decision-log.md)). Offen: 30 von 50 Stück eines Kaufs.
- **Vorschlag (INFERRED):** erlauben, mit dem Feld «Eingegangen» am Kauf aus `pakete/lager/konzept.md` §3.4 (nicht gebaut).

## INF-091 · Zustellung bucht keinen Wareneingang

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1041](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) LP7.

- **Vorschlag (INFERRED):** «Zugestellt» ist eine Meldung; der Wareneingang bleibt ein Schritt im Lager-Reiter, wo die Sperren (R1) und der Lagerort-Vorschlag ([D-972](NewConcept/90-decision-log.md)) greifen.

## INF-092 · Sendungsnummer und Meldungstext am Vorgang

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1042](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) LP7.

- **Vorschlag (INFERRED):** zwei Textfelder 0..1 an «Vorgänge»; die Sendungsnummer bleibt zusätzlich an der Bestellung ([D-933](NewConcept/90-decision-log.md), 0..*).

## INF-093 · Chargen bei Platinen

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1043](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, [`pakete/lager/prozesse.md`](pakete/lager/prozesse.md) Fragen 7.

- **Sein Wunsch:** *«für platinen bräuchten wir auch chargen glaube ich gleich version 2 bestellungen andere charge»*.
- **Vorschlag (INFERRED):** Der Bestandsposten ist die Charge: ein Posten je Kauf, die Herkunft (Kauf → Bestellung, Datum) trennt zwei Bestellungen derselben Version ([D-956](NewConcept/90-decision-log.md)). Angezeigte Chargennummer = Bestellnummer; kein eigenes Feld.

## INF-094 · Versandstufen für alle Verkaufsquellen

**Typ:** `IDEE` · **Status:** `ENTSCHIEDEN` → [D-1044](NewConcept/90-decision-log.md) (31.10.) — 2026-10-23, Thread «Taxmod eBay-Modul».

- **Sein Wunsch:** *«und das später nicht nur für ebay sondern für alle aber das nur mal notieren»* — gemeint sind die Reiter Offen → Verpackt → Versendet → Empfangen der eBay-Versandseite ([D-985](NewConcept/90-decision-log.md)).
- **Offen:** wo die Stufen dann leben (Modeller statt Modul-Option) und ob sie an der Bestellung im Modell stehen ([INF-087](#), [INF-088](#)).

## INF-095 · Bestellungen und Verkäufe ein Knoten mit Richtung?

**Typ:** `FRAGE` · **Status:** `OFFEN` — 2026-10-23, Thread «Taxmod eBay-Modul».

- **Seine Worte:** *«frage mich ob bestellunge nicht das gleich wie verkäufe sind»* — *«eine sind eingehende das andre ausgehende»*.
- **Stand:** [D-933](NewConcept/90-decision-log.md) und [D-934](NewConcept/90-decision-log.md) — zwei Knoten, Verkäufe «nach dem Muster der Bestellungen». Zusammenlegen (ein Knoten, Feld «Richtung» ein/aus, Positionen gemeinsam) berührt Eingang ([D-979](NewConcept/90-decision-log.md)), Lager ([D-957](NewConcept/90-decision-log.md)) und [INF-094](#inf-094--versandstufen-für-alle-verkaufsquellen).
- **Nachtrag, sein Wort:** *«dann könnten wir für beides eine maske machen der benutzer wählt ob eingehend oder ausgehen oder beide .. (keine einschränkung»* — eine Maske/Liste für beide Richtungen, Filter «eingehend / ausgehend / beide», ohne Einschränkung.

## INF-096 · Material und Bezug: zwei Dinge für dasselbe?

**Typ:** `FRAGE` · **Status:** `TEILWEISE ENTSCHIEDEN` ([D-995](NewConcept/90-decision-log.md): das Ding ist das Material) — 2026-10-27, Thread «Taxmod Stock – Lagermodul».

- **Seine Worte:** *«wir sollten die position nicht als material übernehmen ... wir müssen mal über diese zweifaltige konzept nachdenken lager material und Bezug»*.
- **Anlass:** Die eBay-Sammelbuchung vom 27.10. hat für jeden Kauf ohne Material ein neues Material angelegt; ohne «Modell» trug es die Kaufbezeichnung als Namen. Bei 37 Konvoluten ergab das «Materialien» wie *«1 x Intel CPU, 4 x Memory, 4 x … Maus»* (sein Wort: *«ist doch kein material ist eine zusammenstellung»*); sie wurden zurückgenommen.
- **Stand:** [D-967](NewConcept/90-decision-log.md) — ein Material trägt eine Nummer, was es ist, sagt «Bezug»; eine eigene Bezeichnung nur ohne Bezug. [D-988](NewConcept/90-decision-log.md) — angezeigt wird der Name aus dem Bezug. Ein Material ohne Bezug, benannt nach der Kaufposition, ist nach beiden zulässig.
- **Offen:** Braucht es das Material als eigenen Satz neben dem Bezug (Ding unter `Model`), oder zeigt der Bestandsposten direkt auf das Ding? Was geschieht mit einem Kauf, dessen Ding es im Modell noch nicht gibt?
- **Nachtrag, sein Wort (2026-10-27):** *«ja gute idee ich würde später aber gerne den bezug das ding vom den lagereinstellungen trennen weil die nichts oder selten was im beitrag zu tun haben. damit kommen wir zu sichten wir haben das ding, wir haben die präsentations sicht mit den daten wir haben die lager sicht mit den einstellungen fürs lager und wir haben auch noch den bestand dazu alles sind drei unterschideliche facetten der gleichen sache»* — Antwort auf den Vorschlag, den Bestandsposten direkt auf das Ding zeigen zu lassen. Skizze: https://claude.ai/artifact/8YhuraFeFxnEgebA4rsPka
- **Nachtrag, sein Wort (2026-10-27):** *«veilleicht haben wir später auch noch einen verkaufsansicht oder so mit vk preis»* — eine vierte Sicht «Verkauf» (VK-Preis), in der Skizze als «später» eingetragen.
- **Nachtrag, sein Wort (2026-10-27):** *«OK die präsentation sind die technischen daten. einkauf mit lieferanten usw hätte man noch, Das material als kopf mit all den möglichen daten . wenn ich das material öffne kann ich mir die sichten anzeigen lassen, aber es kann auch sinnvoll sein im web zwei zu mixen also präsentation/technische daten und bestand für bom zum beispiel»* — Sichten: technische Daten, Einkauf (Lieferanten), Lager, Bestand, Verkauf; das Material ist der Kopf; im Web lassen sich Sichten mischen (z. B. technische Daten + Bestand in einer Stückliste).
- **Nachtrag, sein Wort (2026-10-27):** *«Kopfdaten vom material sind materilnumm und beschreibung das ist das minimum für den we»* — der Kopf hat Materialnummer und Beschreibung; mehr braucht ein Wareneingang nicht. ⚠️ Weicht von [D-967](NewConcept/90-decision-log.md) ab (*«Eine eigene Bezeichnung hat nur ein Material ohne Bezug»*): hier hat jedes Material eine Beschreibung.
- **Nachtrag, sein Wort (2026-10-27):** *«nummer ist wie gehabt die id»* — die Materialnummer bleibt die Satz-Id (wie [D-967](NewConcept/90-decision-log.md)).
- **Probe gegen den Bestand (2026-10-27, gemessen, nicht entschieden):** Vorschlag Kopf = Nummer, Beschreibung, Titelbild, Hersteller + Teilenummer. Je Lagerort zwei bis drei echte Materialien geprüft:
  - *Bauteile* (98, 76 mit Bezug; z. B. 43124 → BC640): Kopf passt; Hersteller + Teilenummer sind eindeutig.
  - *Platinen* (81, 5 mit Bezug; z. B. 43193 «Leiterplatte 1541II_PowerAdapter»): «Teilenummer» ist das eigene Projekt plus Revision; die Revision gehört in den Kopf, sonst sind V1 und V2 dasselbe Material.
  - *PC-Teile* (200, 6 mit Bezug; z. B. 44292 «ISA 8-bit Floppy Multi-I/O Controller»): Gebrauchtware oft ohne Hersteller/Teilenummer; Kopf trägt nur die Beschreibung. Konvolute sind kein Material (siehe Anlass).
  - *Verbrauchsmaterial* (10, kein Bezug; z. B. 43952 Kontaktspray Kontakt 60, 44741 Disketten DD 15 Stück): keine technische Sicht nötig; dafür fehlt im Kopf die **Mengeneinheit** (ml, Stück, Packung).
  - *Software* (10, kein Bezug; z. B. 44247 Windows 95 mit Lizenzkey): Lizenzschlüssel gilt je Exemplar, nicht je Material; gehört zum Posten, nicht zu einer Sicht.
  - *Werkstatt/Geräte* (7, kein Bezug; z. B. 44407 Toshiba TV/DVD): Seriennummer je Exemplar, wie Software.
  - **Befund:** Kopf hält überall; offen bleiben Mengeneinheit (Kopf oder Lager-Sicht?), Revision bei Platinen und Merkmale je Exemplar (Lizenzkey, Seriennummer) am Posten.
- **Nachtrag, sein Wort (2026-10-27):** *«sollten wir gruppen einfügen Gruppe a lager nach ein oder wir von dem bestellt ... weiss nicht ist nur eine ungare idee»* — Gruppen nach Beschaffungsart: Lagerware (liegt auf Lager) gegenüber Bestellware (wird bei Bedarf bestellt). Gehörte in die Lager-Sicht; noch nicht entschieden.
- **Nachtrag, sein Wort (2026-10-27):** *«gute frage wir haben eine base unit die sagt in was das meterial gemessen wir und einen messeinheit. bei den gruppen bin ich mir noch nicht sicher. auch glaube ich das das wass wir gerade machen unser gruppierungen im tax kaputt macht oder nutzlose»* — zwei Einheiten am Material: Basiseinheit (worin es gezählt wird) und Messeinheit; Einheiten sind schon ein Zweig des Modells ([D-039](NewConcept/90-decision-log.md)), gebaut am Material: nein. Gruppen offen. **Neue Sorge:** Der Material-Kopf könnte die Gruppierung im Taxonomie-Baum entwerten — ein Material ohne Bezug hängt an keiner Gruppe des Baums.
- **Nachtrag, sein Wort (2026-10-27):** *«die hierarchie darstellung macht teile vergleichbar, oder wir nehmen doch das ding als material»* — zweite Möglichkeit: kein eigener Material-Satz; das Ding im Baum ist das Material, die Sichten (Einkauf, Lager, Bestand, Verkauf) hängen als eigene Sätze daran. Folge: Für jeden Wareneingang ohne passendes Ding wird zuerst ein Ding im Baum angelegt (notfalls als Blatt unter einer groben Gruppe).
- **Probe «Ding = Material» (2026-10-27, durchgespielt, nicht entschieden):** dieselben Materialien wie oben.
  - *Bauteile:* BC640 → Ding 43101 ist schon da, Posten zeigt direkt darauf. Ohne Ding (Cliff-Einbaukupplung, AKL-Klemme): Blatt unter der Steckverbinder-Gruppe anlegen.
  - *Platinen:* Projekt = Ding, Revision = Kind-Ding; der Baum bildet V1/V2 von selbst ab.
  - *PC-Teile:* ISA Multi-I/O ohne genaues Modell → grobes Ding «ISA Floppy Multi-I/O Controller»; wird das Modell bekannt, wandern die Posten zum genaueren Kind. AMD K6-2 350 → Ding im CPU-Zweig.
  - *Verbrauch:* Kontaktspray, Diskette DD = Dinge; Basiseinheit am Ding (Stück, ml); «15 Stück» ist die Menge des Postens, die Packung gehört in den Einkauf.
  - *Software / Werkstatt:* Warlords II, Windows 95, Toshiba TV/DVD = Dinge; Lizenzkey und Seriennummer am Posten.
  - **Befund:** Trägt überall. Kosten: rund 319 neue Blätter im Baum, viele grob; der Baum braucht Klassen mit wenig Feldern (Verbrauch, Software, Werkzeug). Zustand (neu, gebraucht, defekt) gehört an den Posten. Ein Konvolut wird beim Wareneingang auf mehrere Dinge geteilt; das passt.
- **Nachtrag, sein Wort (2026-10-27):** *«ok gibt es dennoch infos die aktuell im ding stehen die eigentlich in eine der kategorien gehören»* — gemessen am Live-Modell (read-node 402, 3634, 149000109995, 149000108212):
  - **Einkauf:** Bauteile tragen «Bestell-Nr.» (Lieferanten-Artikelnummer, 0..*) am Ding. «Preisangaben» ist schon ein eigener Zweig (Modell/Bauteil, Lieferant, Plattform, Art, Preis je Stück) — der Sache nach bereits eine Einkaufs-Sicht.
  - **Lager:** Bauteile tragen «Einsatz» am Ding; in der Skizze steht «Verwendung» unter Lager — Zuordnung offen.
  - **Bestand, doppelt:** «Exemplare» (Modell 1..1, Seriennummer, Zustand, BIOS, Datecode, Eingebaut in; 72 Sätze) beschreibt dasselbe Stück wie der Lager-Posten. Zwei Stellen für ein Exemplar.
  - Bleibt am Ding: Bezeichnung, Beschreibung, Bilder, Quellen, Herkunft, Bauform, Hersteller, Serie, Teilenummer, Alternative Bezeichnungen, Kompatibilität.
- **Nachtrag (2026-10-27):** Technische Daten bleiben am Ding und erben im Baum; nur gruppenunabhängige Sichten sind eigene Knoten — entschieden als [D-996](NewConcept/90-decision-log.md).
- **Nachtrag, sein Wort (2026-10-27), GUI:** *«finde die idee mit liste -> einzelansicht gut bin mir aber nicht sicher mit dem anwählen der sicht, könnten man auch gesamt öffnen und tabs für die jeweilige sicht kopf bleibt gleich»* — Liste (gemeinsames Tabellen-Template) → Klick öffnet das ganze Ding; Kopf fest, Sichten als Tabs. Eingabe und Massenansicht noch offen.

## INF-097 · Ein eigenes Menü für die Cockpits?

**Typ:** `IDEE` · **Status:** `DECIDED` ([D-1004](NewConcept/90-decision-log.md)) — 2026-10-28, Thread «Wareneingangs-Cockpit im Taxmod bauen».

- **Sein Wort:** *«Ich weiß nicht, ob wir später vielleicht ein eigenes Menü erstellen sollen, das immer verfügbar ist für diese Module. Das sollten wir uns dann noch mal überlegen.»*
- **Heute:** eBay-Versand und Wareneingang ([D-1001](NewConcept/90-decision-log.md)) sind Seiten unter dem Taxmod-Menü.
- **Vorschlag (INFERRED):** ein Menüpunkt «Cockpits» (oder Einträge in der Admin-Leiste oben, auf jeder Seite erreichbar) mit Versand, Wareneingang und später weiteren Abläufen; Modell, Lager und Konfiguration bleiben unter Taxmod. Siehe [`pakete/lager/cockpit-wareneingang.md`](pakete/lager/cockpit-wareneingang.md) WC6.


## INF-098 · Alte Bestellungen im Wareneingangs-Cockpit: Stichtag und Archiv

**Typ:** `FRAGE` · **Status:** `DECIDED` ([D-1008](NewConcept/90-decision-log.md)) — 2026-10-28, Thread «Wareneingangs-Cockpit im Taxmod bauen».

- **Anlass:** Die Amazon-Historie (2004–2026, über 1000 Bestellungen, tax_mail 0.5.x) kommt ohne «Eingegangen am» ins Modell und stünde damit ganz unter «Bestellt»/«Versendet», jede überfällig ([D-1001](NewConcept/90-decision-log.md) WC2/WC4).
- **Gebaut, Entscheidung offen:** Stichtag «Wareneingang ab» (wp_tax_stock, Vorgabe 2026-10-01, INFERRED): ältere, nicht eingebuchte Bestellungen stehen nur unter «Alle». Seine Wahl zwischen Stichtag, Altersgrenze und Verwerfen im Eingang steht aus.
- **Sein Wort (2026-10-28 19:31), zu den eingebuchten:** *«irgendwann haben wir wahrscheinlich 100 Millionen, 1000 da, vielleicht sollten wir dann noch einen Status archiviert schaffen oder so. Indem wir das dann verschieben könnten, wenn wir es nicht mehr brauchen.»*
- **Offen:** ob «archiviert» ein Wert des Bestellstatus wird (dann von Hand oder per Sammelaktion gesetzt) oder aus Daten folgt (z. B. eingebucht und älter als N Tage); und ob Stichtag und Archiv dasselbe Werkzeug sind.


## INF-099 · Material im Wareneingang: Wähler, Baum und Anlegen

**Typ:** `FRAGE` · **Status:** `OPEN` (Anlegen), Baum `DECIDED` — 2026-10-28, Thread «Taxmod Stock – Lagermodul».

- **Sein Wort (21:48):** *«eigentlich haben wir doch den tax chooser in dem man suchen kann entweder über baum oder text das wäre hier doch das richtige das mit dem anlegen ist glaube ich noch nicht zuende gedacht»*
- **Gebaut (wp_tax_stock 0.3.5):** die Wareneingangszeile zeigt den Satzwähler des Modellers (Wort mit Mülleimer oder Suchfeld), vorbelegt mit dem «Modell» des Kaufs; die Suche läuft nur über die Gruppen der Dinge, nicht über den Ast «Stock». «Neu anlegen» steht nicht mehr in der Zeile.
- **Baum — entschieden ([D-1011](NewConcept/90-decision-log.md)):** seine Kartenwahl «Erst Text, dann Baum»; der Baum lädt Knoten und Sätze erst beim Öffnen.
- **Offen 2 — Anlegen:** wo und wie ein fehlendes Material beim Wareneingang angelegt wird (im Wähler am Knoten, wie das «+» des Satzdialogs D-792, oder als eigener Schritt), ist nach seinem Wort «noch nicht zuende gedacht».
- **Nachtrag, sein Wort (2026-10-29):** *«wo ich jetzt unsicher bin das ist lötpaste eines bestimmten herstellers den hersteller hatten wir aber ausgeklammert. irgendwie brauchen wir im we einen wizzard der unterstützt wenn ein material nicht existierent»* — Anlegen als geführter Ablauf (Assistent) im Wareneingang. Mein Vorschlag, nicht entschieden: (1) Gruppe im Baum wählen, (2) technische Daten der Gruppe ausfüllen, Bezeichnung daraus, (3) Basiseinheit ([D-1019](NewConcept/90-decision-log.md)), (4) Bezugsquelle aus dem Kauf vorbelegt: Händler, Artikelnummer, Packungsinhalt; Hersteller und seine Nummer als zweite Zeile ([D-1018](NewConcept/90-decision-log.md)). Ob ein Markenprodukt (Lötpaste eines Herstellers) eine Sorte mit Hersteller als Bezugsquelle ist oder ein eigenes Material, entscheidet wie bei [D-971](NewConcept/90-decision-log.md) die Austauschbarkeit.

---

## INF-100 · Bestellnummer gehört zu einem Händler oder Hersteller

**Typ:** `FRAGE` · **Status:** `DECIDED` — 2026-10-28, [D-1013](NewConcept/90-decision-log.md) («Lagersicht»).

- **Sein Wort (23:13):** *«bestellnummer gehört doch eigentlich immer zu nem händler oder hersteller»*
- **Entschieden (gelesen):** [D-954](NewConcept/90-decision-log.md) (3): *«Die Bezugsquelle (Mouser-Nummer usw.) ist ein eigenes Feld «Bestell-Nr.» an den Bauteilen»* — ein Feld ohne Angabe, wessen Nummer es ist. [D-779](NewConcept/90-decision-log.md): wer herstellt und unter welcher Nummer man kauft, gehört in den kaufmännischen Teil. [D-933](NewConcept/90-decision-log.md): der Kauf trägt die Artikelnummer, die Bestellung den Händler.
- **Vorschlag (INFERRED):** «Bestell-Nr.» wird eine Zusammensetzung «Bezugsquelle» (0..*): Organisation (Händler oder Hersteller) + Nummer. Ein Bauteil kann so eine Herstellernummer und mehrere Händlernummern haben.
- **Offen:** ob die Bezugsquelle am Bauteil steht oder als Lagersicht ([D-995](NewConcept/90-decision-log.md)) daneben; wie die vorhandenen Bestell-Nr.-Werte ihre Organisation bekommen.

## INF-101 · Bezugskosten am Kauf statt gespeichertem Einstandspreis (2026-10-29)

- **Sein Wort:** *«ich hätte erwartet, dass du die Lieferkosten und Steuern anteilig als Feld da hast und daraus dann ja doch dann den Einstandspreis berechnest. Das wäre so mein Ansatz.»* — und *«Nee, nicht bauen»*.
- **Entschieden (gelesen):** [D-933](NewConcept/90-decision-log.md): «Einstandspreis je Stück» wird **gespeichert**, «weil der Anteil am Versand bei mehreren Positionen sich nicht zurückrechnen lässt».
- **Vorschlag (INFERRED):** am Kauf «Versand anteilig» und «Zoll/Gebühren anteilig» speichern; der Einstandspreis wird daraus gerechnet (Stückpreis + Anteile ÷ Anzahl) statt gespeichert — kein doppelter Fakt.
- **Sein Wort dazu:** *«den Einstandspreis kannst du ja trotzdem errechnen, weil 0 plus irgendwas ergibt ja irgendwas»* — alte Käufe mit eingerechnetem Versand bekommen Anteil 0, ihr Einstandspreis ist dann der Stückpreis, wie heute.
- **Rechenfelder im Konzept (gelesen):** [D-130](NewConcept/90-decision-log.md) (Formel als Baum, `+ − × ÷`, Aggregate), [D-140](NewConcept/90-decision-log.md), [`60-calculation.md`](NewConcept/60-calculation.md) — alter Stand (D-568); offen als INF-081. Dies ist ein zweiter Fall ausserhalb des Lagers, den INF-081 als Auslöser nennt.
- **Entschieden:** [D-1022](NewConcept/90-decision-log.md) — Rechenfeld gebaut (0.1.91), Formel Preis je Stück + Anteile ÷ Anzahl; der Eingang schreibt die Anteile. ⚠️ *Abweichung vom Vorschlag oben: alte Käufe bekommen nicht Anteil 0, sondern den Anteil, der ihren gespeicherten Einstandspreis wieder ergibt (357 Käufe) — sonst hätte sich ihr Einstandspreis geändert.*
- **Offen:** tax_stock schreibt beim Aufteilen eines Konvoluts den Einstandspreis des ersten Teils selbst — das überschreibt jetzt die Rechnung; dort entfällt der Schritt.

## INF-102 · Einkauf: Bestellungen anlegen und nachbestellen (2026-10-30)

**Typ:** `FRAGE` · **Status:** `DECIDED` — 2026-10-30, [D-1027](NewConcept/90-decision-log.md) («alle 6 so wie du es vorgeschalgen hast»).

- **Sein Wort:** *«es geht darum bestellungen zu erstellen»* — *«also selbst zu bestellen»* — *«lass uns das erstmal designen … auch wäre bei jedem material ein button nachbestellen nett, da drücke ich dann drauf und kann das einer offnen bestellung hinzufügen oder eine neue bestelllung anlegen»*
- **Sein Wort (19:18):** *«Das soll eher so, ja, Bedarf sein, … das soll noch nicht feststehen, von wem ich das bestelle»* — *«so kann man zum Beispiel alle Teile von einem Projekt zusammenbestellen, aber bei unterschiedlichen Lieferanten»*
- **Entschieden (gelesen):** [`pakete/lager/konzept.md`](pakete/lager/konzept.md) §3.4 — *«ein Bestellvorschlag ist eine Bestellung «Entwurf»»*; §3.2 Mindestbestand — *«darunter «nachbestellen»»*; [D-1013](NewConcept/90-decision-log.md) Bezugsquelle = Firma + Nummer; [D-958](NewConcept/90-decision-log.md) Mindestbestand in Stufe 4.
- **Entwurf (INFERRED):** [`pakete/lager/einkauf.md`](pakete/lager/einkauf.md) — drei Schritte: Bedarf ohne Händler (Knopf «Nachbestellen» am Material, später Stückliste) → Bezugsquelle je Position wählen → je Händler bestellen; Bedarf bleibt Klammer über mehrere Händler-Bestellungen; Seite «Einkauf»; Fragen E1–E6.
- **gebaut:** E1–E5 ja (wp_tax_stock 0.4.0), E6 (Mouser-API) zum Schluss.

## INF-103 · Lagerplatz-Etiketten drucken (2026-11-01)

**Typ:** `IDEE` · **Status:** `OFFEN`

> *«weiss mir noch eingefallen ist lagerplatz etiketten drucken nimm das nochmal als punkt auf»*

- **Heute:** Lagerorte sind ein Baum (D-1059), mit Pfad «Obergeschoss › Box BT2PS2»; gedruckt wird nichts. Den 62-mm-Druck auf dem Brother QL-810W gibt es schon für Versandlabels (eBay-Modul, pdf.js).
- **Offen für Stefan:** was auf dem Etikett steht (Pfad, Kurzname, Projekt, QR mit Link auf den Lagerort) und ob Material-Etiketten (INF-086) dazugehören.

## INF-104 · Materialart als Eigenschaft quer zum Baum (2026-11-03)

**Typ:** `IDEE` · **Status:** `OFFEN` — aufnehmen, nicht bauen.

> *«es gibt bauteile, bautgruppen und fertigprodukte ? kannst du mal schauen wie die normal aufgeteit werden»* — auf den Vorschlag (Feld «Materialart» als Auswahl am Material): *«ja das kannst du mal aufnehmen aber nicht bauen.»*

- **Üblich (Allgemeinwissen, z. B. SAP-Materialarten, INFERRED):** nach Fertigungsstufe Einzelteil/Bauteil · Baugruppe (Halbfabrikat) · Fertigprodukt; nach Herkunft Rohstoff/Hilfsstoff · Handelsware · Ersatzteil · Verpackung · Betriebsmittel.
- **Kern:** die Stufe ist eine Eigenschaft der Verwendung, kein Ast — dasselbe ESP32-Modul ist gekauft Bauteil, auf einer eigenen Platine Teil einer Baugruppe.
- **Offen:** ob das ein Feld am Material wird, welche Werte, und wie es zur Umordnung des Materialbaums steht (Gespräch vom 2026-11-03).
- **Nachtrag, sein Wort (2026-11-03):** *«weeiterhin haben wir parallel dazu weitere ansichten»* — die Sichten stehen neben dem Baum ([D-996](NewConcept/90-decision-log.md): *«Eigene Knoten sind nur die Sichten, deren Felder für alle Gruppen gleich sind»*); eine Umordnung des Materialbaums betrifft nur das Ding mit seinen technischen Daten. Offen: ob die Materialart am Kopf oder in einer Sicht (Lager/Einkauf) steht.

## INF-105 · Herkunft an jedem Knoten überdenken (2026-11-03)

**Typ:** `FRAGE` · **Status:** `OFFEN`

> *«das mit der herkunft überall müssen wir nochmal überdenken»*

- **Heute (gelesen, live 2026-11-03):** «Quellen», «Herkunft» und «Herkunftshinweis» sind an der Wurzel 402 erklärt und erscheinen dadurch an jedem Knoten, auch an Lagerorten und Lager-Sichten, wo sie nichts bedeuten.
- **Offen für Stefan:** wo Herkunft gebraucht wird (Material, Import-Sätze?) und ob die drei Felder von 402 an diese Knoten wandern.

## INF-106 · Materialliste: erst suchen, dann zeigen (2026-11-03)

**Typ:** `IDEE` · **Status:** `OFFEN` — ausdrücklich nicht heute.

> *«ach würde ich vorschlagen bei material nicht immer alle zu laden erst suchen dann zeigen massen ansicht natürlich immer noch ihren wert sollten das nochmal genauer durchdenken aber nicht heute»*

- **Heute:** die Materialliste lädt alle Materialien (510) und blättert seitenweise.
- **Offen für Stefan:** leere Liste bis zur Suche oder zum Filter, und wann die Massenansicht (alle) trotzdem gezeigt wird.

## INF-107 · RFID/NFC-Tags an Platz und Material; Drucker mit Thermotransfer (2026-11-04)

**Typ:** `IDEE` · **Status:** `OFFEN`

> *«ok hast du ander vorschläge für drucker die auch cups können auch wäre thermo trasfer nett aber optional und ich denke über rfid nach»*, dann *«im grunde könnten wir einfach die id des tags einmal lesen oder wenn wir lesen könne wir auch schreiben. Id hinterlegen hinter platz,material ... oder beschreiben wenn wir schon lesen»*, dann *«ja nimm das mal mit auf und ich schaue mir die drucker an»*.

- **Heute:** Etiketten mit Klartext und QR ([D-1032](NewConcept/90-decision-log.md)), Druck über CUPS ([D-1113](NewConcept/90-decision-log.md)). Kein Tag, kein Feld für eine Tag-ID.
- **Vorschlag (nicht entschieden):** NFC-Sticker (NTAG213/215) zuerst: beschrieben mit demselben Inhalt wie der QR, die Tag-ID optional am Platz bzw. Material hinterlegt. UHF-RFID erst, wenn Inventur im Vorbeigehen gewünscht ist; dafür ein USB-Leser/-Schreiber, kein RFID-Drucker.
- **Drucker:** Stefan sieht sich CUPS-fähige Drucker mit Thermotransfer an (TSC TE200/TE210, Godex G500, Zebra ZD421t; RFID-Druck nur Zebra …R, und der Chip wird nicht über CUPS, sondern roh per ZPL beschrieben).
- **Nachtrag 2026-11-04:** *«es geht mir nicht ums Beschreiben, sondern es geht darum, dass der Chip schon in dem Etikett ist. Und da gibt es, glaube ich, keine DK-Rollen für»* — also Etikettenrollen mit eingebettetem Chip (Inlay), deren ID gelesen und hinterlegt wird. Ungeprüft: für DK keine bekannt; generische Thermorollen mit NFC-Inlay gibt es für 4-Zoll-Drucker (z. B. iDPRT iD880).
- **Seine Richtung 2026-11-04:** QL-Drucker behalten, NFC-Sticker (NTAG213) aufs Etikett oder dahinter — *«Okay, die letzte Lösung jetzt dann. Muss mal gucken, was die kosten.»* Noch kein Beschluss.
- **Offen für Stefan:** NFC oder UHF; nur ID lesen oder auch beschreiben; an welchen Knoten das Feld sitzt; welcher Drucker.

## INF-108 · Kennzahlen-Kacheln: welche, wo, mit welchen Schwellen (2026-11-04)

**Typ:** `IDEE` · **Status:** `OFFEN`

> *«da sollte man überlegen, was man in so eine Teils reinmachen kann und was vielleicht noch sinnvoll ist, so ein Lagerdurchsatz oder Eingangsstatistik über die Monate und all sowas. Vielleicht könnte sich damit ja mal ein Thread beschäftigen, was so interessante Kenndaten sind, auch für das Cockpit dann.»*

- **Heute:** Einheitliche Kachel und die Zusatzfunktion «Kennzahl» am Knoten ([D-1149](NewConcept/90-decision-log.md)); das Cockpit zeigt alle gewählten Kennzahlen. Gewählt ist noch keine.
- **Vorschlag (nicht entschieden):** die Liste in [`pakete/kacheln/konzept.md`](pakete/kacheln/konzept.md) §4 — Wareneingänge, Verbrauch, Bestellungen und Ausgaben je Monat als Startkennzahlen; Überfällig, Unter Mindestbestand, Bestandswert als Modul-Kacheln.
- **Zeitraum (2026-11-04, [D-1167](NewConcept/90-decision-log.md)):** gebaut ohne «Ausgaben je Händler», «Neues Material» und «Auffällig» aus der Skizze — offen, ob und mit welcher Regel (Ausgaben: Bestelldatum oder Eingangsdatum? Auffällig: welche Schwelle?).
- **Offen für Stefan:** welche Startkennzahlen; nur Cockpit oder auch je Bereichs-Übersicht; Schwellen/Ampeln (Design 4.20); Summen über Positionen mit dem Datum des Kopfs; Quoten und Differenzen (Defektquote, Ergebnis); Umrechnung der Währungen.

## INF-109 · Teilbare Ware: Stiftleisten, Buchsenleisten (2026-11-04) — entschieden D-1178

**Typ:** `IDEE` · **Status:** `OFFEN`

> *«diese Pins, ja, die müsste ich wahrscheinlich mal durchziehen. Das ist Stück, also das ist Einheitsware, ne? Da sind ein so ein Stück hat 40 Pins von dem Pin-Header-Geschichten. Und dafür haben wir, glaube ich, noch gar keine Abbildungsmöglichkeit. Und dann knapst man sich immer was ab. Und wenn es Buchsen sind, geht immer eine Buchse verloren.»*

- **Heute:** Ein Material hat eine Basiseinheit, die Bezugsquelle einen Packungsinhalt. Eine Leiste mit 40 Pins, von der Stücke abgebrochen werden, lässt sich so nicht abbilden. Die Stückliste bräuchte «2 × 20 Pins», das Lager zählt aber «Leisten».
- **Vorschlag (nicht entschieden):** Basiseinheit = Pin, die Leiste ist die Packung (40). Der Verbrauch wird in Pins gebucht. Bei Buchsenleisten kommt je Schnitt ein Verlust-Pin dazu, als Eigenschaft des Materials («Verlust je Schnitt»). Angebrochene Leisten sind dann einfach ein Rest in Pins.
- **2026-11-05, sein Wort:** *«pins hört sich richtig an ist aber einwenig komisch in der handabung»*. Vorschlag für die Handhabung (nicht entschieden): gezählt wird in Pins, gezeigt und eingegeben wird aber in Leisten und Rest, also «3 Leisten + 12 Pins». Der Wareneingang bucht ganze Leisten, die Stückliste nennt «2 × 20 Pins», und das Bestücken bucht die Pins plus einen Verlust-Pin je Schnitt bei Buchsen.
- **Offen für Stefan:** Reicht das Zählen in Pins? Wie viel geht beim Abbrechen verloren? Gilt das auch für andere Ware, zum Beispiel Kabel, Schrumpfschlauch oder Litze ([D-1061](NewConcept/90-decision-log.md))?

## INF-110 · Etiketten-Designer und View-Knoten für Etiketten über mehrere Sätze (2026-11-04)

**Typ:** `IDEE` · **Status:** `OFFEN`

> *«Und später können wir uns dann einfach ein Etikett praktisch zusammenbauen. Wir wählen Knoten und sagen, wo was hinkommt auf dem Etikett, irgendwie ein Designer oder so. … wenn wir mehr als ein Objekt irgendwie haben, ja, dann heißt das, wir müssen wahrscheinlich irgendeine View oder so erstellen. View-Knoten, ja. Der mehrere Objekte miteinander verheiratet und dann würden wir den Etikett wieder diesen View-Knoten geben oder so. Ist aber nur gesponnen»*.

- **Heute:** Ein Etikett ist ein Satz mit Layout-JSON; der Modeller liest die genannten Felder aus einem Satz, ein Verweis gibt das Wort des verwiesenen Satzes (eine Stufe, [D-1160](NewConcept/90-decision-log.md)).
- **Vorschlag (nicht entschieden):** Designer = Kästen auf der Etikettfläche ziehen, Feld aus dem gewählten Knoten wählen, schreibt dasselbe JSON. View-Knoten = ein Knoten, der Felder mehrerer verbundener Sätze zu einer Zeile zusammenführt; das Etikett liest dann aus ihm.
- **Offen für Stefan:** Reicht der eine Verweis-Schritt erst einmal? Wann der Designer?

## INF-111 · Verkauf als eigener Fachbereich

**Typ:** `WUNSCH` · **Status:** `OFFEN` — 2026-11-06, Thread «Verkauf im Taxmod aufbauen».

> *«ich denke wir brauchen noch einen thread der sich um den verkauf kümmert»*.

- **Heute:** Ein Verkauf ([D-934](NewConcept/90-decision-log.md)) berührt den Bestand nicht — keine Reservierung, kein Warenausgang, kein Material am verkauften Artikel; Verkäufe gibt es nur über eBay; die Versandstufen leben im eBay-Modul. [D-1044](NewConcept/90-decision-log.md) (Warenausgang als Prozess) ist nicht gebaut.
- **Konzeptentwurf:** [`pakete/verkauf/konzept.md`](pakete/verkauf/konzept.md) — Ablauf Angebot → Verkauf → Reservierung → Versendet = Warenausgang → Empfangen, eigenes Modul `wp_tax_sales`, Fragen VK1–VK7.
- **Gebaut:** nein.

## INF-113 · Materialvarianten: gleiches Material in Farben oder bestückt/unbestückt (2026-11-06) — entschieden D-1208

**Typ:** `IDEE` · **Status:** `OFFEN`, aus dem Thread zur Display-Kiste.

> *«Können wir da vielleicht sowas erfinden wie eine Variante? Ich meine, es ist das gleiche Material, nur einmal bestückt und einmal unbestückt.»* — *«Wir sehen unterschiedliche Farben, auch in Gelb und so. Deswegen würde ich eher zu einer Variante tendieren. Ich meine, wir haben ja eh schon einen Baum. Das heißt, wir könnten einfach darunter dann ja. Oder wir definieren, dass es die in verschiedenen Farben gibt und der Bestand hat dann die Farbe. Check das mal mit dem, was wir schon haben.»* — *«Dann bräuchten wir aber noch sowas wie ein Flag an den Feldern. Darf variieren und darf nicht variieren … Sonst könnte ja auch ein Unterknoten oder Untermaterial die Materialbezeichnung ändern. … Das sollten wir nochmal untersuchen.»*

- **Heute:** Jede Variante ist ein eigenes Material. Beim 0,91″-OLED 128×32 sind das 48476 (blau, Stifte), 49379 (weiß, Stifte) und 49364 (blau, ohne Stifte). Alle Felder werden dreimal gepflegt, und der Bestand je Modell ist nirgends zu sehen. Am Display hängt die eigene Auswahl «Displayfarbe» (149000110375), obwohl alle Farbfelder auf «Farben» zeigen sollen ([D-1080](NewConcept/90-decision-log.md)). Vererbung von Satz zu Satz gibt es nicht; vererbt werden nur die Felder von Knoten zu Kindknoten.
- **Was schon passt:** Die Stufen Modell → Revision ([D-853](NewConcept/90-decision-log.md)) trennen, was das Modell kann, von dem, was am Stück steht. Ein Feld der festen Art steht dabei nur am Modell, eines der wechselnden Art nur an der Revision. Das Exemplar ([D-867](NewConcept/90-decision-log.md)) trägt nur, was für ein Stück gilt.
- **Vorschlag A, Variante als eigener Satz (nicht entschieden):** Das Modell bleibt das Material mit allen festen Feldern. Eine Variante ist ein Satz, der mit «Variante von» (Aggregation 1..1) auf das Modell zeigt. Er trägt nur, was wechseln darf, nämlich Farbe ([D-1080](NewConcept/90-decision-log.md)) und Merkmale wie «Stifte bestückt» ([D-1081](NewConcept/90-decision-log.md)/[D-1112](NewConcept/90-decision-log.md)). Ob ein Feld variieren darf, entscheidet dann der Knoten, an dem es steht. Ein Flag braucht es nicht, und die Bezeichnung des Modells lässt sich an der Variante gar nicht ändern. Die Bezeichnung der Variante wird gerechnet: Modell + Farbe + Merkmale. Gelagert und gekauft wird die Variante. Das Lager zählt den Bestand je Variante und zeigt die Summe am Modell, wie der Gruppenbestand.
- **Vorschlag B, Flag am Feld (nicht entschieden):** Die Kante bekommt eine Zusatzfunktion «darf variieren». Eine Variante ist ein Satz im selben Knoten mit «Variante von», und Felder ohne Flag werden vom Modell gelesen. Das erspart einen zweiten Knoten. Dafür muss jedes Lesen, jeder Renderer und jeder Export die Satz-Vererbung auflösen.
- **Vorschlag C, Farbe am Bestandsposten (nicht entschieden):** Das Material bleibt eins, und der Posten trägt Farbe/Bestückung wie heute schon «Zustand». Das ist am billigsten. Eine Bestellung, eine Stückliste oder ein Mindestbestand je Farbe geht damit aber nicht.
- **2026-11-06, sein Gedanke:** *«ob das nicht evtl eigenschaft der charge sein könnte aber nur so ein gedanke»*. Charge = Bestandsposten, das ist Vorschlag C.
- **2026-11-06, sein Nachsatz:** *«gibt ja noch mit ohne pin, oder ander pinbelegung»*. ⚠️ *Meine Einordnung (INFERRED): Eine andere Pinbelegung ist nicht austauschbar, und eine Stückliste muss sie unterscheiden. Das spricht für A. «Stifte gelötet» lässt sich dagegen am Stück nachholen wie ein Zustand, das spricht für C am Posten. Denkbar ist beides zusammen: Farbe und Pinbelegung als Variante (A), Bestückung am Posten (C).*
- **2026-11-06, sein Wort zur Mischung:** *«hmm nee wenn gehen wir einen weg»* — also nur ein Weg, keine Mischung aus A und C.
- **2026-11-06, seine Richtung:** *«wenn ein Material Kinder hat, dann muss es auch Felder haben, die nur in den Kindern zu füllen sind. Und ob die Felder in den Kindern zu füllen sind, legen wir am Feld dann fest. … Also brauchen wir da irgendwie ein neues Flag, oder? Oder an der Connection wahrscheinlich.»* ⚠️ *Meine Einordnung (INFERRED): Das ist Vorschlag B. Das Flag sitzt als Zusatzfunktion an der Kante, so wie «Rechnen» ([D-1022](NewConcept/90-decision-log.md)), und heißt etwa «Je Variante». Ein Feld mit Flag bleibt am Modell leer und wird in jeder Variante gefüllt. Ein Feld ohne Flag wird am Modell gefüllt und ist in der Variante gesperrt, gelesen vom Modell.*
- **2026-11-06, Vorschlag D (sein Wort):** *«Wir legen das Material gleich an aber sagen, es gibt eine Variante und damit wird nach der normalen ID noch so eine Varianten-ID generiert und dann haben wir eine eigene ID ein eigenes Material aber wissen über die eigentliche Material-ID, dass die zusammengehören. Versuch das mal gegenzuprüfen.»*
  - *Gegenprüfung (INFERRED):* Das passt zu [D-995](NewConcept/90-decision-log.md): *«die Materialnummer ist die Satz-Id des Dings»*. Jede Variante bleibt ein eigenes Ding mit eigener Id, und QR (M-Präfix, [D-1032](NewConcept/90-decision-log.md)), Einkauf, Lager und Stückliste bleiben unverändert. «-1» kann deshalb nicht Teil der Id sein. Es wäre eine zweite, angezeigte Nummer «Stamm-Id-n», die aus dem Verweis «Variante von» und der Reihenfolge gerechnet wird. Angelegt wird über das vorhandene «Material kopieren» mit Haken «als Variante». Der Preis dafür: Die Felder stehen in jeder Variante noch einmal (kopiert, nicht geerbt), ändert man sie am Stamm, wandert die Änderung nicht mit. Das Lager kann den Bestand über den Verweis je Stamm summieren.
- **2026-11-06, seine Feststellung:** *«gefällt mir auch noch nicht ganz ... ich meine wir haben vererbeung auf knoten ebene und nicht auf datensatz ebene stimmts»*. Stimmt: [D-012](NewConcept/90-decision-log.md) *«Inheritance is an edge … at most one parent, no cycles»* gilt zwischen Knoten, und vererbt werden Felder, keine Werte. ⚠️ *Einordnung (INFERRED): B wäre dieselbe Erbkante eine Ebene tiefer, zwischen Sätzen, mit denselben Regeln. Das Flag an der Kante nimmt einzelne Werte von der Vererbung aus.*
- **2026-11-06, seine Frage:** *«Ist das einfach bei allen anderen ein anderes Material oder? Machen die da keine Verbindungen oder?»* Wie es andere machen (aus meinem Wissen, nicht nachgeschlagen): WooCommerce und Shopify haben ein Elternprodukt mit Variationen. Die Variation hat eine eigene Artikelnummer und einen eigenen Bestand, erbt aber die Daten des Elternprodukts. Odoo hat eine Produktvorlage mit Attributen (Farbe …) und je Kombination eine Variante. InvenTree, eine Teileverwaltung für Bastler, hat ein «Template Part» mit Varianten («variant of»), der Bestand lässt sich über alle Varianten zählen, und eine Stückliste kann Varianten zulassen. SAP vergibt meist getrennte Materialnummern oder nutzt Chargenmerkmale. Das ist C. Die meisten nutzen also B, mit Verbindung und Vererbung.
- **2026-11-06:** *«ok kopie finde ich auch doof»* — D (Kopie) fällt weg. Übrig bleiben B in der Bedienung von Woo (Kind-Satz «Variante von», Lesen mit Rückfall auf den Vater, Flag «je Variante» an der Kante) und C (Charge).
- **Offen für Stefan:** A, B oder C? Rechnet sich die Bezeichnung der Variante, oder wird sie gepflegt? Darf eine Variante ein Feld des Modells überschreiben, zum Beispiel ein eigenes Bild? Kommt «Displayfarbe» in «Farben» auf?
- **Gebaut:** nein.

## INF-114 · Standort beim Einloggen und Drucker je Standort (2026-11-08) — entschieden: D-1502

- **2026-11-08, sein Wunsch:** *«vermerke, ob ich mich oben oder unten befinde beim Einloggen. Sodass ich in meinem persönlichen Einstellungen zuweisen kann, welche Drucker oben gültig sind und welche»* [unten].
- **Offen:** Wo der Standort gewählt wird (Login, Kopfzeile), wo die Zuordnung Drucker ↔ Standort liegt (Benutzereinstellungen im Lager), was ohne Standort gilt.
- **2026-11-08, ergänzt:** Arbeitsplatz statt oben/unten, Drucker je Arbeitsplatz, Wechsel jederzeit über eine Benutzereinstellung.
- **Entwurf:** [pakete/arbeitsplatz/konzept.md](pakete/arbeitsplatz/konzept.md).
- **2026-11-20, seine Karte:** A1–A4 wie vorgeschlagen (gemeinsame Plätze, Standarddrucker am Platz, Lagerort vorsehen, je Benutzer). **Entschieden:** [D-1502](NewConcept/90-decision-log.md).
- **Gebaut:** Stufe 1 (Schritte 1–2 des Entwurfs) in Etiketten 0.0.17, Lager 0.64.156. Offen: Schritt 3 (Kopfzeile, Abfrage beim Anmelden); Lagerort als Testplatz-Vorschlag (Lager). Abschalten eines Druckers: [D-1231](NewConcept/90-decision-log.md).

## INF-115 · Posten aufteilen und zusammenbuchen, Bestands-Split (2026-11-08)

- **2026-11-08, sein Wunsch** (4,7 kΩ 0805, Ali-Posten 52891, 150 St. in zwei Magazinen): *«Da würde ich eine bei der Charge eine Split-Nummer einfügen, dass wir wissen, dass die gleiche Charge. Aber in unterschiedlicher Split und dass man die zusammenbuchen könnte wieder.»*
- **2026-11-09, seine Korrektur:** *«Ich habe bestands split fälschlicher weise als chargen split bezeichnet, bitte mal schauen und ändern»* — geteilt wird der Bestandsposten, nicht die Charge.
- **Entwurf:** [pakete/lager/aufteilen.md](pakete/lager/aufteilen.md). **Offen:** S1–S4 dort; Prüfung durch den Design-Wächter.
- **Gebaut:** nein.

## INF-116 · Kauf-Details im Wareneingang: Bestell-/Produkt-Link, Pins und Maße (2026-11-09) — entschieden: D-1249, D-1251

- **2026-11-09, sein Wunsch** (Wareneingang › Bestellung, zwei Edge-Connector-Bestellungen nicht unterscheidbar): *«um zu entscheiden ob etwas angekommen ist ist das wenig info … zum einen einen link zur aliexpress bestellung wäre nett zum andren alle informationen die schon eingeordnet werden könne, pins abmessung oder sowas … frage dich was du bräuchtest um es weiter zu prozessieren»*.
- **Richtung Architektur-Thread (09.11.):** Link-Vorlagen («Bestell-Link», «Produkt-Link» mit `{nr}`) sind Daten am Plattform-Satz im Modell, kein Code. ⚠️ *Gemessen: «Plattform» ist heute ein Textfeld an Bestellung und Kauf, es gibt keinen Plattform-Knoten mit Sätzen.*
- **2026-11-09, seine Antwort** (Pins/Maße als Felder am Kauf?): *«Vielleicht kann man der benutzer mit den zusatz infos ja schon eine warengruppe zuordnen daraus ergeben sich felder, wenn was gefunden wird auch ruhig schon eine vorschlagen, bin mir nicht sicher was zugordnet werden kann wenn der freitext mehr hergibt ist es vielleicht schon ok»* — also keine eigenen Felder am Kauf; stattdessen schon vor dem Einbuchen eine Warengruppe zuordnen (die Felder kommen aus der Gruppe), mit Vorschlag aus dem Freitext; sonst reicht ein reicherer Freitext.
- **Entschieden ([D-1251](NewConcept/90-decision-log.md)):** Material am Kauf über «Modell»/neues Material schon in «Bestellt»/«Versendet»; den Vorschlag rechnen Mail-Leser/Ali-Import. Sein Wort: *«Hört sich gut an der vorschlag»*.
- **Entschieden ([D-1249](NewConcept/90-decision-log.md)):** Link-Vorlagen am Kontakt der Firma, kein eigener Plattform-Knoten.
- **Gebaut:** Bild, volle Bezeichnung, Beschreibung, Art, Anschluss, Artikelnummer je Kauf im Bestellungsdetail (Lager, siehe Commit).

## INF-117 · «Plattform» an der Bestellung als Verweis auf den Kontakt (2026-11-09)

- **Anlass:** [D-1249](NewConcept/90-decision-log.md) legt die Link-Vorlagen an den Kontakt der Firma. ⚠️ *Gemessen: «Plattform» an der Bestellung ist ein Textfeld; das Lager findet die Firma über den gleichen Namen (Groß-/Kleinschreibung egal).*
- **Offen:** Das Textfeld zu einem Verweis auf den Kontakt umbauen (Import-Ziele, vorhandene Bestellungen umstellen). Vom Architektur-Thread vorgemerkt, nicht jetzt bauen.

## INF-118 · Kits und Sortimente: als Ganzes gekauft, als Einzelsorten gelagert (2026-11-09)

- **Anlass, sein Wort:** *«was ich mich frage ist kits bilden wir irgendwie nocch nicht richtig ab wir legen sie zwar in tütchen aber eigentlich sind sie als kits gekauft»*. Fall: AliExpress-Set 56849 / Kauf 56858 (13 Sorten × 5 Stück), im WE in 13 Posten aufgeteilt.
- **Gemessen:** kein Beschluss zu Kit/Sortiment im Decision-Log. Heute ist ein Kit ein Material mit Sortiment-Bezeichnung und leeren Werten (LED-Sortiment, 56849) plus ein beweglicher Lagerort (Tütchen) mit Einzelposten.
- **Optionen (Karte an Stefan, 09.11.):**
  1. Kit als Material mit Inhaltsliste (Material + Menge je Sorte). Bestand nur bei den Sorten; das WE löst ein Kit in seine Sorten auf; nachbestellt wird das Kit. *Empfehlung des Architektur-Threads.*
  2. Kit als eigenes Lagergut (ein Posten), Entnahme einzelner Sorten bucht aus dem Kit.
  3. Kein eigenes Ding: Tütchen + Bezug zum Kauf reicht.
- **Offen:** seine Wahl.

## INF-119 · Ware in Gebrauch: aus dem Lager genommen, aber noch Bestand (2026-11-09)

- **Anlass, sein Wort:** *«was ist mit kabeln dich ich zum gebrauch aus dem lager nehme, sind im grunde bestand aber in benutzung, sowas wie ne reservierung»*, dann *«man könnte sie umlagern in einen benutzungsbreiche ... ist aber nicht so dolle»*.
- **Gemessen:** kein Beschluss zu «in Gebrauch» im Decision-Log. Vorhanden sind Reservierung ([D-1082](NewConcept/90-decision-log.md), [D-1088](NewConcept/90-decision-log.md)), Orte und bewegliche Orte ([D-1030](NewConcept/90-decision-log.md)) und Umbuchen ([D-1233](NewConcept/90-decision-log.md)).
- **Optionen (Karte an Stefan, 09.11.):**
  1. «In Gebrauch» wie eine Reservierung: der Posten bleibt an seinem Heimatort, die Menge ist nicht verfügbar, «Zurückgelegt» hebt es auf. *Empfehlung des Architektur-Threads.*
  2. Als Verbrauch ausbuchen; eine Rückgabe ist ein neuer Zugang.
  3. Umbuchen auf einen Ort «In Benutzung» — von ihm verworfen («nicht so dolle»).
- **Seine Wahl:** «Erstmal offen lassen». Nichts wird gebaut.

## INF-120 · Unterknoten unter Steckverbinder, z. B. «DIN rund» (2026-11-10)

- **Anlass, sein Wort:** *«Haben die Dienststecker groß rund eigentlich eine Gruppe irgendwie, zu der sie zusammengehören?»*, *«Natürlich nicht nur die Stecker, auch die Buchsen dazu.»*, dann *«wir könnten später noch entscheiden, ob wir bei Steckverbinder vielleicht noch einen Unterknoten dazu machen, aber sehe ich jetzt nicht. Lassen wir erstmal weg. Behalten wir mal im Hinterkopf.»*
- **Gemessen:** alle Steckverbinder liegen flach unter `Steckverbinder` 149000104423; die Familie sagt heute der Steckertyp «DIN rund» 149000104369. Der Ali-Thread hat dazu die Serie «DIN rund (IEC 60130-9)» 68248 an 20 Sätze gesetzt — ob sie bleibt, liegt als Karte bei ihm (Steckertyp und Serie sagten dasselbe; bei JST XH wurde die Serie deshalb entfernt, [D-1286](NewConcept/90-decision-log.md)).
- **Offen:** ob ein Unterknoten je Familie kommt. Dagegen spricht, dass er dasselbe sagte wie der Steckertyp (vgl. [D-773](NewConcept/90-decision-log.md), Montageart). Nichts wird gebaut.

## INF-121 · Erbt ein Unterknoten die Zusammensetzung der Bezeichnung? (2026-11-10)

- **Anlass:** unter `Module` 149000104428 neu angelegt `Stromversorgung` 149000110433 mit drei Unterknoten; `Module` setzt seine Bezeichnung aus Typ und Hersteller zusammen, die neuen Knoten nicht — das neue Material 68369 stand ohne Bezeichnung da (gemeldet vom Ali-Thread).
- **Gemessen (Code):** eine Feldwahl `summary_fields` gilt nur an dem Knoten, an dem sie steht; `SettingsResolver::listOf()` liest keine Vorfahren. [D-888](NewConcept/90-decision-log.md) sagt «am Knoten zur Kante», nichts über Kinder.
- **Behelf (kein Beschluss):** die Liste an jedem neuen Knoten setzen (`set_list … field=Bezeichnung`), wie bei `Steckverbinder`.
- **Offen:** ob ein Unterknoten die Liste seines Vaters erbt, solange er keine eigene hat. Folge, wenn ja: jeder Unterknoten ohne eigene Liste bekäme auf einmal gerechnete Namen — vorher messen, welche. Braucht Stefans Wort.

## INF-122 · Fertigung: Vorgangsart beim Verbrauch eines Fertigungsauftrags (2026-11-13)

- **Anlass:** Der Lager-Thread meldet, dass `taxmod_stock_book_build` die Art «Verbrauch» selbst bucht und kein Blatt darunter ([D-1297](NewConcept/90-decision-log.md): Betriebsbedarf, Verlust/Schwund, Defekt/Ausschuss, Projekt, Privat). Ausschuss läuft schon über «Defekt/Ausschuss» (D-1302).
- **Entschieden:** D-1330 (Stefans Karte 13.11.): «Projekt».

## INF-123 · Stückpreis am Kauf: gespeichert oder gerechnet? (2026-11-15)

- **Anlass:** [D-1374](NewConcept/90-decision-log.md) (Kauf-Anzahl zählt Stück). Der Ali-Export-Import hatte Packungspreise als Stückpreis gespeichert; Gesamtpreis und Anzahl waren richtig.
- **Gemessen (Code):** «Preis je Stück» ist am Kauf **gespeichert**, neben «Preis gesamt» und «Anzahl» — eine doppelte Tatsache. Geschrieben vom Mail-Import (Pflichtteil), von `Purchasing` und `Bookings` im Lager; gelesen u. a. vom Wareneingang und als Ersatz für den Einstandspreis.
- **Offen:** ob der Stückpreis aus Gesamt / Anzahl gerechnet wird (dann fällt das Feld als Eingabe weg) oder gespeichert bleibt, weil Händler ihn auf den Beleg schreiben und Rundung den Gesamtpreis nicht immer trifft. Braucht Stefans Wort.

## INF-124 · Einstellungen › Lager über den Formular-Renderer? (2026-11-15)

- **Anlass:** Die Preiswarnung ([D-1375](NewConcept/90-decision-log.md)) kam als Feld in den Lager-Reiter. Der Reiter ist von Hand gebaut (`<p><label>`-Zeilen), nicht über den Formular-Renderer; das neue Feld folgt seinen Nachbarn, damit der Reiter in sich einheitlich bleibt (Architektur 15.11.).
- **Offen:** ob der ganze Reiter auf den Formular-Renderer umgestellt wird — als eigener Schritt, nicht nebenbei.

## INF-125 · Undo je Änderungsnummer ist beschlossen, aber nicht gebaut (2026-11-16)

- **Anlass:** Stefan will keine Sicherung je Änderung mehr, nur eine nächtliche ([D-1407](NewConcept/90-decision-log.md)); was über die eigenen Werkzeuge geändert wird, soll rückgängig machbar sein: *«Und wenn wir da noch Lücken haben, dann müssen wir unsere Tool verbessern.»*
- **Beschlossen:** [D-172](NewConcept/90-decision-log.md) (Undo als neuer Schritt nach vorn), [D-348](NewConcept/90-decision-log.md)/[D-470](NewConcept/90-decision-log.md) (ein Akt = eine Änderungsnummer).
- **Gemessen (Code, 0.2.118):** gebaut: nein — es gibt keine Rücknahme eines Akts über seine Nummer. Die `*_history`-Tabellen halten jede alte Zeile; aus dem Papierkorb holt man Knoten zurück (`trash_node`). Für `remove_record`, `remove_field`, `merge_field` und jede Wertänderung gibt es keinen Weg zurück ausser von Hand aus den Schatten oder aus der Nachtsicherung.
- **Entschieden:** [D-1410](NewConcept/90-decision-log.md) — Undo je Änderungsnummer über `undo_act`, für alle Ops von apply und write-data (gebaut 0.2.121).
- **Gebaut:** Seite «Changes» mit «Undo» je Zeile und in der Sammelauswahl. **Offen:** `labels_history`.


## INF-126 · Scrollstand beim Wechsel auf eine andere Seite (2026-11-16)

- **Anlass:** Stefan sah die Platzansicht im Lager als «leere graue Seite»: *«sie ist nicht grau keine fehlermeldung er scrollt nur ganz nach unten»*. `assets/admin.js` stellt den gemerkten Scrollstand der vorigen Seite wieder her («stay», [D-807](NewConcept/90-decision-log.md)); ist die neue Seite kürzer, klemmt der Browser ans Seitenende.
- **Behoben im Lager:** 0.64.107 hängt an den Link des Platzbaums einen Anker; ein Anker geht vor ([D-788](NewConcept/90-decision-log.md)).
- **Offen:** ob der Modeller den Scrollstand nur noch auf derselben Ansicht wiederherstellt (dann braucht kein Modul mehr einen Anker). D-807 «stay» gilt für Baumklicks bewusst; die Grenze «dieselbe Ansicht» ist noch nicht beschlossen.

## INF-127 · Migration nur über wp-admin, REST/MCP gesperrt bis dahin (2026-11-16)

- **Anlass:** Nach dem Einspielen von 0.2.122 (Schema 58 → 59) lehnten REST- und MCP-Zugriffe ab («schema 58, expected 59, open wp-admin once»), bis ein Aufruf über admin_init die Migration lief (WP-Upload, 16.11. 20:57).
- **Offen:** ob die Migration auch beim ersten REST- oder Ability-Aufruf laufen soll. Dazu kommt: debug.log auf dem Server wird seit 21.07. nicht mehr geschrieben, Fehler lassen sich dort nicht belegen.

## INF-128 · Ein Prüfbericht je Posten oder mehrere Prüf-Sätze? (2026-11-17)

- **Anlass:** Für den Schritt «Test» der Fertigung ([D-1419](NewConcept/90-decision-log.md)) schreibt das Lager 0.64.110 ([D-1420](NewConcept/90-decision-log.md)) das Ergebnis in den vorhandenen Prüfbericht am Posten, einer je Posten, den Verlauf geben die Änderungsnummern.
- **Beschlossen war:** [D-1304](NewConcept/90-decision-log.md) «Ein Test ist ein eigener Satz (Prüfprotokoll), mehrere je Posten». Gebaut ist seit [D-1342](NewConcept/90-decision-log.md) einer je Posten.
- **Offen:** ob ein erneuter Test (nach Reparatur) einen eigenen Satz bekommt (Modelländerung) oder ob der Verlauf über die Änderungsnummern reicht. Bis dahin gilt der gebaute Stand.

## INF-129 · Modeller-Oberfläche ohne deutsche Übersetzung (2026-11-17)

- **Anlass:** Stefan sieht in der Fertigung englische Knöpfe der gemeinsamen Bausteine («Run bulk action», «Cancel»). Der Modeller schreibt seine Texte englisch über die Textdomain `taxmod`, eine Übersetzungsdatei (.po/.mo) gibt es im Repository nicht. Die Module schreiben ihre Texte direkt deutsch.
- **Offen:** ob der Modeller eine deutsche Übersetzungsdatei bekommt (und wer sie pflegt) oder ob die Ausgangssprache wechselt. Bis dahin bleibt es, wie es ist; kein Modul übersetzt Modeller-Texte selbst.

## INF-130 · Änderungsbuch und Verlaufstabellen wachsen ohne Grenze (2026-11-17)

- **Anlass:** Prüfung vom 17.11. (`review-fable-2026-11-17.md`, DB2): `changelog` und alle `*_history`-Tabellen werden nie aufgeräumt; jeder Eintrag trägt Vorher und Nachher als `mediumtext`. Das ist für Undo gewollt ([D-1410](NewConcept/90-decision-log.md)), verlängert aber jede Nachtsicherung und jeden Restore.
- **Offen (Frage an Stefan):** ob es eine Aufbewahrungsregel geben soll, z. B. Vorher/Nachher nach n Monaten leeren und nur die letzten n Akte rücknehmbar halten. Bis dahin bleibt alles stehen.

## INF-131 · Textsuche in Sätzen ist ein voller Durchlauf (2026-11-17)

- **Anlass:** Prüfung vom 17.11. (DB6): `value_text LIKE '%…%'` je Bedingung liest alle Werte. Bei heutiger Grösse (rund 18 500 Sätze) unauffällig.
- **Offen:** ab welcher Grösse ein Volltextindex oder eine eigene Suchspalte nötig wird. Nur vorgemerkt, nichts gebaut.

## INF-132 · Ausschuss im Teilepreis der Fertigung? (2026-11-17)

- **Anlass:** Die Kalkulation beim «Fertigung abschließen» ([D-1425](NewConcept/90-decision-log.md)) bildet den Teilepreis aus den verbrauchten Teilen. Die Spalte «Ausschuss» der Bestückung bucht zusätzlich verlorene Teile aus.
- **Offen:** ob der Ausschuss in den Preis der fertigen Platinen eingeht (echte Kosten) oder getrennt bleibt. Bis zur Antwort: nicht eingerechnet, in der Aufschlüsselung als eigene Zeile «Ausschuss (nicht eingerechnet)» gezeigt.

## INF-133 · Doppelte Klassen `Table` und `ModelGateway::ask()` in den Modulen (2026-11-17)

- **Anlass:** Code-Review R-10. `Table` steht gleich in Lager, Fertigung und Etikett. `ask()` (übersetzt `ModelDoorRefused` in den Modulfehler) steht gleich in den `ModelGateway`-Klassen von Lager, Fertigung und Verkauf.
- **Stand (Architektur 17.11.):** Die Dublette wird geduldet, jede Klasse bleibt in ihrem Modul. Gründe: kleine, stabile Wertklassen; ein gemeinsames Composer-Paket wäre eine neue Abhängigkeit mit eigenem Release-Weg; Injektion am Rand passt nicht, weil `Table` im Modul-Kern gebraucht wird. Den Modeller selbst können Modul-Kerne nicht laden (Release-CI ohne Modeller, vgl. Verkauf «RoleMap not found»).
- **Offen:** ob später ein gemeinsames Modul-Paket kommt. Bis dahin: Änderungen an `Table` oder `ask()` in allen betroffenen Modulen gleich nachziehen.

## INF-134 · Kits: Zielplatz und Beipack (2026-11-17)

- **Anlass:** Kits ([D-1428](NewConcept/90-decision-log.md)) gehen nicht über «Test».
- **Offen:** (a) auf welchen Platz der Zugang der fertigen Kits gebucht wird (im Abschluss-Dialog wählen, oder ein fester Platz «Fertigware»); (b) ob Beipackzettel, Anleitung und Tüte Positionen des Kits sind (Stückliste der Revision erweitern oder eigene Kit-Positionen). Bis zur Antwort: Platz im Dialog wählen, Positionen nur aus der Stückliste der Revision.

## INF-135 · Saat «Parts List» trägt einen Tabellentext «Test 4» (2026-11-17)

- **Anlass:** Grenzlauf ([D-1427](NewConcept/90-decision-log.md)). In der Saat (`data/saat.json`) hat die Beschriftung von «Parts List» in de_DE den Tabellentext «Test 4». Er sieht nach liegengebliebenem Testinhalt aus.
- **Offen:** ob er durch «Stückliste» ersetzt oder geleert wird. Das ändert die Saat und ihre Prüfsumme, deshalb nicht nebenbei. Bis zur Antwort bleibt er unverändert.

## INF-136 · Feldkatalog Schritt 1: Annahmen beim Bau (2026-11-21)

- **Anlass:** Bau von [D-1553](NewConcept/90-decision-log.md) (PR #147). Was das Konzept nicht sagte und der Bau festlegte, `INFERRED`:
  - Der gesäte **Einheitenwert zählt als Grundtyp** wie Integer («Einheitswert › Länge», konzept.md §10).
  - **Zusammengesetzt** ist ein Knoten der neuen Klasse «Zusammengesetzter Datentyp», nicht jeder per Komposition gehaltene Knoten (Konzept-Thread 21.11. mit Stefans Wort 07:16 «eine neue Klasse … zusammengesetzter Datentyp»). Die Klasse erlaubt als Kinder nur sich selbst und trägt `summary_fields`/`mass_felder` wie Kategorie, damit ein Klassenwechsel nichts verliert ([D-733](NewConcept/90-decision-log.md)).
  - Rolle (Grundtyp · Datenelement · zusammengesetzt) wird abgeleitet, nicht gespeichert.
- **Offen:** ob «Abmessung» und weitere bestehende Knoten die Klasse bekommen und in den Ast «Data Types» wandern — späterer Datenjob mit dry_run und undo_act, Stefan entscheidet je Knoten.

## INF-137 · Vorwahl-Rückfall Druck, weg nach Übernahme (2026-11-21)

- **Anlass:** Bau von [D-1558](NewConcept/90-decision-log.md) (PRs #149, Lager #64, Etiketten #25). «Vorwahlen übernehmen» und «Gruppen übernehmen» sind weg; live gibt es 0 Druckregeln, darum wählt der Druckdialog bis zur Übernahme weiter nach der alten Vorwahl (Bauform, Gruppe, Platzart). Zwei Mechanismen nebeneinander sind ein Übergang, kein Zustand (Prüftor 21.11.).
- **Weg:** Lager 0.64.193 mit einer Lese-Ability, die die offenen Vorschläge als `apply`-Ops liefert; der Datenjob geht über die Queue (dry_run, undo_act); danach fällt der Rückfall im Etikettenmodul weg.
- **Stand 21.11.:** Datenjob Akt 602302: 21 Druckregeln (87580–87616) und das eigene Feld «Position» der Druckregeln (149000110592, Ziel 1171 wie die «Position» der Testregeln, Prüftor 21.11.). Offene Testgruppen gab es keine. Die Etiketten-Struktur nennt dieses Feld statt der System-Einstellung «position» 149000101725, die Regel-Ops abgelehnt hatte. 17 der 21 Regeln griffen nicht (Bauform-Filter ohne Ast, Platz-Filter ohne Satz). Sie gelten als Übergang über die Regelfelder «Bauform»/«Platzart», das Ziel steht in [D-1563](NewConcept/90-decision-log.md). Der Rückfall sitzt im **Lager**, nicht im Etikettenmodul (gelesen: Etikett nach Bauform/Gruppe, Etikett der Platzart). Er fällt nach Schritt (3) von D-1563 weg, zusammen mit den Seiten, die ihn einstellten («Etiketten je Bauform», «Standard-Etikett» an der Gruppe).
- **Bleibt:** Die alten Werte stehen weiter im Modell (Gruppen-/Bauform-Eigenschaft, Etikett und Anzahl an der Platzart). Nur `taxmod-stock/rule-proposals` liest sie noch. Ob sie gelöscht werden, ist ein eigener Datenjob.

## INF-138 · Spaltenfolge der Regel-Filter (2026-11-21)

- **Anlass:** Bau von [D-1552](NewConcept/90-decision-log.md). Die Filterzeile zeigt die Felder in der Reihenfolge, in der sie angelegt wurden: Feld · Wert · Operator · Art. D-1552 sagt Art · Feld · Operator · Wert; ein Op zum Umsortieren der Felder eines Knotens gibt es nicht.
- **Weg:** kommt mit dem Ordnen der Formulare im Feldkatalog ([D-1556](NewConcept/90-decision-log.md), Datenjob). Die Liste der Regelseite zeigt die Filter schon in der Reihenfolge von D-1552.

## INF-139 · Zwei Lade-Zustände im Skript (2026-11-21)

- **Anlass:** Bau von [D-1560](NewConcept/90-decision-log.md). Der Platz «neuer Satz» im Baum trägt beim Anlegen weiter seine eigene Klasse `is-busy` (`admin.js`) und ist nicht auf den einen Zustand am `body` umgezogen: er sperrt dort einen einzelnen Platz, kein Formular, und trägt kein `aria-busy`.
- **Weg:** offen — umziehen, sobald der Platz ein `aria-busy` trägt; dann meldet ihn der eine Zustand von selbst.

## INF-140 · Massenänderung im Lager (2026-11-21)

- **Anlass:** Stefan 21.11.: «der Benutzer hat keine Möglichkeit für Massenänderungen … Konzept für Massenänderungen … eher was für Supervisor» und «TRT-Widerstände, die kleiner als 1 Kilo … eingelagert … Lagermassenverwaltung fehlt … eigentlich müsste das ja eine Funktion der Software sein». Beispiel: alle THT-Widerstände Mindestbestand 10, Basiseinheit Stück, Standardlagerort «THT Widerstände»; THT-Widerstände < 1 kΩ an Platz X.
- **Heute:** nur per Datenjob über die Queue (gemacht für die THT-Widerstände, 21.11.). In der Oberfläche gibt es Sammelfunktionen nur je Liste ([D-1403](NewConcept/90-decision-log.md)), keine Auswahl «Knoten + Filter» und kein «Werte setzen» für viele Sätze.
- **Offen:** Auswahl wie bei den Regeln ([D-1552](NewConcept/90-decision-log.md): Knoten + Filter)? Welche Felder dürfen in Masse geändert werden (Lager-Werte, Umbuchen)? Rolle «Supervisor» — gibt es sie, und was darf sie? Vorschau und ein Akt, rückgängig ([D-1410](NewConcept/90-decision-log.md))?
- **Nicht entschieden. Keine Annahme gebaut.**

## INF-141 · Welche Felder «Je Variante» außer Bilder, Pins, Pinbelegung? (2026-11-21)

- **Anlass:** Stefan 21.11. «varianten erstellen war nicht möglich» — live fehlte das Feld «Variante von» (Plan-Schritt 8 von [D-1208](NewConcept/90-decision-log.md) nie gelaufen). Der Datenjob setzt «Je Variante» nur an den drei Feldern, die D-1208 ausdrücklich nennt: Bilder, mit/ohne Pins, Pinbelegung.
- **Offen:** D-1208 nennt «etwa Farbe oder Pins» nur als Beispiel. Soll «Farbe» (und weitere, z. B. Ausrichtung) je Variante eigen sein? Ohne Antwort bleibt Farbe am Vater.
- **Vermerk Feldkatalog (Prüftor 21.11., aus [INF-137](#inf-137--vorwahl-rückfall-druck-weg-nach-übernahme-2026-11-21)):** Beide Positionsfelder der Regeln («Position» der Testregeln 149000110574 und der Druckregeln 149000110592) zeigen auf den Grundtyp 1171. Beim Umzug auf Datenelemente ([D-1553](NewConcept/90-decision-log.md)) ziehen beide auf ein Datenelement «Position».
- **Live nicht gefunden:** das Feld «mit/ohne Pins», das D-1208 als vorhanden nennt («Das Feld für mit/ohne Pins gibt es schon»), gibt es live nicht (gesucht 21.11. an Displays und Steckverbindern). Es wird nicht neu angelegt; offen, ob und wo es entstehen soll.

## INF-142 · Druck-Vorwahlen mit «für»: wohin bei der Übernahme? (2026-11-21) — erledigt

- **Anlass:** Übernahme der heutigen Etiketten-Vorwahlen in Druckregeln ([D-1552](NewConcept/90-decision-log.md), [INF-137](#inf-137--vorwahl-rückfall-druck-weg-nach-übernahme-2026-11-21)). Zuordnung vom Prüftor 21.11. freigegeben: Gruppe → Knoten der Regel; Bauform → Filter Art «Feld»; Platzart → Filter Art «Bestand», Feld Platzart; Etikett und Exemplare bleiben Felder der Regel.
- **Erledigt (Prüftor 21.11.):** Die Druckregel hat ihr eigenes Feld «Wofür» (149000110566, live geprüft per read_node: Ergebnisfeld der Druckregel). «für» wird ohne Umdeutung dorthin übernommen, mit demselben Wert. Die Lese-Ability `taxmod-stock/rule-proposals` (Lager 0.64.195, Etiketten 0.0.39) liefert dafür Operationen. Nur ohne dieses Feld bliebe eine Vorwahl aufgelistet.

## INF-143 · «Länge nur mm/cm/m»: erlaubte Präfixe hängen an der Einheit (2026-11-21)

- **Anlass:** Feldkatalog Schritt 4 ([D-1553](NewConcept/90-decision-log.md)). Stefan 21.11. 11:26: «Für Länge, Breite, Höhe hatten wir ja gesagt, machen wir ein Grundelement, das Millimeter, Zentimeter, Meter, also kein Präfix, zulässt.»
- **Heute:** `erlaubte_praefixe` hängt an der Einheit (Meter), nicht am Datenelement. Das neue Element «Länge» kann deshalb die Einheiten (Meter) und den Vorgabe-Präfix (milli) tragen, aber nicht «nur mm/cm/m». Der Vergleich über den Präfix-Exponenten ([D-1555](NewConcept/90-decision-log.md)) muss bleiben.
- **Offen:** erlaubte Präfixe am Datenelement, oder mm/cm/m als feste Einheiten? Bis dahin: «Länge» mit Vorgabe milli, die Präfixwahl bleibt.
- **Nicht entschieden. Keine Annahme gebaut.**

## INF-144 · Feldhilfe: Rückfall auf den Hilfetext des Zielknotens (2026-11-21)

- **Anlass:** Live-Check (Prüftor 21.11.). Bei Druckregel 87590 zeigen «Wofür», «Knoten» und «Materialgruppe» alle den Hilfetext der Material-Wurzel. Ursache: Hat ein Feld keine eigene Hilfe, fällt es auf die Hilfe seines Zielknotens zurück ([D-1524](NewConcept/90-decision-log.md)).
- **Beschluss dazu:** [D-1553](NewConcept/90-decision-log.md): «a data element … holds every setting of a value — type, units, bounds, renderer, check rules, help … Replaces … the help per field of D-1524.»
- **Offen:** Bei einem Feld auf ein Datenelement *ist* der Zielknoten das Datenelement, der Rückfall liefert also dessen Hilfe. Das folgt aus D-1553. Nicht daraus folgt, was Felder bekommen, die Sätze wählen (Ziel ist ein Ast wie die Material-Wurzel, kein Datenelement): gar keine Hilfe, oder eine eigene?
- **Nicht entschieden. Keine Annahme gebaut.**

## INF-145 · Filterart wird beim Auswerten nicht gelesen (2026-11-21)

- **Anlass:** Prüftor 21.11. (D-1563 Schritt 3). Die Druckregeln lesen je Filter nur Feld, Operator und Wert (`wp_tax_label` `PrintRules`), die Werte kommen immer aus dem Satz selbst (`LabelService::dialogCatalog`, `valuesOf([$record])`).
- **Beschluss dazu:** [D-1552](NewConcept/90-decision-log.md): «each term naming whose fields it offers («Felder von», 0..1: Bestand → stock lot, Einkauf → purchase, Prozess → process; empty = the rule's node)».
- **Heute:** «Bestand», «Einkauf» und «Prozess» lesen in den Druckregeln die Werte des Satzes selbst, nicht die des Postens, Einkaufs oder Prozesses. Die Druckregeln haben deshalb nur Filter der Art «Feld» (D-1563 Schritt 3). Ob die Testregeln im Lager die Art lesen, ist nicht gemessen.
- **Offen auch:** Soll die Sammel-Etikettenwahl im Lager («Etiketten drucken …» für mehrere Materialien) der Druckregel folgen? Heute ist dort das erste Materialetikett vorgewählt, als Vorgabe der Liste (Prüftor 21.11.: bleibt bis dahin so).
- **Offen:** Wo eine Druckfrage den Posten, Einkauf oder Prozess hernimmt (beim Material-Etikett gibt es keinen), und ob ein Filter, dessen Art nicht auflösbar ist, dann nie hält (wie ein nicht gebauter Operator, [D-1541](NewConcept/90-decision-log.md)).
- **Nicht entschieden. Keine Annahme gebaut.**

## INF-147 · Arbeitsplatz als «Wenn»-Art der Regeln (2026-11-21)

- **Anlass:** [D-1571](NewConcept/90-decision-log.md), Prüftor 21.11. Das feste Feld «Arbeitsplatz» der Druckregel fällt weg. Gemessen 21.11.: In keiner der 26 Druckregeln steht ein Arbeitsplatz.
- **Beschluss dazu:** [D-1571](NewConcept/90-decision-log.md): «Wenn»-Zeilen fragen erst die Art (Feld · Bestand · Einkauf · Prozess), dann Feld · Operator · Wert. [D-1502](NewConcept/90-decision-log.md): der Arbeitsplatz ist ein Stammdatum je Benutzer.
- **Offen:** Soll eine Regel nach dem Arbeitsplatz unterscheiden, an dem gedruckt wird? Das wäre eine Art, die nicht den gedruckten Satz liest, sondern den Ort, an dem gedruckt wird.
- ✅ **Entschieden: [D-1641](NewConcept/90-decision-log.md)** (Stefan 02.12. 12:45 «ja»): generische Text-Form des Rechenfelds.

## INF-148 · Feldwahl bei «aus Feld»: freie Wahl unter den Feldern eines Knotens (2026-11-21)

- **Anlass:** Live-Check 11 (Prüftor 21.11.). «Etikett aus Feld» und «Anzahl aus Feld» an der Druckregel zeigen per Feldwahl (renderer field-choice) den Feldnamen. Die Auswahl bietet im Bearbeiten aber nur das gespeicherte Feld an, weil kein Feld der Regel den Knoten nennt, dessen Felder gemeint sind (die Platzart).
- **Beschluss dazu:** [D-1570](NewConcept/90-decision-log.md): «a rule may name a field to read its label and its count from … named as data». [D-1541](NewConcept/90-decision-log.md): die Feldwahl bietet die Felder des Knotens an, den ein anderes Feld desselben Satzes wählt.
- **Offen:** Soll eine Feldwahl die Felder eines fest eingestellten Knotens anbieten («Felder von»), statt die eines Knotens, den der Satz wählt?
- **Nicht entschieden. Nicht bauen.**

## INF-146 · Anzeigesprache der Admin-Formulare nach Benutzer (2026-11-21)

- **Anlass:** Live-Check 4 (Prüftor 21.11.). Der Hilfetext «Text» (Knoten 1175) stand nach Akt 603821 deutsch unter de_DE, im Formular aber weiter englisch. Ursache: Die Admin-Formulare zeichnen in der Standardsprache (`taxmod_neutral_locale`, live `en_US`), nicht in der Sprache des Benutzers.
- **Beschluss dazu:** [D-387](NewConcept/90-decision-log.md): «we declare `en_US` as neutral in the admin config»; [D-959](NewConcept/90-decision-log.md): «Die Texte stehen unter `en_US`, der Sprache, die er erklärt hat». Der Hilfetext wurde darum per Datenjob in en_US gestellt.
- **Offen:** Anzeigesprache der Admin-Formulare nach Benutzer (`get_user_locale`) statt Standardsprache?
- **Nicht entschieden. Nicht bauen.**

## INF-151 · Kundenreservierung ohne Verkauf: am Kunden oder am Verkauf? (2026-11-22)

- Aus [D-1582](NewConcept/90-decision-log.md): der Bezug einer Reservierung ist Produktion › Projekt › Auftrag, daneben Verkauf/Kunde.
- Offen: hängt eine Reservierung für einen Kunden, zu dem es noch keinen Verkauf gibt, am Kunden oder an einem (offenen) Verkauf? Nicht entschieden, nicht gebaut.

## INF-152 · Gerechnete Felder über viele Sätze nachrechnen, ohne Zeitüberschreitung (2026-12-01)

- **Anlass:** D-1627 live. Der dry_run von `set_addons` auf «Wert je Stück» am Bestandsposten (rund 3 400 Sätze) brach nach 60 s ab, danach kam «Lock wait timeout» (Prüftor 01.12.). Gelesen wird als Menge, teuer ist das Schreiben eines neuen Teils je Satz.
- **Beschluss dazu:** [D-1022](NewConcept/90-decision-log.md): «nach jedem Schreiben neu», `set_addons` rechnet alle Sätze in einem Akt. [D-1623](NewConcept/90-decision-log.md) Taktgeber.
- **Offen:** Ab welcher Menge wird in Stapeln über den Taktgeber gerechnet, und wie sieht dann das Undo aus (ein Akt über mehrere Takte)? Ein Wächter mit Zeit- oder Anweisungsdecke für `set_addons` gehört dazu.
- **Nicht entschieden. Nicht bauen.** Für D-1627 umgangen: das bestehende Feld wird das gerechnete, geschrieben werden nur geänderte Sätze.

## INF-153 · Verweise auf Stammdaten als Einträge im Feldkatalog (2026-12-02)

- **Anlass:** D-1635 live (Akt 656290). Hintergrund/Vordergrund an Displays zeigen direkt auf den Knoten «Farben». Stefan 02.12. 07:08: «Und Vordergrund und Hintergrund sind ein Feld im Feldkatalog.» — 07:08: «Naja, das war ja die grundsätzliche Regel, ne? Dass wir nur Felder aus dem Feldkatalog verwenden.»
- **Beschluss dazu:** [D-1553](NewConcept/90-decision-log.md): «Creating a relation offers only data elements; a base type is not chosen directly.» Das Konzeptpapier (taxmod-felder/konzept.md, Begriffe) sagt dagegen: «Relation = Verwendung am Knoten (Knoten verweist auf Datenelement/anderen Knoten)» — Verweise auf andere Knoten sind dort ausgenommen. [D-1559](NewConcept/90-decision-log.md): jede Bedeutung ein eigenes Datenelement, nie ein Name an der Verwendung.
- **Gemessen 02.12.:** `taxmod/fields target_role=outside` → **272** Felder zeigen auf Knoten außerhalb des Katalogs (z. B. Quellen, Hersteller, Farben).
- **Offen:** Bekommen Verweise auf Stammdaten eigene Katalogeinträge? Wenn ja, wie: Datenelement «Farbe» (Grundtyp Verweis, Wurzel = Knoten «Farben», Wahl = Satz), darunter Kinder «Hintergrund» und «Vordergrund», die nur einengen (D-1559); die Verwendung trägt nur Art, Anzahl, optional Name.
- **Empfehlung:** ja, nach diesem Muster; zuerst die Farbfelder (7) als Probe, dann die übrigen Verweise als Datenjob mit dry_run und Undo. Braucht Code: ein Verweis-Datenelement muss Wurzel und Wahl (Knoten/Satz) halten, und die Verwendung muss daraus ihr Angebot lesen.
- **Nicht entschieden. Nicht bauen.**

## INF-154 · Modeller-apply: rund 150 Abfragen je geschriebener Zeile (2026-12-02)

- **Anlass:** Lager #213, Massen-Ausbuchen mit 19 Posten. Der Lese-Teil ist konstant (CD-7, 94/94), der Schreib-Teil über `taxmod/apply` kostet etwa 150 SELECTs auf Knoten und Relationen je geschriebener Zeile. Das betrifft jede Buchung mit mehreren Zeilen. Gemessen hat es der Thread «Massenaktionen im Material-Bestand».
- **Beschluss dazu:** CD-7 «Keine Abfrage in einer Schleife»; [D-1633](NewConcept/90-decision-log.md) (Modell hält während eines Nachrechnens) zeigt den Weg für `set_addons`.
- **Offen:** Hält das Modell auch innerhalb eines `apply`-Akts (Query::whileModelHolds), damit Knoten und Relationen einmal je Akt gelesen werden? Dazu gehört ein Wächter mit Abfragedecke je Zeile.
- **Nicht entschieden. Nicht bauen.**

## INF-155 · Rechenfeld, das Text bildet (2026-12-02)

- **Anlass:** [D-1640](NewConcept/90-decision-log.md): die Kurzform eines Schalters (SPDT, DPDT, 2P3T) soll aus «Pole» und «Stellungen» abgeleitet werden, statt gespeichert zu werden (keine doppelte Tatsache).
- **Beschluss dazu:** [D-1022](NewConcept/90-decision-log.md) / [D-1627](NewConcept/90-decision-log.md): Rechenfelder über Verweise; `calculate` rechnet nur Zahlen.
- **Offen:** Bekommt `calculate` eine Text-Form (Verkettung und Zuordnung Zahl → Buchstabe, z. B. 1→S, 2→D), oder ist die Kurzform eine Anzeige des Renderers aus zwei Feldern?
- **Nicht entschieden. Nicht bauen.**

## INF-156 · Wo hängen gekaufte Sets im Baum, und wie heißen sie? (2026-12-02)

- **Anlass:** Set-Köpfe am Knoten «Taster» (z. B. 95003 «Taster-Sortiment YIXISI») zeigen nur «Taster · …», weil die Bezeichnung dort aus den Feldern des Knotens gerechnet und gesperrt ist ([D-888](NewConcept/90-decision-log.md)).
- **Beschluss dazu:** [D-1381](NewConcept/90-decision-log.md): ein Set ist Material mit «Inhalt» plus Set-Bestand; «Where sets stand in the tree stays open (F2, Verkaufssets concept).»
- **Offen:** (a) eigener Knoten für Sets (z. B. «Sortimente/Sets») mit eigener Feldwahl für die Bezeichnung (z. B. Name + Hersteller), oder (b) Set bleibt am Bauteil-Knoten und die Bezeichnung bekommt eine Ausnahme «eigener Name».
- **Empfehlung Prüftor:** (a): nur Daten (Knoten + Feldwahl), kein Code, kein Sonderfall; (b) bricht die Sperre aus D-888.
- **Nicht entschieden. Nicht bauen.** Frage für Stefans Sammelliste.

## INF-157 · Farbringe und Kondensatorcode: Toleranz, Ort, SMD (2026-12-02)

- **Anlass:** Stefan 02.12. 13:53 «Bei den Widerständen würde ich gerne die Farbcodes angezeigt bekommen … bei den Kondensatoren … 104 oder sowas.» Vorschlag: /mnt/project-files/taxmod-farbcode/vorschlag.md.
- **Beschlossen (trägt den Bau):** [D-149](NewConcept/90-decision-log.md), [D-150](NewConcept/90-decision-log.md), [D-219](NewConcept/90-decision-log.md) («the mapping is model data … standards ship as data packs»; «`2k7` encodes number and prefix, so it hangs on `quantity`»), [D-220](NewConcept/90-decision-log.md). Daraus: Kondensatorcode als invertierbarer Konverter auf dem Einheitenwert, eingeschaltet per `converter` am Feld; Ring-Tabelle als Daten (Datenpaket), nicht im Code.
- **Abweichung Ist-Stand:** D-150 sah «Widerstandswert = Wert + Toleranz» als einen zusammengesetzten Typ vor; gebaut ist Toleranz als eigenes Feld. Gebaut: Konverter auf Einheitenwerten nein, Farbringe nein, «104» nein.
- **Offen (Stefan):** (1) Toleranzring aus dem eigenen Feld mitzeichnen (Knoten-Renderer, D-149 letzter Satz) oder Toleranz in den Widerstandswert ziehen wie D-150? (2) Ringfarben als Verweis auf die Stammdaten «Farben» ([D-1635](NewConcept/90-decision-log.md)) oder eigene Farbwerte im Datenpaket? (3) SMD-Codes (103, 4R7, EIA-96) jetzt oder später? (4) Anzeige auch auf Etiketten?
- ✅ **Entschieden: [D-1643](NewConcept/90-decision-log.md)** (Stefan 02.12. 14:12 «1-4 ja»).

## INF-158 · Reservation without a place: which pieces of a lot does it hold? (2026-12-11)
- **Occasion:** e2e 11.12. (release-1.0 E2/E3/E4/E6) and the regression in Lager 0.64.367 (order 95858, lot 43545, fixed in Lager #447). A reservation names material, lot and quantity, never a place ([D-1083](NewConcept/90-decision-log.md)). Where a lot lies at several places (shelf and a project box), the code has to guess which pieces are meant.
- **Built so far (interim rule, no model change):** picking, provision and consumption assume another subject's reserved pieces lie outside a box first; only what the lot's places outside the box cannot hold is kept back inside it (D-1582). Another project's box is the last place a reserved lot is taken from.
- **Known limit:** a reservation really made inside the box (reserved in place, [D-1302](NewConcept/90-decision-log.md)) whose lot also has pieces outside is taken to lie outside, so another order of the same box may consume those pieces.
- **Proposal (after 1.0):** a field «Lagerort» (0..1) on the reservation position, written when reserving at a place; picking and consumption take exactly there. Proposal file: /mnt/project-files/release-1.0/vorschlag-E3-E8-E9.md (E3, Vorschlag B). Open for Stefan.

## INF-159 · Konsistenzprüfung im Cron: wer liest, wenn niemand angemeldet ist? (2026-12-12)
- **Anlass:** Nacht-Review 12.12., Befund A4. Die Cockpit-Kachel «Konsistenz» zeigt nach jedem Nachtlauf und nach jedem Update «Prüfung fehlgeschlagen». Der Lauf (`ConsistencyWatch::run`, Lager, 04:00 und einmal nach einer neuen Fassung) hat im Cron keinen Benutzer; die Modell-Tür liest über Abilities, die das Recht «ansehen» verlangen, und lehnt ab («model_refused»). Die Prüfung kam im Cron also nie zustande; ein Ergebnis entsteht nur, wenn die erste Ansicht nachholt (`catchUp`, e2e 0.64.305) oder jemand «Jetzt prüfen» drückt.
- **Beschluss dazu:** [D-1605](NewConcept/90-decision-log.md) (Prüfung der Buchungen), [D-1407](NewConcept/90-decision-log.md) (Nachtlauf nach der Sicherung). Zur Identität eines Laufs ohne Benutzer gibt es keinen Beschluss.
- **Verworfen (Prüftor 12.12.):** im Cron als der Benutzer handeln, der zuletzt angemeldet geprüft hat (stille Identitätsübernahme; stand in Lager #473 und ist wieder herausgenommen).
- **Offen:** (a) ein System-Akteur der Modell-Tür mit eigenem, nur lesendem Recht für geplante Läufe (wer vergibt es, wie steht er im Änderungsprotokoll?), oder (b) kein Lauf im Cron: die Kachel zeigt das letzte Ergebnis mit Alter, und die erste Ansicht des Tages holt nach (kostet einmal am Tag Ladezeit in der Seite), oder (c) der Nachtlauf bleibt und meldet ohne Benutzer nichts (Kachel «noch nicht geprüft» statt «fehlgeschlagen»).
- **Nicht entschieden. Nicht bauen.** Bis dahin bleibt A4 sichtbar.

## INF-160 · Archivierte Datensätze in den Verweis-Wählern des Satz-Editors (2026-12-28)
- **Anlass:** Stefan 28.12. («tme» versehentlich als Hersteller angelegt). Lager [D-1850](NewConcept/90-decision-log.md): Kontakte werden gelöscht, wenn unbenutzt, sonst archiviert (Feld «Archiviert» am Basisknoten, wie Material und Platz). Prüftor D-1850: Archivierte sollen auch aus den Wählern verschwinden.
- **Gebaut (Lager #842):** die Firmenwahl des Lagers (`FirmChoice`) lässt archivierte Kontakte weg, der schon gewählte bleibt.
- **Nicht gebaut:** die Verweis-Wähler im Satz-Editor des Modellers (z. B. «Hersteller» am Material, `Rendering` Angebot/Baum). Der Modeller kennt «Archiviert» nicht; er ist nur Datenhaltung + Renderer ([D-1632](NewConcept/90-decision-log.md)).
- **Offen:** (a) der Modeller kennt ein generisches Feld «Archiviert» (Feldkatalog) und lässt so markierte Sätze im Angebot weg, der gewählte bleibt; (b) ein Filter der Modell-Tür, über den Module Sätze aus dem Angebot nehmen; (c) archivierte Sätze bleiben wählbar, nur mit Hinweis «archiviert».
- **Empfehlung:** (a): eine Regel für Material, Platz, Kontakt und alles Weitere, kein Modulcode im Renderer.
- **Nicht entschieden. Nicht bauen.** Frage für Stefans Sammelliste.

## INF-161 · Datenblatt aus Shop: Feld am Material oder Quelle Art «Datenblatt»? (2027-01-01)
- **Anlass:** Stefan 01.01.2027 («das Datenblatt von Mouser holen … anstatt von den anderen»), Lager #930 (Neues Material aus Shop-Daten).
- **Ist:** «Neues Material aus Teilenummer» schreibt die Datenblatt-Adresse des Shops in das Material-Feld «Datenblatt» (`thing_datasheet`), so wie seit Plan 2.0 Punkt 75.
- **Widerspruch:** [D-955](NewConcept/90-decision-log.md): «Datenblätter … stehen an den Bauteilen (Feld «Quellen», Art «Datenblatt»)». Die Stücklisten-Symbole (D-1890) lesen die Quellen, nicht das Material-Feld.
- **Offen:** (a) beim Anlegen eine Quelle Art «Datenblatt» (Webseite = Adresse des Shops) statt des Material-Felds; (b) beides; (c) so lassen.
- **Empfehlung:** (a): ein Ort für Datenblätter, die Stücklisten zeigen es dann sofort.
- **Nicht entschieden. Nicht bauen.** Frage für Stefan (Prüftor Lager 01.01.2027).
