import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import path from 'node:path'
import autoprefixer from 'autoprefixer'

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const apiTarget = env.VITE_API_TARGET || 'http://127.0.0.1:8085'
  return {
    plugins: [vue()],
    base: '/',
    build: {
      rollupOptions: {
        output: {
          manualChunks: {
            'vendor-vue': ['vue', 'vue-router', 'pinia'],
            'vendor-coreui': ['@coreui/vue', '@coreui/icons-vue'],
            'vendor-icons': ['@coreui/icons'],
            'vendor-i18n': ['vue-i18n'],
          },
        },
      },
      chunkSizeWarningLimit: 1000,
    },
    css: {
      postcss: {
        plugins: [
          autoprefixer({}), // add options if needed
        ],
      },
    },
    resolve: {
      alias: [
        // webpack path resolve to vitejs
        {
          find: /^~(.*)$/,
          replacement: '$1',
        },
        {
          find: '@/',
          replacement: `${path.resolve(__dirname, 'src')}/`,
        },
        {
          find: '@',
          replacement: path.resolve(__dirname, '/src'),
        },
      ],
      extensions: ['.mjs', '.js', '.ts', '.jsx', '.tsx', '.json', '.vue', '.scss'],
    },
    server: {
      port: 3000,
      proxy: {
        '/api': {
          target: apiTarget,
          changeOrigin: true,
          secure: false,
          configure(proxy) {
            proxy.on('proxyReq', (proxyReq, req) => {
              // Extract subdomain from local host (e.g. stmarys.localhost → stmarys)
              // Only a <slug>.localhost host names a school. Drop the port first: "localhost:3001"
              // used to become the slug "localhost:3001" and every API call 404'd with
              // "School not found"; so did 127.0.0.1 (slug "127").
              // changeOrigin rewrites Host to the target (127.0.0.1); keep the browser's, so the backend
              // sees the same host the user typed.
              proxyReq.setHeader('Host', req.headers.host || '')
              const hostname = (req.headers.host || '').split(':')[0]
              const slug = hostname.endsWith('.localhost') ? hostname.split('.')[0] : ''
              if (slug && slug !== 'www') {
                proxyReq.setHeader('X-School-Slug', slug)
              }
            })
          },
        },
        '/storage': {
          target: apiTarget,
          changeOrigin: true,
          secure: false,
        },
      },
    },
  }
})
