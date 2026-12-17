// Bridge of the desktop app into the viewer page: choose the main folder (dialog or a folder dropped onto the window —
// only its path goes to the app), tell the language chosen in the viewer's settings (menus follow), and the platform
// for the shortcut shown in the tooltip — no Node or file access for the page.
const { contextBridge, ipcRenderer, webUtils } = require('electron');

contextBridge.exposeInMainWorld('gdlDesktop', {
  chooseFolder: () => ipcRenderer.invoke('gdl:choose-folder'),
  dropFolder: file => ipcRenderer.invoke('gdl:drop-folder', webUtils.getPathForFile(file)),
  setLanguage: lang => ipcRenderer.invoke('gdl:set-language', lang),
  // LP_XMLConverter (settings): { configured, effective } paths; choose one; back to the one of Archicad
  converter: () => ipcRenderer.invoke('gdl:converter'),
  chooseConverter: () => ipcRenderer.invoke('gdl:choose-converter'),
  resetConverter: () => ipcRenderer.invoke('gdl:reset-converter'),
  platform: process.platform,
});
