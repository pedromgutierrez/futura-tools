<script setup>
// Matriz cliente × produto (Odin). Append-only: nunca se edita — inclui-se uma linha nova que
// encerra a anterior em D-1. Visão em grade (segmento × classe) com o fator sobre a lista.
import { ref, computed, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { num, pct, data } from '../format'

const season = ref(null)
const seasons = ref([])
const rows = ref([])
const historico = ref(false)
const dialog = ref({ show: false, v: null })
const snack = ref({ show: false, text: '', color: 'success' })

const CLASSES = ['A', 'B', 'C', 'D', 'S', 'F']
const segmentos = computed(() => [...new Set(rows.value.map((r) => r.segment))])
const classes = computed(() => CLASSES.filter((c) => rows.value.some((r) => r.productClass === c)).concat([...new Set(rows.value.map((r) => r.productClass))].filter((c) => !CLASSES.includes(c))))
const cel = (seg, cls) => rows.value.find((r) => r.segment === seg && r.productClass === cls && r.status === 'ATIVA')

async function carregar() {
  rows.value = (await api.get('/api/matrix', { params: { season: season.value, historico: historico.value ? 1 : 0 } })).data
}
onMounted(async () => {
  const lists = (await api.get('/api/price-lists')).data
  seasons.value = [...new Set(lists.map((l) => l.season))]
  season.value = seasons.value[0]
  await carregar()
})

function novaLinha(base) {
  const hoje = new Date().toISOString().slice(0, 10)
  dialog.value = {
    show: true,
    v: base
      ? { ...base, amiPct: { ...base.amiPct }, roleAdditionalAdjustmentPct: { ...(base.roleAdditionalAdjustmentPct || {}) }, validFrom: hoje }
      : { segment: '', productClass: '', maxAdjustmentPct: 0, initialIndividualAdjustmentSharePct: 50, maxCollectiveAdjustmentPct: 0, collectiveOverPricePct: 0, initialCollectiveAdjustmentSharePct: 50, amiPct: { DISTRIBUIDOR: 0, RTV: 0, GRV: 0, DN: 0 }, cashDiscountPct: 0, roleAdditionalAdjustmentPct: {}, validFrom: hoje },
  }
}
async function gravar() {
  try {
    await api.post('/api/matrix', { ...dialog.value.v, season: season.value })
    dialog.value.show = false
    snack.value = { show: true, text: 'Nova configuração gravada; a anterior foi encerrada em D-1.', color: 'success' }
    await carregar()
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
async function cancelar(r) {
  try {
    await api.post(`/api/matrix/${r.id}/cancelar`)
    await carregar()
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
const COR = { ATIVA: 'success', PROGRAMADA: 'info', INATIVA: 'grey', CANCELADA: 'error' }
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4 ga-3">
      <div>
        <div class="text-h5 font-weight-bold">Matriz cliente × produto</div>
        <div class="text-medium-emphasis">Preço cliente = lista × (1 − ajuste máximo × ajuste inicial). Quanto melhor o segmento e maior a margem da classe, maior o ajuste.</div>
      </div>
      <v-spacer />
      <v-select v-model="season" :items="seasons" label="Safra" density="compact" hide-details variant="outlined" rounded="lg" style="max-width:160px" @update:model-value="carregar" />
      <v-switch v-model="historico" label="Histórico" color="primary" hide-details density="compact" @update:model-value="carregar" />
      <v-btn color="primary" prepend-icon="mdi-plus" @click="novaLinha(null)">Nova configuração</v-btn>
    </div>

    <v-card v-if="!historico" class="mb-4">
      <v-card-title class="text-subtitle-1 font-weight-bold">Fator sobre o preço de lista (preço cliente / lista)</v-card-title>
      <v-table density="compact">
        <thead><tr><th>Classe \ Segmento</th><th v-for="s in segmentos" :key="s" class="text-right">{{ s }}</th></tr></thead>
        <tbody>
          <tr v-for="c in classes" :key="c">
            <td class="font-weight-bold">{{ c }}</td>
            <td v-for="s in segmentos" :key="s" class="num" style="cursor:pointer" @click="cel(s, c) && novaLinha(cel(s, c))">
              <template v-if="cel(s, c)">
                {{ pct(100 - cel(s, c).maxAdjustmentPct * cel(s, c).initialIndividualAdjustmentSharePct / 100, 1) }}
                <div class="text-caption text-medium-emphasis">máx {{ pct(cel(s, c).maxAdjustmentPct, 0) }}</div>
              </template>
              <span v-else class="text-disabled">—</span>
            </td>
          </tr>
        </tbody>
      </v-table>
      <div class="px-4 pb-3 text-caption text-medium-emphasis">Clique numa célula para criar uma nova versão dela.</div>
    </v-card>

    <v-card>
      <v-table density="compact">
        <thead>
          <tr><th>Segmento</th><th>Classe</th><th class="text-right">Aj. máx</th><th class="text-right">Aj. inicial</th><th class="text-right">Aj. coletivo máx</th><th class="text-right">AMI Dist/RTV/GRV/DN</th><th class="text-right">Cash</th><th class="text-right">+% RTV/GRV/DN</th><th>Vigência</th><th>Status</th><th>Por</th><th></th></tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id">
            <td>{{ r.segment }}</td><td>{{ r.productClass }}</td>
            <td class="num">{{ pct(r.maxAdjustmentPct) }}</td><td class="num">{{ pct(r.initialIndividualAdjustmentSharePct, 0) }}</td>
            <td class="num">{{ pct(r.maxCollectiveAdjustmentPct) }}</td>
            <td class="num">{{ [r.amiPct.DISTRIBUIDOR, r.amiPct.RTV, r.amiPct.GRV, r.amiPct.DN].map((v) => num(v, 1)).join(' / ') }}</td>
            <td class="num">{{ pct(r.cashDiscountPct, 1) }}</td>
            <td class="num">{{ ['RTV', 'GRV', 'DN'].map((g) => num((r.roleAdditionalAdjustmentPct || {})[g] || 0, 1)).join(' / ') }}</td>
            <td>{{ data(r.validFrom) }} → {{ r.validTo ? data(r.validTo) : '…' }}</td>
            <td><v-chip size="x-small" variant="tonal" :color="COR[r.status]">{{ r.status }}</v-chip></td>
            <td class="text-caption">{{ r.createdBy || 'importação' }}</td>
            <td><v-btn v-if="r.status === 'PROGRAMADA'" size="x-small" variant="text" color="error" @click="cancelar(r)">Cancelar</v-btn></td>
          </tr>
        </tbody>
      </v-table>
    </v-card>

    <v-dialog v-model="dialog.show" max-width="640">
      <v-card v-if="dialog.v" class="pa-4">
        <v-card-title>Nova configuração · safra {{ season }}</v-card-title>
        <v-card-text>
          <v-row dense>
            <v-col cols="4"><v-text-field v-model="dialog.v.segment" label="Segmento do cliente" /></v-col>
            <v-col cols="4"><v-text-field v-model="dialog.v.productClass" label="Classe do produto" /></v-col>
            <v-col cols="4"><v-text-field v-model="dialog.v.validFrom" type="date" label="Início de vigência" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="dialog.v.maxAdjustmentPct" type="number" label="% Ajuste máximo" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="dialog.v.initialIndividualAdjustmentSharePct" type="number" label="% Ajuste inicial (do máx.)" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="dialog.v.maxCollectiveAdjustmentPct" type="number" label="% Ajuste coletivo máx." /></v-col>
            <v-col v-for="g in ['DISTRIBUIDOR', 'RTV', 'GRV', 'DN']" :key="g" cols="3"><v-text-field v-model.number="dialog.v.amiPct[g]" type="number" :label="`AMI ${g}`" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="dialog.v.cashDiscountPct" type="number" label="% Cash (à vista)" /></v-col>
            <v-col cols="12"><div class="text-subtitle-2">Ajuste adicional por papel (cascata RTV → GRV → DN sobre o preço oferta)</div></v-col>
            <v-col v-for="g in ['RTV', 'GRV', 'DN', 'DISTRIBUIDOR']" :key="'r' + g" cols="3"><v-text-field v-model.number="dialog.v.roleAdditionalAdjustmentPct[g]" type="number" :label="`+% ${g}`" /></v-col>
          </v-row>
          <div class="text-caption text-medium-emphasis">A linha vigente da mesma chave terá a vigência encerrada um dia antes do início desta.</div>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="dialog.show = false">Cancelar</v-btn><v-btn color="primary" @click="gravar">Gravar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="4000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
