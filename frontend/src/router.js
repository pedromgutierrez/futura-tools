import { createRouter, createWebHashHistory } from 'vue-router'
import { useAuth } from './stores/auth'
import Login from './views/Login.vue'
import Inicio from './views/Inicio.vue'
import Negociar from './views/Negociar.vue'
import Historico from './views/Historico.vue'
import Ofertas from './views/Ofertas.vue'
import OfertaDetalhe from './views/OfertaDetalhe.vue'
import Matriz from './views/Matriz.vue'
import Excecoes from './views/Excecoes.vue'
import Configuracao from './views/Configuracao.vue'
import Carteira from './views/Carteira.vue'
import Mapa from './views/Mapa.vue'
import Ficha from './views/Ficha.vue'
import Produtos from './views/Produtos.vue'
import Dados from './views/Dados.vue'

const routes = [
  { path: '/', redirect: '/inicio' },
  { path: '/login', name: 'login', component: Login, meta: { public: true } },
  { path: '/inicio', name: 'inicio', component: Inicio },
  { path: '/carteira', name: 'carteira', component: Carteira },
  { path: '/mapa', name: 'mapa', component: Mapa },
  { path: '/clientes/:id?', name: 'ficha', component: Ficha },
  { path: '/negociar/:id?', name: 'negociar', component: Negociar },
  { path: '/historico', name: 'historico', component: Historico },
  { path: '/ofertas', name: 'ofertas', component: Ofertas },
  { path: '/produtos', name: 'produtos', component: Produtos },
  { path: '/ofertas/:id', name: 'oferta', component: OfertaDetalhe },
  { path: '/matriz', name: 'matriz', component: Matriz, meta: { pricing: true } },
  { path: '/excecoes', name: 'excecoes', component: Excecoes, meta: { aprovador: true } },
  { path: '/dados', name: 'dados', component: Dados, meta: { pricing: true } },
  { path: '/configuracao', name: 'configuracao', component: Configuracao, meta: { pricing: true } },
]

const router = createRouter({ history: createWebHashHistory(), routes })

router.beforeEach(async (to) => {
  const auth = useAuth()
  if (!to.meta.public && !auth.isAuthenticated) return { name: 'login' }
  if (to.name === 'login' && auth.isAuthenticated) return { name: 'inicio' }
  if (auth.isAuthenticated) {
    try {
      await auth.loadMe()
    } catch {
      /* 401 já manda para o login (api.js) */
    }
  }
  if (to.meta.pricing && !auth.isPricing) return { name: 'inicio' }
  if (to.meta.aprovador && !auth.decidesExceptions) return { name: 'inicio' }
})

export default router
