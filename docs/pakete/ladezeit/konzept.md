# Paket · Ladezeit — Baum nur teilweise laden

**Stand 2026-11-17.** Freigegeben vom Architektur-Thread (17.11.): F1 — die URL bleibt Träger des Faltzustands, nachgeführt per `history.replaceState`; F3 — S0+S1, dann S2+S3, dann S4+S5. **Gebaut: S0+S1** ([D-1416](../../NewConcept/90-decision-log.md), live als Modeller 0.2.124), **S2+S3** ([D-1417](../../NewConcept/90-decision-log.md), Modeller 0.2.125), **S4+S5** ([D-1418](../../NewConcept/90-decision-log.md), Branch). Nach S1–S4 zeichnet ein Knotenklick nur noch Baum (zugeklappt, wenige KB), Detailhälfte und deren Satzdialoge; was davon später kommen soll, zeigt die Messzeile je Block live.

Sein Wort (17.11.): *«besonders das initiale Laden dauert sehr lange, der Baum wird einmal komplett bei jedem
Seitenaufbau geladen; evtl. könnte man nur die Teile laden, die gebraucht werden, und updaten, wenn sich was ändert»*.

---

## 0 · Kurzfassung

| | |
|---|---|
| **Hauptbefund** | Jeder Klick im Modellbaum (Knoten wählen, Ast auf-/zuklappen) ist ein **voller Seitenaufbau**: Baum, Detailhälfte, gemeinsamer Auswahlbaum, Satzdialog-Körper — alles neu. |
| **Grösster Einzelposten** | Der gemeinsame Auswahlbaum ([D-815](../../NewConcept/90-decision-log.md)) steht mit **allen** Knoten in jeder Knotenseite: gemessen **~360 KB HTML** bei 837 Knoten, obwohl er meist nie geöffnet wird. |
| **Vorschlag** | 6 Schritte, jeder einzeln lieferbar. Erst Messzeile (S0), dann nachladen statt mitschicken (S1–S4), dann ein gemeinsamer Teilbaum-Baustein für die Module (S5). |
| **Bleibt** | Der Server zeichnet ([D-623](../../NewConcept/90-decision-log.md)); das Skript holt nur fertige Stücke und setzt sie ein — wie [D-898](../../NewConcept/90-decision-log.md), [D-1147](../../NewConcept/90-decision-log.md), [D-1340](../../NewConcept/90-decision-log.md), [D-1408](../../NewConcept/90-decision-log.md). |
| **Fragen an Architektur** | §5 |

---

## 1 · Gemessen (17.11.)

**Modellgrösse live** (über `taxmod/read-tree`, `taxmod/query`): 837 Knoten, 124 davon mit Kindern, Tiefe bis 7;
3396 Sätze unter «Material», 146 Lagerorte.

**Kern-Messung** (PHPUnit, In-Memory-Repositories mit dem Live-Baum nachgebaut, ohne Datenbank, Cloud-Rechner):

| Teil | Zeilen | Zeit | HTML |
|---|---|---|---|
| Lauf über den ganzen Baum (`Tree::rowsUnder`) | 839 | 5 ms | — |
| Modellbaum zugeklappt zeichnen | 7 | 3 ms | 3 KB |
| Modellbaum ganz offen (Suche) | 839 | 15 ms | 320 KB |
| **Gemeinsamer Auswahlbaum (jede Knotenseite)** | 839 | 16 ms | **363 KB** |

⚠️ **Nicht gemessen:** die echte Seite auf Strato (Abfragen, Gesamtzeit, Browser). Kein Browserzugang und kein
WordPress in diesem Container. Frühere Messungen im Code: ~130–165 Abfragen je Knotenseite ([D-814](../../NewConcept/90-decision-log.md)),
REST-Grundlast Strato ~1,8 s. Darum ist **S0 die Messzeile**, damit die Zahlen live entstehen.

---

## 2 · Was heute bei jedem Seitenaufbau passiert

```mermaid
flowchart LR
  K["Klick: Knoten / Ast ▸"] --> P["ganze Seite neu (GET)"]
  P --> B["Modellbaum<br/>Faltzustand in der URL"]
  P --> D["Detailhälfte<br/>Kopf · Labels · Einstellungen · Felder · Vorschau · Sätze · «Used by»"]
  P --> A["Auswahlbaum<br/>alle 837 Knoten, ~360 KB"]
  P --> S["Satzdialog-Körper<br/>(> 20 KB schon nachgeladen, D-898)"]
```

