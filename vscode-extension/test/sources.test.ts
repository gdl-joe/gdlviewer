import { describe, expect, it } from "vitest";
import { addRoot, buildDiagnostics, fileOf, isPlaceable, objectDirOf, projectOf, rootFor, sourceRoots, underRoots, type ViewerResult } from "../src/sources";

const P = "/dev/mein-objekt.project";
const exists = (files: string[]) => (p: string) => files.includes(p);

describe("objectDirOf", () => {
  it("finds the object folder directly below 02_source", () => {
    const f = `${P}/02_source/kg-rohr/4-3D-Script.gdl`;
    expect(objectDirOf(f, exists([`${P}/02_source/kg-rohr/1-Master-Script.gdl`]))).toBe(`${P}/02_source/kg-rohr`);
  });
  it("finds objects one group deeper (02_source/Makros/<macro>)", () => {
    const f = `${P}/02_source/Makros/_kg_muffe/Parameters.xml`;
    expect(objectDirOf(f, exists([`${P}/02_source/Makros/_kg_muffe/1-Master-Script.gdl`]))).toBe(`${P}/02_source/Makros/_kg_muffe`);
  });
  it("finds HSF folders: the script lies one level deeper in scripts/", () => {
    const hsf = exists([`${P}/02_source/Makros/Fluegel/libpartdata.xml`, `${P}/02_source/Makros/Fluegel/scripts`]);
    expect(objectDirOf(`${P}/02_source/Makros/Fluegel/scripts/3d.gdl`, hsf)).toBe(`${P}/02_source/Makros/Fluegel`);
    expect(objectDirOf(`${P}/02_source/Makros/Fluegel/paramlist.xml`, hsf)).toBe(`${P}/02_source/Makros/Fluegel`);
  });
  it("ignores files outside 02_source and folders without master script", () => {
    expect(objectDirOf(`${P}/08_Specs/x.md`, exists([]))).toBeNull();
    expect(objectDirOf(`${P}/02_source/notes/readme.gdl`, exists([]))).toBeNull();
  });
  it("finds objects without 02_source: HSF from libpart2hsf, scripts folder also renamed, and source folders", () => {
    const L = "/home/u/Bibliothek";
    const files = exists([`${L}/Tisch/libpartdata.xml`, `${L}/Tisch/scripts`, `${L}/Makros/Bein/libpartdata.xml`, `${L}/Makros/Bein/Skripte`, `${L}/Stuhl/libpartdata.xml`, `${L}/Stuhl/Scripte`, `${L}/Lampe/1-Master-Script.gdl`]);
    expect(objectDirOf(`${L}/Tisch/scripts/3d.gdl`, files)).toBe(`${L}/Tisch`);
    expect(objectDirOf(`${L}/Makros/Bein/Skripte/1d.gdl`, files)).toBe(`${L}/Makros/Bein`);
    expect(objectDirOf(`${L}/Stuhl/paramlist.xml`, files)).toBe(`${L}/Stuhl`);
    expect(objectDirOf(`${L}/Lampe/4-3D-Script.gdl`, files)).toBe(`${L}/Lampe`);
    expect(objectDirOf(`${L}/notizen/readme.gdl`, files)).toBeNull();
    expect(objectDirOf(`${L}/Tisch/libpartdata.xml`, exists([`${L}/Tisch/libpartdata.xml`]))).toBeNull();
  });
});

describe("sourceRoots / underRoots", () => {
  it("takes one folder or a list, ~ = home, empty entries dropped", () => {
    expect(sourceRoots("~/GDL", "/home/u")).toEqual(["/home/u/GDL"]);
    expect(sourceRoots(["~/GDL", " ", "/srv/HSF", 3], "/home/u")).toEqual(["/home/u/GDL", "/srv/HSF"]);
    expect(sourceRoots(undefined, "/home/u")).toEqual([]);
  });
  it("accepts objects below any of the folders, nothing else", () => {
    const roots = ["/dev", "/hsf"];
    expect(underRoots(`${P}/02_source/kg-rohr`, roots)).toBe(true);
    expect(underRoots("/hsf/Fenster.project/02_source/Fenster/scripts/3d.gdl", roots)).toBe(true);
    expect(underRoots("/hsf", roots)).toBe(false);
    expect(underRoots("/hsf-alt/x.project/02_source/a", roots)).toBe(false);
    expect(underRoots("/dev/../etc", roots)).toBe(false);
  });
});

