import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

/**
 * The PHP front controller serves the built HTML for `/` and `/app/*`; every
 * other asset is requested from `/assets/...`. Assets are emitted flat (no
 * nested `assets/assets/` folder) and hashed, so Apache/cPanel can cache them
 * forever while the HTML stays fresh.
 */
export default defineConfig({
  root: 'resources',
  // Read the repository .env for VITE_CLERK_* values. Vite still exposes only
  // VITE_-prefixed values to browser code; database secrets stay server-side.
  envDir: '..',
  base: '/assets/',
  plugins: [react()],
  build: {
    outDir: '../public/assets',
    emptyOutDir: true,
    assetsDir: '.',
    sourcemap: false,
    target: 'es2020',
    rollupOptions: {
      output: {
        entryFileNames: '[name]-[hash].js',
        chunkFileNames: 'chunk-[hash].js',
        assetFileNames: '[name]-[hash][extname]',
      },
    },
  },
  server: {
    port: 5173,
    // Arena exposes the Vite server through an e2b preview hostname.
    allowedHosts: ['.e2b.app'],
    proxy: {
      // Dev server: relative /api calls reach the PHP app on 8080, so the
      // browser never needs CORS or a hard-coded host.
      '/api': 'http://127.0.0.1:8080',
    },
  },
});
