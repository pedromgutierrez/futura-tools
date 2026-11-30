import { defineStore } from 'pinia'
import api from '../api'

// lexik JWT (POST /api/login_check). Os papéis vêm no payload do token (roles).
function payload(token) {
  try {
    return JSON.parse(atob(token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/')))
  } catch {
    return {}
  }
}

export const useAuth = defineStore('auth', {
  state: () => ({
    token: localStorage.getItem('zeus_token') || '',
    email: localStorage.getItem('zeus_email') || '',
  }),
  getters: {
    isAuthenticated: (s) => !!s.token,
    roles: (s) => payload(s.token).roles || [],
    isPricing() {
      return this.roles.includes('ROLE_PRICING') || this.roles.includes('ROLE_ADMIN')
    },
    isAprovador() {
      return this.roles.includes('ROLE_APROVADOR') || this.roles.includes('ROLE_ADMIN')
    },
  },
  actions: {
    async login(email, password) {
      const { data } = await api.post('/api/login_check', { email, password })
      this.token = data.token
      this.email = email
      localStorage.setItem('zeus_token', data.token)
      localStorage.setItem('zeus_email', email)
    },
    logout() {
      this.token = ''
      this.email = ''
      localStorage.removeItem('zeus_token')
      localStorage.removeItem('zeus_email')
    },
  },
})
