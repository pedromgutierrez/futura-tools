<script setup>
// EXCEÇÕES à alçada (spec v2 §7) — substitui a senha diária da planilha por decisão registrada.
// Aparecem aqui os pedidos de quem está abaixo do usuário na hierarquia; aprova-se até o teto do papel.
import { ref, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { money, pct, num, data } from '../format'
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
    <div class="text-h5 font-weight-bold mb-1">Exceções para decidir</div>
    <div class="text-medium-emphasis mb-4" style="max-width:860px">
      Vendedores pedindo mais desconto do que a alçada deles permite. Você aprova até <b>{{ rows[0]?.myCapPct != null ? pct(rows[0].myCapPct, 1) : 'o seu limite' }}</b>;
      acima disso, deixe para o nível de cima. O teto da Matriz continua valendo.
    </div>
    <div v-if="!rows.length" class="vazio">
      <v-icon size="40" color="success">mdi-check-all</v-icon>
      <div class="mt-2">Nada pendente. Bom trabalho!</div>
    </div>
    <v-row>
      <v-col v-for="r in rows" :key="r.id" cols="12" md="6" xl="4">
        <v-card class="pa-4 h-100 d-flex flex-column">
          <div class="d-flex align-start">
            <div class="flex-grow-1">
              <div class="text-subtitle-1 font-weight-bold">{{ r.negotiation.client.name }}</div>
              <div class="text-caption text-medium-emphasis">
                <router-link :to="{ name: 'negociar', params: { id: r.negotiation.id } }">Negociação #{{ r.negotiation.id }}</router-link>
                · {{ contexto(r.negotiation.culture, r.negotiation.season) }} · {{ money(r.negotiation.negotiatedTotal, r.negotiation.currency) }}
              </div>
            </div>
            <div class="text-right">
              <div class="text-caption text-medium-emphasis">pede</div>
              <div class="text-h5 font-weight-bold text-warning">+{{ num(r.requestedPct, 1) }}%</div>
            </div>
          </div>
          <v-alert v-if="r.myCapPct != null && r.requestedPct > r.myCapPct" type="warning" variant="tonal" density="compact" class="mt-2">Acima do seu limite: você pode aprovar até {{ num(r.myCapPct, 1) }}%.</v-alert>
          <div class="justif mt-3">
            <v-icon size="small" class="mr-1">mdi-format-quote-open</v-icon>{{ r.justification || 'Sem justificativa.' }}
          </div>
          <div class="text-caption text-medium-emphasis mt-2">Pedido por {{ r.requestedBy }}<template v-if="r.requestedByRole"> ({{ r.requestedByRole }})</template></div>
          <v-spacer />
          <div class="d-flex ga-2 mt-3">
            <v-btn variant="text" color="error" @click="abrir(r, false)">Reprovar</v-btn>
            <v-spacer />
            <v-btn variant="tonal" :to="{ name: 'negociar', params: { id: r.negotiation.id } }">Ver negociação</v-btn>
            <v-btn color="success" variant="flat" @click="abrir(r, true)">Aprovar</v-btn>
          </div>
        </v-card>
      </v-col>
    </v-row>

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

<style scoped>
.vazio { padding: 40px; text-align: center; color: rgba(0, 0, 0, 0.5); border: 1px dashed rgba(0, 0, 0, 0.15); border-radius: 12px; }
.justif { background: #f4f7fb; border-radius: 8px; padding: 10px 12px; font-size: 0.9rem; }
</style>