- **Ast auf-/zuklappen** ist ein Link (`TreeRenderer`, `taxmod-tree-fold-box`) — der Faltzustand reist in `taxmod_collapsed`
  ([D-345](../../NewConcept/90-decision-log.md), [D-612](../../NewConcept/90-decision-log.md)). Ein Dreieck kostet also eine ganze Seite.
- **Knoten wählen** ist ebenfalls ein Link → ganze Seite, obwohl links fast nichts anders aussieht.
- **«Used by»** steht in einem zugeklappten `<details>`, wird aber immer gezeichnet.
- **Nach dem Speichern** holt die Projektion ([D-1408](../../NewConcept/90-decision-log.md)) die ganze Seite im Hintergrund — also wieder alles inkl. Auswahlbaum.

---

## 3 · Vorschlag — sechs Schritte

```mermaid
flowchart TB
  S0["S0 Messzeile"] --> S1["S1 Auswahlbaum nachladen"]
  S1 --> S2["S2 Ast-Kinder nachladen"]
  S2 --> S3["S3 Knotenklick tauscht nur rechts"]
  S3 --> S4["S4 Zugeklapptes nachladen"]
  S2 --> S5["S5 Teilbaum-Baustein für Module"]
```

| | Was | Wie (bestehende Bausteine) | Erwartung |
|---|---|---|---|
| **S0** | **Messzeile** im Entwicklermodus: Zeit je Teil (Baum, Detail, Auswahlbaum, Körper), Anzahl Abfragen, KB | eigener Haken unter dem Entwicklermodus ([D-705](../../NewConcept/90-decision-log.md)); dasselbe wie «Drawn in … ms» der Listen | echte Live-Zahlen vor/nach |
| **S1** | **Gemeinsamer Auswahlbaum** steht nicht mehr in der Seite: leere Vorlage mit Adresse, Skript holt ihn beim ersten Öffnen | genau das Muster von [D-898](../../NewConcept/90-decision-log.md) (Hash-Schlüssel, Transient, «bitte neu laden» bei Ablauf) | −360 KB je Knotenseite, −1 Baumlauf mit Einstellungen |
| **S2** | **Ast aufklappen ohne Seitenaufbau**: das Dreieck holt die Kindzeilen (vom Server gezeichnet, gleicher `TreeNodeRenderer`) und setzt sie ein; zuklappen nur im Browser | ein admin-ajax-Akt «Kinder eines Knotens»; Faltzustand siehe Frage F1 | Dreieck: statt ganzer Seite ein paar KB |
| **S3** | **Knoten wählen tauscht nur die rechte Hälfte**; der Baum bleibt stehen, Adresse per `history.pushState` | `assets/live.js` ([D-1340](../../NewConcept/90-decision-log.md)): Bereich `taxmod-detail-pane` statt `.wrap`; ohne Skript Link wie bisher | Klick: Baum nicht neu, Scroll bleibt |
| **S4** | **Zugeklapptes erst beim Öffnen**: «Used by», später weitere eingeklappte Blöcke | `ListPage::lazyDetails` ([D-1147](../../NewConcept/90-decision-log.md)) | weniger Abfragen je Knotenseite |
| **S5** | **Ein Teilbaum-Baustein für alle Bäume**: Knotenbaum und Satzbaum (Lagerorte, Materialgruppen) holen Kinder über denselben Akt, falten über **ein** Skript, merken den Zustand an **einer** Stelle | aus S2; Module (Lager `placeTree`, `MaterialPicker`) stellt der Code-Review-Thread um | Dubletten weg (s. §4) |

Jeder Schritt: Kern- und Grenzlauf grün (PR-9), eigener Wächter (z. B. «kein Auswahlbaum im Seiten-HTML», «Dreieck ist kein Link mehr»).

---

## 4 · Dubletten rund um den Baum (Befund, Code-Review-Thread informiert)

Vier Faltmechanismen für dieselbe Sache:

| Wo | Wie gefaltet | Zustand gemerkt |
|---|---|---|
| Modellbaum (`NodesScreen`, `TreeRenderer`) | Link → ganze Seite | URL `taxmod_collapsed` |
| Auswahlbaum-Dialog (`admin.js`, `.taxmod-tree-fold`) | im Browser | nicht |
| Seitenbaum der Module (`side-tree.js`, `ListPage::sideTree`) | im Browser, «Alle auf/zu» | Benutzer-Meta |
| Satzbaum (`admin.js`, `is-open`) | im Browser | nicht |

