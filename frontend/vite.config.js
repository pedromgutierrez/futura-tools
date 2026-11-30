import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import vuetify from 'vite-plugin-vuetify'

// Front do Zeus (API Symfony irmã em :8091). Dev server em :5185.
export default defineConfig({
  plugins: [vue(), vuetify({ autoImport: true })],
  server: { port: 5185 },
})
