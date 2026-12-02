<script setup>
// CARTEIRA (Futura): clientes com a situação de recompra do artifact "Novos clientes"
// (Abastecido · Hora de ligar · Risco de parar · Comprou 1 vez · Novo), volume de 12 meses,
// segmento e perfil (tipo de loja × porte). O comercial vê só a própria carteira (regra da API).
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import api from '../api'
import { num } from '../format'

const router = useRouter()
const clientes = ref([])
const carregando = ref(true)
const busca = ref('')
const filtro = ref({ status: null, uf: null, segmento: null })

const SITUACOES = {
  'Risco de parar': ['error', 'mdi-alert-octagon-outline', 'Comprava e parou de repor: ligar primeiro.'],
  'Hora de ligar': ['warning', 'mdi-phone-outline', 'Pelo ritmo de compra, o estoque deve estar acabando.'],
  'Comprou 1 vez': ['grey', 'mdi-numeric-1-circle-outline', 'Ainda sem histórico para prever a recompra.'],
  Abastecido: ['success', 'mdi-check-circle-outline', 'Comprou há pouco tempo.'],
  Novo: ['primary', 'mdi-store-plus-outline', 'Prospect cadastrado a partir do mapa.'],
}
const ORDEM = Object.keys(SITUACOES)
const TIPOS = { T: 'Loja de tintas', M: 'Material de construção' }
const PORTES = ['', 'Micro', 'Pequena', 'Média/grande']

onMounted(async () => {
  try {
    clientes.value = (await api.get('/api/clients', { params: { carteira: 1 } })).data
  } finally {
    carregando.value = false
  }
})

const contagem = computed(() => {
  const c = {}
  for (const x of clientes.value) c[x.purchaseStatus || 'Sem situação'] = (c[x.purchaseStatus || 'Sem situação'] || 0) + 1
  return c
})
const ufs = computed(() => [...new Set(clientes.value.map((c) => c.state).filter(Boolean))].sort())
const segmentos = computed(() => [...new Set(clientes.value.map((c) => c.segment).filter(Boolean))])
const lista = computed(() => {
  const q = busca.value.trim().toLowerCase()
  return clientes.value
    .filter((c) => (!filtro.value.status || (c.purchaseStatus || 'Sem situação') === filtro.value.status)
      && (!filtro.value.uf || c.state === filtro.value.uf)
      && (!filtro.value.segmento || c.segment === filtro.value.segmento)
      && (!q || `${c.name} ${c.erpCode} ${c.city || ''} ${c.document || ''}`.toLowerCase().includes(q)))
    .sort((a, b) => (ORDEM.indexOf(a.purchaseStatus) + 99 * !a.purchaseStatus) - (ORDEM.indexOf(b.purchaseStatus) + 99 * !b.purchaseStatus) || (b.volume12m || 0) - (a.volume12m || 0))
})
const volumeTotal = computed(() => lista.value.reduce((s, c) => s + (c.volume12m || 0), 0))

const headers = [
  { title: 'Situação', key: 'purchaseStatus', width: 170 },
  { title: 'Cliente', key: 'name' },
  { title: 'Município', key: 'city' },
  { title: 'Segmento', key: 'segment' },
  { title: 'Galões / ano', key: 'volume12m', align: 'end' },
  { title: 'Perfil', key: 'perfil', sortable: false },
  { title: 'Negociador', key: 'negotiatorCode' },
  { title: '', key: 'acoes', sortable: false, align: 'end' },
]
const negociar = (c, kit = false) => router.push({ name: 'negociar', query: { clientId: c.id, nome: c.name, ...(kit ? { kit: 1 } : {}) } })
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4">
      <div>
        <div class="text-h5 font-weight-bold">Carteira</div>
        <div class="text-medium-emphasis text-body-2">Quem ligar hoje: situação de recompra prevista pelo ritmo de compra de cada cliente.</div>
      </div>
    </div>

    <div class="d-flex flex-wrap ga-2 mb-4">
      <v-chip v-for="s in [...ORDEM, 'Sem situação'].filter((x) => contagem[x])" :key="s" :color="SITUACOES[s]?.[0]"
        :variant="filtro.status === s ? 'flat' : 'tonal'" :prepend-icon="SITUACOES[s]?.[1]" :title="SITUACOES[s]?.[2]"
        @click="filtro.status = filtro.status === s ? null : s">
        {{ s }} · {{ contagem[s] }}
      </v-chip>
    </div>

    <v-card>
      <div class="d-flex flex-wrap ga-3 pa-4 align-center">
        <v-text-field v-model="busca" prepend-inner-icon="mdi-magnify" placeholder="Cliente, código, CNPJ ou município" hide-details density="compact" style="max-width:360px" />
        <v-select v-model="filtro.uf" :items="ufs" label="UF" clearable hide-details density="compact" style="max-width:120px" />
        <v-select v-model="filtro.segmento" :items="segmentos" label="Segmento" clearable hide-details density="compact" style="max-width:180px" />
        <v-spacer />
        <span class="text-body-2 text-medium-emphasis">{{ num(lista.length, 0) }} clientes · {{ num(volumeTotal, 0) }} galões/ano</span>
      </div>
      <v-data-table :headers="headers" :items="lista" :loading="carregando" density="compact" items-per-page="50" hover>
        <template #item.purchaseStatus="{ item }">
          <v-chip v-if="item.purchaseStatus" size="small" :color="SITUACOES[item.purchaseStatus]?.[0]" variant="tonal" :prepend-icon="SITUACOES[item.purchaseStatus]?.[1]">{{ item.purchaseStatus }}</v-chip>
          <span v-else class="text-medium-emphasis">—</span>
        </template>
        <template #item.name="{ item }">
          <router-link :to="{ name: 'ficha', params: { id: item.id } }" class="text-decoration-none font-weight-medium">{{ item.name }}</router-link><div class="text-caption text-medium-emphasis">{{ item.erpCode }}<template v-if="item.document"> · CNPJ {{ item.document }}</template></div>
        </template>
        <template #item.city="{ item }">{{ [item.city, item.state].filter(Boolean).join(' / ') || '—' }}</template>
        <template #item.volume12m="{ item }">{{ num(item.volume12m, 0) }}</template>
        <template #item.perfil="{ item }">
          <span v-if="item.storeType || item.porte" class="text-body-2">{{ TIPOS[item.storeType] || 'Outro tipo de loja' }} · {{ PORTES[item.porte] || 'porte ?' }}</span>
          <span v-else class="text-caption text-medium-emphasis">não identificado</span>
        </template>
        <template #item.acoes="{ item }">
          <v-btn size="small" variant="text" prepend-icon="mdi-card-account-details-outline" :to="{ name: 'ficha', params: { id: item.id } }">Ficha</v-btn>
          <v-btn size="small" variant="text" color="primary" prepend-icon="mdi-calculator-variant-outline" @click="negociar(item)">Negociar</v-btn>
          <v-btn v-if="item.purchaseStatus === 'Novo' || item.purchaseStatus === 'Comprou 1 vez'" size="small" variant="text" prepend-icon="mdi-package-variant-plus" @click="negociar(item, true)">Kit</v-btn>
        </template>
      </v-data-table>
    </v-card>
  </v-container>
</template>