Dazu laden die Ajax-Akte `handleRecordNodes` und `handleRecordBranch` jedes Mal den **ganzen** Baum, um einen Ast zu finden.
S5 macht daraus einen Baustein. **Der Code-Review-Thread fasst den Baum-Code nicht an** (Absprache 17.11.); er stellt die
Module danach um.

---

## 5 · Fragen an den Architektur-Thread

- **F1 — Faltzustand des Modellbaums:** bisher in der URL (D-345/D-612). Mit S2 klappt das Dreieck ohne Seitenaufbau.
  Vorschlag: **wie der Seitenbaum der Module pro Benutzer merken** ([D-1186](../../NewConcept/90-decision-log.md), `ListPage::treeState`) —
  das war sein Wunsch («fortgeschrieben») und macht einen Mechanismus statt zwei. Alternative: URL per `history.replaceState`
  nachführen (bleibt teilbar, aber jeder Link der Seite trägt den Zustand weiter).
- **F2 — Suche im Modellbaum** klappt alles auf (320 KB). Bleibt vorerst so (Server sucht, [D-1340](../../NewConcept/90-decision-log.md)); nur Treffer + Weg werden gezeichnet. Kein Handlungsbedarf, nur zur Kenntnis.
- **F3 — Reihenfolge:** S0 und S1 zuerst als ein Release (klein, risikoarm, grösster Gewinn), dann S2+S3 zusammen.

## 6 · Annahmen, die das Konzept nicht sagt

- ⚠️ *Angenommen: der Auswahlbaum darf wie ein grosser Satzdialog-Körper behandelt werden (D-898 nennt nur Satzdialoge).*
- ⚠️ *Angenommen: «Used by» darf erst beim Aufklappen laden, weil es schon heute zugeklappt steht.*

---

## Seitenzeit-Protokoll ([D-1476](../../NewConcept/90-decision-log.md), 2026-11-19)

Sein Wort (19.11.): *«Das finde ich eigentlich ganz gut, dass du das mal mitloggst, vielleicht für jede Seite. Dann kann ich dir
das schicken, dann musst du nicht messen.»*

```mermaid
flowchart LR
  P["Verwaltungsaufruf: page oder action beginnt mit taxmod"] -->|Ende der Anfrage| E["ein Eintrag: Zeit, Abfragen, Speicher, OPcache"]
  E --> R["Ring der letzten 200 Aufrufe<br/>eine Option, nicht autoload"]
  R --> A["Fähigkeit taxmod/page-times (nur lesen)"]
  R --> T["Tabelle unter Konfiguration<br/>im Entwicklermodus, Haken «Drawing times»"]
```

