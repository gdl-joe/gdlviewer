// src/extension.ts
// GDL Viewer in VS Code: live preview of the object of the active GDL file (the local viewer
// server, bin/dev-viewer.sh, in a webview beside the editor), interpreter errors and unknown
// commands at the source line, PRINT output in an output channel.
import * as vscode from "vscode";
import * as cp from "child_process";
import * as fs from "fs";
import * as http from "http";
import * as os from "os";
import * as path from "path";
import { addRoot, buildDiagnostics, fileOf, isPlaceable, objectDirOf, projectOf, rootFor, sourceRoots, underRoots, type Severity, type ViewerResult } from "./sources";

let panel: vscode.WebviewPanel | undefined;
let shownDir: string | undefined;
let server: cp.ChildProcess | undefined;
/** folder of the extension (bundled server, static PHP) and its storage (imported objects, caches) */
let extensionDir = "";
let storageDir = "";
let collection: vscode.DiagnosticCollection;
let channel: vscode.OutputChannel;
let status: vscode.StatusBarItem;
let state: vscode.Memento;
let lastPrints = "";
/** folders of the last result: needed to find the file of a clicked body (fileOf) */
let lastFolders: { dir: string; dirs: Record<string, string> } | undefined;

const cfg = () => vscode.workspace.getConfiguration("gdlViewer");
/**
 * Settings that start a program or choose what it serves: only from the user / machine settings,
 * never from a workspace (.vscode/settings.json of an opened folder could otherwise run any script).
 */
function machineSetting<T>(key: string, fallback: T): T {
  const i = cfg().inspect<T>(key);
  return i?.globalValue ?? i?.defaultValue ?? fallback;
}
const port = () => machineSetting<number>("port", 8090);
const home = (p: string) => p.replace(/^~(?=\/|$)/, os.homedir());
/** Folders with the GDL projects (gdlViewer.sourceRoot: one or a list). */
const roots = () => sourceRoots(machineSetting<unknown>("sourceRoot", []), os.homedir());
/** Roots the own server was started with: a changed setting restarts it. */
let serverRoots = "";

export function activate(context: vscode.ExtensionContext) {
  state = context.globalState;
  extensionDir = context.extensionPath;
  storageDir = context.globalStorageUri.fsPath;
  collection = vscode.languages.createDiagnosticCollection("gdl-viewer");
  channel = vscode.window.createOutputChannel("GDL Viewer");
  status = vscode.window.createStatusBarItem(vscode.StatusBarAlignment.Right, 100);
  status.command = "gdlViewer.open";
  context.subscriptions.push(
    collection, channel, status,
    vscode.commands.registerCommand("gdlViewer.open", () => open()),
    vscode.commands.registerCommand("gdlViewer.stopServer", () => stopServer(true)),
    vscode.commands.registerCommand("gdlViewer.licenses", () => showLicenses()),
    vscode.window.onDidChangeActiveTextEditor(e => onEditor(e)),
    vscode.window.onDidChangeActiveColorTheme(() => panel?.webview.postMessage({ type: "theme", theme: theme() })),
    vscode.workspace.onDidChangeConfiguration(e => {
      if (e.affectsConfiguration("gdlViewer.sourceRoot")) void restartForRoots().then(reloadPanel);
    }),
  );
  onEditor(vscode.window.activeTextEditor);
}

