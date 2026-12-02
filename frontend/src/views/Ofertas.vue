<script setup>
import { ref, onMounted } from 'vue'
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
</script>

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
    <v-card>
      <v-table>
        <thead><tr><th>Nome</th><th v-if="agro">Cultura</th><th>{{ periodo }}</th><th>Vigência</th><th>Lista de preços</th><th class="text-right">Itens</th><th>Status</th></tr></thead>
        <tbody>
          <tr v-for="o in rows" :key="o.id" style="cursor:pointer" @click="router.push({ name: 'oferta', params: { id: o.id } })">
            <td class="font-weight-medium">{{ o.name }}</td><td v-if="agro">{{ o.culture }}</td><td>{{ o.season }}</td>
            <td>{{ data(o.validFrom) }} a {{ data(o.validTo) }}</td><td>{{ o.priceList || '—' }}</td><td class="num">{{ o.items }}</td>
            <td><v-chip size="small" variant="tonal" :color="COR[o.status]">{{ o.status }}</v-chip></td>
          </tr>
        </tbody>
      </v-table>
    </v-card>
    <v-snackbar v-model="snack.show" :color="snack.color">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