- **Eine Stelle für alle Module**: der Modeller schreibt mit, kein Modul tut etwas dazu.
- **Festgehalten wird nur** die Seite, ihr Reiter oder die Aktion. Kein Suchwort, keine Satz-Id, kein Benutzer.
- **Immer an**, abstellbar unter Konfiguration › Entwicklermodus › «Page time log».
- **Kein Modell, keine Tabelle, kein Schema**: Messwerte, nach denen keine Seite etwas entscheidet.
- **Ein Wächterlauf schreibt nicht mit** (`page-times-check.php`).
- ⚠️ Gemessen wird die Zeit **auf dem Server** bis zum Ende der Anfrage. Was der Browser danach braucht, steht nicht darin.
- **Wohin die Zeit ging** ([D-1482](../../NewConcept/90-decision-log.md)): je Eintrag die ms bis WordPress geladen ist, bis die Seite gezeichnet ist, und die Wartezeit auf fremde Server (nur ms). Die Fähigkeit nennt dazu, was eine leere Abfrage kostet; gemessen nur beim Lesen der Fähigkeit.
- **Datenbank oder Programm** ([D-1493](../../NewConcept/90-decision-log.md)): je Eintrag die ms in den Anweisungen des Modells und die ms in seinen gestreamten Lesungen (nur Zahlen).
- **Die Vorschau eines Satzes, Feld für Feld** ([D-1482, Nachtrag 2](../../NewConcept/90-decision-log.md)): die Fähigkeit `taxmod/preview-times` (nur lesen) zeichnet die bearbeitbare Vorschau eines Satzes und nennt je Schritt und je Feld ms, Abfragen und KB — Feldnamen und Zahlen, keine Werte. Seine Zeile (21.11.): *«Detail: Vorschau 15825 ms / 661 Abfragen»*; mit erfundenen Sätzen brauchte dieselbe Vorschau 0,3 s, gemessen wird also dort, wo seine Daten sind.
- **Ein auffälliges Feld erklärt sich** ([D-1482, Nachtrag 3](../../NewConcept/90-decision-log.md)): ab 100 KB zählt die Messung das Markup des Feldes aus (häufigste Elemente und Klassennamen), ab 50 Abfragen nennt sie deren Formen mit Anzahl — jede Zahl und jeder Text darin ist durch `?` ersetzt. Weiterhin kein Wert eines Satzes.
- **Ab 500 Sätzen suchen statt laden** ([D-1587](../../NewConcept/90-decision-log.md)): liegen unter dem Ziel eines Auswahlfeldes 500 Sätze oder mehr, steht in der Seite der Wähler der Suche (D-958) und kein Angebot; der gewählte Satz behält sein Wort. Gezählt wird an den Satzzeilen, ohne Werte. Das gilt auch für ein Feld mit Vorbelegung (D-791 Schritt 3) und für den Dialog «Mehrere hinzufügen» (D-806) — gemessen live am 2026-11-29 blieb das Feld «Revisionen» sonst bei 2,8 s und 1126 KB, weil «Part» eine Vorbelegung trägt. Die Vorbelegung urteilt über die Treffer: was sie filtert, fällt weg, was passt, steht vorn. **Was der Beschluss nicht sagt und hier angenommen ist:** (1) gesucht und geblättert wird nur unter dem Ziel des Feldes, nicht unter ganz `Model` — der Wähler nennt den Knoten, der Rand prüft ihn; (2) der Baum neben der Suche bleibt, er lädt wie bei D-1011 erst beim Öffnen; (3) die Vorbelegung urteilt mit den **gespeicherten** Werten der Zeile und ihres Halters, eine neue Zeile zählt mit denen des Halters (wie D-826) — über höchstens 300 Treffer je Anfrage, gezeigt werden 30; (4) im Dialog «Mehrere hinzufügen» gibt es ab der Schwelle nur die Suche, keinen Baum.
- **Eine Stückliste liest die gewählten Sätze aller Zeilen gemeinsam** (`CD-7`, zu [D-1587](../../NewConcept/90-decision-log.md)): ohne Angebot, also beim Fernfeld und beim blossen Zeigen, kannte jede Zeile nur ihren gewählten Satz und las Felder, Einstellungen und Knoten für sein Wort je Zeile neu — gemessen live am 2026-11-29 an «Revisionen» 307 Abfragen statt 249 bei 17 Fernfeldern. Die Zeilen einer Stückliste teilen sich jetzt einen Lesezug; `page-times-check` hält fest, dass fünfzehn Zeilen nicht mehr Abfragen kosten als drei.
- **Die Spalte eines suchenden Wählers ist breit genug für seinen Namen** (zu [D-1587](../../NewConcept/90-decision-log.md)): eine Tabelle in einer Zelle hat feste, gleich breite Spalten — gemessen im Live-Check 42 am 2026-11-29 acht zu je 66 px, «Part» abgeschnitten. Die Zeichnung kennzeichnet Kopf und Zellen einer Spalte, in der gesucht wird; der Kopf gibt ihr 20em, die Tabelle wächst um sie, und die Zelle schneidet die Trefferliste nicht ab. `search-column-check` misst das im Browser.
- **Eine Tabelle in einer Zelle ist nur so breit wie nötig** (zu [D-1587](../../NewConcept/90-decision-log.md)): gemessen im Live-Check 44 am 2026-11-29 war «Revisionen» 4337 px breit, und 9 von 17 Namen der Spalte «Part» endeten mit «…». Die Zeichnung nennt der Tabelle die Zahl ihrer Spalten; die Mindestbreite ist 7em je Spalte, höchstens die 42em von bisher, und die Spalte eines suchenden Wählers bringt ihre 20em mit, ohne den anderen etwas zu nehmen. Ein Name, der länger ist als die Spalte, bricht um. **Angenommen, nicht beschlossen:** 7em je Spalte und das Umbrechen statt einer breiteren Spalte.
- **Eine Verweisliste kann ihre Sätze untereinander zeigen** ([D-1594](../../NewConcept/90-decision-log.md)): *«A reference list under the complex renderer can be set, as a setting at the field, to show its records one below the other instead of as a table … Without the setting the table of D-937 stays.»* Anlass, live gemessen an Satz 45520: 16 Spalten, 3931 px bei 683 px sichtbar. Eingestellt wird es mit der Wahl des Komplex-Renderers am Feld (`set_setting`, `renderer` = `complex`, an der Verwendungsstelle); dann ist jeder Satz ein Kasten, ausgelegt wie der Knoten selbst, und was die Zeile konnte (aus der Liste nehmen), steht oben rechts im Kasten. Eine Tabelle darin hält dieselben festen Spalten wie eine Tabelle in einer Zelle (7em je Spalte, höchstens 42em, die Spalte eines suchenden Wählers 20em) und rollt, wo das nicht reicht, an ihrem Block — gemessen im Live-Check 49 nahmen «Positionen» und «Anschlüsse» im Kasten sonst ihre freie Breite, 1327 und 1075 px bei 637 px. `list-below-check` misst das im Browser bei 683 px. Das gilt auch, wo das Ziel selbst schon den Komplex-Renderer hat und das Feld ihn nur festhält (D-798: dieselbe Zeile nennt das Objekt des Knotens) — gemessen live am 2026-11-29 nach Akt 612513: die Tabelle blieb, weil eine solche Zeile als Glied des Knotens aufgelöst wird; die Auflösung sagt jetzt dazu, dass die Kante es festhält, und die Verweisliste liest das. ⚠️ *Angenommen, nicht beschlossen: dass die Einstellung die vorhandene Renderer-Wahl am Feld ist und kein neuer Schalter (D-1594 nennt den Namen der Einstellung selbst INFERRED; [D-106](../../NewConcept/90-decision-log.md) macht die Anzeige einer Aggregation zur Wahl an der Kante); dass sie nur an Verweislisten wirkt, nicht an mehreren eigenen Teilen; Rahmen und Abstände des Kastens.*
- **Was die zweite Messung fand, und was daraus wurde** (21.11., Knoten Bauplan): «Variante von» fragte je Knoten unter seinem Ziel drei Anweisungen (565 für ein Feld) — die Einstellungen aller Knoten und Besitzer kommen jetzt in einem Zug (`CD-7`). «Revisionen» zeichnet die gewählte Revision samt Stückliste mit, und jede Zeile der Stückliste bildete für ihren Wähler die Worte aller angebotenen Sätze neu (15,7 s bei 108 Abfragen) — die Worte eines Angebots werden jetzt einmal je Angebot gebildet, je Zeile bleiben nur der gewählte Satz, die Vorbelegung und der Baum. Gebaut: ja; live nachgemessen: noch nicht.

