<script setup>
// INÍCIO: o que fazer hoje. Clientes para ligar (recompra), exceções para decidir,
// negociações em aberto e campanhas em vigor; depois, as últimas negociações.
import { ref, computed, onMounted } from 'vue'
import api from '../api'
import { useAuth } from '../stores/auth'
import { money, num, data, STATUS_NEGOCIACAO } from '../format'
import { useVocab } from '../vocab'
const { agro, periodo, contexto } = useVocab()

const auth = useAuth()
const negs = ref([])
const ofertas = ref([])
const ajustes = ref([])
const clientes = ref([])
const carregando = ref(true)

onMounted(async () => {
  try {
    const [n, o, c] = await Promise.all([
      api.get('/api/negotiations'), api.get('/api/offers'),
      api.get('/api/clients', { params: { carteira: 1 } }).catch(() => ({ data: [] })),
    ])
    negs.value = n.data
    ofertas.value = o.data.filter((x) => x.status === 'ATIVA')
    clientes.value = c.data
    if (auth.decidesExceptions) ajustes.value = (await api.get('/api/excecoes')).data
  } finally {
    carregando.value = false
  }
})

const hora = new Date().getHours()
const saudacao = hora < 12 ? 'Bom dia' : hora < 18 ? 'Boa tarde' : 'Boa noite'
const nome = computed(() => {
  const e = auth.email || ''
  const n = e.split('@')[0].split(/[._-]/)[0]
  return n && !/^(pricing|admin|teste)$/i.test(n) ? n.charAt(0).toUpperCase() + n.slice(1) : ''
})
const PRIORIDADE = { 'Risco de parar': 0, 'Hora de ligar': 1 }
const paraLigar = computed(() => clientes.value
  .filter((c) => c.purchaseStatus in PRIORIDADE)
  .sort((a, b) => PRIORIDADE[a.purchaseStatus] - PRIORIDADE[b.purchaseStatus] || (b.volume12m || 0) - (a.volume12m || 0)))
const abertas = computed(() => negs.value.filter((n) => ['EM_NEGOCIACAO', 'AGUARDANDO_AJUSTE', 'EM_APROVACAO'].includes(n.status)))
const pendentes = computed(() => ajustes.value.filter((a) => a.status === 'PENDENTE' || !a.status))

