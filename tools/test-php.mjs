// Tests für docs/api.php: mit dem PHP am Rechner, wenn es mbstring hat, sonst mit PHP 8.5 in Docker.
import { spawnSync } from "node:child_process";

const test = "tests/api.test.php";
const lokal = spawnSync("php", ["-r", "exit(extension_loaded('mbstring') ? 0 : 1);"], { stdio: "ignore" });
const r = lokal.status === 0
  ? spawnSync("php", [test], { stdio: "inherit" })
  : spawnSync("docker", ["run", "--rm", "-v", `${process.cwd()}:/app`, "-w", "/app", "php:8.5-cli", "php", test], { stdio: "inherit" });
if (r.error) console.error(`Weder PHP mit mbstring noch Docker gefunden: ${r.error.message}`);
process.exit(r.status ?? 1);
