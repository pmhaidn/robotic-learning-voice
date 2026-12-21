import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import { firmwareBuildPlugin } from './scripts/vite-build-api.mjs'
import { voiceAgentPlugin } from './scripts/voice-agent-api.mjs'

export default defineConfig({
  plugins: [react(), firmwareBuildPlugin(), voiceAgentPlugin()],
  server: { allowedHosts: true },
  preview: { allowedHosts: true },
})
