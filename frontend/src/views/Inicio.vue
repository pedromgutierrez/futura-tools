<script setup>
import { ref, onMounted } from 'vue'
import api from '../api'
import { useAuth } from '../stores/auth'
import { money, data, STATUS_NEGOCIACAO } from '../format'
import { useVocab } from '../vocab'
const { agro, periodo, contexto } = useVocab()

const auth = useAuth()
const negs = ref([])
const ofertas = ref([])
const ajustes = ref([])

onMounted(async () => {
  const [n, o] = await Promise.all([api.get('/api/negotiations'), api.get('/api/offers')])
  negs.value = n.data
  ofertas.value = o.data.filter((x) => x.status === 'ATIVA')
  if (auth.decidesExceptions) ajustes.value = (await api.get('/api/excecoes')).data
})
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-6">
      <div>
        <div class="text-h5 font-weight-bold">Bom dia</div>
        <div class="text-medium-emphasis">Preço do perfil do cliente, margem do pedido e carteira — Futura Tintas.</div>
      </div>
      <v-spacer />
      <v-btn color="primary" size="large" prepend-icon="mdi-plus" :to="{ name: 'negociar' }">Nova negociação</v-btn>
    </div>

    <v-row>
      <v-col cols="12" md="4">
        <v-card class="pa-5">
          <div class="text-overline">Em negociação</div>
          <div class="text-h4 font-weight-bold">{{ negs.filter((n) => n.status === 'EM_NEGOCIACAO').length }}</div>
          <div class="text-caption text-medium-emphasis">recalculadas toda madrugada com as condições vigentes</div>
        </v-card>
      </v-col>
      <v-col cols="12" md="4">
        <v-card class="pa-5">
          <div class="text-overline">Ofertas ativas</div>
          <div class="text-h4 font-weight-bold">{{ ofertas.length }}</div>
          <div class="text-caption text-medium-emphasis">{{ ofertas.map((o) => o.name).join(' · ') || '—' }}</div>
        </v-card>
      </v-col>
      <v-col v-if="auth.decidesExceptions" cols="12" md="4">
        <v-card class="pa-5" :to="{ name: 'excecoes' }">
          <div class="text-overline">Exceções para decidir</div>
          <div class="text-h4 font-weight-bold">{{ ajustes.length }}</div>
          <div class="text-caption text-medium-emphasis">pedidos à sua alçada</div>
        </v-card>
      </v-col>
    </v-row>

    <v-card class="mt-6">
      <v-card-title class="text-subtitle-1 font-weight-bold">Últimas negociações</v-card-title>
      <v-table density="comfortable">
        <thead><tr><th>#</th><th>Cliente</th><th>{{ agro ? 'Cultura' : periodo }}</th><th>Oferta</th><th class="text-right">Negociado</th><th>Status</th><th>Criada</th></tr></thead>
        <tbody>
          <tr v-for="n in negs.slice(0, 8)" :key="n.id" style="cursor:pointer" @click="$router.push({ name: 'negociar', params: { id: n.id } })">
            <td>{{ n.id }}</td><td>{{ n.client.name }}</td><td>{{ contexto(n.culture, n.season) }}</td>
            <td>{{ n.offer || 'Venda transacional' }}</td><td class="num">{{ money(n.negotiatedTotal, n.currency) }}</td>
            <td><v-chip size="small" :color="(STATUS_NEGOCIACAO[n.status] || [])[1]" variant="tonal">{{ (STATUS_NEGOCIACAO[n.status] || [n.status])[0] }}</v-chip></td>
            <td>{{ data(n.createdAt) }}</td>
          </tr>
          <tr v-if="!negs.length"><td colspan="7" class="text-medium-emphasis text-center py-6">Nenhuma negociação ainda.</td></tr>
        </tbody>
      </v-table>
    </v-card>
  </v-container>
</template>
