<script setup>
// Tela de NEGOCIAÇÃO (Odin: Home → Configuração de manejo → Negociação → Resumo).
// Toda edição chama o simulador do servidor (POST /api/pricing/simulate); a tela só desenha.
// Spec v2 §6: o preço negociado começa na LISTA; o vendedor desce até o piso dele (preço oferta
// menos a autonomia do papel e a exceção aprovada), item a item ou pelo total.
import { ref, reactive, computed, watch, onMounted, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { num, money, pct, data, PAGAMENTOS, SEGMENT_ORDER, STATUS_NEGOCIACAO } from '../format'

const auth = useAuth()
const route = useRoute()
const router = useRouter()

// ── estado
const negotiationId = ref(route.params.id ? +route.params.id : null)
const status = ref('EM_NEGOCIACAO')
const clienteBusca = ref('')
const clientes = ref([])
const cliente = ref(null)
const manejo = ref(null)
const form = reactive({
  season: null,
  culture: null,
  offerId: null, // null = venda transacional
  priceListId: null,
  payment: 'A_PRAZO',
  dueDate: null,
  channel: null,
  area: null,
})
const volumes = reactive({}) // código do item -> volume
const precos = reactive({}) // código do item -> preço negociado
const vt = ref([]) // [{productId, name, volume, negotiatedPrice, discountPct}]
const negotiatedTotal = ref(null)
const result = ref(null)
const erro = ref('')
const calculando = ref(false)
const salvando = ref(false)
const snack = ref({ show: false, text: '', color: 'success' })
const ajusteDialog = ref({ show: false, pct: 1, justificativa: '' })
const perdidaDialog = ref({ show: false, motivo: '' })
const produtoBusca = ref('')
const produtos = ref([])
const kitDialog = ref({ show: false, carregando: false, kit: null, motivo: '', profile: null })

const editavel = computed(() => status.value === 'EM_NEGOCIACAO')
const seesCost = computed(() => manejo.value?.seesCost ?? auth.isPricing)
const currency = computed(() => result.value?.context?.priceList?.currency || 'BRL')
const pricesHidden = computed(() => !!result.value?.pricesHidden)
const restricoes = computed(() => result.value?.context?.offer?.restrictions || {})
const canais = computed(() => (manejo.value?.channels || []).map((c) => ({ title: c.name, value: c.code })))

// Agro: safra/cultura vêm da área do CRM. Sem cultura (Futura): períodos das listas de preço, cultura ''.
const usaCultura = computed(() => manejo.value?.requireCulture ?? true)
const rotuloPeriodo = computed(() => manejo.value?.periodLabel || 'Safra')
const seasons = computed(() => (usaCultura.value ? Object.keys(manejo.value?.areas || {}) : manejo.value?.periods || []))
const cultures = computed(() => (usaCultura.value ? Object.keys(manejo.value?.areas?.[form.season] || {}) : ['']))
const ofertasDisponiveis = computed(() =>
  (manejo.value?.offers || []).filter((o) => o.season === form.season && o.culture === form.culture),
)
const term = computed(() =>
  (manejo.value?.financialTerms || []).find((t) => t.season === form.season && t.culture === form.culture),
)

// ── busca de cliente (Home do Odin: comercial vê só a própria carteira)
let tBusca
watch(clienteBusca, (q) => {
  clearTimeout(tBusca)
  tBusca = setTimeout(async () => {
    clientes.value = (await api.get('/api/clients', { params: { q } })).data
  }, 250)
})

async function escolherCliente(c, preserve = false) {
  cliente.value = c
  if (!c) return
  manejo.value = (await api.get(`/api/pricing/manejo/${c.id}`)).data
  if (preserve) return
  form.season = seasons.value[0] || null
  form.culture = usaCultura.value ? cultures.value[0] || null : '' // tintas: sem cultura (''), não null
  aplicarDefaults()
}

function aplicarDefaults() {
  form.area = usaCultura.value ? manejo.value?.areas?.[form.season]?.[form.culture] ?? null : null
  const of = ofertasDisponiveis.value.find((o) => o.enabled)
  form.offerId = of ? of.id : null
  form.priceListId = of?.priceListId || (manejo.value?.priceLists || []).find((l) => l.season === form.season)?.id || null
  // vencimento padrão: início dos juros da condição do período; sem condição, 30 dias
  form.dueDate = term.value?.interestStartDate || new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10)
  form.channel = manejo.value?.client?.channel || manejo.value?.channels?.[0]?.code || null
  Object.keys(volumes).forEach((k) => delete volumes[k])
  Object.keys(precos).forEach((k) => delete precos[k])
  negotiatedTotal.value = null
}

// ── simulação
function requisicao() {
  return {
    negotiationId: negotiationId.value || undefined,
    clientId: cliente.value?.id,
    offerId: form.offerId,
    priceListId: form.priceListId,
    season: form.season,
    culture: form.culture,
    dueDate: form.dueDate,
    payment: form.payment,
    channel: form.channel,
    area: form.area !== null && form.area !== '' ? +form.area : undefined,
    items: [...new Set([...Object.keys(volumes), ...Object.keys(precos)])].map((code) => ({
      code,
      ...(volumes[code] !== undefined ? { volume: +volumes[code] } : {}),
      ...(precos[code] !== undefined && precos[code] !== '' ? { negotiatedPrice: +precos[code] } : {}),
    })),
    transactional: vt.value.map((v) => ({
      productId: v.productId,
      volume: +v.volume || 0,
      ...(v.negotiatedPrice ? { negotiatedPrice: +v.negotiatedPrice } : v.discountPct !== null && v.discountPct !== '' && v.discountPct !== undefined ? { discountPct: +v.discountPct } : {}),
    })),
    negotiatedTotal: negotiatedTotal.value ? +negotiatedTotal.value : null,
  }
}