/** Licence files packed into the extension (build-standalone.sh): choose one and open it. */
async function showLicenses() {
  const de = vscode.env.language.startsWith("de");
  const items = [
    { label: "Graphisoft Public Permissions", description: "GRAPHISOFT-PUBLIC-PERMISSIONS.pdf", file: "GRAPHISOFT-PUBLIC-PERMISSIONS.pdf" },
    { label: de ? "Hinweise und Fremdkomponenten" : "Notices and third-party components", description: "NOTICE.md", file: "NOTICE.md" },
    { label: de ? "Lizenz GNU AGPL-3.0" : "Licence GNU AGPL-3.0", description: "LICENSE", file: "LICENSE" },
  ];
  const pick = await vscode.window.showQuickPick(items, { title: de ? "GDL Viewer: Lizenzen und Graphisoft-Erlaubnis" : "GDL Viewer: Licences and Graphisoft permissions" });
  if (!pick) return;
  // vsce packs LICENSE as LICENSE.txt
  const file = [pick.file, `${pick.file}.txt`].map(f => path.join(extensionDir, f)).find(f => fs.existsSync(f)) ?? path.join(extensionDir, pick.file);
  const uri = vscode.Uri.file(file);
  if (!fs.existsSync(uri.fsPath)) {
    void vscode.window.showErrorMessage(`GDL Viewer: ${de ? "Datei fehlt" : "File missing"} – ${uri.fsPath}`);
    return;
  }
  if (pick.file.endsWith(".pdf")) {
    // VS Code shows no PDF itself: the system's PDF program
    await vscode.env.openExternal(uri);
  } else if (pick.file.endsWith(".md")) {
    await vscode.commands.executeCommand("markdown.showPreview", uri);
  } else {
    await vscode.window.showTextDocument(uri, { preview: true });
  }
}

export function deactivate() {
  stopServer(false);
}

/** Object folder of the active editor, if it is a GDL source (02_source layout or HSF). */
function activeObject(editor = vscode.window.activeTextEditor): string | null {
  return editor && editor.document.uri.scheme === "file" ? objectDirOf(editor.document.uri.fsPath) : null;
}

function onEditor(editor: vscode.TextEditor | undefined) {
  const dir = activeObject(editor);
  if (dir) {
    status.text = "$(eye) GDL-Vorschau";
    status.tooltip = "GDL Viewer: Vorschau dieses Objekts öffnen";
    status.show();
  } else if (!panel) {
    status.hide();
  }
  if (!dir) return;
  if (!panel) {
    if (cfg().get<boolean>("autoOpen", false)) void open(dir);
    return;
  }
  if (!cfg().get<boolean>("followEditor", true) || dir === shownDir) return;
  // a macro of the project that is shown: stay on the object that calls it (as the live preview does)
  if (shownDir && projectOf(dir, roots()) === projectOf(shownDir, roots()) && !isPlaceable(dir, undefined, roots())) return;
  show(dir);
}

async function open(dir = activeObject()) {
  if (!dir) {
    void vscode.window.showInformationMessage("GDL Viewer: Bitte zuerst ein Skript eines Objekts öffnen (02_source/<Objekt>/ oder HSF-Ordner mit scripts/).");
    return;
  }
  if (!underRoots(dir, roots())) {
    void outsideRoots(dir);
    return;
  }
  if (panel) {
    panel.reveal(undefined, true);
    if (dir !== shownDir) show(dir);
    return;
  }
  if (!(await ensureServer())) return;
  panel = vscode.window.createWebviewPanel("gdlViewer", "GDL-Vorschau", { viewColumn: vscode.ViewColumn.Beside, preserveFocus: true }, {
    enableScripts: true,
    retainContextWhenHidden: true,
  });
  panel.iconPath = vscode.Uri.joinPath(vscode.Uri.file(__dirname), "..", "media", "icon.png");
  panel.onDidDispose(() => {
    panel = undefined;
    shownDir = undefined;
    collection.clear();
    if (!activeObject()) status.hide();
  });
  panel.webview.onDidReceiveMessage(m => onViewerMessage(m));
  shownDir = dir;
  panel.webview.html = await html(viewerUrl(dir));
  panel.title = `GDL-Vorschau: ${basename(dir)}`;
}

/**
 * The object lies outside the source folders: offer to share the folder holding its project with one click
 * (written to the user settings, the server only reads shared folders), or to open the setting. While the
 * editor follows, only once per project.
 */