describe("rootFor / addRoot (share a folder with one click)", () => {
  it("shares the folder that holds the object's project", () => {
    expect(rootFor("/home/u/Docs/4_GDL/Fenster.project/02_source/Makros/Fluegel")).toBe("/home/u/Docs/4_GDL");
  });
  it("without 02_source: the folder open in VS Code that holds the object, else the object's parent folder", () => {
    expect(rootFor("/home/u/GDL/Bibliothek/Makros/Bein", ["/home/u/GDL/Bibliothek", "/home/u/andere"])).toBe("/home/u/GDL/Bibliothek");
    expect(rootFor("/home/u/GDL/Bibliothek/Makros/Bein", ["/home/u/GDL", "/home/u/GDL/Bibliothek"])).toBe("/home/u/GDL/Bibliothek");
    expect(rootFor("/home/u/lose/Fenster")).toBe("/home/u/lose");
    expect(rootFor("/home/u/lose/Fenster", ["/home/u/lose/Fenster"])).toBe("/home/u/lose");
  });
  it("adds the folder as ~ path, keeps what is there, no duplicates", () => {
    expect(addRoot(undefined, "/home/u/Docs/4_GDL", "/home/u")).toEqual(["~/Docs/4_GDL"]);
    expect(addRoot("~/Docs/1_GDL", "/home/u/Docs/4_GDL", "/home/u")).toEqual(["~/Docs/1_GDL", "~/Docs/4_GDL"]);
    expect(addRoot(["~/Docs/4_GDL"], "/home/u/Docs/4_GDL", "/home/u")).toEqual(["~/Docs/4_GDL"]);
    expect(addRoot([], "/srv/gdl", "/home/u")).toEqual(["/srv/gdl"]);
  });
});

describe("projectOf / isPlaceable", () => {
  it("cuts at 02_source", () => {
    expect(projectOf(`${P}/02_source/kg-rohr`)).toBe(P);
  });
  it("without 02_source: the innermost shared folder that holds the object", () => {
    expect(projectOf("/home/u/GDL/Bibliothek/Makros/Bein", ["/home/u/GDL", "/home/u/GDL/Bibliothek"])).toBe("/home/u/GDL/Bibliothek");
    expect(projectOf("/home/u/GDL/Bibliothek/Makros/Bein", ["/home/u/andere"])).toBeNull();
  });
  it("reads IsPlaceable from the library XML", () => {
    const head = (xml: string) => (p: string) => (p === `${P}/05_library_xml/_kg_muffe/_kg_muffe.xml` ? xml : null);
    expect(isPlaceable(`${P}/02_source/_kg_muffe`, head('<Symbol IsPlaceable="false">'))).toBe(false);
    expect(isPlaceable(`${P}/02_source/_kg_muffe`, head('<Symbol IsPlaceable="true">'))).toBe(true);
  });
  it("reads IsPlaceable from libpartdata.xml of an HSF folder", () => {
    const head = (xml: string) => (p: string) => (p === `${P}/02_source/Fluegel/libpartdata.xml` ? xml : null);
    expect(isPlaceable(`${P}/02_source/Fluegel`, head("<Identification>\n\t\t<IsPlaceable>false</IsPlaceable>"))).toBe(false);
    expect(isPlaceable(`${P}/02_source/Fluegel`, head("<IsPlaceable>true</IsPlaceable>"))).toBe(true);
  });
  it("without XML: a Makro(s) folder means macro", () => {
    expect(isPlaceable(`${P}/02_source/Makros/_kg_muffe`, () => null)).toBe(false);
    expect(isPlaceable(`${P}/02_source/kg-rohr`, () => null)).toBe(true);
  });
});