let tSim
function simular() {
  clearTimeout(tSim)
  tSim = setTimeout(async () => {
    if (!cliente.value || !form.season || (usaCultura.value && !form.culture) || !form.dueDate) return
    calculando.value = true
    erro.value = ''
    try {
      result.value = (await api.post('/api/pricing/simulate', requisicao())).data
    } catch (e) {
      erro.value = erroDe(e, 'Falha ao calcular.')
    } finally {
      calculando.value = false
    }
  }, 300)
}
watch(() => [form.offerId, form.priceListId, form.payment, form.dueDate, form.channel, form.area], simular)
watch(() => [form.season, form.culture], () => { if (cliente.value && !carregando.value) { aplicarDefaults(); simular() } })

// ── linhas da tela
const linhasOferta = computed(() => {
  const items = result.value?.offer?.items || []
  const lines = Object.fromEntries((result.value?.lines || []).filter((l) => l.kind === 'OFERTA').map((l) => [l.code, l]))
  return items.filter((i) => i.productId).map((i) => ({ ...i, line: lines[i.code] }))
})
const grupos = computed(() => {
  const g = {}
  for (const l of linhasOferta.value) {
    const s = l.portfolioSegment || 'DEFENSIVOS'
    ;(g[s] ||= []).push(l)
  }
  return [...SEGMENT_ORDER.filter((s) => g[s]), ...Object.keys(g).filter((s) => !SEGMENT_ORDER.includes(s))].map((s) => ({ segment: s, items: g[s] }))
})
const linhasVt = computed(() => (result.value?.lines || []).filter((l) => l.kind === 'VT'))
const totals = computed(() => result.value?.totals || {})
const issues = computed(() => result.value?.issues || [])

const gruposOferta = computed(() => result.value?.offer?.groups || [])

function setVolume(code, v) {
  volumes[code] = v === '' ? 0 : +v
  negotiatedTotal.value = null
  simular()
}
function setPreco(code, v) {
  if (v === '' || v === null) delete precos[code]
  else precos[code] = +v
  negotiatedTotal.value = null
  simular()
}
function contribTxt(i) {
  return (i.contributions || []).map((c) => `${c.self ? 'próprio item' : c.name}: ${num(c.contributionPct, 2)}% de ${num(c.comboDiscountPct, 2)}% (share ${num(c.sharePct, 1)}% · gatilho ${num(c.msTriggerPct, 0)} → objetivo ${num(c.msObjectivePct, 0)})`).join('\n')
}
const LIMITE = { TETO_MATRIZ: 'teto da matriz', PISO_PRODUTO: 'preço mínimo do produto', DESCONTO_LIVRE: 'desconto livre do produto' }
function editarTotal(v) {
  negotiatedTotal.value = v
  simular()
}

// ── margem do pedido (Futura): o comercial vê só o sinal; pricing vê também o %.
const margemPedido = computed(() => result.value?.orderMargin || null)
const SINAL = { OK: ['Dentro da margem', 'success', 'mdi-check-circle'], LIMITE: ['No limite da margem', 'warning', 'mdi-alert-circle'], ABAIXO: ['Abaixo da margem mínima', 'error', 'mdi-close-circle'] }
const sinal = computed(() => SINAL[margemPedido.value?.status] || null)
const icms = computed(() => result.value?.context?.icmsFactor || 1)
const indicePreco = computed(() => result.value?.context?.priceIndex || null)
function aplicarDescontoLivre(f) {
  const k = vt.value.findIndex((v) => v.productId === f.productId)
  if (k < 0) return
  vt.value[k].negotiatedPrice = null
  vt.value[k].discountPct = f.recommendedPct < f.maxPct ? f.recommendedPct : f.maxPct
  simular()
}
function setVtDesconto(k, v) {
  if (k < 0) return
  vt.value[k].discountPct = v === '' ? null : +v
  vt.value[k].negotiatedPrice = null
  simular()
}
function setVtPreco(k, v) {
  vt.value[k].negotiatedPrice = v === '' ? null : +v
  vt.value[k].discountPct = null
  simular()
}

// ── kit de entrada (artifact "Novos clientes"): 1º pedido de loja nova
async function abrirKits() {
  kitDialog.value = { show: true, carregando: true, kit: null, motivo: '', profile: null }
  try {
    const { data: d } = await api.get('/api/futura/kits', { params: { clientId: cliente.value?.id, priceListId: form.priceListId } })
    kitDialog.value.kit = d.kit
    kitDialog.value.motivo = d.motivo || ''
    kitDialog.value.profile = d.profile || null
  } catch (e) {
    kitDialog.value.motivo = erroDe(e, 'Não foi possível carregar os kits.')
  } finally {
    kitDialog.value.carregando = false
  }
}
function usarKit(o) {
  const nomes = Object.fromEntries((o.items || []).map((i) => [i.code, i.code]))
  vt.value = (o.lines?.lines || []).map((l) => ({ productId: l.productId, name: nomes[l.code], volume: l.volume, negotiatedPrice: null, discountPct: l.discountPct || null }))
  kitDialog.value.show = false
  const falta = o.lines?.missing?.length ? ` (${o.lines.missing.length} produto(s) do kit sem preço na lista ficaram de fora)` : ''
  snack.value = { show: true, text: `Kit "${o.name}" carregado${falta}.`, color: falta ? 'warning' : 'success' }
  simular()
}
const PORTES = ['', 'microempresa', 'pequeno porte', 'médio ou grande porte']
const TIPOS = { T: 'loja de tintas', M: 'material de construção' }

// ── venda transacional
// catálogo inteiro (poucas centenas de itens): carrega uma vez e filtra na tela
async function carregarProdutos() {
  if (!produtos.value.length) produtos.value = (await api.get('/api/products', { params: { todos: 1 } })).data
}
const filtroProduto = (_v, q, item) => {
  const t = (q || '').toLowerCase().trim()
  const p = item?.raw || {}
  return !t || `${p.name} ${p.code}`.toLowerCase().includes(t)
}
function adicionarVt(p) {
  if (!p) return
  if (vt.value.some((v) => v.productId === String(p.id))) {
    snack.value = { show: true, text: 'Produto já está na venda transacional.', color: 'warning' }
    return
  }
  vt.value.push({ productId: String(p.id), name: p.name, volume: p.packageMultiple || 1, negotiatedPrice: null, discountPct: null })
  produtoBusca.value = ''
  simular()
}
function removerVt(i) {
  if (i < 0) return
  vt.value.splice(i, 1)
  simular()
}

