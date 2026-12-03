// SPDX-License-Identifier: GPL-3.0-only

'use strict';

// Compiles the plugin's gettext sources (plugin/MediaRecordingQuestion/locale/<lang>/<lang>.po)
// into the .mo files LimeSurvey loads for PluginBase::gT(). Also writes de-informal
// from de, with the formal "Sie" sentences replaced, because LimeSurvey looks up the
// admin language code literally (de, de-informal).
// Usage: node scripts/build-plugin-translations.js [--check]

const fs = require('node:fs');
const path = require('node:path');

const localeRoot = path.join(__dirname, '..', 'plugin', 'MediaRecordingQuestion', 'locale');
const informal = {
  "Laden Sie Benötigtes rechtzeitig herunter; gelöschte Aufnahmen lassen sich nicht wiederherstellen.":
    "Lade Benötigtes rechtzeitig herunter; gelöschte Aufnahmen lassen sich nicht wiederherstellen.",
  "Wählen Sie zwischen 1 und 500 Aufnahmen aus.":
    "Wähle zwischen 1 und 500 Aufnahmen aus.",
  "Wie lange Aufnahmen aufbewahrt werden, konnte nicht vom Upload-Dienst gelesen werden. Fragen Sie vor der Datenerhebung die Administration und laden Sie Benötigtes rechtzeitig herunter.":
    "Wie lange Aufnahmen aufbewahrt werden, konnte nicht vom Upload-Dienst gelesen werden. Frag vor der Datenerhebung die Administration und lade Benötigtes rechtzeitig herunter.",
  "Aufnahmen werden %d Tage nach dem Upload automatisch gelöscht. Laden Sie Benötigtes rechtzeitig auf der Seite „Aufnahmen“ der Umfrage herunter; gelöschte Aufnahmen lassen sich nicht wiederherstellen.":
    "Aufnahmen werden %d Tage nach dem Upload automatisch gelöscht. Lade Benötigtes rechtzeitig auf der Seite „Aufnahmen“ der Umfrage herunter; gelöschte Aufnahmen lassen sich nicht wiederherstellen.",
  "Laden Sie Benötigtes rechtzeitig herunter; gelöschte Aufnahmen lassen sich nicht wiederherstellen. Aufnahmen, die Teilnehmende durch eine neue Aufnahme ersetzt haben, werden beim Abschicken der Antwort gelöscht.":
    "Lade Benötigtes rechtzeitig herunter; gelöschte Aufnahmen lassen sich nicht wiederherstellen. Aufnahmen, die Teilnehmende durch eine neue Aufnahme ersetzt haben, werden beim Abschicken der Antwort gelöscht.",
  "Der Upload-Dienst meldet keine automatische Löschfrist. Fragen Sie die Administration, wie lange Aufnahmen aufbewahrt werden.":
    "Der Upload-Dienst meldet keine automatische Löschfrist. Frag die Administration, wie lange Aufnahmen aufbewahrt werden.",
  'Bitte versuchen Sie es später erneut. Es wurde nichts aufgenommen oder gespeichert. Wenn Sie über eine Rekrutierungsplattform eingeladen wurden, können Sie die Studie dort zurückgeben oder sich an das Studienteam wenden.':
    'Bitte versuche es später erneut. Es wurde nichts aufgenommen oder gespeichert. Wenn du über eine Rekrutierungsplattform eingeladen wurdest, kannst du die Studie dort zurückgeben oder dich an das Studienteam wenden.',
  'Sie haben keine Berechtigung für die Aufnahmen dieser Umfrage.': 'Du hast keine Berechtigung für die Aufnahmen dieser Umfrage.',
};

function unquote(value) {
  return JSON.parse(value.replace(/\\\$/g, '$'));
}

function parsePo(text) {
  const messages = new Map();
  let id = null;
  let str = null;
  let field = null;
  const flush = () => {
    if (id !== null && str !== null) messages.set(id, str);
    id = null; str = null; field = null;
  };
  for (const raw of text.split(/\r?\n/)) {
    const line = raw.trim();
    if (line === '' || line.startsWith('#')) { if (line === '') flush(); continue; }
    let match;
    if ((match = line.match(/^msgid\s+(".*")$/))) { flush(); id = unquote(match[1]); field = 'id'; }
    else if ((match = line.match(/^msgstr\s+(".*")$/))) { str = unquote(match[1]); field = 'str'; }
    else if ((match = line.match(/^(".*")$/))) {
      if (field === 'id') id += unquote(match[1]);
      else if (field === 'str') str += unquote(match[1]);
    } else {
      throw new Error(`Unsupported .po line: ${line}`);
    }
  }
  flush();
  return messages;
}

function buildMo(messages) {
  const entries = [...messages.entries()].sort(([a], [b]) => (Buffer.from(a) < Buffer.from(b) ? -1 : 1));
  const count = entries.length;
  const headerSize = 28;
  const idTable = headerSize;
  const strTable = idTable + count * 8;
  let offset = strTable + count * 8;
  const ids = [];
  const strs = [];
  const chunks = [];
  for (const [id] of entries) {
    const bytes = Buffer.from(id, 'utf8');
    ids.push([bytes.length, offset]);
    chunks.push(bytes, Buffer.from([0]));
    offset += bytes.length + 1;
  }
  for (const [, str] of entries) {
    const bytes = Buffer.from(str, 'utf8');
    strs.push([bytes.length, offset]);
    chunks.push(bytes, Buffer.from([0]));
    offset += bytes.length + 1;
  }
  const head = Buffer.alloc(strTable + count * 8);
  head.writeUInt32LE(0x950412de, 0);
  head.writeUInt32LE(0, 4);
  head.writeUInt32LE(count, 8);
  head.writeUInt32LE(idTable, 12);
  head.writeUInt32LE(strTable, 16);
  head.writeUInt32LE(0, 20);
  head.writeUInt32LE(0, 24);
  ids.forEach(([length, at], index) => { head.writeUInt32LE(length, idTable + index * 8); head.writeUInt32LE(at, idTable + index * 8 + 4); });
  strs.forEach(([length, at], index) => { head.writeUInt32LE(length, strTable + index * 8); head.writeUInt32LE(at, strTable + index * 8 + 4); });
  return Buffer.concat([head, ...chunks]);
}

const check = process.argv.includes('--check');
const outputs = [];
const german = parsePo(fs.readFileSync(path.join(localeRoot, 'de', 'de.po'), 'utf8'));
outputs.push(['de', german]);
outputs.push(['de-informal', new Map([...german].map(([id, str]) => [id, informal[str] || str]))]);

let stale = false;
for (const [language, messages] of outputs) {
  const target = path.join(localeRoot, language, `${language}.mo`);
  const bytes = buildMo(messages);
  if (check) {
    if (!fs.existsSync(target) || !fs.readFileSync(target).equals(bytes)) {
      console.error(`${path.relative(process.cwd(), target)} is out of date; run node scripts/build-plugin-translations.js`);
      stale = true;
    }
  } else {
    fs.mkdirSync(path.dirname(target), {recursive: true});
    fs.writeFileSync(target, bytes);
    console.log(`Wrote ${path.relative(process.cwd(), target)} (${messages.size - 1} messages)`);
  }
}
process.exitCode = stale ? 1 : 0;
