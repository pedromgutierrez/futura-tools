<script setup>
import { ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { data } from '../format'

const auth = useAuth()
const router = useRouter()
const rows = ref([])
const snack = ref({ show: false, text: '', color: 'success' })
const COR = { RASCUNHO: 'warning', ATIVA: 'success', INATIVA: 'grey' }

async function carregar() {
  rows.value = (await api.get('/api/offers')).data
}
async function nova() {
  try {
    const { data: o } = await api.post('/api/offers', { name: 'Nova oferta', status: 'RASCUNHO', phases: [], items: [] })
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
        <div class="text-h5 font-weight-bold">Ofertas estruturadas</div>
        <div class="text-medium-emphasis">Pacotes por cultura e safra: o desconto de cada item depende do share no próprio item e nos catalisadores.</div>
      </div>
      <v-spacer />
      <v-btn v-if="auth.isPricing" color="primary" prepend-icon="mdi-plus" @click="nova">Nova oferta</v-btn>
    </div>
    <v-card>
      <v-table>
        <thead><tr><th>Nome</th><th>Cultura</th><th>Safra</th><th>Vigência</th><th>Lista de preços</th><th class="text-right">Itens</th><th>Status</th></tr></thead>
        <tbody>
          <tr v-for="o in rows" :key="o.id" style="cursor:pointer" @click="router.push({ name: 'oferta', params: { id: o.id } })">
            <td class="font-weight-medium">{{ o.name }}</td><td>{{ o.culture }}</td><td>{{ o.season }}</td>
            <td>{{ data(o.validFrom) }} a {{ data(o.validTo) }}</td><td>{{ o.priceList || '—' }}</td><td class="num">{{ o.items }}</td>
            <td><v-chip size="small" variant="tonal" :color="COR[o.status]">{{ o.status }}</v-chip></td>
          </tr>
        </tbody>
      </v-table>
    </v-card>
    <v-snackbar v-model="snack.show" :color="snack.color">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