const cartoes = computed(() => [
  { t: 'Clientes para ligar', v: paraLigar.value.length, s: `${paraLigar.value.filter((c) => c.purchaseStatus === 'Risco de parar').length} com risco de parar`, icon: 'mdi-phone-alert-outline', cor: 'warning', to: { name: 'carteira', query: { status: 'Risco de parar' } } },
  ...(auth.decidesExceptions ? [{ t: 'Exceções para decidir', v: pendentes.value.length, s: 'pedidos de desconto acima da alçada', icon: 'mdi-check-decagram-outline', cor: 'error', to: { name: 'excecoes' } }] : []),
  { t: 'Negociações em aberto', v: abertas.value.length, s: 'recalculadas toda madrugada', icon: 'mdi-calculator-variant-outline', cor: 'primary', to: { name: 'historico' } },
  { t: agro.value ? 'Ofertas ativas' : 'Campanhas ativas', v: ofertas.value.length, s: ofertas.value.map((o) => o.name).slice(0, 2).join(' · ') || 'nenhuma', icon: 'mdi-package-variant-closed', cor: 'secondary', to: { name: 'ofertas' } },
])
const COR_SIT = { 'Risco de parar': 'error', 'Hora de ligar': 'warning' }
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-6 flex-wrap ga-3">
      <div>
        <div class="text-h5 font-weight-bold">{{ saudacao }}{{ nome ? `, ${nome}` : '' }}</div>
        <div class="text-medium-emphasis">O que pede atenção hoje.</div>
      </div>
      <v-spacer />
      <v-btn variant="tonal" prepend-icon="mdi-map-outline" :to="{ name: 'mapa' }">Onde crescer</v-btn>
      <v-btn color="primary" prepend-icon="mdi-plus" :to="{ name: 'negociar' }">Nova negociação</v-btn>
    </div>

    <v-progress-linear v-if="carregando" indeterminate color="primary" class="mb-4" />

    <v-row>
      <v-col v-for="c in cartoes" :key="c.t" cols="12" sm="6" :md="12 / cartoes.length">
        <v-card class="pa-5 h-100 cartao" :to="c.to">
          <div class="d-flex align-center">
            <v-avatar :color="c.cor" variant="tonal" rounded="lg" size="44"><v-icon>{{ c.icon }}</v-icon></v-avatar>
            <div class="ml-4">
              <div class="text-h4 font-weight-bold">{{ c.v }}</div>
              <div class="text-body-2 font-weight-medium">{{ c.t }}</div>
            </div>
          </div>
          <div class="text-caption text-medium-emphasis mt-2 text-truncate">{{ c.s }}</div>
        </v-card>
      </v-col>
    </v-row>

    <v-row class="mt-2">
      <v-col cols="12" lg="5">
        <v-card class="h-100">
          <div class="d-flex align-center px-5 pt-4">
            <div class="text-subtitle-1 font-weight-bold">Ligar primeiro</div><v-spacer />
            <v-btn size="small" variant="text" append-icon="mdi-arrow-right" :to="{ name: 'carteira' }">Carteira</v-btn>
          </div>
          <div class="text-caption text-medium-emphasis px-5 mb-2">Pelo ritmo de compra, estão perto de repor (ou pararam). Maiores primeiro.</div>
          <v-list density="comfortable" class="py-0">
            <v-list-item v-for="c in paraLigar.slice(0, 7)" :key="c.id" :to="{ name: 'ficha', params: { id: c.id } }">
              <v-list-item-title class="font-weight-medium">{{ c.name }}</v-list-item-title>
              <v-list-item-subtitle>{{ [c.city, c.state].filter(Boolean).join(' / ') }} · {{ num(c.volume12m, 0) }} gal/ano</v-list-item-subtitle>
              <template #append><v-chip size="x-small" :color="COR_SIT[c.purchaseStatus]" variant="tonal">{{ c.purchaseStatus }}</v-chip></template>
            </v-list-item>
            <v-list-item v-if="!paraLigar.length && !carregando"><v-list-item-subtitle>Ninguém precisa de ligação agora.</v-list-item-subtitle></v-list-item>
          </v-list>
        </v-card>
      </v-col>
      <v-col cols="12" lg="7">
        <v-card class="h-100">
          <div class="d-flex align-center px-5 pt-4">
            <div class="text-subtitle-1 font-weight-bold">Últimas negociações</div><v-spacer />
            <v-btn size="small" variant="text" append-icon="mdi-arrow-right" :to="{ name: 'historico' }">Histórico</v-btn>
          </div>
          <v-table density="comfortable" hover>
            <thead><tr><th>Cliente</th><th>{{ agro ? 'Cultura/safra' : periodo }}</th><th>Tipo</th><th class="text-right">Valor</th><th>Situação</th><th>Criada</th></tr></thead>
            <tbody>
              <tr v-for="n in negs.slice(0, 8)" :key="n.id" style="cursor:pointer" @click="$router.push({ name: 'negociar', params: { id: n.id } })">
                <td class="font-weight-medium">{{ n.client.name }}</td><td>{{ contexto(n.culture, n.season) }}</td>
                <td>{{ n.offer || 'Venda avulsa' }}</td><td class="num">{{ money(n.negotiatedTotal, n.currency) }}</td>
                <td><v-chip size="small" :color="(STATUS_NEGOCIACAO[n.status] || [])[1]" variant="tonal">{{ (STATUS_NEGOCIACAO[n.status] || [n.status])[0] }}</v-chip></td>
                <td>{{ data(n.createdAt) }}</td>
              </tr>
              <tr v-if="!negs.length && !carregando"><td colspan="6" class="text-medium-emphasis text-center py-6">Nenhuma negociação ainda. Comece por "Nova negociação".</td></tr>
            </tbody>
          </v-table>
        </v-card>
      </v-col>
    </v-row>
  </v-container>
</template>

<style scoped>
.cartao { transition: box-shadow 0.15s; }
.cartao:hover { box-shadow: 0 0 0 2px #004299 !important; }
</style>
