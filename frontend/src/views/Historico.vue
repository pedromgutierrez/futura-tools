<script setup>
import { ref, computed, onMounted } from 'vue'
import api from '../api'
import { money, data, STATUS_NEGOCIACAO } from '../format'
import { useVocab } from '../vocab'
import { useAuth } from '../stores/auth'
const auth = useAuth()

const { agro, periodo, contexto } = useVocab()
const rows = ref([])
const status = ref(null)
const busca = ref('')
const loading = ref(false)

async function carregar() {
  loading.value = true
  rows.value = (await api.get('/api/negotiations', { params: { status: status.value || undefined } })).data
  loading.value = false
}
onMounted(carregar)

const filtradas = computed(() => {
  const q = busca.value.toLowerCase()
  return rows.value.filter((r) => !q || r.client.name.toLowerCase().includes(q) || String(r.id) === q)
})
const headers = computed(() => [
  { title: '#', key: 'id', width: 70 },
  { title: 'Cliente', key: 'client.name' },
  { title: agro.value ? 'Cultura / safra' : periodo.value, key: 'culture' },
  { title: 'Tipo', key: 'kind' },
  { title: 'Modalidade', key: 'payment' },
  { title: 'Negociado', key: 'negotiatedTotal', align: 'end' },
  { title: 'Criado por', key: 'createdBy' },
  { title: 'Criada em', key: 'createdAt' },
  { title: 'Status', key: 'status' },
])
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4 ga-3">
      <div>
        <div class="text-h5 font-weight-bold">Negociações</div>
        <div class="text-medium-emphasis text-body-2">Todas as negociações{{ auth.isPricing ? '' : ' da sua carteira' }}. Clique numa linha para abrir.</div>
      </div>
      <v-spacer />
      <v-btn color="primary" prepend-icon="mdi-plus" :to="{ name: 'negociar' }">Nova negociação</v-btn>
    </div>
    <div class="d-flex flex-wrap align-center ga-2 mb-4">
      <v-chip :variant="!status ? 'flat' : 'tonal'" color="primary" @click="status = null; carregar()">Todas</v-chip>
      <v-chip v-for="[v, [t, cor]] in Object.entries(STATUS_NEGOCIACAO)" :key="v" :variant="status === v ? 'flat' : 'tonal'" :color="cor" @click="status = status === v ? null : v; carregar()">{{ t }}</v-chip>
      <v-spacer />
      <v-text-field v-model="busca" placeholder="Cliente ou nº" prepend-inner-icon="mdi-magnify" density="compact" hide-details style="max-width:260px" />
    </div>
    <v-card>
      <v-data-table :headers="headers" :items="filtradas" :loading="loading" items-per-page="25" hover @click:row="(_, { item }) => $router.push({ name: 'negociar', params: { id: item.id } })">
        <template #item.client.name="{ item }">
          <div>{{ item.client.name }}</div>
          <div class="text-caption text-medium-emphasis">{{ item.client.owner }}</div>
        </template>
        <template #item.culture="{ item }">{{ contexto(item.culture, item.season) }}</template>
        <template #item.kind="{ item }">{{ item.kind === 'COM_OFERTA' ? agro ? 'Com oferta' : 'Campanha' : 'Venda avulsa' }}</template>
        <template #item.payment="{ item }">{{ item.payment === 'A_VISTA' ? 'À vista' : 'A prazo' }} · {{ data(item.dueDate) }}</template>
        <template #item.negotiatedTotal="{ item }"><span class="num">{{ money(item.negotiatedTotal, item.currency) }}</span></template>
        <template #item.createdAt="{ item }">{{ data(item.createdAt) }}</template>
        <template #item.status="{ item }">
          <v-chip size="small" variant="tonal" :color="(STATUS_NEGOCIACAO[item.status] || [])[1]">{{ (STATUS_NEGOCIACAO[item.status] || [item.status])[0] }}</v-chip>
        </template>
      </v-data-table>
    </v-card>
  </v-container>
</template>
