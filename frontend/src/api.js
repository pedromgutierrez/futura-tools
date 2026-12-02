import axios from 'axios'

// Cliente HTTP da API do Futura Tools. Injeta o Bearer JWT e, em 401, manda pro login (mesmo padrão da Workflow).
const api = axios.create({
  // Em produção a API fica no mesmo domínio (/api): VITE_API_BASE vazio → URLs relativas.
  baseURL: import.meta.env.VITE_API_BASE ?? 'http://localhost:8095',
})

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('futura_token')
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})

api.interceptors.response.use(
  (r) => r,
  (error) => {
    if (error.response?.status === 401 && location.hash !== '#/login') {
      localStorage.removeItem('futura_token')
      localStorage.removeItem('futura_email')
      location.hash = '#/login'
      window.location.reload()
    }
    return Promise.reject(error)
  },
)

/** Mensagem de erro de regra (422 {erro}) ou genérica. */
export function erroDe(e, padrao = 'Falha na operação.') {
  return e?.response?.data?.erro || e?.response?.data?.message || padrao
}

export default api
