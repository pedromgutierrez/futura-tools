import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import vuetify from 'vite-plugin-vuetify'

// Front do Futura Tools (API Symfony irmã em :8095). Dev server em :5189.
export default defineConfig({
  plugins: [vue(), vuetify({ autoImport: true })],
  server: { port: 5189 },
})