const warnedOutside = new Set<string>();
async function outsideRoots(dir: string, once = false) {
  const key = projectOf(dir, roots()) ?? dir;
  if (once && warnedOutside.has(key)) return;
  warnedOutside.add(key);
  const folder = rootFor(dir, (vscode.workspace.workspaceFolders ?? []).map(w => w.uri.fsPath));
  const share = folder ? `Ordner „${path.basename(folder)}“ freigeben` : undefined;
  const text = roots().length
    ? `GDL Viewer: ${basename(dir)} liegt außerhalb der freigegebenen Quellordner. ${folder ? `${folder} für die Vorschau freigeben?` : ""}`
    : `GDL Viewer: Noch kein Quellordner freigegeben. ${folder ? `${folder} für die Vorschau freigeben?` : ""}`;
  const a = await vscode.window.showWarningMessage(text, ...(share ? [share] : []), "Einstellung öffnen");
  if (a === "Einstellung öffnen") {
    void vscode.commands.executeCommand("workbench.action.openSettings", "gdlViewer.sourceRoot");
  } else if (a && a === share && folder) {
    const value = addRoot(cfg().inspect<unknown>("sourceRoot")?.globalValue, folder, os.homedir());
    await cfg().update("sourceRoot", value, vscode.ConfigurationTarget.Global);
    channel.appendLine(`Quellordner freigegeben: ${folder}`);
    warnedOutside.delete(key);
    await restartForRoots();
    if (panel) show(dir);
    else void open(dir);
  }
}

/** Source folders changed: restart the own server with them (one restart at a time). */
let restarting: Promise<void> | undefined;
function restartForRoots(): Promise<void> {
  restarting ??= (async () => {
    if (!server || serverRoots === roots().join(path.delimiter)) return;
    channel.appendLine("Quellordner geändert – Vorschau-Server startet neu");
    stopServer(false);
    for (let i = 0; i < 20 && (await health()); i++) await new Promise(r => setTimeout(r, 250));
    if (panel) await ensureServer();
  })().finally(() => {
    restarting = undefined;
  });
  return restarting;
}

/** Reload the object shown in the preview (after a restart of the server). */
function reloadPanel() {
  if (panel && shownDir) void panel.webview.postMessage({ type: "navigate", url: viewerUrl(shownDir) });
}

/** Load another object in the open preview. */
function show(dir: string) {
  if (!panel) return;
  if (!underRoots(dir, roots())) {
    void outsideRoots(dir, true);
    return;
  }
  shownDir = dir;
  collection.clear();
  panel.title = `GDL-Vorschau: ${basename(dir)}`;
  void panel.webview.postMessage({ type: "navigate", url: viewerUrl(dir) });
}

function viewerUrl(dir: string): string {
  const q = new URLSearchParams({ src: dir, theme: theme() });
  const hidden = state.get<boolean>("settingsHidden");
  if (hidden !== undefined) q.set("panel", hidden ? "0" : "1");
  return `http://127.0.0.1:${port()}/?${q.toString()}`;
}

function theme(): "light" | "dark" {
  const k = vscode.window.activeColorTheme.kind;
  return k === vscode.ColorThemeKind.Light || k === vscode.ColorThemeKind.HighContrastLight ? "light" : "dark";
}

function basename(dir: string): string {
  return dir.split(/[\\/]/).pop() ?? dir;
}

