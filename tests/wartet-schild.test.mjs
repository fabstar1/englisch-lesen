// wartetSchild in docs/app.js: „wird übersetzt …“ nur für einen Lauf, der plausibel noch läuft.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const quelle = readFileSync(new URL("../docs/app.js", import.meta.url), "utf8");
const funktion = quelle.match(/function wartetSchild\(e, sonst\) \{[\s\S]*?\n\}\n/);
assert.ok(funktion, "wartetSchild nicht in docs/app.js gefunden");

const JETZT = 1_800_000_000;
const el = (tag, attrs) => ({ tag, ...attrs });
const wartetSchild = new Function("el", "Date", `${funktion[0]}; return wartetSchild;`)(el, { now: () => JETZT * 1000 });

test("frischer Lauf: wird übersetzt", () => {
  assert.equal(wartetSchild({ status: "arbeit", seit: JETZT - 60 }, "x").text, "wird übersetzt …");
  assert.equal(wartetSchild({ status: "arbeit", seit: JETZT - 3 * 3600 + 1 }, "x").text, "wird übersetzt …");
});

test("toter Lauf (älter als 3 Stunden oder ohne seit): zeigt das Warteschild", () => {
  assert.equal(wartetSchild({ status: "arbeit", seit: JETZT - 3 * 3600 }, "noch nicht übersetzt").text, "noch nicht übersetzt");
  assert.equal(wartetSchild({ status: "arbeit" }, "wartet auf Verarbeitung").text, "wartet auf Verarbeitung");
  assert.equal(wartetSchild({ status: "arbeit", seit: JETZT - 99999, translate: true, targetLevel: "B1" }, "x").text, "wird ins Englische übersetzt, B1");
});

test("fehlgeschlagen und wartend bleiben wie bisher", () => {
  assert.equal(wartetSchild({ status: "fehler", grund: "Paywall" }, "x").text, "fehlgeschlagen: Paywall");
  assert.equal(wartetSchild({}, "wartet auf Verarbeitung").text, "wartet auf Verarbeitung");
});