## Schmale Lesung ([D-1486](../../NewConcept/90-decision-log.md), 2026-11-19)

```mermaid
flowchart LR
  P["Seite des Moduls"] --> T["Tabelle: Knoten + genannte Felder"]
  T -->|"Feld genannt"| N["eine Anweisung: Werte nur dieser Felder"]
  T -->|"anderes Feld gefragt"| G["Knoten einmal ganz lesen, Zähler +1"]
```

Ein Modul nennt die Felder, die es von einem Knoten liest; die Tür liefert dafür dasselbe wie die ganze Lesung. Ein nicht
genanntes Feld wird nie als leer beantwortet: der Knoten wird einmal ganz gelesen. Gemessen und Zahlen: D-1486. Bewacht von
`model-door-records-check` (gleiche Werte, eine Anweisung). Live ohne Wirkung; im Lager zurückgebaut (D-1491), die Tür-Methode entfernt (D-1489).

## Schlanker Lese-Weg ([D-1489](../../NewConcept/90-decision-log.md), 2026-11-19)

```mermaid
flowchart LR
  M["Modul: Knoten"] --> D["ModelDoor::records"]
  D --> R["Wertzeilen strömen (Query::each)"]
  R --> F["falten: Satz → Feld → Rohwerte"]
  F --> V["Varianten zeigen (D-1208)"]
```

Die Tür faltet die Wertzeilen eines Knotens direkt; es gibt kein Wert-Objekt je Zeile und keine gehaltene Antwort. Was der
Rohwert einer Zeile ist, sagt eine Stelle (`TypedValue::rawOf`). Die schmale Lesung von D-1486 blieb live ohne Wirkung und
ist im Lager zurückgebaut (D-1491); Zahlen stehen in den Beschlüssen.

Die Datenbank ordnet dabei nur nach dem Satz; die Reihenfolge der Werte im Satz stellt die Lesung selbst her ([D-1492](../../NewConcept/90-decision-log.md)): ein Sortierlauf über alle Werte samt Text entfällt.
