// Einrichtung: das Skript, das root ausführt, geht per SSH vom Rechner und liegt nicht auf dem Server.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const lies = (pfad) => readFileSync(new URL(`../${pfad}`, import.meta.url), "utf8");

test("deploy lässt einrichten.sh aus dem Archiv", () => {
  assert.match(lies("tools/deploy.mjs"), /"--exclude=arbeiter\/einrichten\.sh"/);
});

test("npm run einrichten startet tools/einrichten.mjs", () => {
  assert.equal(JSON.parse(lies("package.json")).scripts.einrichten, "node tools/einrichten.mjs");
});

test("einrichten.mjs schickt das lokale Skript base64-kodiert per sudo bash -c", () => {
  const q = lies("tools/einrichten.mjs");
  assert.match(q, /arbeiter", "einrichten\.sh"/);
  assert.match(q, /sudo bash -c "\$\(echo \$\{Buffer\.from\(skript\)\.toString\("base64"\)\} \| base64 -d\)"/);
  assert.match(q, /stdio: "inherit"/);
});

test("einrichten.sh: LF, Shebang, keine Anleitung mit Pfad auf dem Server, Eingabe aus /dev/null", () => {
  const s = lies("arbeiter/einrichten.sh");
  assert.ok(s.startsWith("#!/usr/bin/env bash\n"));
  assert.ok(!s.includes("\r"));
  assert.match(s, /npm run einrichten/);
  assert.ok(!/sudo bash \/home\/stilno\/englisch-lesen-ki\/einrichten\.sh/.test(s));
  assert.match(s, /claude --version <\/dev\/null/);
});

test("einrichten.sh: Sandbox einmal als Feld, Unit und Probe daraus; Probe ist arbeiter.php --probe", () => {
  const s = lies("arbeiter/einrichten.sh");
  assert.equal((s.match(/^SANDBOX=\(/gm) || []).length, 1);
  assert.ok(s.includes("$(printf '%s\\n' \"${SANDBOX[@]}\")"));
  assert.ok(s.includes("for p in \"${DIENST[@]}\" \"${SANDBOX[@]}\"; do props+=(-p \"$p\"); done"));
  assert.ok(s.includes("systemd-run --wait --pipe --quiet \"${props[@]}\" /usr/bin/php8.5 $KI/arbeiter.php --probe </dev/null"));
  assert.ok(!/^ProtectSystem=/m.test(s), "Sandbox-Zeilen stehen nicht noch einmal fest in der Unit");
});
