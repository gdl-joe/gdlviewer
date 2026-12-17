import { defineConfig } from 'vite';

// Dev: PHP API runs separately via `composer serve` (server/, port 8080).
export default defineConfig({
  server: {
    proxy: {
      '/api.php': 'http://localhost:8080',
      '/textures': 'http://localhost:8080',
    },
  },
  build: {
    outDir: 'dist',
    // the viewer and the admin page (admin.html, src/admin.ts)
    rollupOptions: { input: { main: 'index.html', admin: 'admin.html' } },
  },
});
