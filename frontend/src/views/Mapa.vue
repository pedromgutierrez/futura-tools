<script setup>
// MAPA E EXPANSÃO (Futura) — portado do artifact "Novos clientes" (D3):
//  - Brasil por UF, cor pelo share da Futura em relação à meta; clique na UF para aproximar;
//  - municípios onde já vendemos (verde, tamanho pela venda) e municípios-alvo sem venda (vazados);
//  - ficha do município: mercado, região imediata, clientes Futura e lojas do CNPJ (tintas e material
//    de construção), com "cadastrar e negociar o kit de entrada".
// Os dados vêm em MIL LITROS; a tela mostra galões de 3,6 L, como a Futura trabalha.
import { ref, computed, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import { geoMercator, geoPath, scaleSqrt } from 'd3'
import api, { erroDe } from '../api'
import { num } from '../format'

const router = useRouter()
const W = 820
const H = 760
const GAL = 3.6
const POP_MIN = 10000

const carregando = ref(true)
const erro = ref('')
const P = ref(null) // painel
const clientes = ref([])
const aba = ref('mapa')
const camadas = ref(['vendas', 'alvos'])
const tip = ref(null) // tooltip {x, y, t, l: [linhas]}
const wrap = ref(null)
const buscaCidade = ref(null)
const abaFicha = ref('resumo')
const ufSel = ref(null)
const cidadeSel = ref(null)
const lojas = ref({ tipo: 'T', itens: [], carregando: false, limite: 25, busca: '' })
const snack = ref({ show: false, text: '', color: 'success' })
const filtroCid = ref({ uf: null, sit: 'Sem venda', limite: 60 })

const rows = (t) => t.v.map((v) => Object.fromEntries(t.k.map((k, i) => [k, v[i]])))
const gal = (milL) => (milL || 0) * 1000 / GAL
const fmtGal = (milL) => {
  const g = gal(milL)
  if (g >= 1e6) return `${num(g / 1e6, 1)} mi galões`
  if (g >= 1e4) return `${num(g / 1e3, g >= 1e5 ? 0 : 1)} mil galões`
  return `${num(g, 0)} galões`
}
const fmtPct = (v) => `${num(v * 100, v !== 0 && Math.abs(v) < 0.01 ? 2 : 1)}%`
const hab = (p) => (p >= 1e6 ? `${num(p / 1e6, 1)} mi hab.` : p >= 1e4 ? `${num(p / 1e3, 0)} mil hab.` : `${num(p, 0)} hab.`)

onMounted(async () => {
  try {
    const [p, c] = await Promise.all([api.get('/api/futura/mercado/painel'), api.get('/api/futura/mercado/clientes')])
    P.value = p.data
    clientes.value = c.data
  } catch (e) {
    erro.value = erroDe(e, 'Não foi possível carregar o mapa.')
  } finally {
    carregando.value = false
  }
})

const K = computed(() => P.value?.k || {})
const UFS = computed(() => (P.value ? rows(P.value.ufs) : []))
const UFM = computed(() => new Map(UFS.value.map((u) => [u.uf, u])))
const REG = computed(() => (P.value ? rows(P.value.reg) : []))
const CID = computed(() => {
  if (!P.value) return []
  return rows(P.value.cid).map((c) => ({
    ...c,
    reg: REG.value[c.ri],
    sit: c.ven > 0 ? (c.opo > 0 ? 'Vende pouco' : 'Vende bem') : 'Sem venda',
    alvo: c.opo > 0 && (c.ven > 0 || c.pop >= POP_MIN),
  }))
})
const cliPorCidade = computed(() => {
  const m = new Map()
  for (const c of clientes.value) (m.get(c.cityCode) || m.set(c.cityCode, []).get(c.cityCode)).push(c)
  return m
})

// ── projeção: Brasil inteiro ou a UF escolhida
const features = computed(() => P.value?.geo?.features || [])
const foco = computed(() => (ufSel.value ? features.value.find((f) => f.properties.sigla === ufSel.value) : P.value?.geo))
const proj = computed(() => (foco.value ? geoMercator().fitExtent([[12, 12], [W - 12, H - 12]], foco.value) : null))
const path = computed(() => (proj.value ? geoPath(proj.value) : null))
// faixas de share do estado (em relação à meta): da mais clara à mais escura
const FAIXAS = computed(() => {
  const a = K.value.alvo || 0.04
  return [[0, '#eef3fa'], [0.005, '#d4e2f3'], [0.01, '#a9c4e6'], [0.02, '#6f9bd3'], [0.03, '#3a73bd'], [a, '#004299']]
})
const cor = (s) => { let c = FAIXAS.value[0][1]; for (const [min, x] of FAIXAS.value) if (s >= min) c = x; return c }
const op = () => 1
const estados = computed(() => (path.value ? features.value.map((f) => ({ uf: f.properties.sigla, nome: f.properties.nome, d: path.value(f), c: path.value.centroid(f), share: UFM.value.get(f.properties.sigla)?.share || 0 })) : []))

const pontos = computed(() => {
  if (!proj.value) return { ativos: [], alvos: [] }
  const dentro = (c) => !ufSel.value || c.uf === ufSel.value
  const ativos = CID.value.filter((c) => c.ven > 0 && dentro(c))
  // no Brasil inteiro, só os 400 maiores alvos sem venda (o resto aparece ao aproximar a UF)
  let alvos = CID.value.filter((c) => c.alvo && c.ven === 0 && dentro(c)).sort((a, b) => b.pot - a.pot)
  if (!ufSel.value) alvos = alvos.slice(0, 400)
  const r = scaleSqrt().domain([0, Math.max(...ativos.map((c) => c.ven), 1)]).range(ufSel.value ? [3, 18] : [1.8, 13])
  const xy = (c) => proj.value([c.lon, c.lat])
  return {
    ativos: ativos.map((c) => ({ c, xy: xy(c), r: r(c.ven) })).sort((a, b) => b.r - a.r),
    alvos: alvos.map((c) => ({ c, xy: xy(c) })),
  }
})
const kpisFoco = computed(() => {
  if (ufSel.value) {
    const u = UFM.value.get(ufSel.value)
    return u ? [['Share', fmtPct(u.share)], ['Vendas', fmtGal(u.vendas_mil_L) + '/ano'], ['Mercado', fmtGal(u.potencial_mil_L) + '/ano'], ['Espaço para crescer', fmtGal(u.oport_mil_L) + '/ano'], ['Clientes', num(u.clientes, 0)], ['Cidades com venda', `${num(u.cidades_ativas, 0)} de ${num(u.municipios, 0)}`]] : []
  }
  const k = K.value
  return [['Share', fmtPct(k.share || 0)], ['Vendas', fmtGal((k.vendas_mi || 0) * 1000) + '/ano'], ['Mercado', fmtGal((k.mercado_mi || 0) * 1000) + '/ano'],
    ['Espaço para crescer', fmtGal((k.oport_mi || 0) * 1000) + '/ano', `se cada região chegar a ${fmtPct(k.alvo || 0)}`], ['Clientes', num(k.clientes, 0)], ['Cidades com venda', `${num(k.cidades, 0)} de ${num(k.municipios, 0)}`]]
})

function mostrarTip(ev, t, l) {
  const r = wrap.value?.getBoundingClientRect()
  if (!r) return
  tip.value = { x: ev.clientX - r.left + 14, y: ev.clientY - r.top + 10, t, l }
}
const esconderTip = () => (tip.value = null)
const tipUf = (e) => { const u = UFM.value.get(e.uf); return [`Share ${fmtPct(e.share)} (meta ${fmtPct(K.value.alvo || 0)})`, u ? `Vendas ${fmtGal(u.vendas_mil_L)}/ano` : '', u ? `${num(u.clientes, 0)} clientes` : '', e.uf === ufSel.value ? 'Clique para voltar ao Brasil' : 'Clique para aproximar'].filter(Boolean) }
const tipCid = (c) => [c.ven > 0 ? `Vendemos ${fmtGal(c.ven)}/ano · share ${fmtPct(c.pot ? c.ven / c.pot : 0)}` : 'Ainda sem venda', `Mercado ${fmtGal(c.pot)}/ano`, `${num(c.lt, 0)} lojas de tintas · ${num(c.lm, 0)} de material`, 'Clique para abrir']
const metaPct = computed(() => { const s = ufSel.value ? UFM.value.get(ufSel.value)?.share || 0 : K.value.share || 0; return Math.min(100, (s / (K.value.alvo || 0.04)) * 100) })
const rankingUfs = computed(() => [...UFS.value].sort((a, b) => b.oport_mil_L - a.oport_mil_L))
const topCidades = computed(() => CID.value.filter((c) => c.alvo && (!ufSel.value || c.uf === ufSel.value)).sort((a, b) => b.opo - a.opo).slice(0, 8))
const opcoesBusca = computed(() => CID.value.filter((c) => c.pop >= 5000 || c.ven > 0).map((c) => ({ title: `${c.municipio} – ${c.uf}`, value: c.cod })))
watch(buscaCidade, (cod) => { if (cod) { const c = CID.value.find((x) => x.cod === cod); if (c) abrirCidade(c); buscaCidade.value = null } })
const STATUS_REG = { Crescer: 'success', Manter: 'primary', 'Abrir – perto da base': 'warning', 'Abrir – longe da base': 'grey' }
const maxOpoUf = computed(() => Math.max(1, ...UFS.value.map((u) => u.oport_mil_L)))

function escolherUf(uf) {
  ufSel.value = ufSel.value === uf ? null : uf
  cidadeSel.value = null
}

// ── ficha do município
function abrirCidade(c) {
  cidadeSel.value = c
  abaFicha.value = 'resumo'
  if (c.uf !== ufSel.value) ufSel.value = c.uf
  lojas.value = { tipo: c.lt ? 'T' : 'M', itens: [], carregando: false, limite: 25, busca: '' }
  carregarLojas()
}
async function carregarLojas() {
  const c = cidadeSel.value
  if (!c) return
  lojas.value.carregando = true
  try {
    lojas.value.itens = (await api.get(`/api/futura/mercado/lojas/${c.cod}`, { params: { tipo: lojas.value.tipo } })).data
  } catch (e) {
    lojas.value.itens = []
    snack.value = { show: true, text: erroDe(e, 'Não deu para abrir as lojas.'), color: 'error' }
  } finally {
    lojas.value.carregando = false
  }
}
watch(() => lojas.value.tipo, carregarLojas)
const lojasFiltradas = computed(() => {
  const q = lojas.value.busca.trim().toLowerCase()
  const it = q ? lojas.value.itens.filter((l) => `${l.nome} ${l.bairro} ${l.endereco}`.toLowerCase().includes(q)) : lojas.value.itens
  return [...it].sort((a, b) => (!!b.clientePos - !!a.clientePos) || (b.porte - a.porte) || (b.capital - a.capital))
})
const clientesCidade = computed(() => (cidadeSel.value ? cliPorCidade.value.get(cidadeSel.value.cod) || [] : []))
const vizinhoAtivo = computed(() => {
  const c = cidadeSel.value
  if (!c || c.ven > 0) return null
  const R = Math.PI / 180
  const km = (a, b) => 2 * 6371 * Math.asin(Math.sqrt(Math.sin((b.lat - a.lat) * R / 2) ** 2 + Math.cos(a.lat * R) * Math.cos(b.lat * R) * Math.sin((b.lon - a.lon) * R / 2) ** 2))
  let best = null
  for (const x of CID.value) if (x.ven > 0) { const d = km(c, x); if (!best || d < best[1]) best = [x, d] }
  return best
})
const PORTE = ['', 'Microempresa', 'Pequeno porte', 'Médio ou grande porte']
const TIPO = { T: 'Loja de tintas', AT: 'Atacado de tintas', AM: 'Atacado de material de construção', M: 'Material de construção', S: 'Vende tinta', F: 'Ferragens' }
const SIT = { 'Risco de parar': 'error', 'Hora de ligar': 'warning', Abastecido: 'success', 'Comprou 1 vez': 'grey', Novo: 'primary' }
const fone = (d) => (!d ? '' : d.length >= 10 ? `(${d.slice(0, 2)}) ${d.length === 11 ? d.slice(2, 7) + '-' + d.slice(7) : d.slice(2, 6) + '-' + d.slice(6)}` : d)
const cep = (c) => (c && c.length === 8 ? `${c.slice(0, 5)}-${c.slice(5)}` : c || '')
const maps = (l, c) => 'https://www.google.com/maps/search/' + encodeURIComponent(`${l.nome} ${l.endereco || ''} ${c.municipio} ${c.uf}`)

const rede = ref({ show: false, itens: [], nome: '' })
async function verRede(l) {
  rede.value = { show: true, itens: [], nome: l.nome }
  rede.value.itens = (await api.get(`/api/futura/mercado/rede/${l.cnpj}`)).data
  const nomes = new Map(CID.value.map((c) => [c.cod, `${c.municipio} – ${c.uf}`]))
  rede.value.itens.forEach((x) => { x.cidade = nomes.get(x.cityCode) || x.cityCode })
}

async function negociarLoja(l) {
  const c = cidadeSel.value
  try {
    const { data: r } = await api.post('/api/futura/prospects', { cityCode: c.cod, uf: c.uf, municipio: c.municipio, nome: l.nome, cnpj: l.cnpj || null, tipo: l.tipo, porte: l.porte })
    snack.value = { show: true, text: r.existing ? 'Loja já cadastrada: abrindo a negociação.' : 'Loja cadastrada como prospect.', color: 'success' }
    router.push({ name: 'negociar', query: { clientId: r.id, nome: r.name, kit: 1 } })
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
function negociarCliente(cl, kit = false) {
  router.push({ name: 'negociar', query: { clientId: cl.id, nome: cl.name, ...(kit ? { kit: 1 } : {}) } })
}

// ── lista de cidades (aba "Cidades")
const listaCidades = computed(() => {
  const f = filtroCid.value
  return CID.value.filter((c) => c.alvo && (!f.uf || c.uf === f.uf) && (!f.sit || c.sit === f.sit)).sort((a, b) => b.opo - a.opo)
})
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4 flex-wrap ga-3">
      <div>
        <div class="text-h5 font-weight-bold">Mapa de expansão</div>
        <div class="text-medium-emphasis text-body-2">Onde vendemos, quanto mercado existe e onde abrir clientes. Vendas de {{ K.per || '—' }}/2026, em galões por ano.</div>
      </div>
      <v-spacer />
      <v-autocomplete v-if="P" v-model="buscaCidade" :items="opcoesBusca" placeholder="Buscar cidade" prepend-inner-icon="mdi-magnify" density="compact" hide-details clearable style="width:260px;flex:none" />
      <v-btn-toggle v-model="aba" mandatory density="comfortable" color="primary" variant="outlined">
        <v-btn value="mapa" prepend-icon="mdi-map-outline">Mapa</v-btn>
        <v-btn value="cidades" prepend-icon="mdi-format-list-bulleted">Lista de cidades</v-btn>
      </v-btn-toggle>
    </div>

    <v-progress-linear v-if="carregando" indeterminate color="primary" />
    <v-alert v-else-if="erro" type="warning" variant="tonal">{{ erro }}</v-alert>

    <template v-else-if="P">
      <!-- KPIs -->
      <v-card class="pa-4 mb-4">
        <div class="d-flex flex-wrap align-center ga-6">
          <div style="min-width:240px;flex:1.4">
            <div class="text-caption text-medium-emphasis">Share {{ ufSel ? `em ${UFM.get(ufSel)?.nome}` : 'no Brasil' }} · meta {{ fmtPct(K.alvo || 0) }}</div>
            <div class="d-flex align-center ga-3">
              <div class="text-h5 font-weight-bold">{{ kpisFoco[0]?.[1] }}</div>
              <v-progress-linear :model-value="metaPct" color="primary" bg-color="grey-lighten-2" height="8" rounded class="flex-grow-1" />
              <span class="text-caption text-medium-emphasis text-no-wrap">{{ num(metaPct, 0) }}% da meta</span>
            </div>
          </div>
          <v-divider vertical />
          <div v-for="k in kpisFoco.slice(1)" :key="k[0]" style="min-width:120px;flex:1">
            <div class="text-caption text-medium-emphasis">{{ k[0] }}</div>
            <div class="text-subtitle-1 font-weight-bold" :class="{ 'text-success': k[0] === 'Espaço para crescer' }">{{ k[1] }}</div>
          </div>
        </div>
      </v-card>

      <!-- ABA MAPA -->
      <v-row v-if="aba === 'mapa'" dense>
        <v-col cols="12" md="8">
          <v-card class="pa-2">
            <div class="d-flex align-center px-2 pt-1 ga-2 flex-wrap">
              <v-breadcrumbs density="compact" class="pa-0">
                <v-breadcrumbs-item :disabled="!ufSel && !cidadeSel" @click="ufSel = null; cidadeSel = null" style="cursor:pointer">Brasil</v-breadcrumbs-item>
                <template v-if="ufSel"><v-breadcrumbs-divider>›</v-breadcrumbs-divider><v-breadcrumbs-item :disabled="!cidadeSel" style="cursor:pointer" @click="cidadeSel = null">{{ UFM.get(ufSel)?.nome }}</v-breadcrumbs-item></template>
                <template v-if="cidadeSel"><v-breadcrumbs-divider>›</v-breadcrumbs-divider><v-breadcrumbs-item disabled>{{ cidadeSel.municipio }}</v-breadcrumbs-item></template>
              </v-breadcrumbs>
              <v-spacer />
              <v-chip-group v-model="camadas" multiple selected-class="text-primary" class="py-0">
                <v-chip value="vendas" filter variant="outlined" size="small"><i class="sw ativo mr-1" />Onde vendemos</v-chip>
                <v-chip value="alvos" filter variant="outlined" size="small"><i class="sw alvo mr-1" />Oportunidades sem venda</v-chip>
              </v-chip-group>
            </div>
            <div ref="wrap" class="position-relative" @mouseleave="esconderTip">
              <svg :viewBox="`0 0 ${W} ${H}`" class="mapa" role="img" aria-label="Mapa do Brasil com vendas e oportunidades da Futura">
                <g>
                  <path v-for="e in estados" :key="e.uf" :d="e.d" class="uf" :class="{ sel: e.uf === ufSel, apagado: ufSel && e.uf !== ufSel }" :style="{ fill: cor(e.share) }"
                    @click="escolherUf(e.uf)" @mousemove="(ev) => mostrarTip(ev, e.nome, tipUf(e))" @mouseleave="esconderTip" />
                </g>
                <g v-if="!ufSel" class="rotulos">
                  <text v-for="e in estados" :key="'t' + e.uf" :x="e.c[0]" :y="e.c[1]" :class="{ claro: e.share >= 0.02 }">{{ e.uf }}</text>
                </g>
                <g>
                  <template v-if="camadas.includes('alvos')">
                    <circle v-for="a in pontos.alvos" :key="'a' + a.c.cod" :cx="a.xy[0]" :cy="a.xy[1]" :r="ufSel ? 3.4 : 2.2" class="alvo" :class="{ on: cidadeSel?.cod === a.c.cod }"
                      @click="abrirCidade(a.c)" @mousemove="(ev) => mostrarTip(ev, `${a.c.municipio} – ${a.c.uf}`, tipCid(a.c))" @mouseleave="esconderTip" />
                  </template>
                  <template v-if="camadas.includes('vendas')">
                    <circle v-for="a in pontos.ativos" :key="'v' + a.c.cod" :cx="a.xy[0]" :cy="a.xy[1]" :r="a.r" class="ativo" :class="{ on: cidadeSel?.cod === a.c.cod }"
                      @click="abrirCidade(a.c)" @mousemove="(ev) => mostrarTip(ev, `${a.c.municipio} – ${a.c.uf}`, tipCid(a.c))" @mouseleave="esconderTip" />
                  </template>
                </g>
              </svg>
              <div v-if="tip" class="tip" :style="{ left: tip.x + 'px', top: tip.y + 'px' }">
                <b>{{ tip.t }}</b>
                <div v-for="l in tip.l" :key="l">{{ l }}</div>
              </div>
            </div>
            <div class="legenda">
              <div class="d-flex align-center ga-1">
                <span class="mr-1">Share do estado:</span>
                <span v-for="([min, c], i) in FAIXAS" :key="i" class="faixa-leg"><i :style="{ background: c }" />{{ i === FAIXAS.length - 1 ? `meta ${fmtPct(min)}+` : fmtPct(min) }}</span>
              </div>
              <span><i class="sw ativo" />Vendemos (maior = mais venda)</span>
              <span><i class="sw alvo" />Sem venda, com mercado{{ ufSel ? '' : ' (400 maiores)' }}</span>
            </div>
          </v-card>
        </v-col>

        <!-- PAINEL LATERAL -->
        <v-col cols="12" md="4">
          <v-card class="painel">
            <!-- cidade -->
            <template v-if="cidadeSel">
              <div class="pa-4 pb-2">
                <div class="d-flex align-start">
                  <div>
                    <div class="text-h6 font-weight-bold">{{ cidadeSel.municipio }} – {{ cidadeSel.uf }}</div>
                    <div class="text-body-2 text-medium-emphasis">{{ hab(cidadeSel.pop) }} · {{ cidadeSel.rank }}º maior mercado do estado</div>
                  </div>
                  <v-spacer /><v-btn icon="mdi-close" size="small" variant="text" @click="cidadeSel = null" />
                </div>
                <v-chip v-if="cidadeSel.ven > 0" size="small" :color="cidadeSel.opo > 0 ? 'warning' : 'success'" variant="tonal" class="mt-2">{{ cidadeSel.opo > 0 ? 'Vendemos, mas há espaço' : 'Bem atendida' }}</v-chip>
                <v-chip v-else size="small" color="orange" variant="tonal" class="mt-2">Ainda não vendemos aqui</v-chip>
              </div>
              <v-tabs v-model="abaFicha" density="compact" color="primary" grow style="flex:none">
                <v-tab value="resumo">Resumo</v-tab>
                <v-tab value="clientes">Clientes ({{ clientesCidade.length }})</v-tab>
                <v-tab value="lojas">Lojas</v-tab>
              </v-tabs>
              <v-divider style="flex:none" />
              <div class="pa-4 rolagem">
                <v-window v-model="abaFicha">
                  <v-window-item value="resumo">
                    <div class="mini-kpis">
                      <div><span>Mercado</span><b>{{ fmtGal(cidadeSel.pot) }}/ano</b></div>
                      <div><span>Vendemos</span><b>{{ cidadeSel.ven > 0 ? fmtGal(cidadeSel.ven) + '/ano' : '—' }}</b></div>
                      <div><span>Share</span><b>{{ fmtPct(cidadeSel.pot ? cidadeSel.ven / cidadeSel.pot : 0) }}</b></div>
                      <div><span>Espaço para crescer</span><b class="text-success">{{ fmtGal(cidadeSel.opo) }}/ano</b></div>
                      <div><span>Lojas de tintas</span><b>{{ num(cidadeSel.lt, 0) }}</b></div>
                      <div><span>Material de construção</span><b>{{ num(cidadeSel.lm, 0) }}</b></div>
                    </div>
                    <div v-if="cidadeSel.reg" class="caixa mt-3">
                      <div class="text-caption text-medium-emphasis">Região imediata</div>
                      <div class="d-flex align-center ga-2"><b>{{ cidadeSel.reg.regiao_imediata }}</b><v-chip size="x-small" :color="STATUS_REG[cidadeSel.reg.status]" variant="tonal">{{ cidadeSel.reg.status }}</v-chip></div>
                      <div class="text-caption text-medium-emphasis">share {{ fmtPct(cidadeSel.reg.share) }} · {{ num(cidadeSel.reg.clientes, 0) }} clientes</div>
                    </div>
                    <div v-if="vizinhoAtivo" class="text-body-2 mt-3">
                      <v-icon size="small" class="mr-1">mdi-map-marker-distance</v-icon>Mais perto com venda: <a href="#" @click.prevent="abrirCidade(vizinhoAtivo[0])">{{ vizinhoAtivo[0].municipio }} – {{ vizinhoAtivo[0].uf }}</a> ({{ num(vizinhoAtivo[1], 0) }} km)
                    </div>
                    <div v-if="cidadeSel.vend" class="text-body-2 mt-2"><v-icon size="small" class="mr-1">mdi-account-tie-outline</v-icon>Negociador da área: {{ cidadeSel.vend }}</div>
                    <v-btn v-if="cidadeSel.lt + cidadeSel.lm > 0" block variant="tonal" color="primary" class="mt-4" prepend-icon="mdi-store-search-outline" @click="abaFicha = 'lojas'">Ver lojas para prospectar</v-btn>
                  </v-window-item>

                  <v-window-item value="clientes">
                    <div v-if="!clientesCidade.length" class="text-body-2 text-medium-emphasis">Nenhum cliente Futura nesta cidade.</div>
                    <div v-for="cl in clientesCidade" :key="cl.id" class="linha">
                      <div class="d-flex align-center">
                        <router-link :to="{ name: 'ficha', params: { id: cl.id } }" class="font-weight-medium text-decoration-none flex-grow-1">{{ cl.name }}</router-link>
                        <v-chip v-if="cl.status" size="x-small" :color="SIT[cl.status]" variant="tonal">{{ cl.status }}</v-chip>
                      </div>
                      <div class="d-flex align-center">
                        <div class="text-caption text-medium-emphasis flex-grow-1">{{ cl.segment }} · {{ num(cl.volume12m, 0) }} gal/ano</div>
                        <v-btn size="x-small" variant="text" color="primary" @click="negociarCliente(cl)">Negociar</v-btn>
                      </div>
                    </div>
                  </v-window-item>

                  <v-window-item value="lojas">
                    <v-btn-toggle v-model="lojas.tipo" mandatory density="compact" color="primary" variant="outlined" divided class="mb-2 w-100">
                      <v-btn value="T" size="small" class="flex-grow-1">Tintas ({{ num(cidadeSel.lt, 0) }})</v-btn>
                      <v-btn value="M" size="small" class="flex-grow-1">Material ({{ num(cidadeSel.lm, 0) }})</v-btn>
                      <v-btn value="X" size="small" class="flex-grow-1">Outras</v-btn>
                    </v-btn-toggle>
                    <v-text-field v-model="lojas.busca" density="compact" hide-details placeholder="Buscar loja ou bairro" prepend-inner-icon="mdi-magnify" class="mb-2" />
                    <v-progress-linear v-if="lojas.carregando" indeterminate color="primary" />
                    <div v-else-if="!lojasFiltradas.length" class="text-body-2 text-medium-emphasis">Nenhuma loja registrada nesse grupo.</div>
                    <div v-for="l in lojasFiltradas.slice(0, lojas.limite)" :key="l.nome + l.endereco" class="linha">
                      <div class="d-flex align-center flex-wrap ga-1">
                        <b class="text-body-2 font-weight-bold">{{ l.nome }}</b>
                        <v-chip v-if="l.clientePos" size="x-small" color="success" variant="flat">Cliente</v-chip>
                        <v-chip v-else-if="l.perto > 0" size="x-small" color="warning" variant="tonal">Bairro de cliente</v-chip>
                        <v-chip v-else-if="l.perto < 0" size="x-small" variant="tonal">Perto de cliente</v-chip>
                      </div>
                      <div class="text-caption">
                        {{ [TIPO[l.tipo], PORTE[l.porte]].filter(Boolean).join(' · ') }}
                        <template v-if="l.rede > 1"> · <a href="#" @click.prevent="verRede(l)">rede com {{ l.rede }} lojas</a></template>
                      </div>
                      <div class="text-caption text-medium-emphasis">{{ [l.endereco, l.bairro, cep(l.cep)].filter(Boolean).join(' · ') }}</div>
                      <div class="d-flex flex-wrap align-center ga-1 mt-1">
                        <v-btn v-for="t in [...new Set([l.fone1, l.fone2].filter(Boolean))]" :key="t" :href="`tel:${t}`" size="x-small" variant="tonal" prepend-icon="mdi-phone">{{ fone(t) }}</v-btn>
                        <v-btn v-if="l.email" :href="`mailto:${l.email}`" size="x-small" variant="tonal" icon="mdi-email-outline" :title="l.email" />
                        <v-btn :href="maps(l, cidadeSel)" target="_blank" rel="noopener" size="x-small" variant="tonal" icon="mdi-map-marker-outline" title="Abrir no Google Maps" />
                        <v-spacer />
                        <v-btn v-if="!l.clientePos && (l.tipo === 'T' || l.tipo === 'M')" size="x-small" color="primary" variant="flat" prepend-icon="mdi-package-variant-plus" @click="negociarLoja(l)">Oferecer kit</v-btn>
                      </div>
                    </div>
                    <v-btn v-if="lojasFiltradas.length > lojas.limite" size="small" variant="text" block @click="lojas.limite += 25">Mostrar mais ({{ lojasFiltradas.length - lojas.limite }})</v-btn>
                  </v-window-item>
                </v-window>
              </div>
            </template>

            <!-- Brasil / estado -->
            <template v-else>
              <div class="pa-4 rolagem-total">
                <div class="text-subtitle-1 font-weight-bold">{{ ufSel ? `Maiores oportunidades em ${UFM.get(ufSel)?.nome}` : 'Maiores oportunidades' }}</div>
                <div class="text-caption text-medium-emphasis mb-2">Cidades com mais espaço para crescer. Clique para ver lojas e clientes.</div>
                <div v-for="(c, i) in topCidades" :key="c.cod" class="rank" @click="abrirCidade(c)">
                  <span class="pos">{{ i + 1 }}</span>
                  <div class="flex-grow-1">
                    <div class="font-weight-medium">{{ c.municipio }} – {{ c.uf }}</div>
                    <div class="text-caption text-medium-emphasis">{{ c.ven > 0 ? 'vendemos pouco' : 'sem venda' }} · {{ num(c.lt, 0) }} lojas de tintas</div>
                  </div>
                  <b class="text-success text-body-2">+{{ fmtGal(c.opo) }}</b>
                </div>
                <v-btn variant="text" size="small" block class="mt-1" append-icon="mdi-arrow-right" @click="aba = 'cidades'; filtroCid.uf = ufSel">Ver todas na lista</v-btn>

                <template v-if="!ufSel">
                  <v-divider class="my-4" />
                  <div class="text-subtitle-1 font-weight-bold">Estados por espaço para crescer</div>
                  <div class="text-caption text-medium-emphasis mb-2">Barra = galões/ano a ganhar. Clique para aproximar.</div>
                  <div v-for="u in rankingUfs.slice(0, 12)" :key="u.uf" class="rank" @click="escolherUf(u.uf)">
                    <span class="uf-sig">{{ u.uf }}</span>
                    <div class="flex-grow-1">
                      <v-progress-linear :model-value="u.oport_mil_L / maxOpoUf * 100" color="success" height="6" rounded />
                      <div class="text-caption text-medium-emphasis">share {{ fmtPct(u.share) }} · {{ num(u.clientes, 0) }} clientes</div>
                    </div>
                    <span class="text-caption font-weight-bold">{{ fmtGal(u.oport_mil_L) }}</span>
                  </div>
                </template>
              </div>
            </template>
          </v-card>
        </v-col>
      </v-row>

      <!-- ABA CIDADES -->
      <v-card v-else class="pa-4">
        <div class="d-flex flex-wrap ga-3 mb-3 align-center">
          <v-select v-model="filtroCid.uf" :items="[...UFS].sort((a, b) => a.nome.localeCompare(b.nome)).map((u) => ({ title: u.nome, value: u.uf }))" label="Estado" clearable density="compact" hide-details style="max-width:220px" />
          <v-btn-toggle v-model="filtroCid.sit" density="compact" color="primary" variant="outlined" divided>
            <v-btn value="Sem venda" size="small">Ainda sem venda</v-btn>
            <v-btn value="Vende pouco" size="small">Vendemos pouco</v-btn>
            <v-btn :value="null" size="small">Todas</v-btn>
          </v-btn-toggle>
          <v-spacer />
          <span class="text-body-2 text-medium-emphasis">{{ num(listaCidades.length, 0) }} cidades, da maior oportunidade para a menor</span>
        </div>
        <v-table density="comfortable" hover>
          <thead><tr><th>Cidade</th><th class="text-right">População</th><th class="text-right">Mercado/ano</th><th class="text-right">Vendemos/ano</th><th class="text-right">Espaço para crescer</th><th>Região</th><th class="text-right">Lojas tintas · material</th><th class="text-right">Distância da base</th></tr></thead>
          <tbody>
            <tr v-for="c in listaCidades.slice(0, filtroCid.limite)" :key="c.cod" style="cursor:pointer" @click="aba = 'mapa'; abrirCidade(c)">
              <td><b>{{ c.municipio }}</b> <span class="text-medium-emphasis">– {{ c.uf }}</span></td>
              <td class="text-right">{{ hab(c.pop) }}</td>
              <td class="text-right">{{ fmtGal(c.pot) }}</td>
              <td class="text-right">{{ c.ven > 0 ? fmtGal(c.ven) : '—' }}</td>
              <td class="text-right font-weight-bold text-success">+{{ fmtGal(c.opo) }}</td>
              <td>{{ c.reg?.regiao_imediata }} <v-chip v-if="c.reg" size="x-small" :color="STATUS_REG[c.reg.status]" variant="tonal">{{ c.reg.status }}</v-chip></td>
              <td class="text-right">{{ num(c.lt, 0) }} · {{ num(c.lm, 0) }}</td>
              <td class="text-right">{{ c.dist ? `${num(c.dist, 0)} km` : 'na base' }}</td>
            </tr>
          </tbody>
        </v-table>
        <v-btn v-if="listaCidades.length > filtroCid.limite" variant="text" class="mt-2" @click="filtroCid.limite += 60">Mostrar mais</v-btn>
      </v-card>
    </template>

    <v-dialog v-model="rede.show" max-width="560" scrollable>
      <v-card class="pa-2">
        <v-card-title>Rede · {{ rede.nome }}</v-card-title>
        <v-card-text>
          <div v-for="(x, i) in rede.itens" :key="i" class="linha">
            <b>{{ x.nome }}</b> <span class="text-caption">· {{ TIPO[x.tipo] || x.tipo }}</span>
            <div class="text-caption text-medium-emphasis">{{ x.cidade }} · {{ x.endereco }}</div>
          </div>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="rede.show = false">Fechar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="3500">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.mapa { width: 100%; height: 68vh; min-height: 420px; display: block; }
.uf { stroke: #fff; stroke-width: 0.9; cursor: pointer; transition: opacity 0.15s; }
.uf:hover { stroke: #1b2b44; stroke-width: 1.4; }
.uf.sel { stroke: #1b2b44; stroke-width: 1.6; }
.uf.apagado { opacity: 0.35; }
.rotulos text { font-size: 11px; font-weight: 700; fill: #1b2b44; text-anchor: middle; dominant-baseline: middle; pointer-events: none; opacity: 0.7; }
.rotulos text.claro { fill: #fff; opacity: 0.9; }
.ativo { fill: #2e9e5b; fill-opacity: 0.85; stroke: #fff; stroke-width: 0.8; cursor: pointer; }
.alvo { fill: #fff; stroke: #e0791a; stroke-width: 1.3; cursor: pointer; }
.ativo:hover, .alvo:hover, .ativo.on, .alvo.on { stroke: #111; stroke-width: 2.4; }
.tip { position: absolute; pointer-events: none; background: #1b2b44; color: #fff; padding: 8px 10px; border-radius: 8px; font-size: 0.75rem; line-height: 1.35; max-width: 260px; z-index: 5; box-shadow: 0 4px 14px rgba(0, 0, 0, 0.2); }
.legenda { display: flex; flex-wrap: wrap; align-items: center; gap: 18px; padding: 6px 10px 8px; color: #555; font-size: 0.75rem; }
.faixa-leg { display: inline-flex; align-items: center; gap: 3px; margin-right: 4px; }
.faixa-leg i { width: 16px; height: 10px; border-radius: 2px; display: inline-block; border: 1px solid rgba(0, 0, 0, 0.08); }
.sw { display: inline-block; width: 11px; height: 11px; border-radius: 50%; margin-right: 6px; vertical-align: -1px; }
.sw.ativo { background: #2e9e5b; }
.sw.alvo { border: 2px solid #e0791a; background: #fff; }
.painel { height: calc(68vh + 92px); min-height: 520px; display: flex; flex-direction: column; }
.rolagem { overflow-y: auto; flex: 1; }
.rolagem-total { overflow-y: auto; height: 100%; }
.linha { padding: 10px 0; border-bottom: 1px solid rgba(0, 0, 0, 0.06); }
.mini-kpis { display: grid; grid-template-columns: 1fr 1fr; gap: 12px 16px; }
.mini-kpis span { display: block; font-size: 0.72rem; color: rgba(0, 0, 0, 0.55); }
.mini-kpis b { font-size: 0.95rem; }
.caixa { background: #f4f7fb; border-radius: 8px; padding: 10px 12px; }
.rank { display: flex; align-items: center; gap: 10px; padding: 8px 6px; border-radius: 8px; cursor: pointer; }
.rank:hover { background: #f1f5fb; }
.rank .pos { width: 22px; height: 22px; border-radius: 50%; background: #e3ecf8; color: #004299; font-size: 0.72rem; font-weight: 700; display: flex; align-items: center; justify-content: center; flex: none; }
.rank .uf-sig { width: 28px; font-weight: 700; color: #004299; font-size: 0.8rem; flex: none; }
</style>
