// Before every build: the user manuals (04_documentation/Handbuch) go into public/handbuch/, so the viewer
// can link them (left bar, keyboard dialog) and the package carries them. Built by build_anwender.py.
import { copyFileSync, existsSync, mkdirSync } from 'node:fs';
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
