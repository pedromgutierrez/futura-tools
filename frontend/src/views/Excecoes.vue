<script setup>
// EXCEÇÕES à alçada (spec v2 §7) — substitui a senha diária da planilha por decisão registrada.
// Aparecem aqui os pedidos de quem está abaixo do usuário na hierarquia; aprova-se até o teto do papel.
import { ref, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { money, pct, data } from '../format'
import { useVocab } from '../vocab'
const { contexto } = useVocab()

const rows = ref([])
const decidir = ref({ show: false, r: null, aprovar: true, pct: null, motivo: '' })
const snack = ref({ show: false, text: '', color: 'success' })

async function carregar() {
  rows.value = (await api.get('/api/excecoes')).data
}
onMounted(carregar)

function abrir(r, aprovar) {
  decidir.value = { show: true, r, aprovar, pct: r.requestedPct, motivo: '' }
}
async function confirmar() {
  const d = decidir.value
  try {
    await api.post(`/api/excecoes/${d.r.id}/decidir`, { aprovar: d.aprovar, pct: d.aprovar ? +d.pct : undefined, motivo: d.motivo })
    d.show = false
    snack.value = { show: true, text: d.aprovar ? 'Exceção aprovada — negociação recalculada.' : 'Exceção reprovada.', color: 'success' }
    await carregar()
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="text-h5 font-weight-bold mb-1">Exceções pendentes</div>
    <div class="text-medium-emphasis mb-4">
      Pedidos de quem está abaixo de você na hierarquia. A exceção desce o piso da negociação abaixo da autonomia do vendedor;
      você aprova até o seu teto<template v-if="rows[0]?.myCapPct != null"> ({{ pct(rows[0].myCapPct) }})</template> — acima disso, deixe para o nível de cima.
      O teto da matriz (ajuste máximo) continua valendo.
    </div>
    <v-card>
      <v-table>
        <thead><tr><th>Negociação</th><th>Cliente</th><th class="text-right">Negociado</th><th class="text-right">Pedido</th><th>Justificativa</th><th>Pedido por</th><th></th></tr></thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id">
            <td><router-link :to="{ name: 'negociar', params: { id: r.negotiation.id } }">#{{ r.negotiation.id }}</router-link> · {{ contexto(r.negotiation.culture, r.negotiation.season) }}</td>
            <td>{{ r.negotiation.client.name }}</td>
            <td class="num">{{ money(r.negotiation.negotiatedTotal, r.negotiation.currency) }}</td>
            <td class="num font-weight-bold">{{ pct(r.requestedPct) }}</td>
            <td class="text-caption">{{ r.justification || '—' }}</td>
            <td class="text-caption">{{ r.requestedBy }}<div v-if="r.requestedByRole" class="text-medium-emphasis">{{ r.requestedByRole }}</div></td>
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
        <v-card-title>{{ decidir.aprovar ? 'Aprovar exceção' : 'Reprovar exceção' }}</v-card-title>
        <v-card-text>
          <v-text-field v-if="decidir.aprovar" v-model="decidir.pct" type="number" label="Exceção aprovada (%)" :hint="decidir.r.myCapPct != null ? `Seu teto: ${pct(decidir.r.myCapPct)}` : ''" persistent-hint />
          <v-textarea v-model="decidir.motivo" :label="decidir.aprovar ? 'Observação (opcional)' : 'Motivo (obrigatório)'" rows="3" variant="outlined" />
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="decidir.show = false">Cancelar</v-btn><v-btn :color="decidir.aprovar ? 'success' : 'error'" @click="confirmar">Confirmar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
