// Alle tests/*.test.php: mit dem PHP am Rechner, wenn es mbstring hat, sonst mit PHP 8.5 in Docker.
import { spawnSync } from "node:child_process";
import { readdirSync } from "node:fs";

const tests = readdirSync("tests").filter((f) => f.endsWith(".test.php")).sort().map((f) => `tests/${f}`);
const lokal = spawnSync("php", ["-r", "exit(extension_loaded('mbstring') ? 0 : 1);"], { stdio: "ignore" });
let fehler = 0;
for (const test of tests) {
  console.log(`== ${test}`);
  const r = lokal.status === 0
    ? spawnSync("php", [test], { stdio: "inherit" })
    : spawnSync("docker", ["run", "--rm", "-v", `${process.cwd()}:/app`, "-w", "/app", "php:8.5-cli", "php", test], { stdio: "inherit" });
  if (r.error) {
    console.error(`Weder PHP mit mbstring noch Docker gefunden: ${r.error.message}`);
    process.exit(1);
  }
  if (r.status !== 0) fehler++;
}
console.log(fehler ? `${fehler} Testdatei(en) mit Fehlern` : "Alle PHP-Tests bestanden");
process.exit(fehler ? 1 : 0);