// ── ações
async function salvar(silencioso = false) {
  salvando.value = true
  try {
    const req = requisicao()
    const { data: r } = negotiationId.value
      ? await api.put(`/api/negotiations/${negotiationId.value}`, req)
      : await api.post('/api/negotiations', req)
    if (!negotiationId.value) {
      negotiationId.value = r.id
      router.replace({ name: 'negociar', params: { id: r.id } })
    }
    alterado.value = false
    if (!silencioso) snack.value = { show: true, text: `Negociação #${r.id} salva.`, color: 'success' }
    simular()
    return true
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
    return false
  } finally {
    salvando.value = false
  }
}
// ── fechar o pedido: salva o que estiver na tela e trava o preço
const fechando = ref(false)
const fecharDialog = ref(false)
async function fecharPedido() {
  fechando.value = true
  try {
    if (!(await salvar(true))) return
    const { data: r } = await api.post(`/api/negotiations/${negotiationId.value}/fechar`)
    status.value = r.status
    fecharDialog.value = false
    snack.value = { show: true, text: 'Pedido fechado: preço travado.', color: 'success' }
    simular()
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    fechando.value = false
  }
}
function abrirExcecao() {
  ajusteDialog.value = { show: true, pct: fluxo.value?.excecaoPct || 1, justificativa: '' }
}
async function pedirAjuste() {
  try {
    await api.post(`/api/negotiations/${negotiationId.value}/excecao`, { pct: +ajusteDialog.value.pct, justificativa: ajusteDialog.value.justificativa })
    status.value = 'AGUARDANDO_AJUSTE'
    ajusteDialog.value.show = false
    simular()
    snack.value = { show: true, text: 'Pedido de exceção enviado à alçada.', color: 'success' }
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
async function marcarPerdida() {
  try {
    await api.post(`/api/negotiations/${negotiationId.value}/perdida`, { motivo: perdidaDialog.value.motivo })
    status.value = 'PERDIDA'
    perdidaDialog.value.show = false
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
async function duplicar() {
  const { data: d } = await api.post(`/api/negotiations/${negotiationId.value}/duplicar`)
  negotiationId.value = null
  status.value = 'EM_NEGOCIACAO'
  ignorarRota = true
  router.replace({ name: 'negociar' })
  await carregarRequisicao(d.request)
  snack.value = { show: true, text: 'Cópia criada — revise os volumes e salve.', color: 'info' }
}

// ── abrir negociação salva
const carregando = ref(false)
async function carregarRequisicao(req) {
  carregando.value = true
  const c = (await api.get('/api/clients')).data.find((x) => x.id === req.clientId) || { id: req.clientId, name: `Cliente #${req.clientId}` }
  await escolherCliente(c, true)
  Object.assign(form, {
    season: req.season, culture: req.culture, offerId: req.offerId, priceListId: req.priceListId,
    payment: req.payment, dueDate: req.dueDate, channel: req.channel || manejo.value?.client?.channel || null,
    area: req.area ?? manejo.value?.areas?.[req.season]?.[req.culture] ?? null,
  })
  Object.keys(volumes).forEach((k) => delete volumes[k])
  Object.keys(precos).forEach((k) => delete precos[k])
  for (const i of req.items || []) {
    if (i.volume !== undefined) volumes[i.code] = i.volume
    if (i.negotiatedPrice !== undefined) precos[i.code] = i.negotiatedPrice
  }
  vt.value = (req.transactional || []).map((t) => ({ ...t, name: t.productId }))
  negotiatedTotal.value = req.negotiatedTotal ?? null
  // os watchers de período/cultura rodam depois deste bloco: só libera quando já passaram,
  // senão eles reaplicam os padrões e apagam o total, os preços e a campanha salvos
  await nextTick()
  carregando.value = false
  simular()
}
async function iniciar() {
  clientes.value = (await api.get('/api/clients')).data
  if (!negotiationId.value && route.query.clientId) {
    const id = +route.query.clientId
    const c = clientes.value.find((x) => x.id === id) || (await api.get('/api/clients', { params: { q: route.query.nome || '' } })).data.find((x) => x.id === id)
    if (c) {
      await escolherCliente(c)
      simular()
      if (route.query.kit) abrirKits()
    }
  }
  if (negotiationId.value) {
    const { data: n } = await api.get(`/api/negotiations/${negotiationId.value}`)
    status.value = n.status
    await carregarRequisicao(n.request)
  }
}
onMounted(iniciar)
// mesma tela com outro cliente/negociação (ex.: menu Negociar → link com ?clientId): reabre do zero
let ignorarRota = false
watch(() => route.fullPath, (novo, velho) => {
  if (ignorarRota) { ignorarRota = false; return }
  if (route.name !== 'negociar' || novo === velho) return
  if (route.params.id && +route.params.id === negotiationId.value) return
  negotiationId.value = route.params.id ? +route.params.id : null
  status.value = 'EM_NEGOCIACAO'
  trocarCliente()
  iniciar()
})

const fluxo = computed(() => result.value?.fluxo || null)
const alterado = ref(false) // mudou algo depois de salvar
watch(() => JSON.stringify([form, volumes, precos, vt.value, negotiatedTotal.value]), () => { if (!carregando.value && negotiationId.value) alterado.value = true })
const ICONE = {
  feito: ['mdi-check-circle', 'success'], atual: ['mdi-arrow-right-circle', 'primary'], atencao: ['mdi-alert-circle', 'warning'],
  aguardando: ['mdi-clock-outline', 'warning'], bloqueado: ['mdi-close-circle', 'error'], pendente: ['mdi-circle-outline', 'grey'],
  pulado: ['mdi-minus-circle-outline', 'grey-lighten-1'], futuro: ['mdi-circle-outline', 'grey-lighten-1'], cancelado: ['mdi-close-circle-outline', 'grey'],
}
const statusChip = computed(() => STATUS_NEGOCIACAO[status.value] || [status.value, 'grey'])

// ── apoio à tela nova
const detalhes = ref(false) // colunas técnicas (piso, preço cliente, margem por linha)
const descontoDe = (l) => (l && l.listPrice > 0 ? (1 - l.negotiatedPrice / l.listPrice) * 100 : 0)
function setDescontoOferta(i, v) {
  if (v === '' || v === null || !i.line) return setPreco(i.code, '')
  setPreco(i.code, +(i.line.listPrice * (1 - +v / 100)).toFixed(4))
}
function passoVolume(i, d) {
  const m = +i.packageMultiple || 1
  setVolume(i.code, Math.max(0, (+i.volumeFinal || 0) + d * m))
}
const vtIdx = (l) => vt.value.findIndex((v) => String(v.productId) === String(l.productId))
const vtDe = (l) => vt.value[vtIdx(l)]
function setVtVolume(l, v) {
  const k = vtIdx(l)
  if (k < 0) return
  vt.value[k].volume = Math.max(0, +v || 0)
  simular()
}
function passoVt(l, d) {
  setVtVolume(l, (+l.volume || 0) + d * (+l.packageMultiple || 1))
}
function trocarCliente() {
  cliente.value = null
  manejo.value = null
  result.value = null
  vt.value = []
}
const temItens = computed(() => linhasOferta.value.length + linhasVt.value.length > 0)
const qtdItens = computed(() => linhasOferta.value.filter((i) => (i.volumeFinal || 0) > 0).length + linhasVt.value.filter((l) => l.volume > 0).length)
const descontoTotal = computed(() => (totals.value.list ? (1 - totals.value.negotiated / totals.value.list) * 100 : 0))
const nomeOferta = computed(() => (manejo.value?.offers || []).find((o) => o.id === form.offerId)?.name)
const SIT = { 'Risco de parar': 'error', 'Hora de ligar': 'warning', Abastecido: 'success', 'Comprou 1 vez': 'grey', Novo: 'primary' }
const clienteNovo = computed(() => ['Novo', 'Comprou 1 vez'].includes(manejo.value?.client?.purchaseStatus))
const metaPct = (i) => Math.min(100, ((+i.sharePct || 0) / Math.max(1, +i.msObjectivePct || 100)) * 100)
const faltaMeta = (i) => Math.max(0, Math.ceil(((+i.volumeSuggested || 0) * (+i.msObjectivePct || 100)) / 100 - (+i.volumeFinal || 0)))
const unitOf = (i) => i.unit || ''
</script>

<template>
  <v-container fluid class="pa-6">
    <!-- Cabeçalho -->
    <div class="d-flex align-center mb-4 flex-wrap ga-2">
      <div class="text-h5 font-weight-bold">{{ negotiationId ? `Negociação #${negotiationId}` : 'Nova negociação' }}</div>
      <v-chip v-if="negotiationId" :color="statusChip[1]" variant="tonal">{{ statusChip[0] }}</v-chip>
      <v-progress-circular v-if="calculando" indeterminate size="18" width="2" color="primary" class="ml-2" />
      <v-spacer />
      <v-btn v-if="negotiationId" variant="text" prepend-icon="mdi-content-copy" @click="duplicar">Duplicar</v-btn>
      <v-btn v-if="negotiationId && editavel" variant="text" color="error" prepend-icon="mdi-close-circle-outline" @click="perdidaDialog.show = true">Marcar como perdida</v-btn>
    </div>

    <!-- 1. CLIENTE -->
    <v-card v-if="!cliente" class="pa-6 mb-4">
      <div class="passo"><span class="n">1</span>Para quem é o pedido?</div>
      <v-autocomplete
        v-model="cliente" v-model:search="clienteBusca" :items="clientes" item-title="name" return-object autofocus
        placeholder="Nome, CNPJ ou código do cliente" prepend-inner-icon="mdi-account-search-outline" no-filter hide-details
        :no-data-text="clienteBusca ? 'Nenhum cliente encontrado' : 'Digite para buscar'"
        style="max-width:640px" @update:model-value="(c) => { escolherCliente(c); simular() }"
      >
        <template #item="{ props, item }">
          <v-list-item v-bind="props" :subtitle="[item.raw.segment, item.raw.city, item.raw.state, item.raw.purchaseStatus].filter(Boolean).join(' · ')" />
        </template>
      </v-autocomplete>
      <div class="text-caption text-medium-emphasis mt-2">Loja nova? Cadastre pelo <router-link :to="{ name: 'mapa' }">Mapa</router-link> e ofereça o kit de entrada.</div>
    </v-card>

    <v-card v-else class="pa-4 mb-4">
      <div class="d-flex align-center flex-wrap ga-3">
        <v-avatar color="primary" variant="tonal" size="44"><v-icon>mdi-storefront-outline</v-icon></v-avatar>
        <div>
          <div class="text-subtitle-1 font-weight-bold">{{ cliente.name }}</div>
          <div class="text-caption text-medium-emphasis">
            {{ [manejo?.client?.city, manejo?.client?.state].filter(Boolean).join(' / ') }}
            <template v-if="manejo?.client?.volume12m != null"> · {{ num(manejo.client.volume12m, 0) }} {{ usaCultura ? '' : 'gal' }}/ano</template>
          </div>
        </div>
        <v-chip v-if="manejo?.client?.segment" color="primary" variant="flat" size="small">{{ manejo.client.segment }}</v-chip>
        <v-chip v-if="manejo?.client?.purchaseStatus" :color="SIT[manejo.client.purchaseStatus]" variant="tonal" size="small">{{ manejo.client.purchaseStatus }}</v-chip>
        <v-chip v-if="indicePreco" size="small" variant="outlined" :title="indicePreco.matched ? 'Preço de tabela ajustado ao tipo, porte e região da loja' : 'Loja sem tipo/porte: preço de referência'">
          {{ indicePreco.matched ? `Preço do perfil ${indicePreco.factor >= 1 ? '+' : ''}${num((indicePreco.factor - 1) * 100, 1)}%` : 'Preço de referência' }}
        </v-chip>
        <v-spacer />
        <v-btn size="small" variant="text" prepend-icon="mdi-card-account-details-outline" :to="{ name: 'ficha', params: { id: cliente.id } }">Ficha</v-btn>
        <v-btn v-if="!negotiationId" size="small" variant="text" prepend-icon="mdi-swap-horizontal" @click="trocarCliente">Trocar</v-btn>
      </div>

      <!-- 2. CONDIÇÕES -->
      <v-divider class="my-4" />
      <div class="passo"><span class="n">2</span>Condições</div>
      <v-row v-if="manejo" dense>
        <v-col v-if="seasons.length > 1 || usaCultura" cols="6" md="2">
          <v-select v-model="form.season" :items="seasons" :label="rotuloPeriodo" hide-details :disabled="!!negotiationId" />
        </v-col>
        <template v-if="usaCultura">
          <v-col cols="6" md="2"><v-select v-model="form.culture" :items="cultures" label="Cultura" hide-details :disabled="!!negotiationId" /></v-col>
          <v-col cols="6" md="2"><v-text-field v-model="form.area" label="Área (ha)" type="number" hide-details :disabled="!editavel" /></v-col>
        </template>
        <v-col cols="12" md="4">
          <v-select
            v-model="form.offerId" :label="usaCultura ? 'Oferta' : 'Campanha'" hide-details :disabled="!!negotiationId"
            :items="[{ title: usaCultura ? 'Sem oferta (venda avulsa)' : 'Sem campanha (venda avulsa)', value: null }, ...ofertasDisponiveis.map((o) => ({ title: o.name, value: o.id, props: { disabled: !o.enabled, subtitle: o.disabledReason || `até ${data(o.validTo)}` } }))]"
          />
        </v-col>
        <v-col cols="12" md="3">
          <div class="text-caption text-medium-emphasis mb-1">Pagamento</div>
          <v-btn-toggle v-model="form.payment" mandatory density="comfortable" color="primary" variant="outlined" divided :disabled="!editavel">
            <v-btn value="A_PRAZO">A prazo</v-btn><v-btn value="A_VISTA">À vista</v-btn>
          </v-btn-toggle>
        </v-col>
        <v-col cols="6" md="2"><v-text-field v-model="form.dueDate" type="date" label="Vencimento" hide-details :disabled="!editavel" /></v-col>
        <v-col v-if="(manejo.priceLists || []).filter((l) => l.season === form.season).length > 1" cols="6" md="3">
          <v-select v-model="form.priceListId" :items="(manejo.priceLists || []).filter((l) => l.season === form.season)" item-title="name" item-value="id" label="Tabela de preço" hide-details :disabled="!editavel" />
        </v-col>
        <v-col v-if="canais.length > 1" cols="6" md="3"><v-select v-model="form.channel" :items="canais" label="Canal" hide-details :disabled="!editavel" /></v-col>
      </v-row>
    </v-card>

    <v-alert v-if="erro" type="error" variant="tonal" class="mb-4">{{ erro }}</v-alert>

    <!-- 3. PRODUTOS + RESUMO -->
    <v-row v-if="result && cliente">
      <v-col cols="12" lg="8">
        <v-card class="pa-4 mb-4">
          <div class="d-flex align-center flex-wrap ga-2 mb-3">
            <div class="passo mb-0"><span class="n">3</span>Produtos</div>
            <v-spacer />
            <v-btn v-if="editavel" :variant="clienteNovo ? 'flat' : 'tonal'" :color="clienteNovo ? 'primary' : undefined" size="small" prepend-icon="mdi-package-variant-plus" @click="abrirKits">Kit de entrada</v-btn>
            <v-btn size="small" variant="text" :prepend-icon="detalhes ? 'mdi-eye-off-outline' : 'mdi-eye-outline'" @click="detalhes = !detalhes">{{ detalhes ? 'Menos colunas' : 'Mais detalhes' }}</v-btn>
          </div>
          <v-autocomplete
            v-if="editavel" v-model:search="produtoBusca" :items="produtos" :item-title="(p) => `${p.name} · ${p.code}`" return-object :custom-filter="filtroProduto"
            placeholder="Adicionar produto: digite o nome ou código" prepend-inner-icon="mdi-plus" hide-details class="mb-3"
            no-data-text="Nenhum produto com esse nome ou código" @focus="carregarProdutos"
            :model-value="null" @update:model-value="adicionarVt"
          />

          <!-- itens da campanha -->
          <template v-if="linhasOferta.length">
            <div class="d-flex align-center mb-2 mt-1">
              <v-icon size="small" color="primary" class="mr-1">mdi-package-variant-closed</v-icon>
              <span class="text-subtitle-2">{{ nomeOferta || 'Campanha' }}</span>
              <span class="text-caption text-medium-emphasis ml-2">desconto cresce conforme a loja chega perto da meta</span>
            </div>
            <div v-for="i in linhasOferta" :key="i.code" class="linha">
              <div class="prod">
                <div class="font-weight-medium"><v-icon v-if="i.locomotive" size="x-small" color="amber">mdi-star</v-icon> {{ i.productName }}</div>
                <div class="d-flex align-center ga-2 mt-1">
                  <v-progress-linear :model-value="metaPct(i)" :color="i.sharePct >= i.msObjectivePct ? 'success' : i.sharePct >= i.msTriggerPct ? 'primary' : 'warning'" height="6" rounded style="max-width:140px" />
                  <span class="text-caption text-medium-emphasis">
                    {{ usaCultura ? `share ${num(i.sharePct, 1)}%` : `${num(i.sharePct, 0)}% da meta de ${num(i.volumeSuggested, 0)}` }}
                    <template v-if="faltaMeta(i) > 0 && !usaCultura"> · faltam {{ faltaMeta(i) }} p/ desconto cheio</template>
                  </span>
                </div>
              </div>
              <div class="qtd">
                <v-btn icon="mdi-minus" size="x-small" variant="text" :disabled="!editavel" @click="passoVolume(i, -1)" />
                <v-text-field :model-value="i.volumeFinal" type="number" density="compact" hide-details variant="outlined" class="num-in" :disabled="!editavel" @change="(e) => setVolume(i.code, e.target.value)" />
                <v-btn icon="mdi-plus" size="x-small" variant="text" :disabled="!editavel" @click="passoVolume(i, 1)" />
              </div>
              <div v-if="!pricesHidden" class="col-n">
                <div class="text-caption text-medium-emphasis">tabela</div>{{ money(i.listPriceAtDue, currency) }}
              </div>
              <div class="col-d">
                <v-text-field :model-value="i.line ? +descontoDe(i.line).toFixed(1) : ''" type="number" suffix="%" density="compact" hide-details variant="outlined" class="num-in"
                  :disabled="!editavel || !i.line" :error="!!i.line && i.line.negotiatedPrice + 1e-9 < i.line.floorPrice" @change="(e) => setDescontoOferta(i, e.target.value)" />
                <div class="text-caption text-medium-emphasis">campanha {{ num(i.discountPct, 1) }}%</div>
              </div>
              <div v-if="!pricesHidden" class="col-n">
                <div class="text-caption text-medium-emphasis">preço</div><b>{{ money(i.line?.negotiatedPrice, currency) }}</b>
              </div>
              <div v-if="!pricesHidden" class="col-t">{{ money((i.line?.negotiatedPrice ?? 0) * (i.line?.volume ?? 0), currency) }}</div>
              <span v-if="editavel" style="width:28px" />
              <div v-if="detalhes" class="det">
                piso {{ money(i.floorPrice, currency) }}<template v-if="i.floorLimitedBy"> ({{ LIMITE[i.floorLimitedBy] }})</template>
                · preço campanha {{ money(i.offerPrice, currency) }}<template v-if="seesCost"> · cliente {{ money(i.clientPrice, currency) }} · margem {{ i.line?.margin ? pct(i.line.margin.marginPct, 1) : '—' }}</template>
              </div>
            </div>
          </template>

          <!-- itens avulsos -->
          <div v-if="linhasVt.length" class="d-flex align-center mb-2 mt-4">
            <v-icon size="small" class="mr-1">mdi-cart-outline</v-icon>
            <span class="text-subtitle-2">{{ linhasOferta.length ? 'Fora da campanha' : 'Produtos' }}</span>
          </div>
          <div v-for="l in linhasVt" :key="l.productId" class="linha">
            <div class="prod">
              <div class="font-weight-medium">{{ l.productName }}</div>
              <div class="text-caption text-medium-emphasis">
                emb. {{ num(l.packageMultiple, 0) }}
                <span v-if="l.floorLimitedBy === 'DESCONTO_LIVRE'" class="text-primary"> · desconto livre até {{ num(l.freeDiscountMaxPct, 0) }}%</span>
                <span v-else> · você dá até {{ num(descontoDe({ listPrice: l.listPrice, negotiatedPrice: l.floorPrice }), 1) }}%</span>
              </div>
            </div>
            <div class="qtd">
              <v-btn icon="mdi-minus" size="x-small" variant="text" :disabled="!editavel" @click="passoVt(l, -1)" />
              <v-text-field :model-value="l.volume" type="number" density="compact" hide-details variant="outlined" class="num-in" :disabled="!editavel" @change="(e) => setVtVolume(l, e.target.value)" />
              <v-btn icon="mdi-plus" size="x-small" variant="text" :disabled="!editavel" @click="passoVt(l, 1)" />
            </div>
            <div v-if="!pricesHidden" class="col-n"><div class="text-caption text-medium-emphasis">tabela</div>{{ money(l.listPrice, currency) }}</div>
            <div class="col-d">
              <v-text-field :model-value="vtDe(l)?.discountPct ?? +descontoDe(l).toFixed(1)" type="number" suffix="%" density="compact" hide-details variant="outlined" class="num-in"
                :disabled="!editavel" :error="l.negotiatedPrice + 1e-9 < l.floorPrice" @change="(e) => setVtDesconto(vtIdx(l), e.target.value)" />
            </div>
            <div v-if="!pricesHidden" class="col-n"><div class="text-caption text-medium-emphasis">preço</div><b>{{ money(l.negotiatedPrice, currency) }}</b></div>
            <div v-if="!pricesHidden" class="col-t">{{ money(l.negotiatedPrice * l.volume, currency) }}</div>
            <v-btn v-if="editavel" icon="mdi-close" size="x-small" variant="text" @click="removerVt(vtIdx(l))" />
            <div v-if="detalhes" class="det">
              piso {{ money(l.floorPrice, currency) }}<template v-if="seesCost"> · cliente {{ money(l.offerPrice, currency) }} · margem {{ l.margin ? pct(l.margin.marginPct, 1) : '—' }}</template>
            </div>
          </div>

          <div v-if="!temItens" class="vazio">
            <v-icon size="36" color="grey-lighten-1">mdi-cart-outline</v-icon>
            <div class="mt-1">Nenhum produto ainda. Busque acima{{ clienteNovo ? ' ou use o kit de entrada' : '' }}.</div>
          </div>
        </v-card>
      </v-col>

      <!-- RESUMO -->
      <v-col cols="12" lg="4">
        <div class="resumo">
          <v-card class="pa-5">
            <div class="text-subtitle-1 font-weight-bold mb-3">Resumo do pedido</div>
            <div class="lin"><span>{{ qtdItens }} produto{{ qtdItens === 1 ? '' : 's' }} · preço de tabela</span><span class="num">{{ money(totals.list, currency) }}</span></div>
            <div class="lin"><span>Descontos</span><span class="num text-success">− {{ money((totals.list || 0) - (totals.negotiated || 0), currency) }} ({{ num(descontoTotal, 1) }}%)</span></div>
            <v-divider class="my-2" />
            <div class="lin total"><span>Total</span><span class="num">{{ money(totals.negotiated, currency) }}</span></div>
            <div v-if="icms > 1" class="lin text-caption text-medium-emphasis"><span>com ICMS da UF</span><span class="num">{{ money((totals.negotiated || 0) * icms, currency) }}</span></div>
            <v-text-field
              v-if="editavel && temItens" :model-value="negotiatedTotal ?? ''" type="number" label="Fechar por um total" placeholder="opcional" persistent-placeholder
              density="compact" hide-details class="mt-3" prepend-inner-icon="mdi-calculator" @change="(e) => editarTotal(e.target.value)"
            />
            <div class="text-caption text-medium-emphasis mt-1" v-if="editavel && temItens">O desconto é distribuído entre os produtos, respeitando o piso de cada um.</div>

            <!-- margem -->
            <div v-if="margemPedido && sinal" class="margem mt-4" :class="`m-${margemPedido.status}`">
              <div class="d-flex align-center ga-2">
                <v-icon :color="sinal[1]">{{ sinal[2] }}</v-icon>
                <b>{{ sinal[0] }}</b>
                <v-spacer />
                <span v-if="seesCost && margemPedido.marginPct !== undefined" class="num">{{ pct(margemPedido.marginPct, 1) }}</span>
              </div>
              <div v-if="seesCost && margemPedido.marginPct !== undefined" class="text-caption">mínima {{ num(margemPedido.minPct, 0) }}% · ideal {{ num(margemPedido.idealPct, 0) }}%</div>
              <div v-if="margemPedido.room >= 1" class="text-body-2 mt-1">Ainda cabe até <b>{{ money(margemPedido.room * icms, currency) }}</b> de desconto.</div>
              <div v-if="margemPedido.status === 'ABAIXO'" class="text-body-2 mt-1">
                Para voltar:
                <span v-for="(sg, i) in margemPedido.suggestions" :key="sg.productId">{{ i ? ' ou ' : '' }}+{{ sg.addVolume }} {{ sg.productName }}</span>
                <span v-if="margemPedido.suggestions.length">, ou </span>reduza os descontos.
              </div>
              <div v-for="f in margemPedido.freeDiscount" :key="f.productId" class="text-body-2 mt-2 d-flex align-center ga-2">
                <v-icon size="small" color="primary">mdi-sale</v-icon>
                <span class="flex-grow-1">{{ f.productName }}: até {{ num(f.maxPct, 0) }}%<template v-if="f.recommendedPct < f.maxPct"> (sugerido {{ num(f.recommendedPct, 0) }}%)</template></span>
                <v-btn v-if="editavel" size="x-small" variant="tonal" @click="aplicarDescontoLivre(f)">Aplicar</v-btn>
              </div>
            </div>

            <v-alert v-if="fluxo?.corrigir?.length" type="warning" variant="tonal" density="compact" class="mt-4">
              <div class="font-weight-bold mb-1">Corrigir antes de fechar</div>
              <div v-for="(m, k) in fluxo.corrigir" :key="k" class="text-body-2">• {{ m }}</div>
            </v-alert>

            <!-- caminho até o pedido -->
            <div v-if="fluxo" class="fluxo mt-4">
              <div class="text-subtitle-2 font-weight-bold mb-2">Caminho até o pedido</div>
              <div v-for="(e, k) in fluxo.etapas" :key="e.key" class="etapa" :class="`e-${e.estado}`">
                <div class="trilho">
                  <v-icon :color="ICONE[e.estado][1]" size="20">{{ ICONE[e.estado][0] }}</v-icon>
                  <div v-if="k < fluxo.etapas.length - 1" class="linha-v" />
                </div>
                <div class="pb-3">
                  <div class="text-body-2 font-weight-medium">{{ e.titulo }}</div>
                  <div class="text-caption text-medium-emphasis">{{ e.detalhe }}</div>
                </div>
              </div>
              <div v-if="fluxo.precisaExcecao && fluxo.motivos.length" class="text-caption text-medium-emphasis mt-n1 mb-1">
                Por quê: {{ fluxo.motivos.join(' · ') }}
              </div>
            </div>

            <template v-if="editavel">
              <v-btn v-if="fluxo?.podeFechar && negotiationId && !alterado" block color="success" size="large" class="mt-3" prepend-icon="mdi-lock-check-outline" :loading="fechando" @click="fecharDialog = true">
                Fechar pedido
              </v-btn>
              <v-btn block :color="fluxo?.podeFechar && negotiationId && !alterado ? undefined : 'primary'" :variant="fluxo?.podeFechar && negotiationId && !alterado ? 'tonal' : 'flat'" size="large" class="mt-3"
                prepend-icon="mdi-content-save-outline" :loading="salvando" :disabled="!temItens || (!!negotiationId && !alterado)" @click="salvar()">
                {{ negotiationId ? (alterado ? 'Salvar alterações' : 'Salvo') : 'Salvar negociação' }}
              </v-btn>
              <v-btn v-if="fluxo?.precisaExcecao && fluxo.aprovador && !restricoes.noExtraAutonomy && status !== 'AGUARDANDO_AJUSTE'" block variant="tonal" color="warning" class="mt-2"
                prepend-icon="mdi-account-arrow-up-outline" :disabled="!negotiationId || alterado" @click="abrirExcecao">
                Pedir {{ num(fluxo.excecaoPct, 1) }}% a {{ fluxo.aprovador.name }}
              </v-btn>
              <div v-if="(fluxo?.precisaExcecao || fluxo?.podeFechar) && (!negotiationId || alterado)" class="text-caption text-medium-emphasis text-center mt-1">Salve para seguir.</div>
            </template>
            <v-alert v-else-if="status === 'ENVIADA'" type="success" variant="tonal" density="compact" class="mt-4" icon="mdi-lock-check-outline">
              Pedido fechado: preço travado e fora do recálculo noturno. Para mudar, use Duplicar.
            </v-alert>
            <v-alert v-else-if="status === 'AGUARDANDO_AJUSTE'" type="info" variant="tonal" density="compact" class="mt-4" icon="mdi-clock-outline">
              Aguardando a decisão da exceção. A negociação fica bloqueada até lá.
            </v-alert>
            <div class="text-caption text-medium-emphasis mt-3">
              {{ result.context.role?.name || 'Sem papel comercial' }} · {{ form.payment === 'A_VISTA' ? 'à vista' : `vence em ${data(form.dueDate)}` }}
              <template v-if="result.interestFactor && Math.abs(result.interestFactor - 1) > 1e-6"> · {{ result.timeComponent === 'antecipação' ? 'antecipação' : 'juros' }} {{ pct(Math.abs(result.interestFactor - 1) * 100, 1) }}</template>
            </div>
          </v-card>
        </div>
      </v-col>
    </v-row>
    <div v-else-if="cliente && !erro" class="text-center py-10"><v-progress-circular indeterminate color="primary" /></div>

    <v-dialog v-model="ajusteDialog.show" max-width="460">
      <v-card class="pa-4">
        <v-card-title>Pedir mais desconto</v-card-title>
        <v-card-text>
          <p class="text-body-2 mb-3">Vai para quem está acima de você. Se aprovado, você pode dar esse % a mais, e a negociação é recalculada. O teto da Matriz continua valendo.</p>
          <v-text-field v-model="ajusteDialog.pct" type="number" label="Desconto a mais" suffix="%" />
          <v-textarea v-model="ajusteDialog.justificativa" label="Por quê? (concorrência, volume, cliente estratégico…)" rows="3" variant="outlined" />
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="ajusteDialog.show = false">Cancelar</v-btn><v-btn color="primary" @click="pedirAjuste">Enviar pedido</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-dialog v-model="kitDialog.show" max-width="720" scrollable>
      <v-card class="pa-2">
        <v-card-title>Kit de entrada</v-card-title>
        <v-card-subtitle v-if="kitDialog.kit">
          {{ TIPOS[kitDialog.kit.storeType] }}, {{ PORTES[kitDialog.kit.porte] }}, região {{ kitDialog.kit.region }} · montado com {{ kitDialog.kit.similarClients }} clientes parecidos
        </v-card-subtitle>
        <v-card-text>
          <v-progress-linear v-if="kitDialog.carregando" indeterminate color="primary" />
          <v-alert v-else-if="!kitDialog.kit" type="info" variant="tonal">{{ kitDialog.motivo || 'Sem kit para este cliente.' }}</v-alert>
          <template v-else>
            <v-alert v-if="kitDialog.kit.assumed?.storeType || kitDialog.kit.assumed?.porte" type="warning" variant="tonal" density="compact" class="mb-3">
              Perfil do cliente incompleto: assumi {{ TIPOS[kitDialog.kit.storeType] }}, {{ PORTES[kitDialog.kit.porte] }}.
            </v-alert>
            <p class="text-body-2 mb-3">Primeiro pedido de loja nova: produtos no preço do perfil, sem desconto, e a massa com desconto forte para a marca entrar na loja.</p>
            <v-card v-for="o in kitDialog.kit.options" :key="o.name" variant="outlined" class="mb-2 pa-3">
              <div class="d-flex align-center">
                <div>
                  <b>{{ o.name }}</b>
                  <div class="text-caption text-medium-emphasis">{{ o.items.length }} produtos · massa com {{ num(o.massaDiscountPct, 0) }}% de desconto</div>
                </div>
                <v-spacer />
                <v-btn size="small" color="primary" variant="flat" :disabled="!o.lines?.lines?.length" @click="usarKit(o)">Usar este kit</v-btn>
              </div>
              <div class="text-caption mt-1">{{ o.items.map((i) => `${i.qty}× ${i.code}`).join(' · ') }}</div>
            </v-card>
          </template>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="kitDialog.show = false">Fechar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-dialog v-model="fecharDialog" max-width="460">
      <v-card class="pa-4">
        <v-card-title>Fechar pedido</v-card-title>
        <v-card-text class="text-body-2">
          O preço de {{ money(totals.negotiated, currency) }} fica travado: a negociação sai do recálculo noturno e não pode mais ser editada
          (para mudar, use Duplicar). Quando o ERP estiver ligado, é daqui que o pedido seguirá para ele.
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="fecharDialog = false">Cancelar</v-btn><v-btn color="success" variant="flat" :loading="fechando" @click="fecharPedido">Fechar pedido</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-dialog v-model="perdidaDialog.show" max-width="420">
      <v-card class="pa-4">
        <v-card-title>Marcar como perdida</v-card-title>
        <v-card-text><v-textarea v-model="perdidaDialog.motivo" label="O que aconteceu?" rows="3" variant="outlined" /></v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="perdidaDialog.show = false">Cancelar</v-btn><v-btn color="error" @click="marcarPerdida">Confirmar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="3500">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.passo { display: flex; align-items: center; font-size: 1.05rem; font-weight: 700; margin-bottom: 12px; }
.passo .n { width: 26px; height: 26px; border-radius: 50%; background: #004299; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 0.8rem; margin-right: 10px; }
.linha { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 10px 4px; border-bottom: 1px solid rgba(0, 0, 0, 0.06); }
.linha .prod { flex: 1 1 220px; min-width: 0; }
.linha .qtd { display: flex; align-items: center; width: 150px; }
.linha .col-n { width: 96px; text-align: right; font-variant-numeric: tabular-nums; font-size: 0.9rem; }
.linha .col-d { width: 100px; }
.linha .col-t { width: 110px; text-align: right; font-weight: 700; font-variant-numeric: tabular-nums; }
.linha .det { flex-basis: 100%; font-size: 0.75rem; color: rgba(0, 0, 0, 0.55); padding-left: 2px; }
.num-in :deep(input) { text-align: right; }
.vazio { padding: 28px; text-align: center; color: rgba(0, 0, 0, 0.5); border: 1px dashed rgba(0, 0, 0, 0.15); border-radius: 10px; }
.resumo { position: sticky; top: 130px; }
.etapa { display: flex; gap: 10px; }
.trilho { display: flex; flex-direction: column; align-items: center; }
.linha-v { width: 2px; flex: 1; background: rgba(0, 0, 0, 0.1); margin: 2px 0; min-height: 10px; }
.e-futuro, .e-pulado, .e-cancelado { opacity: 0.6; }
.lin { display: flex; justify-content: space-between; padding: 3px 0; }
.lin.total { font-size: 1.25rem; font-weight: 700; }
.margem { border-radius: 10px; padding: 12px 14px; }
.m-OK { background: #e9f6ee; }
.m-LIMITE { background: #fff4dc; }
.m-ABAIXO { background: #fde7e5; }
</style>
