<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { data } from '../format'
import { useVocab } from '../vocab'

const auth = useAuth()
const { agro, periodo } = useVocab()
const router = useRouter()
const rows = ref([])
const snack = ref({ show: false, text: '', color: 'success' })
const COR = { RASCUNHO: 'warning', ATIVA: 'success', INATIVA: 'grey' }

async function carregar() {
  rows.value = (await api.get('/api/offers')).data
}
async function nova() {
  try {
    const { data: o } = await api.post('/api/offers', { name: agro.value ? 'Nova oferta' : 'Nova campanha', groups: [], items: [] })
    router.push({ name: 'oferta', params: { id: o.id } })
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
onMounted(carregar)
const filtro = ref('TODAS')
const FILTROS = [['TODAS', 'Todas'], ['ATIVA', 'Ativas'], ['RASCUNHO', 'Rascunhos'], ['INATIVA', 'Encerradas']]
const NOME = { ATIVA: 'Ativa', RASCUNHO: 'Rascunho', INATIVA: 'Encerrada' }
const ORDEM = { ATIVA: 0, RASCUNHO: 1, INATIVA: 2 }
const visiveis = computed(() => rows.value.filter((o) => filtro.value === 'TODAS' || o.status === filtro.value).sort((a, b) => (ORDEM[a.status] ?? 3) - (ORDEM[b.status] ?? 3) || String(b.validFrom).localeCompare(String(a.validFrom))))
const hoje = new Date().toISOString().slice(0, 10)
const vigente = (o) => o.status === 'ATIVA' && (!o.validFrom || o.validFrom <= hoje) && (!o.validTo || o.validTo >= hoje)
</script>

<style scoped>
.cartao { cursor: pointer; transition: box-shadow 0.15s; }
.cartao:hover { box-shadow: 0 0 0 2px #004299 !important; }
.vazio { padding: 40px; text-align: center; color: rgba(0, 0, 0, 0.5); border: 1px dashed rgba(0, 0, 0, 0.15); border-radius: 12px; }
</style>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4">
      <div>
        <div class="text-h5 font-weight-bold">{{ agro ? 'Ofertas estruturadas' : 'Campanhas' }}</div>
        <div class="text-medium-emphasis">{{ agro
          ? 'Pacotes por cultura e safra: o desconto de cada item depende do share no próprio item e nos catalisadores.'
          : 'Campanhas por meta de volume: o desconto de cada produto sobe conforme a loja atinge a meta dele e dos produtos que puxam a venda (látex, massa, selador…).' }}</div>
      </div>
      <v-spacer />
      <v-btn v-if="auth.isPricing" color="primary" prepend-icon="mdi-plus" @click="nova">{{ agro ? 'Nova oferta' : 'Nova campanha' }}</v-btn>
    </div>
    <v-btn-toggle v-model="filtro" mandatory density="compact" color="primary" variant="outlined" divided class="mb-4">
      <v-btn v-for="[v, t] in FILTROS" :key="v" :value="v" size="small">{{ t }} ({{ v === 'TODAS' ? rows.length : rows.filter((o) => o.status === v).length }})</v-btn>
    </v-btn-toggle>
    <div v-if="!visiveis.length" class="vazio">
      <v-icon size="40" color="grey-lighten-1">mdi-package-variant-closed</v-icon>
      <div class="mt-2">{{ rows.length ? 'Nenhuma campanha neste filtro.' : `Nenhuma ${agro ? 'oferta' : 'campanha'} ainda.` }}</div>
      <v-btn v-if="auth.isPricing && !rows.length" color="primary" variant="tonal" class="mt-3" prepend-icon="mdi-plus" @click="nova">Criar a primeira</v-btn>
    </div>
    <v-row>
      <v-col v-for="o in visiveis" :key="o.id" cols="12" sm="6" lg="4">
        <v-card class="pa-4 h-100 cartao" @click="router.push({ name: 'oferta', params: { id: o.id } })">
          <div class="d-flex align-start">
            <div class="text-subtitle-1 font-weight-bold flex-grow-1">{{ o.name }}</div>
            <v-chip size="small" variant="tonal" :color="COR[o.status]">{{ NOME[o.status] || o.status }}</v-chip>
          </div>
          <div class="text-body-2 text-medium-emphasis mt-1">
            <v-icon size="small">mdi-calendar-range</v-icon> {{ data(o.validFrom) }} a {{ data(o.validTo) }}
            <span v-if="vigente(o)" class="text-success ml-1">· em vigor</span>
          </div>
          <div class="text-body-2 text-medium-emphasis"><v-icon size="small">mdi-tag-outline</v-icon> {{ o.priceList || 'sem tabela' }} · {{ agro ? `${o.culture} ` : '' }}{{ periodo }} {{ o.season }}</div>
          <div class="text-body-2 mt-2"><b>{{ o.items }}</b> produto{{ o.items === 1 ? '' : 's' }}</div>
        </v-card>
      </v-col>
    </v-row>
    <v-snackbar v-model="snack.show" :color="snack.color">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
