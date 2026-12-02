<script setup>
// Matriz cliente × produto (Odin; spec v2 §4). Append-only: nunca se edita — inclui-se uma versão
// nova da célula, que encerra a anterior em D-1. Segmentos, classes, papéis e canais vêm da
// configuração da empresa.
import { ref, computed, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { num, pct, data } from '../format'
import { useVocab } from '../vocab'

const auth = useAuth()
const { periodo } = useVocab()
const season = ref(null)
const seasons = ref([])
const canal = ref(null) // null = células que valem para todos os canais
const rows = ref([])
const historico = ref(false)
const dialog = ref({ show: false, v: null })
const snack = ref({ show: false, text: '', color: 'success' })

const cfg = computed(() => auth.settings || { clientSegments: [], productClasses: [], roles: [], channels: [], cashBenefit: {} })
const segmentos = computed(() => cfg.value.clientSegments.map((x) => x.code))
const classes = computed(() => cfg.value.productClasses.map((x) => x.code))
const papeis = computed(() => cfg.value.roles)
const porCelula = computed(() => cfg.value.cashBenefit?.mode === 'POR_CELULA')
const cel = (seg, cls) =>
  rows.value.find((r) => r.segment === seg && r.productClass === cls && r.status === 'ATIVA' && (r.channel || null) === canal.value)
  || (canal.value ? rows.value.find((r) => r.segment === seg && r.productClass === cls && r.status === 'ATIVA' && !r.channel) : null)

async function carregar() {
  rows.value = (await api.get('/api/matrix', { params: { season: season.value, historico: historico.value ? 1 : 0 } })).data
}
onMounted(async () => {
  await auth.loadMe()
  const lists = (await api.get('/api/price-lists')).data
  seasons.value = [...new Set(lists.map((l) => l.season))]
  season.value = seasons.value[0]
  await carregar()
})

function novaLinha(base, seg = '', cls = '') {
  const hoje = new Date().toISOString().slice(0, 10)
  const autonomia = Object.fromEntries(papeis.value.map((r) => [r.code, base?.roleAutonomyPct?.[r.code] ?? 0]))
  dialog.value = {
    show: true,
    v: {
      segment: base?.segment || seg, productClass: base?.productClass || cls, channel: base ? base.channel : canal.value,
      startAdjustmentPct: base?.startAdjustmentPct ?? 0, maxAdjustmentPct: base?.maxAdjustmentPct ?? 0,
      roleAutonomyPct: autonomia, cashBenefitPct: base?.cashBenefitPct ?? 0, validFrom: hoje,
    },
  }
}
async function gravar() {
  try {
    await api.post('/api/matrix', { ...dialog.value.v, season: season.value })
    dialog.value.show = false
    snack.value = { show: true, text: 'Nova versão gravada; a anterior foi encerrada em D-1.', color: 'success' }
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
const autonomiaTxt = (r) => papeis.value.map((p) => num(r.roleAutonomyPct?.[p.code] || 0, 1)).join(' / ')
const COR = { ATIVA: 'success', PROGRAMADA: 'info', INATIVA: 'grey', CANCELADA: 'error' }
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4 ga-3 flex-wrap">
      <div>
        <div class="text-h5 font-weight-bold">Matriz cliente × produto</div>
        <div class="text-medium-emphasis">
          Preço cliente = lista × (1 − ajuste de partida). O ajuste máximo<template v-if="cfg.capTotalDiscountAtMatrixMax"> é o teto do desconto total sobre a lista</template>.
          A autonomia de cada papel desce o piso abaixo do preço oferta ({{ cfg.autonomyMode === 'TETO' ? 'teto por papel' : 'em cascata' }}).
        </div>
      </div>
      <v-spacer />
      <v-select v-model="season" :items="seasons" :label="periodo" density="compact" hide-details variant="outlined" rounded="lg" style="max-width:160px" @update:model-value="carregar" />
      <v-select v-model="canal" :items="[{ title: 'Todos os canais', value: null }, ...cfg.channels.map((c) => ({ title: c.name, value: c.code }))]" label="Canal" density="compact" hide-details variant="outlined" rounded="lg" style="max-width:200px" />
      <v-switch v-model="historico" label="Histórico" color="primary" hide-details density="compact" @update:model-value="carregar" />
      <v-btn color="primary" prepend-icon="mdi-plus" @click="novaLinha(null)">Nova célula</v-btn>
    </div>

    <v-card v-if="!historico" class="mb-4">
      <v-card-title class="text-subtitle-1 font-weight-bold">Ajuste de partida · máximo (%)</v-card-title>
      <v-table density="compact">
        <thead><tr><th>Classe \ Segmento</th><th v-for="s in segmentos" :key="s" class="text-right">{{ s }}</th></tr></thead>
        <tbody>
          <tr v-for="c in classes" :key="c">
            <td class="font-weight-bold">{{ c }}</td>
            <td v-for="s in segmentos" :key="s" class="num" style="cursor:pointer" @click="novaLinha(cel(s, c), s, c)">
              <template v-if="cel(s, c)">
                {{ num(cel(s, c).startAdjustmentPct, 1) }} · <b>{{ num(cel(s, c).maxAdjustmentPct, 1) }}</b>
                <div class="text-caption text-medium-emphasis">
                  aut. {{ autonomiaTxt(cel(s, c)) }}<template v-if="canal && !cel(s, c).channel"> · geral</template>
                </div>
              </template>
              <span v-else class="text-disabled">—</span>
            </td>
          </tr>
        </tbody>
      </v-table>
      <div class="px-4 pb-3 text-caption text-medium-emphasis">
        Clique numa célula para criar uma nova versão dela. Autonomia: {{ papeis.map((p) => p.name).join(' / ') }}.
        Com um canal selecionado, a célula do canal tem precedência sobre a geral.
      </div>
    </v-card>

    <v-card>
      <v-table density="compact">
        <thead>
          <tr><th>Segmento</th><th>Classe</th><th>Canal</th><th class="text-right">Partida</th><th class="text-right">Máximo</th><th class="text-right">Autonomia {{ papeis.map((p) => p.code).join('/') }}</th><th v-if="porCelula" class="text-right">À vista</th><th>Vigência</th><th>Status</th><th>Por</th><th></th></tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id">
            <td>{{ r.segment }}</td><td>{{ r.productClass }}</td><td>{{ r.channel || 'todos' }}</td>
            <td class="num">{{ pct(r.startAdjustmentPct, 1) }}</td><td class="num">{{ pct(r.maxAdjustmentPct, 1) }}</td>
            <td class="num">{{ autonomiaTxt(r) }}</td>
            <td v-if="porCelula" class="num">{{ pct(r.cashBenefitPct, 1) }}</td>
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
        <v-card-title>Nova versão da célula · {{ periodo.toLowerCase() }} {{ season }}</v-card-title>
        <v-card-text>
          <v-row dense>
            <v-col cols="4"><v-select v-model="dialog.v.segment" :items="segmentos" label="Segmento do cliente" /></v-col>
            <v-col cols="4"><v-select v-model="dialog.v.productClass" :items="classes" label="Classe do produto" /></v-col>
            <v-col cols="4"><v-select v-model="dialog.v.channel" :items="[{ title: 'Todos', value: null }, ...cfg.channels.map((c) => ({ title: c.name, value: c.code }))]" label="Canal" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="dialog.v.startAdjustmentPct" type="number" label="% Ajuste de partida" hint="Já no preço cliente" persistent-hint /></v-col>
            <v-col cols="4"><v-text-field v-model.number="dialog.v.maxAdjustmentPct" type="number" label="% Ajuste máximo" :hint="cfg.capTotalDiscountAtMatrixMax ? 'Teto do desconto total' : ''" persistent-hint /></v-col>
            <v-col cols="4"><v-text-field v-model="dialog.v.validFrom" type="date" label="Início de vigência" /></v-col>
            <v-col cols="12"><div class="text-subtitle-2 mt-2">Autonomia por papel (%) — {{ cfg.autonomyMode === 'TETO' ? 'limite total de cada papel' : 'em cascata, cada nível soma sobre o anterior' }}</div></v-col>
            <v-col v-for="p in papeis" :key="p.code" cols="4"><v-text-field v-model.number="dialog.v.roleAutonomyPct[p.code]" type="number" :label="p.name" /></v-col>
            <v-col v-if="porCelula" cols="4"><v-text-field v-model.number="dialog.v.cashBenefitPct" type="number" label="% Benefício à vista" /></v-col>
          </v-row>
          <div class="text-caption text-medium-emphasis">A versão vigente da mesma célula terá a vigência encerrada um dia antes do início desta.</div>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="dialog.show = false">Cancelar</v-btn><v-btn color="primary" @click="gravar">Gravar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="4000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
