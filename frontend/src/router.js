import { createRouter, createWebHashHistory } from 'vue-router'
import { useAuth } from './stores/auth'
import Login from './views/Login.vue'
import Inicio from './views/Inicio.vue'
import Negociar from './views/Negociar.vue'
import Historico from './views/Historico.vue'
import Ofertas from './views/Ofertas.vue'
import OfertaDetalhe from './views/OfertaDetalhe.vue'
import Matriz from './views/Matriz.vue'
import Ajustes from './views/Ajustes.vue'

const routes = [
  { path: '/', redirect: '/inicio' },
  { path: '/login', name: 'login', component: Login, meta: { public: true } },
  { path: '/inicio', name: 'inicio', component: Inicio },
  { path: '/negociar/:id?', name: 'negociar', component: Negociar },
  { path: '/historico', name: 'historico', component: Historico },
  { path: '/ofertas', name: 'ofertas', component: Ofertas },
  { path: '/ofertas/:id', name: 'oferta', component: OfertaDetalhe },
  { path: '/matriz', name: 'matriz', component: Matriz, meta: { pricing: true } },
  { path: '/ajustes', name: 'ajustes', component: Ajustes, meta: { aprovador: true } },
]

const router = createRouter({ history: createWebHashHistory(), routes })

router.beforeEach((to) => {
  const auth = useAuth()
  if (!to.meta.public && !auth.isAuthenticated) return { name: 'login' }
  if (to.name === 'login' && auth.isAuthenticated) return { name: 'inicio' }
  if (to.meta.pricing && !auth.isPricing) return { name: 'inicio' }
  if (to.meta.aprovador && !auth.isAprovador) return { name: 'inicio' }
})

export default router
