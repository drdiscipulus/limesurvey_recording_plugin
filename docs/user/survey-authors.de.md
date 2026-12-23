# Anleitung für Studienautor:innen

Für Studienautor:innen, die einer LimeSurvey-Umfrage Audio- oder Videoantworten
hinzufügen. Die englische Fassung ist der
[Guide For Survey Authors](survey-authors.md).

## Eine Aufnahmefrage anlegen

Teilnehmende nehmen im Browser auf; die Aufnahme wird auf einen eigenen Server
hochgeladen, und LimeSurvey speichert einen kurzen signierten Verweis wie
`rec_s1_...`. Wie Sie eine Aufnahmefrage anlegen, hängt vom Editor ab. Beide
Wege ergeben dieselbe Aufnahmefunktion, dieselben Einstellungen, Dateien und
dieselbe Seite **Aufnahmen**.

**Klassischer Editor (empfohlen).** Er hat eigene Fragetypen:

1. Fügen Sie eine Frage hinzu und wählen Sie in der Liste der Fragetypen
   **Audio recording** oder **Video recording** (Gruppe **Recordings**; die
   Namen sind englisch, weil LimeSurvey Namen eigener Fragetypen nicht
   übersetzt).
2. Geben Sie den Fragetext ein und aktivieren Sie **Zwingend notwendig**, wenn
   eine Aufnahme erforderlich ist.
3. Die Aufnahme-Einstellungen (siehe unten), auch der Technik-Check, stehen
   im Abschnitt „Aufnahme“.

![Fragetypen Audio recording und Video recording im klassischen Editor](../images/create-classic-editor.png)

**Neuer Editor (Standard in LimeSurvey 7).** Er bietet nur die Fragetypen von
LimeSurvey selbst an. Eine Aufnahmefrage ist dort eine Frage vom Typ **Kurzer
Text** mit der Einstellung **Antwort aufnehmen**:

1. Fügen Sie eine Frage hinzu und wählen Sie **Kurzer Text**.
2. Geben Sie den Fragetext ein und aktivieren Sie **Zwingend notwendig**, wenn
   eine Aufnahme erforderlich ist.
3. Schalten Sie die Einstellungen rechts auf **Erweitert**, öffnen Sie unten
   den Abschnitt **Aufnahme** und stellen Sie **Antwort aufnehmen** auf
   **Audioaufnahme** oder **Videoaufnahme**.

![Antwort aufnehmen bei einer Frage vom Typ Kurzer Text im neuen Editor](../images/create-new-editor.png)

In beiden Editoren zeigt die Frage selbst ein Textfeld; die Aufnahmefunktion
erscheint erst in der laufenden Umfrage. Prüfen Sie das Ergebnis deshalb in der
Vorschau.

Eine Frage vom Typ **Audio recording** oder **Video recording** öffnet der
neue Editor mit dem Hinweis, dass der Fragetyp dort noch nicht unterstützt
wird: Bearbeiten Sie sie im klassischen Editor (Schaltfläche **Zurück zum
klassischen Editor** im neuen Editor). Die Umfrage läuft in beiden Fällen.
Eine Frage vom Typ Kurzer Text mit **Antwort aufnehmen** lässt sich in beiden
Editoren bearbeiten.

**Hinweis zum neuen Editor.** Er zeigt die Beschriftungen der Einstellungen,
aber nicht ihre Hilfetexte (die Erklärungen stehen in dieser Anleitung und im
klassischen Editor). Er speichert jede Änderung im Hintergrund: Ändern Sie
eine Einstellung nach der anderen, und wenn eine Einstellung unverändert
aussieht, nachdem die Seite zur Ruhe gekommen ist, setzen Sie sie erneut oder
öffnen Sie die Frage noch einmal.

Bleibt „Antwort aufnehmen“ auf **Aus (Textantwort)**, ist die Frage ein
normales Textfeld. Die Seite **Aufnahmen** der Umfrage warnt, wenn keine Frage
der Umfrage aufnimmt, und ihr Fragefilter zeigt Medium und Qualität jeder Frage
mit Aufnahmen. So fällt eine vergessene Einstellung schnell auf.

