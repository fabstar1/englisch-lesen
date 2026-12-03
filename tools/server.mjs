// Verbindung der Werkzeuge zum Server: ruft docs/api.php dort über SSH als Site-User stilno auf.
// Anmeldung als fab mit SSH-Schlüssel (Host-Alias "server" in ~/.ssh/config), danach sudo.
import { spawnSync } from "node:child_process";
import { existsSync } from "node:fs";

// Am Windows-Rechner kann nur der Windows-SSH-Client den Schlüssel aus dem Agenten nutzen.
const WINDOWS_SSH = "C:/Windows/System32/OpenSSH/ssh.exe";
export const SSH = process.env.EL_SSH || (process.platform === "win32" && existsSync(WINDOWS_SSH) ? WINDOWS_SSH : "ssh");
export const HOST = process.env.EL_SERVER || "server";
export const WEB = "/home/stilno/htdocs/www.stilno.de/englisch-lesen";
export const DATEN = "/home/stilno/daten/englisch-lesen";

/**
 * Ruft api.php auf dem Server auf und liefert die Ausgabe. Wirft mit der Fehlermeldung des Servers.
 * Argumente gehen durch die Shell auf dem Server: nur geprüfte Ids und Dateinamen übergeben.
 */
export function api(args, eingabe) {
  for (const a of args) {
    if (!/^[A-Za-z0-9._-]+$/.test(a)) throw new Error(`Ungültiges Argument: ${a}`);
  }
  const r = spawnSync(SSH, [HOST, "cd /tmp && sudo -u stilno php8.5", `${WEB}/api.php`, ...args], {
    input: eingabe,
    encoding: "utf8",
    maxBuffer: 256 * 1024 * 1024,
  });
  if (r.error) throw new Error(`SSH lässt sich nicht starten: ${r.error.message}`);
  if (r.status !== 0) throw new Error((r.stderr || `api.php endete mit Code ${r.status}`).trim());
  return r.stdout;
}
