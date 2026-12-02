import { defineStore } from 'pinia'
import api from '../api'

// lexik JWT (POST /api/login_check). Os papéis de sistema vêm no token; o papel na hierarquia
// comercial e a configuração da empresa vêm de GET /api/me (carregado uma vez por sessão).
function payload(token) {
  try {
    return JSON.parse(atob(token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/')))
  } catch {
    return {}
  }
}

export const useAuth = defineStore('auth', {
  state: () => ({
    token: localStorage.getItem('futura_token') || '',
    email: localStorage.getItem('futura_email') || '',
    me: null,
  }),
  getters: {
    isAuthenticated: (s) => !!s.token,
    roles: (s) => payload(s.token).roles || [],
    isPricing() {
      return this.roles.includes('ROLE_PRICING') || this.roles.includes('ROLE_ADMIN')
    },
    /** Decide exceções quem tem alguém abaixo na hierarquia da empresa. */
    decidesExceptions: (s) => !!s.me?.decidesExceptions,
    settings: (s) => s.me?.settings || null,
    roleName: (s) => s.me?.commercialRole?.name || null,
  },
  actions: {
    async login(email, password) {
      const { data } = await api.post('/api/login_check', { email, password })
      this.token = data.token
      this.email = email
      localStorage.setItem('futura_token', data.token)
      localStorage.setItem('futura_email', email)
      await this.loadMe(true)
    },
    async loadMe(force = false) {
      if (!this.token || (this.me && !force)) return this.me
      this.me = (await api.get('/api/me')).data
      return this.me
    },
    logout() {
      this.token = ''
      this.email = ''
      this.me = null
      localStorage.removeItem('futura_token')
      localStorage.removeItem('futura_email')
    },
  },
})