Die Aufnahmefunktion folgt der Sprache der Umfrage. Englisch und Deutsch sind
enthalten; andere Sprachen fallen auf Englisch zurück.

## Was Teilnehmende sehen

1. `Start`, dann den Zugriff auf Mikrofon (und Kamera) erlauben.
2. Die Geräte werden vorbereitet, ein Countdown 3–2–1 läuft, dann beginnt die
   Aufnahme mit einem Timer. Ein grüner Pegelbalken („Mikrofon“) bewegt sich,
   während Teilnehmende sprechen.
3. `Beenden` schließt die Aufnahme ab. `Vorschau`/`Pause` spielt sie ab,
   `Verwerfen` beginnt von vorn.
4. `Speichern` lädt sie hoch. „Aufnahme gespeichert.“ bestätigt den Erfolg.
5. Danach nimmt `Ersetzen` eine neue Fassung auf (die gespeicherte bleibt
   gültig, bis die neue gespeichert ist), und `Löschen` entfernt die Aufnahme
   nach einer Bestätigung vom Server.

Die Schaltflächen sind für Smartphones und Tablets angeordnet. Die Schritte
nach vorn (`Start`, `Pause`/`Fortsetzen`, `Vorschau`, `Beenden`, `Speichern`,
`Ersetzen`) stehen in der oberen Reihe, jeder immer an derselben Stelle. Was
eine Aufnahme verwirft oder löscht (`Abbrechen` beim Gerätestart,
`Verwerfen`, `Löschen`), steht getrennt in einer zurückhaltenden Reihe unter
einer Linie. Ein Doppeltipp trifft daher nie eine solche Schaltfläche statt
der zuvor angetippten. Eine gerade erschienene Schaltfläche ignoriert Tipps
für einen Sekundenbruchteil (die Bedienung per Tastatur wird nicht
verzögert), und `Verwerfen` und `Löschen` fragen in einem Dialog nach, dessen
Bestätigung kurz gesperrt und in dem „Aufnahme behalten“ vorausgewählt ist.

Gespeichert wird immer erst mit einem Klick auf `Speichern`, auch wenn die
maximale Dauer eine Aufnahme beendet. Wer mit einer nicht gespeicherten
Aufnahme weitergehen will, sieht „Bitte speichern oder verwerfen Sie Ihre
Aufnahme, bevor Sie fortfahren.“ Die Pflichtfrage-Meldung von LimeSurvey
verschwindet, sobald eine Aufnahme gespeichert ist.

Eine nicht gespeicherte Aufnahme geht verloren, wenn die Seite neu geladen oder
geschlossen wird; der Browser fragt vorher nach. Danach steht dort „Ihre letzte
Aufnahme wurde nicht gespeichert. Bitte nehmen Sie erneut auf.“, und die
Aufnahme beginnt von vorn. Eine vorher gespeicherte Aufnahme bleibt erhalten.

### Tonwarnungen

- Während der Aufnahme erscheint nach fünf Sekunden ohne Ton „Wir hören
  nichts. ...“ und verschwindet, sobald wieder Ton ankommt.
- Nach `Beenden` zeigt eine Aufnahme ohne Ton „In Ihrer Aufnahme war kein Ton
  zu hören. ...“. Teilnehmende können sie trotzdem speichern, werden aber
  gebeten, ihr Mikrofon zu prüfen und erneut aufzunehmen.

Stumme Aufnahmen liegen fast immer an einem stummgeschalteten oder falschen
Mikrofon; durch die Warnungen bemerken Teilnehmende das schon während der
Umfrage und nicht erst hinterher.

### Probleme beim Hochladen

Fehler zeigen eine verständliche Meldung und einen Fehlercode, zum Beispiel
„(Fehlercode: INVALID_MEDIA)“. Schicken Teilnehmende einen Screenshot, erkennt
die Administration am Code, was passiert ist. `Speichern` wird nur dann erneut
angeboten, wenn ein neuer Versuch helfen kann (Verbindungs- oder
Serverprobleme); sonst nennt die Meldung, was zu tun ist, etwa neu aufnehmen
oder die Seite neu laden.

## Die Aufgabe erst nach dem Aufnahmestart zeigen

