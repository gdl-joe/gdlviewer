// Before every build: the user manuals (04_documentation/Handbuch) go into public/handbuch/, so the viewer
// can link them (left bar, keyboard dialog) and the package carries them. Built by build_anwender.py.
// The licence files go into public/legal/ (Info area): Graphisoft's permissions ask for a notice that can be reached.
import { copyFileSync, existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const source = join(here, '../../04_documentation/Handbuch');
const target = join(here, '../public/handbuch');
mkdirSync(target, { recursive: true });
for (const name of ['GDL-Web-Viewer_Anwender_Handbuch_DE.pdf', 'GDL-Web-Viewer_User_Manual_EN.pdf']) {
  // a copy without the documentation folder (e.g. unpacked test package) keeps what is already there
  if (existsSync(join(source, name))) copyFileSync(join(source, name), join(target, name));
  else if (!existsSync(join(target, name))) console.warn(`Handbuch fehlt: ${name}`);
}

const root = join(here, '../..');
const legal = join(here, '../public/legal');
mkdirSync(legal, { recursive: true });
// as .txt with a byte order mark: shown in the browser with correct umlauts on every web server
for (const [name, to] of [['GRAPHISOFT-PUBLIC-PERMISSIONS.pdf', null], ['NOTICE.md', 'NOTICE.txt'], ['LICENSE', 'LICENSE.txt']]) {
  const from = join(root, name);
  if (existsSync(from)) {
    if (to === null) copyFileSync(from, join(legal, name));
    else writeFileSync(join(legal, to), `\uFEFF${readFileSync(from, 'utf8').replace(/^\uFEFF/, '')}`);
  } else if (!existsSync(join(legal, to ?? name))) {
    // never build a viewer without them
    throw new Error(`Lizenzdatei fehlt: ${name}`);
  }
}