/** Webview page: the viewer in a full-size iframe; relays its messages to the extension. */
async function html(url: string): Promise<string> {
  const external = await vscode.env.asExternalUri(vscode.Uri.parse(`http://127.0.0.1:${port()}`));
  const origin = external.toString(true).replace(/\/$/, "");
  const nonce = Array.from({ length: 24 }, () => Math.floor(Math.random() * 36).toString(36)).join("");
  return `<!DOCTYPE html>
<html lang="de"><head><meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; frame-src ${origin} http://127.0.0.1:${port()}; style-src 'unsafe-inline'; script-src 'nonce-${nonce}';">
<style>html, body, iframe { margin: 0; padding: 0; border: 0; width: 100%; height: 100%; overflow: hidden; display: block; }</style>
</head><body>
<iframe id="viewer" src="${escapeAttr(url)}" allow="clipboard-write"></iframe>
<script nonce="${nonce}">
  const vscode = acquireVsCodeApi();
  const frame = document.getElementById('viewer');
  window.addEventListener('message', e => {
    const d = e.data;
    if (!d || typeof d.type !== 'string') return;
    if (e.source === frame.contentWindow) {
      // viewer → extension: results and the state of the settings column
      if (d.type.startsWith('gdl-viewer:')) vscode.postMessage(d);
      return;
    }
    // extension → viewer
    if (d.type === 'navigate') frame.src = d.url;
    else if (d.type === 'theme') frame.contentWindow.postMessage({ type: 'gdl-viewer:theme', theme: d.theme }, '*');
  });
</script>
</body></html>`;
}

/**
 * Click on a body in the preview: open the script that created it at that line, in the editor
 * column beside the preview. Only files below the object's project (fileOf) — never a path from
 * the message itself.
 */
async function openSource(script: string, line: number) {
  if (!lastFolders) return;
  const file = fileOf(script, lastFolders.dir, lastFolders.dirs);
  if (!file || !underRoots(file, roots())) {
    void vscode.window.setStatusBarMessage(`GDL Viewer: keine Datei für ${script}`, 4000);
    return;
  }
  const doc = await vscode.workspace.openTextDocument(vscode.Uri.file(file));
  const row = Math.max(0, Math.min(doc.lineCount - 1, line - 1));
  const column = vscode.window.visibleTextEditors.find(e => e.document.uri.scheme === "file")?.viewColumn ?? vscode.ViewColumn.One;
  const editor = await vscode.window.showTextDocument(doc, { viewColumn: column, selection: new vscode.Range(row, 0, row, doc.lineAt(row).text.length) });
  editor.revealRange(new vscode.Range(row, 0, row, 0), vscode.TextEditorRevealType.InCenterIfOutsideViewport);
}

function escapeAttr(s: string): string {
  return s.replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;");
}

function onViewerMessage(m: { type?: string; hidden?: boolean; script?: unknown; line?: unknown }) {
  if (m.type === "gdl-viewer:panel" && typeof m.hidden === "boolean") {
    void state.update("settingsHidden", m.hidden);
    return;
  }
  if (m.type === "gdl-viewer:source" && typeof m.script === "string" && typeof m.line === "number") {
    void openSource(m.script, m.line);
    return;
  }
  if (m.type !== "gdl-viewer:result") return;
  const r = m as unknown as ViewerResult;
  lastFolders = { dir: r.dir, dirs: r.dirs };
  const { diagnostics, unplaced } = buildDiagnostics(r);
  const severity: Record<Severity, vscode.DiagnosticSeverity> = {
    error: vscode.DiagnosticSeverity.Error,
    warning: vscode.DiagnosticSeverity.Warning,
    information: vscode.DiagnosticSeverity.Information,
  };
  const byFile = new Map<string, vscode.Diagnostic[]>();
  for (const d of diagnostics) {
    const diag = new vscode.Diagnostic(new vscode.Range(d.line0, 0, d.line0, Number.MAX_SAFE_INTEGER), d.message, severity[d.severity]);
    diag.source = "GDL Viewer";
    const list = byFile.get(d.file) ?? [];
    list.push(diag);
    byFile.set(d.file, list);
  }
  collection.clear();
  for (const [file, list] of byFile) collection.set(vscode.Uri.file(file), list);

  // PRINT output and messages without a source file: output channel, only when they changed
  const lines = [
    ...r.prints.map(p => `PRINT  ${p.script}${p.line ? ` ${p.line}` : ""}:  ${p.text}`),
    ...unplaced.map(u => `Hinweis  ${u}`),
  ];
  const text = lines.join("\n");
  if (text && text !== lastPrints) {
    channel.appendLine(`── ${basename(r.dir)}  ${new Date().toLocaleTimeString("de-DE")}`);
    channel.appendLine(text);
  }
  lastPrints = text;
}

