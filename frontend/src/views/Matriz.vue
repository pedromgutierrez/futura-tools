<script setup>
// Matriz de descontos: segmento do cliente × classe do produto. Cada célula diz
//   - desconto inicial (já sai no preço do cliente),
//   - alçada de cada nível (quanto pode dar a mais sem pedir exceção),
//   - teto (limite do desconto total).
// Nunca se edita uma célula: grava-se uma versão nova com data de início, que encerra a anterior em D-1
// (histórico completo). Segmentos, classes, níveis e canais vêm da Configuração.
import { ref, computed, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { num, money, data } from '../format'
import { useVocab } from '../vocab'

const auth = useAuth()
const { periodo, agro } = useVocab()
const season = ref(null)
const seasons = ref([])
const canal = ref(null) // null = regra geral (todos os canais)
const rows = ref([])
const historicoTodo = ref([])
const mostrarHistorico = ref(false)
const ed = ref({ show: false, v: null, versoes: [] })
const snack = ref({ show: false, text: '', color: 'success' })
const gravando = ref(false)

const cfg = computed(() => auth.settings || { clientSegments: [], productClasses: [], roles: [], channels: [], cashBenefit: {} })
const segmentos = computed(() => cfg.value.clientSegments)
const classes = computed(() => cfg.value.productClasses)
const papeis = computed(() => cfg.value.roles)
const canais = computed(() => cfg.value.channels || [])
const porCelula = computed(() => cfg.value.cashBenefit?.mode === 'POR_CELULA')
const cascata = computed(() => cfg.value.autonomyMode !== 'TETO')
const nomeSeg = (c) => segmentos.value.find((x) => x.code === c)?.name || c
const nomeCls = (c) => classes.value.find((x) => x.code === c)?.name || c
const nomeCanal = (c) => (c ? canais.value.find((x) => x.code === c)?.name || c : 'Todos os canais')

const cel = (seg, cls) =>
  rows.value.find((r) => r.segment === seg && r.productClass === cls && r.status === 'ATIVA' && (r.channel || null) === canal.value)
  || (canal.value ? rows.value.find((r) => r.segment === seg && r.productClass === cls && r.status === 'ATIVA' && !r.channel) : null)
const programada = (seg, cls) => rows.value.some((r) => r.segment === seg && r.productClass === cls && r.status === 'PROGRAMADA' && (r.channel || null) === canal.value)

/** alçada acumulada por nível (cascata soma; teto usa o próprio valor) */
function acumulada(aut) {
  let soma = 0
  return papeis.value.map((p) => (soma = cascata.value ? soma + (+aut?.[p.code] || 0) : +aut?.[p.code] || 0))
}
const tetoMax = computed(() => Math.max(1, ...rows.value.filter((r) => r.status === 'ATIVA').map((r) => +r.maxAdjustmentPct || 0)))
const fundo = (r) => {
  if (!r) return {}
  const a = Math.min(1, (+r.maxAdjustmentPct || 0) / tetoMax.value)
  return { background: `rgba(0, 66, 153, ${0.05 + a * 0.22})` }
}

async function carregar() {
  rows.value = (await api.get('/api/matrix', { params: { season: season.value, historico: 0 } })).data
  if (mostrarHistorico.value) await carregarHistorico()
}
async function carregarHistorico() {
  historicoTodo.value = (await api.get('/api/matrix', { params: { season: season.value, historico: 1 } })).data
}
onMounted(async () => {
  await auth.loadMe()
  const lists = (await api.get('/api/price-lists')).data
  seasons.value = [...new Set(lists.map((l) => l.season))].sort().reverse()
  season.value = seasons.value[0]
  await carregar()
})
async function alternarHistorico() {
  mostrarHistorico.value = !mostrarHistorico.value
  if (mostrarHistorico.value) await carregarHistorico()
}

async function abrir(seg, cls) {
  const base = cel(seg, cls)
  const hoje = new Date().toISOString().slice(0, 10)
  ed.value = {
    show: true,
    versoes: [],
    v: {
      segment: seg, productClass: cls, channel: canal.value,
      startAdjustmentPct: base?.startAdjustmentPct ?? 0, maxAdjustmentPct: base?.maxAdjustmentPct ?? 0,
      roleAutonomyPct: Object.fromEntries(papeis.value.map((r) => [r.code, base?.roleAutonomyPct?.[r.code] ?? 0])),
      cashBenefitPct: base?.cashBenefitPct ?? 0, validFrom: hoje,
    },
  }
  const todas = (await api.get('/api/matrix', { params: { season: season.value, historico: 1 } })).data
  ed.value.versoes = todas.filter((r) => r.segment === seg && r.productClass === cls && (r.channel || null) === canal.value)
}
const edAcum = computed(() => (ed.value.v ? acumulada(ed.value.v.roleAutonomyPct) : []))
const edTotal = computed(() => (ed.value.v ? (+ed.value.v.startAdjustmentPct || 0) + (edAcum.value.at(-1) || 0) : 0))
const passaTeto = computed(() => ed.value.v && +ed.value.v.maxAdjustmentPct > 0 && edTotal.value > +ed.value.v.maxAdjustmentPct + 1e-9)
const exemplo = computed(() => {
  const v = ed.value.v
  if (!v) return null
  const teto = +v.maxAdjustmentPct || 0
  const lim = (d) => (cfg.value.capTotalDiscountAtMatrixMax && teto > 0 ? Math.min(d, teto) : d)
  const ini = +v.startAdjustmentPct || 0
  return {
    cliente: 100 * (1 - lim(ini) / 100),
    niveis: papeis.value.map((p, i) => ({ nome: p.name, preco: 100 * (1 - lim(ini + edAcum.value[i]) / 100) })),
    piso: teto > 0 ? 100 * (1 - teto / 100) : null,
  }
})

async function gravar() {
  gravando.value = true
  try {
    await api.post('/api/matrix', { ...ed.value.v, season: season.value })
    ed.value.show = false
    snack.value = { show: true, text: 'Salvo. A versão anterior fica no histórico.', color: 'success' }
    await carregar()
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    gravando.value = false
  }
}
async function cancelar(r) {
  try {
    await api.post(`/api/matrix/${r.id}/cancelar`)
    await carregar()
    if (ed.value.show) await abrir(ed.value.v.segment, ed.value.v.productClass)
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
const STATUS = { ATIVA: ['Em vigor', 'success'], PROGRAMADA: ['Programada', 'info'], INATIVA: ['Encerrada', 'grey'], CANCELADA: ['Cancelada', 'error'] }
const quem = (r) => (r.createdBy ? r.createdBy.split('@')[0] : 'carga inicial')
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4 ga-3 flex-wrap">
      <div>
        <div class="text-h5 font-weight-bold">Matriz de descontos</div>
        <div class="text-medium-emphasis">Quanto desconto cada segmento de cliente pode ter em cada classe de produto. Clique numa célula para ver ou alterar.</div>
      </div>
      <v-spacer />
      <v-select v-if="seasons.length > 1" v-model="season" :items="seasons" :label="periodo" density="compact" hide-details style="max-width:150px" @update:model-value="carregar" />
      <v-select v-if="canais.length > 1" v-model="canal" :items="[{ title: 'Todos os canais', value: null }, ...canais.map((c) => ({ title: c.name, value: c.code }))]" label="Canal" density="compact" hide-details style="max-width:240px" />
      <v-btn :variant="mostrarHistorico ? 'tonal' : 'text'" prepend-icon="mdi-history" @click="alternarHistorico">Histórico de alterações</v-btn>
    </div>

    <!-- Como ler -->
    <v-row dense class="mb-3">
      <v-col v-for="[ic, t, d] in [
        ['mdi-tag-outline', 'Desconto inicial', 'Já sai aplicado no preço do cliente.'],
        ['mdi-account-tie-outline', 'Alçada', `Quanto cada nível pode dar a mais sem pedir exceção${cascata ? ' (somando os níveis de baixo)' : ''}.`],
        ['mdi-arrow-collapse-up', 'Teto', cfg.capTotalDiscountAtMatrixMax ? 'Limite do desconto total: nenhuma combinação passa daqui.' : 'Limite da alçada.'],
      ]" :key="t" cols="12" md="4">
        <div class="d-flex ga-3 pa-3 rounded-lg bg-surface h-100" style="border:1px solid rgba(0,0,0,.06)">
          <v-icon color="primary">{{ ic }}</v-icon>
          <div><div class="font-weight-bold text-body-2">{{ t }}</div><div class="text-caption text-medium-emphasis">{{ d }}</div></div>
        </div>
      </v-col>
    </v-row>

    <v-card class="mb-4">
      <div class="matriz-wrap">
        <table class="matriz">
          <thead>
            <tr>
              <th class="canto">Produto ↓ · Cliente →</th>
              <th v-for="sg in segmentos" :key="sg.code">
                {{ sg.name }}
                <div v-if="sg.minIndex !== null && sg.minIndex !== undefined" class="sub">{{ +sg.minIndex ? `a partir de ${num(sg.minIndex, 0)}${agro ? '' : ' gal/ano'}` : 'entrada' }}</div>
                <div v-else class="sub">manual</div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in classes" :key="c.code">
              <th class="linha-cls">{{ c.name }}</th>
              <td v-for="sg in segmentos" :key="sg.code" :style="fundo(cel(sg.code, c.code))" @click="abrir(sg.code, c.code)">
                <template v-if="cel(sg.code, c.code)">
                  <div class="teto">até {{ num(cel(sg.code, c.code).maxAdjustmentPct, 0) }}%</div>
                  <div class="det">
                    <span v-if="+cel(sg.code, c.code).startAdjustmentPct">inicial {{ num(cel(sg.code, c.code).startAdjustmentPct, 1) }}% · </span>
                    {{ papeis[0]?.name?.toLowerCase() }} {{ num(acumulada(cel(sg.code, c.code).roleAutonomyPct)[0], 1) }}%
                  </div>
                  <v-icon v-if="programada(sg.code, c.code)" size="x-small" color="info" class="flag" title="Tem mudança programada">mdi-clock-outline</v-icon>
                  <v-icon v-if="canal && !cel(sg.code, c.code).channel" size="x-small" class="flag2" title="Usando a regra geral (todos os canais)">mdi-link-variant</v-icon>
                </template>
                <span v-else class="vazio"><v-icon size="small">mdi-plus</v-icon> definir</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="px-4 py-2 text-caption text-medium-emphasis">
        Cor mais forte = teto maior. <v-icon size="x-small" color="info">mdi-clock-outline</v-icon> mudança programada.
        <template v-if="canal"> <v-icon size="x-small">mdi-link-variant</v-icon> sem regra própria do canal: vale a geral.</template>
      </div>
    </v-card>

    <!-- Histórico geral -->
    <v-card v-if="mostrarHistorico">
      <v-card-title class="text-subtitle-1 font-weight-bold">Histórico de alterações · {{ periodo.toLowerCase() }} {{ season }}</v-card-title>
      <v-table density="compact">
        <thead><tr><th>Cliente</th><th>Produto</th><th v-if="canais.length > 1">Canal</th><th class="text-right">Inicial</th><th class="text-right">Teto</th><th>Vigência</th><th>Situação</th><th>Por</th><th></th></tr></thead>
        <tbody>
          <tr v-for="r in historicoTodo" :key="r.id">
            <td>{{ nomeSeg(r.segment) }}</td><td>{{ nomeCls(r.productClass) }}</td><td v-if="canais.length > 1">{{ nomeCanal(r.channel) }}</td>
            <td class="num">{{ num(r.startAdjustmentPct, 1) }}%</td><td class="num">{{ num(r.maxAdjustmentPct, 1) }}%</td>
            <td>{{ data(r.validFrom) }} → {{ r.validTo ? data(r.validTo) : 'sem fim' }}</td>
            <td><v-chip size="x-small" variant="tonal" :color="STATUS[r.status][1]">{{ STATUS[r.status][0] }}</v-chip></td>
            <td class="text-caption">{{ quem(r) }}</td>
            <td><v-btn v-if="r.status === 'PROGRAMADA'" size="x-small" variant="text" color="error" @click="cancelar(r)">Cancelar</v-btn></td>
          </tr>
        </tbody>
      </v-table>
    </v-card>

    <!-- Editor da célula -->
    <v-navigation-drawer v-model="ed.show" location="right" temporary width="460">
      <div v-if="ed.v" class="pa-5">
        <div class="d-flex align-start mb-1">
          <div>
            <div class="text-caption text-medium-emphasis">Cliente {{ nomeSeg(ed.v.segment) }} comprando</div>
            <div class="text-h6 font-weight-bold">{{ nomeCls(ed.v.productClass) }}</div>
            <div v-if="canais.length > 1" class="text-caption text-medium-emphasis">{{ nomeCanal(ed.v.channel) }}</div>
          </div>
          <v-spacer /><v-btn icon="mdi-close" variant="text" size="small" @click="ed.show = false" />
        </div>
        <v-divider class="my-3" />

        <v-row dense>
          <v-col cols="6"><v-text-field v-model.number="ed.v.startAdjustmentPct" type="number" label="Desconto inicial" suffix="%" hint="já no preço do cliente" persistent-hint /></v-col>
          <v-col cols="6"><v-text-field v-model.number="ed.v.maxAdjustmentPct" type="number" label="Teto de desconto" suffix="%" hint="limite total" persistent-hint /></v-col>
        </v-row>

        <div class="text-subtitle-2 font-weight-bold mt-4">Alçada de cada nível</div>
        <div class="text-caption text-medium-emphasis mb-2">{{ cascata ? 'Cada nível soma a sua parte à dos de baixo.' : 'Limite total de cada nível.' }}</div>
        <div v-for="(p, i) in papeis" :key="p.code" class="d-flex align-center ga-3 mb-2">
          <div style="width:140px" class="text-body-2">{{ p.name }}</div>
          <v-text-field v-model.number="ed.v.roleAutonomyPct[p.code]" type="number" :prefix="cascata ? '+' : ''" suffix="%" density="compact" hide-details style="max-width:110px" />
          <div v-if="cascata" class="text-caption text-medium-emphasis">até {{ num(edAcum[i], 1) }}%</div>
        </div>
        <v-alert v-if="passaTeto" type="warning" variant="tonal" density="compact" class="mt-2">
          Inicial + alçada do último nível = {{ num(edTotal, 1) }}%, acima do teto de {{ num(ed.v.maxAdjustmentPct, 1) }}%. {{ cfg.capTotalDiscountAtMatrixMax ? 'O teto prevalece.' : '' }}
        </v-alert>

        <v-text-field v-if="porCelula" v-model.number="ed.v.cashBenefitPct" type="number" label="Desconto à vista" suffix="%" class="mt-4" />

        <!-- Exemplo -->
        <v-card v-if="exemplo" variant="tonal" color="primary" class="pa-3 mt-4">
          <div class="text-caption font-weight-bold mb-1">Exemplo: produto de tabela {{ money(100) }}</div>
          <div class="d-flex text-body-2"><span>Preço do cliente</span><v-spacer /><b>{{ money(exemplo.cliente) }}</b></div>
          <div v-for="n in exemplo.niveis" :key="n.nome" class="d-flex text-body-2"><span>{{ n.nome }} chega a</span><v-spacer />{{ money(n.preco) }}</div>
          <div v-if="exemplo.piso !== null" class="d-flex text-body-2 mt-1"><span>Mínimo possível (teto)</span><v-spacer /><b>{{ money(exemplo.piso) }}</b></div>
          <div class="text-caption mt-1" style="opacity:.75">Sem campanha e sem o índice de preço da loja.</div>
        </v-card>

        <v-row dense class="mt-4">
          <v-col cols="6"><v-text-field v-model="ed.v.validFrom" type="date" label="Vale a partir de" /></v-col>
          <v-col v-if="canais.length > 1" cols="6">
            <v-select v-model="ed.v.channel" :items="[{ title: 'Todos os canais', value: null }, ...canais.map((c) => ({ title: c.name, value: c.code }))]" label="Vale para" />
          </v-col>
        </v-row>
        <div class="d-flex ga-2 mt-2">
          <v-spacer /><v-btn variant="text" @click="ed.show = false">Fechar</v-btn>
          <v-btn color="primary" :loading="gravando" prepend-icon="mdi-content-save-outline" @click="gravar">Salvar</v-btn>
        </div>

        <template v-if="ed.versoes.length">
          <div class="text-subtitle-2 font-weight-bold mt-6 mb-2">Versões desta célula</div>
          <v-timeline density="compact" side="end" truncate-line="both">
            <v-timeline-item v-for="r in ed.versoes" :key="r.id" :dot-color="STATUS[r.status][1]" size="x-small">
              <div class="text-body-2"><b>inicial {{ num(r.startAdjustmentPct, 1) }}% · teto {{ num(r.maxAdjustmentPct, 1) }}%</b></div>
              <div class="text-caption text-medium-emphasis">
                {{ STATUS[r.status][0] }} · {{ data(r.validFrom) }} → {{ r.validTo ? data(r.validTo) : 'sem fim' }} · {{ quem(r) }}
                <a v-if="r.status === 'PROGRAMADA'" href="#" class="text-error ml-1" @click.prevent="cancelar(r)">cancelar</a>
              </div>
            </v-timeline-item>
          </v-timeline>
        </template>
      </div>
    </v-navigation-drawer>

    <v-snackbar v-model="snack.show" :color="snack.color" timeout="4000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.matriz-wrap { overflow-x: auto; }
.matriz { width: 100%; border-collapse: separate; border-spacing: 0; }
.matriz th, .matriz td { border-bottom: 1px solid rgba(0, 0, 0, 0.06); border-right: 1px solid rgba(0, 0, 0, 0.06); }
.matriz thead th { padding: 12px; font-size: 0.85rem; font-weight: 700; text-align: center; background: #f7f9fc; min-width: 120px; }
.matriz thead th .sub { font-size: 0.7rem; font-weight: 400; color: rgba(0, 0, 0, 0.55); }
.matriz th.canto { text-align: left; font-size: 0.75rem; font-weight: 500; color: rgba(0, 0, 0, 0.55); min-width: 160px; }
.matriz th.linha-cls { text-align: left; padding: 12px 16px; font-weight: 600; background: #f7f9fc; white-space: nowrap; }
.matriz td { position: relative; text-align: center; padding: 14px 8px; cursor: pointer; transition: box-shadow 0.15s; }
.matriz td:hover { box-shadow: inset 0 0 0 2px #004299; }
.matriz .teto { font-size: 1.15rem; font-weight: 700; color: #00336f; }
.matriz .det { font-size: 0.72rem; color: rgba(0, 0, 0, 0.6); }
.matriz .vazio { font-size: 0.8rem; color: rgba(0, 0, 0, 0.35); }
.matriz .flag { position: absolute; top: 6px; right: 6px; }
.matriz .flag2 { position: absolute; top: 6px; left: 6px; opacity: 0.5; }
</style>
