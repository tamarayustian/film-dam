import { defineConfig } from 'vitest/config';
import react from '@vitejs/plugin-react';

// Build output lands in the plugin's gfx/frontend/ directory so that
// pages/index.php can load the hashed assets (see manifest).
export default defineConfig({
  plugins: [react()],
  build: {
    outDir: '../plugin/hmcc_workspace/gfx/frontend',
    emptyOutDir: true,
    manifest: true,
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: './src/setupTests.ts',
    css: false,
  },
});