// ── local viewer server (server/bin/dev-viewer.sh) ──────────────────────────────────────────

function health(): Promise<boolean> {
  return new Promise(resolve => {
    const req = http.get({ host: "127.0.0.1", port: port(), path: "/api.php?action=health", timeout: 1500 }, res => {
      res.resume();
      resolve(res.statusCode === 200);
    });
    req.on("error", () => resolve(false));
    req.on("timeout", () => {
      req.destroy();
      resolve(false);
    });
  });
}

/**
 * The server that comes with the extension (platform package, build-standalone.sh): a static PHP and the viewer
 * (server + built interface) — no Herd, no project folder needed.
 */
function bundledServer(): { php: string; router: string } | undefined {
  const php = path.join(extensionDir, "php", process.platform === "win32" ? "php.exe" : "php");
  const router = path.join(extensionDir, "server-bundle", "server", "bin", "dev-router.php");
  return fs.existsSync(php) && fs.existsSync(router) ? { php, router } : undefined;
}

/** Server running, or started now: the own start script (development of the viewer) or the bundled server. */
async function ensureServer(): Promise<boolean> {
  if (await health()) return true;
  const script = home(machineSetting<string>("serverScript", ""));
  const root = roots().join(path.delimiter);
  const bundle = bundledServer();
  serverRoots = root;
  if (script) {
    channel.appendLine(`Starte Vorschau-Server: ${script} ${root} ${port()}`);
    server = cp.spawn("bash", [script, root, String(port())], { stdio: ["ignore", "pipe", "pipe"] });
  } else if (bundle) {
    fs.mkdirSync(storageDir, { recursive: true });
    // the package keeps the executable flag; set it anyway in case an unpacker dropped it
    if (process.platform !== "win32") {
      try { fs.chmodSync(bundle.php, 0o755); } catch { /* read-only install: start as it is */ }
    }
    channel.appendLine(`Starte Vorschau-Server (mitgeliefert) auf Port ${port()}, Quellen: ${root}`);
    server = cp.spawn(bundle.php, ["-d", "memory_limit=1024M", "-d", "display_errors=0", "-S", `127.0.0.1:${port()}`, bundle.router], {
      cwd: path.dirname(path.dirname(bundle.router)),
      stdio: ["ignore", "pipe", "pipe"],
      windowsHide: true,
      // live preview of the sources below root; imported state and caches in the extension's storage, no config file
      env: { ...process.env, GDLWEB_DEV_ROOT: root, GDLWEB_STORAGE: path.join(storageDir, "storage"), GDLWEB_CONFIG: path.join(storageDir, "config.json") },
    });
  } else {
    void vscode.window.showErrorMessage("GDL Viewer: kein Vorschau-Server – Erweiterung für dieses System installieren oder „gdlViewer.serverScript“ setzen.");
    return false;
  }
  server.stdout?.on("data", b => channel.append(String(b)));
  server.stderr?.on("data", b => channel.append(String(b)));
  server.on("exit", code => {
    channel.appendLine(`Vorschau-Server beendet (${code ?? "–"})`);
    server = undefined;
  });
  return vscode.window.withProgress({ location: vscode.ProgressLocation.Window, title: "GDL-Vorschau startet …" }, async () => {
    for (let i = 0; i < 60; i++) {
      if (await health()) return true;
      if (!server) break;
      await new Promise(r => setTimeout(r, 500));
    }
    channel.show(true);
    void vscode.window.showErrorMessage("GDL Viewer: Der Vorschau-Server startet nicht – Details im Ausgabefenster „GDL Viewer“.");
    return false;
  });
}

function stopServer(manual: boolean) {
  if (server) {
    server.kill();
    server = undefined;
  } else if (manual) {
    void vscode.window.showInformationMessage("GDL Viewer: Der Server wurde nicht von VS Code gestartet (z. B. per Aufgabe) und läuft weiter.");
  }
}
