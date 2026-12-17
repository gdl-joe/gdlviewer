// Attribute picker like Archicad's: a button with previews + name, opening a searchable
// popup list (previews, name, optional ID column).

export interface PickerItem {
  value: number;
  name: string;
  id?: string;
  /** preview cells (CSS backgrounds or ready elements), left to right */
  previews: (string | (() => Element))[];
  tooltip?: string;
}

let openPopup: HTMLElement | null = null;

function closePopup(): void {
  openPopup?.remove();
  openPopup = null;
}

document.addEventListener('mousedown', e => {
  if (openPopup && !openPopup.contains(e.target as Node)) closePopup();
});
document.addEventListener('keydown', e => {
  if (e.key === 'Escape') closePopup();
});

function previewCells(item: PickerItem | undefined, count: number): HTMLElement[] {
  const cells: HTMLElement[] = [];
  for (let i = 0; i < count; i++) {
    const cell = document.createElement('span');
    cell.className = 'pk-prev';
    const p = item?.previews[i];
    if (typeof p === 'string') cell.style.background = p;
    else if (p) {
      const el = p();
      // line types need a wide cell, profile icons stay square
      cell.classList.add(el.classList.contains('pk-square') ? 'square' : 'wide');
      cell.appendChild(el);
    }
    cells.push(cell);
  }
  return cells;
}

export function picker(items: PickerItem[], value: unknown, locked: boolean, send: (v: number) => void, title: string): HTMLElement {
  const current = items.find(it => Math.abs(it.value - Number(value)) < 1e-9);
  const previewCount = Math.max(0, ...items.map(it => it.previews.length));
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'pk-button';
  btn.disabled = locked;
  btn.title = current?.tooltip ?? '';
  btn.append(...previewCells(current, previewCount), Object.assign(document.createElement('span'), {
    className: 'pk-name',
    textContent: current ? current.name : `#${String(value)}`,
  }), Object.assign(document.createElement('span'), { className: 'pk-arrow', textContent: '›' }));
  btn.addEventListener('click', () => {
    closePopup();
    const pop = document.createElement('div');
    pop.className = 'pk-popup';
    const r = btn.getBoundingClientRect();
    pop.style.left = `${Math.max(8, Math.min(r.left, window.innerWidth - 380))}px`;
    pop.style.top = `${Math.min(r.bottom + 2, window.innerHeight - 380)}px`;
    const search = Object.assign(document.createElement('input'), { type: 'search', placeholder: `${title} suchen` });
    const list = document.createElement('div');
    list.className = 'pk-list';
    const fill = (q: string) => {
      const needle = q.trim().toLowerCase();
      list.replaceChildren(...items
        .filter(it => !needle || it.name.toLowerCase().includes(needle) || (it.id ?? '').toLowerCase().includes(needle))
        .sort((a, b) => a.name.localeCompare(b.name, 'de'))
        .map(it => {
          const row = document.createElement('div');
          row.className = 'pk-row' + (it === current ? ' on' : '');
          row.title = it.tooltip ?? '';
          row.append(...previewCells(it, previewCount), Object.assign(document.createElement('span'), { className: 'pk-name', textContent: it.name }));
          if (it.id !== undefined) row.appendChild(Object.assign(document.createElement('span'), { className: 'pk-id', textContent: it.id }));
          row.addEventListener('click', () => {
            closePopup();
            send(it.value);
          });
          return row;
        }));
    };
    search.addEventListener('input', () => fill(search.value));
    fill('');
    pop.append(search, list);
    document.body.appendChild(pop);
    openPopup = pop;
    search.focus();
    list.querySelector('.on')?.scrollIntoView({ block: 'center' });
  });
  return btn;
}