Wer die Aufgabe vor der Aufnahme sieht, kann eine Antwort vorbereiten oder
sich eine schreiben lassen und sie vorlesen. Damit die Aufgabe erst erscheint,
wenn die Aufnahme läuft, setzen Sie sie im Fragetext (Quelltext-Ansicht des
Editors) in ein Element mit der Klasse `mrq-prompt`:

```html
<p>Klick auf Start. Deine Aufgabe erscheint, sobald die Aufnahme beginnt.</p>
<div class="mrq-prompt">
  <p>Denk an das letzte Mal, als ein Kunde eine Rechnung deutlich zu spät
  bezahlt hat. Was hast du an dem Tag als Erstes getan?</p>
</div>
```

Alles außerhalb des Elements bleibt sichtbar. Die Aufgabe erscheint nach dem
Countdown 3–2–1 und bleibt danach sichtbar (auch bei einer neuen Aufnahme,
nach dem Neuladen mit gespeicherter Aufnahme und wenn der Browser nicht
aufnehmen kann). Kombinieren lässt sich das mit LimeSurveys eigenen
Funktionen, etwa frühere Antworten in die Aufgabe einsetzen oder sie per
Gleichung aus einem Pool ziehen. Die Aufgabe steht weiterhin im Quelltext der
Seite: Das verhindert Vorbereitung, nicht ein Programm, das die Seite ausliest.

## Bedingungen auf Aufnahmen

Andere Fragen können von einer Aufnahme abhängen. Die Bedingung
`!is_empty(VOICE)` (mit dem Code der Aufnahmefrage) ist erfüllt, sobald eine
Aufnahme gespeichert ist, und nicht mehr, wenn sie gelöscht wird, auch für
Fragen auf derselben Seite. Blendet eine Bedingung eine Aufnahmefrage aus,
während jemand aufnimmt, endet die Aufnahme, und Mikrofon und Kamera werden
ausgeschaltet.

## Technik-Check

Probleme mit der Aufnahme sollen sich zeigen, bevor Teilnehmende Zeit in die
Studie investieren. Stellen Sie eine kurze Aufnahmefrage an den Anfang der
Umfrage und schalten Sie in ihren Einstellungen unter `Aufnahme` die
Option „Als Technik-Check verwenden“ ein. Den Fragetext schreiben Sie selbst,
zum Beispiel:

> Kurzer Technik-Check vor dem Start: Bitte klicken Sie auf Start und sagen Sie
> „eins, zwei, drei, vier, fünf“. Klicken Sie dann auf Beenden und Speichern.

Der Check ist nur mit einer gespeicherten Aufnahme von mindestens 3 Sekunden
(fest eingestellt) mit hörbarem Ton bestanden; andernfalls bleibt `Speichern`
ausgeblendet, und ein Hinweis erklärt, was zu beheben ist. Teilnehmende sehen
dann „Technik-Test erfolgreich. Sie können fortfahren.“

Ist ein technisches Problem nachgewiesen (der Browser kann nicht aufnehmen,
kein Mikrofon, das Aufnahmeformat wird abgelehnt, zwei stumme Versuche,
wiederholte Fehler der Geräte oder beim Hochladen), erscheint die Schaltfläche
„Studie beenden“. Ein verweigerter Mikrofonzugriff zählt nicht, sodass sich der Check
auf diesem Weg nicht umgehen lässt. Nach der Bestätigung werden Teilnehmende
ausgesteuert:

- Mit einer **Screen-out-URL** (Einstellung der Check-Frage) werden sie dorthin
  weitergeleitet, zum Beispiel zum Screen-out-Link Ihres Panels. Platzhalter
  funktionieren wie bei der End-URL der Umfrage; für einen URL-Parameter wie
  `{PASSTHRU:PROLIFIC_PID}` legen Sie den Parameter zuerst unter
  `Panel-Integration` der Umfrage an.
- Ohne URL erklärt ein Abschlusstext, dass eine technische Voraussetzung nicht
  erfüllt ist.

Die Antwort bleibt unvollständig, und ihre Antwort auf die Check-Frage lautet
`TECHFAIL:<Grund>` (zum Beispiel `TECHFAIL:NO_SOUND`), sodass sich diese Fälle
in Exporten leicht filtern lassen. Aufnahmen aus dem Check werden wie andere
Aufnahmen gespeichert.