describe("fileOf", () => {
  const dirs = { "dev--kg-rohr": `${P}/02_source/kg-rohr`, "dev--kg-muffe": `${P}/02_source/Makros/_KG_Muffe` };
  it("maps the shown object's scripts", () => {
    expect(fileOf("3d", `${P}/02_source/kg-rohr`, dirs)).toBe(`${P}/02_source/kg-rohr/4-3D-Script.gdl`);
    expect(fileOf("parameter", `${P}/02_source/kg-rohr`, dirs)).toBe(`${P}/02_source/kg-rohr/2-Parameter-Script.gdl`);
  });
  it("maps macro scripts by folder name, case-insensitive, with or without .gsm", () => {
    expect(fileOf("Makro _kg_muffe: master", `${P}/02_source/kg-rohr`, dirs)).toBe(`${P}/02_source/Makros/_KG_Muffe/1-Master-Script.gdl`);
    expect(fileOf("Makro _kg_muffe.gsm: 3d", `${P}/02_source/kg-rohr`, dirs)).toBe(`${P}/02_source/Makros/_KG_Muffe/4-3D-Script.gdl`);
  });
  it("maps into scripts/ of HSF folders (libpart2hsf), for the object and its macros", () => {
    const H = `${P}/02_source`;
    const hsf = exists([`${H}/Fenster/libpartdata.xml`, `${H}/Fenster/scripts`, `${H}/Makros/Fluegel/libpartdata.xml`, `${H}/Makros/Fluegel/scripts`]);
    const hdirs = { "dev--fenster": `${H}/Fenster`, "dev--fluegel": `${H}/Makros/Fluegel` };
    expect(fileOf("3d", `${H}/Fenster`, hdirs, hsf)).toBe(`${H}/Fenster/scripts/3d.gdl`);
    expect(fileOf("parameter", `${H}/Fenster`, hdirs, hsf)).toBe(`${H}/Fenster/scripts/vl.gdl`);
    expect(fileOf("Makro fluegel: master", `${H}/Fenster`, hdirs, hsf)).toBe(`${H}/Makros/Fluegel/scripts/1d.gdl`);
    expect(fileOf("Makro fluegel: forward", `${H}/Fenster`, hdirs, hsf)).toBe(`${H}/Makros/Fluegel/scripts/fwm.gdl`);
  });
  it("maps into a renamed scripts folder (Skripte, Scripte)", () => {
    const L = "/home/u/Bibliothek";
    const hsf = exists([`${L}/Tisch/libpartdata.xml`, `${L}/Tisch/Skripte`, `${L}/Makros/Bein/libpartdata.xml`, `${L}/Makros/Bein/Scripte`]);
    const ldirs = { "dev--tisch": `${L}/Tisch`, "dev--bein": `${L}/Makros/Bein` };
    expect(fileOf("3d", `${L}/Tisch`, ldirs, hsf)).toBe(`${L}/Tisch/Skripte/3d.gdl`);
    expect(fileOf("Makro bein: 2d", `${L}/Tisch`, ldirs, hsf)).toBe(`${L}/Makros/Bein/Scripte/2d.gdl`);
  });
  it("gives null for the viewer's own context script and unknown macros", () => {
    expect(fileOf("context", `${P}/02_source/kg-rohr`, dirs)).toBeNull();
    expect(fileOf("Makro fremd: 3d", `${P}/02_source/kg-rohr`, dirs)).toBeNull();
  });
});

describe("buildDiagnostics", () => {
  const base: ViewerResult = {
    type: "gdl-viewer:result", object: "dev--kg-rohr", dir: `${P}/02_source/kg-rohr`,
    dirs: { "dev--kg-muffe": `${P}/02_source/_kg_muffe` }, errors: [], warnings: [], prints: [], unknown: [],
  };
  it("errors → error at the line (0-based), warnings → information", () => {
    const { diagnostics } = buildDiagnostics({
      ...base,
      errors: [{ script: "Makro _kg_muffe: 3d", line: 43, message: "Division durch 0" }],
      warnings: [{ script: "master", line: 271, message: "Nicht initialisierte Variable GLOB_FEEDBACK_MODE" }],
    });
    expect(diagnostics).toEqual([
      { file: `${P}/02_source/_kg_muffe/4-3D-Script.gdl`, line0: 42, severity: "error", message: "Division durch 0" },
      { file: `${P}/02_source/kg-rohr/1-Master-Script.gdl`, line0: 270, severity: "information", message: "Nicht initialisierte Variable GLOB_FEEDBACK_MODE" },
    ]);
  });
  it("unknown commands → warning at their first line, without line → unplaced", () => {
    const { diagnostics, unplaced } = buildDiagnostics({
      ...base,
      unknown: [
        { view: "3D", cmd: "MASS", n: 2, at: { script: "3d", line: 5 } },
        { view: "Dialog", cmd: "UI_FOO", n: 1 },
      ],
    });
    expect(diagnostics).toEqual([
      { file: `${P}/02_source/kg-rohr/4-3D-Script.gdl`, line0: 4, severity: "warning", message: "Befehl unbekannt, bitte nachpflegen: MASS (3D, 2×)" },
    ]);
    expect(unplaced).toEqual(["Befehl unbekannt, bitte nachpflegen: UI_FOO (Dialog, 1×)"]);
  });
  it("an error without line goes to line 1", () => {
    const { diagnostics } = buildDiagnostics({ ...base, errors: [{ script: "2d", line: null, message: "x" }] });
    expect(diagnostics[0].line0).toBe(0);
  });
});
