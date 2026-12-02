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
const op = (s) => { const a = K.value.alvo || 0.04; return s >= a ? 0.9 : s >= 0.03 ? 0.66 : s >= 0.02 ? 0.48 : s >= 0.01 ? 0.32 : s >= 0.005 ? 0.18 : 0.07 }
const estados = computed(() => (path.value ? features.value.map((f) => ({ uf: f.properties.sigla, nome: f.properties.nome, d: path.value(f), share: UFM.value.get(f.properties.sigla)?.share || 0 })) : []))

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

function escolherUf(uf) {
  ufSel.value = ufSel.value === uf ? null : uf
  cidadeSel.value = null
}

// ── ficha do município
function abrirCidade(c) {
  cidadeSel.value = c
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
        <div class="text-medium-emphasis text-body-2">Onde a Futura vende, quanto mercado há em cada cidade e quais lojas abrir. Vendas de {{ K.per || '—' }}/2026 · lojas: {{ P?.fonteLojas || 'Receita Federal (CNPJ)' }}.</div>
      </div>
      <v-spacer />
      <v-btn-toggle v-model="aba" mandatory density="comfortable" color="primary" variant="outlined">
        <v-btn value="mapa" prepend-icon="mdi-map-outline">Mapa</v-btn>
        <v-btn value="cidades" prepend-icon="mdi-format-list-bulleted">Cidades</v-btn>
      </v-btn-toggle>
    </div>

    <v-progress-linear v-if="carregando" indeterminate color="primary" />
    <v-alert v-else-if="erro" type="warning" variant="tonal">{{ erro }}</v-alert>

    <template v-else-if="P">
      <v-row dense class="mb-2">
        <v-col v-for="k in kpisFoco" :key="k[0]" cols="6" md="2">
          <v-card class="pa-3 h-100">
            <div class="text-caption text-medium-emphasis">{{ k[0] }}{{ ufSel && k[0] === 'Share' ? ` · ${ufSel}` : '' }}</div>
            <div class="text-subtitle-1 font-weight-bold">{{ k[1] }}</div>
            <div v-if="k[2]" class="text-caption text-medium-emphasis">{{ k[2] }}</div>
          </v-card>
        </v-col>
      </v-row>

      <!-- ABA MAPA -->
      <v-row v-if="aba === 'mapa'" dense>
        <v-col cols="12" :md="cidadeSel ? 7 : 12" :lg="cidadeSel ? 7 : 9">
          <v-card class="pa-2 position-relative">
            <div class="d-flex align-center px-2 pt-1 ga-2 flex-wrap">
              <v-btn v-if="ufSel" size="small" variant="text" prepend-icon="mdi-arrow-left" @click="ufSel = null; cidadeSel = null">Brasil</v-btn>
              <span class="text-subtitle-2">{{ ufSel ? UFM.get(ufSel)?.nome : 'Brasil' }}</span>
              <v-spacer />
              <v-select :model-value="ufSel" :items="[...UFS].sort((a, b) => a.nome.localeCompare(b.nome)).map((u) => ({ title: u.nome, value: u.uf }))" label="Ver um estado" density="compact" hide-details clearable style="max-width:220px" @update:model-value="(v) => { ufSel = v; cidadeSel = null }" />
            </div>
            <svg :viewBox="`0 0 ${W} ${H}`" class="mapa" role="img" aria-label="Mapa do Brasil com vendas e oportunidades da Futura">
              <g>
                <path v-for="e in estados" :key="e.uf" :d="e.d" class="uf" :class="{ sel: e.uf === ufSel }" :style="{ fillOpacity: op(e.share) }" @click="escolherUf(e.uf)">
                  <title>{{ e.nome }} · share {{ fmtPct(e.share) }} — clique para {{ e.uf === ufSel ? 'voltar' : 'aproximar' }}</title>
                </path>
              </g>
              <g>
                <circle v-for="a in pontos.alvos" :key="'a' + a.c.cod" :cx="a.xy[0]" :cy="a.xy[1]" :r="ufSel ? 3.2 : 2.2" class="alvo" :class="{ on: cidadeSel?.cod === a.c.cod }" @click="abrirCidade(a.c)">
                  <title>{{ a.c.municipio }} ({{ a.c.uf }}) · sem venda · mercado {{ fmtGal(a.c.pot) }}/ano</title>
                </circle>
                <circle v-for="a in pontos.ativos" :key="'v' + a.c.cod" :cx="a.xy[0]" :cy="a.xy[1]" :r="a.r" class="ativo" :class="{ on: cidadeSel?.cod === a.c.cod }" @click="abrirCidade(a.c)">
                  <title>{{ a.c.municipio }} ({{ a.c.uf }}) · vendemos {{ fmtGal(a.c.ven) }}/ano · share {{ fmtPct(a.c.pot ? a.c.ven / a.c.pot : 0) }}</title>
                </circle>
              </g>
            </svg>
            <div class="legenda text-caption">
              <span><i class="sw ativo" />Já vendemos (tamanho = venda)</span>
              <span><i class="sw alvo" />Alvo sem venda{{ ufSel ? '' : ' (400 maiores)' }}</span>
              <span><i class="sw uf" />Share do estado: mais escuro = mais perto da meta de {{ fmtPct(K.alvo || 0) }}</span>
            </div>
          </v-card>
        </v-col>

        <!-- FICHA DO MUNICÍPIO -->
        <v-col v-if="cidadeSel" cols="12" md="5" lg="5">
          <v-card class="pa-4 ficha">
            <div class="d-flex align-start">
              <div>
                <div class="text-h6 font-weight-bold">{{ cidadeSel.municipio }} – {{ cidadeSel.uf }}</div>
                <div class="text-body-2 text-medium-emphasis">{{ hab(cidadeSel.pop) }} · classe {{ cidadeSel.classe }} · {{ cidadeSel.rank }}º em mercado na UF</div>
              </div>
              <v-spacer />
              <v-btn icon="mdi-close" size="small" variant="text" @click="cidadeSel = null" />
            </div>
            <v-row dense class="my-2">
              <v-col cols="6"><div class="text-caption text-medium-emphasis">Mercado</div><div class="font-weight-bold">{{ fmtGal(cidadeSel.pot) }}/ano</div></v-col>
              <v-col cols="6"><div class="text-caption text-medium-emphasis">Vendemos</div><div class="font-weight-bold">{{ cidadeSel.ven > 0 ? fmtGal(cidadeSel.ven) + '/ano' : 'nada ainda' }}</div></v-col>
              <v-col cols="6"><div class="text-caption text-medium-emphasis">Share</div><div class="font-weight-bold">{{ fmtPct(cidadeSel.pot ? cidadeSel.ven / cidadeSel.pot : 0) }}</div></v-col>
              <v-col cols="6"><div class="text-caption text-medium-emphasis">Espaço para crescer</div><div class="font-weight-bold">{{ fmtGal(cidadeSel.opo) }}/ano</div></v-col>
            </v-row>
            <div v-if="cidadeSel.reg" class="text-body-2 mb-2">
              Região imediata <b>{{ cidadeSel.reg.regiao_imediata }}</b>: <v-chip size="x-small" color="primary" variant="tonal">{{ cidadeSel.reg.status }}</v-chip>
              <span class="text-medium-emphasis"> · share {{ fmtPct(cidadeSel.reg.share) }} · {{ num(cidadeSel.reg.clientes, 0) }} clientes</span>
            </div>
            <div v-if="vizinhoAtivo" class="text-body-2 mb-2">
              Cidade com venda mais perto: <a href="#" @click.prevent="abrirCidade(vizinhoAtivo[0])">{{ vizinhoAtivo[0].municipio }} – {{ vizinhoAtivo[0].uf }}</a> ({{ num(vizinhoAtivo[1], 0) }} km)
            </div>
            <div v-if="cidadeSel.vend" class="text-body-2 mb-2 text-medium-emphasis">Negociador da área: {{ cidadeSel.vend }}</div>

            <template v-if="clientesCidade.length">
              <div class="text-subtitle-2 mt-3 mb-1">Clientes Futura aqui ({{ clientesCidade.length }})</div>
              <div v-for="cl in clientesCidade" :key="cl.id" class="linha d-flex align-center">
                <div class="flex-grow-1">
                  {{ cl.name }}
                  <div class="text-caption text-medium-emphasis">{{ cl.segment }} · {{ num(cl.volume12m, 0) }} galões/ano · negociador {{ cl.negotiator }}</div>
                </div>
                <v-chip v-if="cl.status" size="x-small" :color="SIT[cl.status]" variant="tonal" class="mr-1">{{ cl.status }}</v-chip>
                <v-btn size="x-small" variant="text" :to="{ name: 'ficha', params: { id: cl.id } }">Ficha</v-btn>
                <v-btn size="x-small" variant="text" color="primary" @click="negociarCliente(cl)">Negociar</v-btn>
              </div>
            </template>

            <div class="text-subtitle-2 mt-4 mb-1">Lojas no CNPJ</div>
            <v-btn-toggle v-model="lojas.tipo" mandatory density="compact" color="primary" variant="outlined" class="mb-2">
              <v-btn value="T" size="small">Tintas · {{ num(cidadeSel.lt, 0) }}</v-btn>
              <v-btn value="M" size="small">Material de construção · {{ num(cidadeSel.lm, 0) }}</v-btn>
              <v-btn value="X" size="small">Outras</v-btn>
            </v-btn-toggle>
            <v-text-field v-model="lojas.busca" density="compact" hide-details placeholder="Buscar loja ou bairro" prepend-inner-icon="mdi-magnify" class="mb-2" />
            <v-progress-linear v-if="lojas.carregando" indeterminate color="primary" />
            <div v-else-if="!lojasFiltradas.length" class="text-body-2 text-medium-emphasis">Nenhuma loja registrada nesse grupo.</div>
            <div v-for="l in lojasFiltradas.slice(0, lojas.limite)" :key="l.nome + l.endereco" class="linha">
              <div class="d-flex align-center flex-wrap ga-1">
                <b>{{ l.nome }}</b>
                <v-chip v-if="l.clientePos" size="x-small" color="success" variant="flat">Cliente Futura</v-chip>
                <v-chip v-else-if="l.perto > 0" size="x-small" color="warning" variant="tonal">Bairro de cliente</v-chip>
                <v-chip v-else-if="l.perto < 0" size="x-small" variant="tonal">Perto de cliente</v-chip>
              </div>
              <div class="text-caption">
                {{ [TIPO[l.tipo], PORTE[l.porte]].filter(Boolean).join(' · ') }}
                <template v-if="l.rede > 1"> · <a href="#" @click.prevent="verRede(l)">{{ l.filial ? 'filial de rede' : 'rede' }} com {{ l.rede }} lojas</a></template>
              </div>
              <div class="text-caption text-medium-emphasis">{{ [l.endereco, l.bairro, cep(l.cep)].filter(Boolean).join(' · ') }}</div>
              <div class="text-caption d-flex flex-wrap ga-3">
                <a v-for="t in [...new Set([l.fone1, l.fone2].filter(Boolean))]" :key="t" :href="`tel:${t}`">{{ fone(t) }}</a>
                <span v-if="l.email">{{ l.email }}</span>
                <a :href="maps(l, cidadeSel)" target="_blank" rel="noopener">Maps ↗</a>
                <a v-if="!l.clientePos && (l.tipo === 'T' || l.tipo === 'M')" href="#" @click.prevent="negociarLoja(l)">Cadastrar e negociar o kit ›</a>
              </div>
            </div>
            <v-btn v-if="lojasFiltradas.length > lojas.limite" size="small" variant="text" @click="lojas.limite += 25">Mostrar mais ({{ lojasFiltradas.length - lojas.limite }})</v-btn>
          </v-card>
        </v-col>
      </v-row>

      <!-- ABA CIDADES -->
      <v-card v-else class="pa-4">
        <div class="d-flex flex-wrap ga-3 mb-3 align-center">
          <v-select v-model="filtroCid.uf" :items="[...UFS].sort((a, b) => a.uf.localeCompare(b.uf)).map((u) => u.uf)" label="UF" clearable density="compact" hide-details style="max-width:120px" />
          <v-btn-toggle v-model="filtroCid.sit" density="compact" color="primary" variant="outlined">
            <v-btn value="Sem venda" size="small">Sem venda</v-btn>
            <v-btn value="Vende pouco" size="small">Vende pouco</v-btn>
            <v-btn :value="null" size="small">Todas</v-btn>
          </v-btn-toggle>
          <v-spacer />
          <span class="text-body-2 text-medium-emphasis">{{ num(listaCidades.length, 0) }} cidades com espaço para crescer (população ≥ {{ num(POP_MIN, 0) }} ou já com venda), da maior oportunidade para a menor</span>
        </div>
        <v-table density="compact">
          <thead><tr><th>Município</th><th class="text-right">População</th><th class="text-right">Mercado</th><th class="text-right">Vendemos</th><th class="text-right">Espaço para crescer</th><th>Região imediata</th><th class="text-right">Lojas (tintas · material)</th><th class="text-right">Distância da base</th></tr></thead>
          <tbody>
            <tr v-for="c in listaCidades.slice(0, filtroCid.limite)" :key="c.cod" style="cursor:pointer" @click="aba = 'mapa'; abrirCidade(c)">
              <td><b>{{ c.municipio }}</b> – {{ c.uf }}</td>
              <td class="text-right">{{ hab(c.pop) }}</td>
              <td class="text-right">{{ fmtGal(c.pot) }}</td>
              <td class="text-right">{{ c.ven > 0 ? fmtGal(c.ven) : '—' }}</td>
              <td class="text-right font-weight-bold">{{ fmtGal(c.opo) }}</td>
              <td>{{ c.reg?.regiao_imediata }} <v-chip size="x-small" variant="tonal">{{ c.reg?.status }}</v-chip></td>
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
.mapa { width: 100%; height: 70vh; min-height: 420px; display: block; }
.uf { fill: rgb(var(--v-theme-primary)); stroke: #fff; stroke-width: 0.8; cursor: pointer; transition: fill-opacity 0.15s; }
.uf:hover { stroke: #333; stroke-width: 1.4; }
.uf.sel { stroke: #222; stroke-width: 1.6; }
.ativo { fill: #2e9e5b; fill-opacity: 0.82; stroke: #fff; stroke-width: 0.8; cursor: pointer; }
.alvo { fill: #fff; stroke: #e0791a; stroke-width: 1.3; cursor: pointer; }
.ativo.on, .alvo.on { stroke: #111; stroke-width: 2.4; }
.legenda { display: flex; flex-wrap: wrap; gap: 16px; padding: 4px 8px 8px; color: #555; }
.sw { display: inline-block; width: 11px; height: 11px; border-radius: 50%; margin-right: 6px; vertical-align: -1px; }
.sw.ativo { background: #2e9e5b; }
.sw.alvo { border: 2px solid #e0791a; background: #fff; }
.sw.uf { border-radius: 2px; background: rgb(var(--v-theme-primary)); opacity: 0.6; }
.ficha { max-height: 82vh; overflow-y: auto; }
.linha { padding: 8px 0; border-bottom: 1px solid rgba(0, 0, 0, 0.06); }
</style>