## Aufnahme-Einstellungen

Beide Editoren zeigen dieselben Einstellungen.

| Einstellung | Bedeutung | Standardwert |
| --- | --- | --- |
| Antwort aufnehmen | Aus (Textantwort), Audioaufnahme, Videoaufnahme | Aus (Textantwort) |
| Maximale Dauer (Sekunden) | die Aufnahme stoppt bei dieser Länge zur Durchsicht; höchstens die Grenze des Servers (meist 300 s) | 120 bei Audio, 180 bei Video |
| Mindestdauer (Sekunden) | eine kürzere Aufnahme lässt sich nicht speichern; Teilnehmende sehen „Ihre Aufnahme ist kürzer als … Sekunden“ und nehmen erneut auf. Wird nur im Browser geprüft | leer (kein Minimum) |
| Neu aufnehmen erlauben | `Ersetzen` nach dem Speichern anbieten | an |
| Qualität | Standard oder Hoch, siehe unten | Standard |
| Als Technik-Check verwenden, Screen-out-URL | siehe [Technik-Check](#technik-check) | aus, leer |

Alles andere ist fest eingestellt: Timer und Status werden angezeigt, der
Technik-Check verlangt 3 Sekunden mit Ton, und die Grenze für die Dateigröße
ergibt sich aus Dauer und Qualität.

| Qualität | Audiofrage | Videofrage | Geeignet für |
| --- | --- | --- | --- |
| Standard | Opus mono 48 kbit/s, Echounterdrückung, Rauschunterdrückung und automatische Pegelanpassung an (etwa 0,36 MB pro Minute) | 360p, 24 fps, etwa 500 kbit/s (etwa 4 MB pro Minute) | Transkription (zum Beispiel mit Whisper), Anhören, Erkennen, dass eine reale Person spricht |
| Hoch | Opus mono 128 kbit/s, **keine** Verarbeitung im Browser (etwa 1 MB pro Minute) | 720p, 30 fps, etwa 2,5 Mbit/s (etwa 19 MB pro Minute) | akustische Stimmanalyse (Praat, openSMILE: Grundfrequenz, Jitter, Shimmer, Formanten); Auswertung von Gesichtsausdrücken |

Wählen Sie **Hoch nur für Auswertungen**. Audio in Qualität Hoch klingt in
lauter Umgebung schlechter als Standard, weil der Browser Rauschen und Echo
nicht mehr filtert; bitten Sie Teilnehmende um einen ruhigen Raum und nach
Möglichkeit um Kopfhörer. Bei Video in Qualität Hoch bitten Sie um ein frontal
sichtbares Gesicht und Licht von vorne und halten Aufnahmen bei 1–2 Minuten.
Die Seite „Aufnahmen“ zeigt für jede Aufnahme, was die Geräte tatsächlich
geliefert haben (Auflösung, Bildrate, Abtastrate, Verarbeitung), denn Browser
behandeln die angeforderten Einstellungen nur als Wünsche.

„Weiter“ bleibt anklickbar; leere Pflichtantworten fängt die
Pflichtfrage-Prüfung von LimeSurvey ab.

### Wie lange Aufnahmen aufbewahrt werden

Die Editoren nennen die Aufbewahrungsfrist Ihres Servers: Bei zum Beispiel 60
Tagen heißt die Einstellung im neuen und im klassischen Editor **Antwort
aufnehmen (Löschung nach 60 Tagen)**, und der klassische Frageeditor zeigt
zusätzlich den Hinweis „Aufnahmen werden 60 Tage nach dem Hochladen automatisch gelöscht“ (auch in der
Hilfe der Einstellung). Derselbe Hinweis steht oben auf der Seite „Aufnahmen“.
Laden Sie Benötigtes vor diesem Datum herunter; gelöschte Aufnahmen lassen sich
nicht wiederherstellen. Kann die Frist nicht vom Upload-Dienst gelesen werden,
sagt der Hinweis das, statt eine Zahl zu nennen.

Nehmen Teilnehmende erneut auf, wird nur die Aufnahme in der abgeschickten
Antwort behalten; die ersetzten Aufnahmen werden beim Abschicken der Antwort
gelöscht.

Auch Aufnahmen ohne abgeschickte Antwort werden gelöscht, in der Regel nach zwei
Tagen: von Teilnehmenden, die die Umfrage verlassen, „Umfrage verlassen und
Antworten löschen“ gewählt oder eine volle Quote getroffen haben, und von
Antworten, die Sie gelöscht haben. Unfertige Antworten, die noch fortgesetzt
werden können („Später fortfahren“ oder Zugangscode), behalten ihre Aufnahmen.

**Bevor Sie eine Umfrage löschen,** löschen Sie ihre Aufnahmen auf der Seite
„Aufnahmen“. Danach gibt es diese Seite nicht mehr, und die Dateien bleiben bis
zum Ende der Aufbewahrungsfrist auf dem Server.

## Auf Aufnahmen zugreifen

Die Seite **Aufnahmen** einer Umfrage erreichen Sie auf drei Wegen:

- auf der klassischen Seite **Antworten** (Umfragemenü **Antworten** in der
  klassischen Oberfläche) über die Schaltfläche **Aufnahmen** oben;
- auf den klassischen Einstellungsseiten der Umfrage über das Menü
  **Werkzeuge**, Eintrag **Aufnahmen**;
- aus dem neuen Editor: Seine eigene Antwortseite hat keinen Link zu den
  Aufnahmen. Klicken Sie oben auf **Zurück zum klassischen Editor** und nehmen
  Sie einen der beiden Wege oben, oder legen Sie ein Lesezeichen auf die
  Adresse der Seite, zum Beispiel
  `https://survey.example.org/index.php/admin/pluginhelper?sa=sidebody&plugin=MediaRecordingQuestion&method=recordingsPage&surveyId=123456`
  (mit Ihrem Server und Ihrer Umfrage-ID).

Dafür brauchen Sie das Recht, die Antworten der Umfrage zu lesen; fehlt der
Eintrag, wenden Sie sich an die Person, der die Umfrage gehört, oder an die
LimeSurvey-Administration.
Die Seite funktioniert wie die Seite der Antworten:

- die Brotkrumennavigation führt über die Antworten und Statistiken der
  Umfrage zu **Aufnahmen**, und **Zurück zu den Antworten** führt dorthin
  zurück;
- eine Zeile oben nennt, wann Aufnahmen automatisch gelöscht werden, daneben
  steht **Alle Aufnahmen als ZIP herunterladen**;
- die Tabelle zeigt Antwort-ID, Frage, Zeitpunkt des Hochladens, Größe, Dauer
  und das Löschdatum (hervorgehoben, wenn höchstens sieben Tage bleiben); die
  Köpfe der beiden Datumsspalten nennen ihre Zeitzone (UTC, sofern die
  Administration keine andere eingestellt hat); das Info-Symbol neben der Frage
  zeigt, was die Geräte geliefert haben (Auflösung, Abtastrate, Verarbeitung),
  `recordings.csv` enthält es vollständig;
- die Zeile unter den Spaltenköpfen filtert nach Antwort-ID und Frage; ein
  Klick auf einen Spaltenkopf sortiert (Antwort-ID, Frage, Hochgeladen, Größe,
  Dauer);
- unten: die Anzahl der angezeigten Ergebnisse, die Zeilen pro Seite (5, 10,
  20, 50, 100, 250 oder 500; standardmäßig 20) und die Seitensteuerung; Filter,
  Sortierung und Seitengröße bleiben beim Blättern erhalten;
- das Menü **...** einer Zeile lädt diese Aufnahme herunter oder löscht sie;
  markieren Sie Zeilen (oder alle mit dem Kästchen im Tabellenkopf) für
  **Auswahl als ZIP herunterladen** oder **Auswahl löschen**.

![Die Seite „Aufnahmen“ mit Filtern, Aktionsmenü und Seitensteuerung](../images/recordings-page.png)

Markieren Sie Zeilen, um mehrere Aufnahmen auf einmal herunterzuladen oder zu
löschen:

![Auswahl mit Sammelaktionen](../images/recordings-selection.png)

Zum Löschen brauchen Sie das Recht, Antworten zu löschen, und Sie werden um
Bestätigung gebeten; gelöschte Aufnahmen verschwinden aus der Liste (das
Protokoll des Upload-Dienstes hält fest, wer was gelöscht hat). Die Seite folgt
Ihrer Sprache in der LimeSurvey-Administration (Deutsch oder Englisch). Die
Seite spielt Aufnahmen nicht ab: Laden Sie sie herunter und verwenden Sie Ihre
eigenen Werkzeuge.

Heruntergeladene Dateien heißen `<responseId>_<questionCode>.<ext>`, zum
Beispiel `42_interview.webm`: die LimeSurvey-Antwort-ID, in der die Aufnahme
gespeichert ist, und der Code der Aufnahmefrage. Eine Aufnahme ohne
gespeicherte Antwort heißt `no-response_<questionCode>_<id>.<ext>`, wobei
`<id>` der zufällige Teil ihres Verweises ist. Der Download funktioniert auch,
nachdem die Umfrage deaktiviert oder erneut aktiviert wurde. Die Aufnahmen
eines Pretests stehen dann weiter in der Liste, neben denen der Hauptstudie und
mit den Antwort-IDs aus den archivierten Antworten. Um beides zu trennen, laden
Sie die Aufnahmen des Pretests herunter oder löschen Sie sie, bevor Sie die
Umfrage für die Hauptstudie aktivieren. Um Aufnahmen einer Panel- oder
Teilnehmenden-ID zuzuordnen, behalten Sie diese ID in der Umfrage (zum Beispiel
über die Panel-Integration der Umfrage) und verknüpfen über die Antwort-ID im
LimeSurvey-Export.

Das ZIP enthält außerdem `recordings.csv` mit einer Zeile pro Datei: Dateiname,
der als Antwort gespeicherte Verweis (`rec_s1_...`), Antwort-ID, Frage, Medium
und Dateityp, Größe, Dauer, Zeitpunkt des Hochladens und Löschdatum (beide in
UTC nach ISO 8601, zum Beispiel `2026-12-02T14:05:00+00:00`), eine
SHA-256-Prüfsumme, die Qualität und was die Geräte geliefert haben. Eine
Aufnahme, die Teilnehmende durch erneutes Aufnehmen ersetzt haben, ist nicht
aufgeführt und wird beim Abschicken der Antwort gelöscht.

Aufnahmen werden nach der Aufbewahrungsfrist des Servers automatisch gelöscht,
gerechnet ab dem Hochladen. Laden Sie Forschungsdaten vor Ablauf dieser Frist
herunter; der Verweis bleibt in LimeSurvey erhalten, auch wenn die Datei
gelöscht ist.

## Vor dem Start einer Studie

Ein breiter Test auf verschiedenen Endgeräten steht noch aus: Version 2.2.0
wurde auf einem iPhone (Safari) von Hand ausprobiert, iPad, Mac und Chrome auf
Android sind noch nicht auf echten Geräten getestet. Machen Sie vor jedem
Feldstart einen Pretest. Legen Sie auf jedem Gerätetyp, den Ihre Teilnehmenden
nutzen, eine kleine Testantwort an:

| Gerät | Technik-Check bestanden | Aufnahme gespeichert | Pegelbalken bewegt sich |
| --- | --- | --- | --- |
| iPhone (Safari) | | | |
| Android (Chrome) | | | |
| Computer (Chrome/Edge oder Firefox) | | | |

Prüfen Sie außerdem einmal mit stummgeschaltetem Mikrofon, dass die Warnungen
und bei einer Check-Frage „Studie beenden“ erscheinen. Prüfen Sie dann, dass
die heruntergeladenen Dateien die erwarteten Antwort-IDs und Fragecodes tragen,
dass eine berechtigte Forscherin oder ein berechtigter Forscher die
Testdateien herunterladen kann und dass die Aufbewahrungsfrist zum Projektplan
passt.

Wenden Sie sich an die Server-Administration, wenn „Antwort aufnehmen“ fehlt,
das Hochladen wiederholt fehlschlägt oder die Aufbewahrungsfrist geändert
werden muss.
