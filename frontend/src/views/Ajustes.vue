<script setup>
// Alçada do AJUSTE COLETIVO — substitui a senha diária da planilha por decisão registrada.
import { ref, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { money, pct, data } from '../format'

const rows = ref([])
const decidir = ref({ show: false, r: null, aprovar: true, pct: null, motivo: '' })
const snack = ref({ show: false, text: '', color: 'success' })

async function carregar() {
  rows.value = (await api.get('/api/ajustes')).data
}
onMounted(carregar)

function abrir(r, aprovar) {
  decidir.value = { show: true, r, aprovar, pct: r.requestedPct, motivo: '' }
}
async function confirmar() {
  const d = decidir.value
  try {
    await api.post(`/api/ajustes/${d.r.id}/decidir`, { aprovar: d.aprovar, pct: d.aprovar ? +d.pct : undefined, motivo: d.motivo })
    d.show = false
    snack.value = { show: true, text: d.aprovar ? 'Ajuste aprovado — negociação recalculada.' : 'Ajuste reprovado.', color: 'success' }
    await carregar()
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="text-h5 font-weight-bold mb-1">Ajustes coletivos pendentes</div>
    <div class="text-medium-emphasis mb-4">O percentual aprovado é limitado ao teto coletivo da matriz para cada classe de produto.</div>
    <v-card>
      <v-table>
        <thead><tr><th>Negociação</th><th>Cliente</th><th class="text-right">Negociado</th><th class="text-right">Pedido</th><th>Justificativa</th><th>Pedido por</th><th></th></tr></thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id">
            <td><router-link :to="{ name: 'negociar', params: { id: r.negotiation.id } }">#{{ r.negotiation.id }}</router-link> · {{ r.negotiation.culture }} {{ r.negotiation.season }}</td>
            <td>{{ r.negotiation.client.name }}</td>
            <td class="num">{{ money(r.negotiation.negotiatedTotal, r.negotiation.currency) }}</td>
            <td class="num font-weight-bold">{{ pct(r.requestedPct) }}</td>
            <td class="text-caption">{{ r.justification || '—' }}</td>
            <td class="text-caption">{{ r.requestedBy }}</td>
            <td class="text-right">
              <v-btn size="small" variant="tonal" color="success" class="mr-1" @click="abrir(r, true)">Aprovar</v-btn>
              <v-btn size="small" variant="text" color="error" @click="abrir(r, false)">Reprovar</v-btn>
            </td>
          </tr>
          <tr v-if="!rows.length"><td colspan="7" class="text-center text-medium-emphasis py-6">Nada pendente.</td></tr>
        </tbody>
      </v-table>
    </v-card>

    <v-dialog v-model="decidir.show" max-width="420">
      <v-card v-if="decidir.r" class="pa-4">
        <v-card-title>{{ decidir.aprovar ? 'Aprovar ajuste' : 'Reprovar ajuste' }}</v-card-title>
        <v-card-text>
          <v-text-field v-if="decidir.aprovar" v-model="decidir.pct" type="number" label="Ajuste aprovado (%)" />
          <v-textarea v-model="decidir.motivo" :label="decidir.aprovar ? 'Observação (opcional)' : 'Motivo (obrigatório)'" rows="3" variant="outlined" />
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="decidir.show = false">Cancelar</v-btn><v-btn :color="decidir.aprovar ? 'success' : 'error'" @click="confirmar">Confirmar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
