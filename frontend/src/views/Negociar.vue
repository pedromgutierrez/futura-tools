<script setup>
// Tela de NEGOCIAÇÃO (Odin: Home → Configuração de manejo → Negociação → Resumo).
// Toda edição chama o simulador do servidor (POST /api/pricing/simulate); a tela só desenha.
// Spec v2 §6: o preço negociado começa na LISTA; o vendedor desce até o piso dele (preço oferta
// menos a autonomia do papel e a exceção aprovada), item a item ou pelo total.
import { ref, reactive, computed, watch, onMounted } from 'vue'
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
  form.culture = cultures.value[0] || null
  aplicarDefaults()
}

function aplicarDefaults() {
  form.area = usaCultura.value ? manejo.value?.areas?.[form.season]?.[form.culture] ?? null : null
  const of = ofertasDisponiveis.value.find((o) => o.enabled)
  form.offerId = of ? of.id : null
  form.priceListId = of?.priceListId || (manejo.value?.priceLists || []).find((l) => l.season === form.season)?.id || null
  form.dueDate = term.value?.interestStartDate || null
  form.channel = manejo.value?.client?.channel || manejo.value?.channels?.[0]?.code || null
  Object.keys(volumes).forEach((k) => delete volumes[k])
  Object.keys(precos).forEach((k) => delete precos[k])
  negotiatedTotal.value = null
}

// ── simulação
function requisicao() {
  return {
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
let tProd
watch(produtoBusca, (q) => {
  clearTimeout(tProd)
  tProd = setTimeout(async () => {
    produtos.value = (await api.get('/api/products', { params: { q } })).data
  }, 250)
})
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
  vt.value.splice(i, 1)
  simular()
}

// ── ações
async function salvar() {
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
    snack.value = { show: true, text: `Negociação #${r.id} salva.`, color: 'success' }
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    salvando.value = false
  }
}
async function pedirAjuste() {
  try {
    await api.post(`/api/negotiations/${negotiationId.value}/excecao`, { pct: +ajusteDialog.value.pct, justificativa: ajusteDialog.value.justificativa })
    status.value = 'AGUARDANDO_AJUSTE'
    ajusteDialog.value.show = false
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
  carregando.value = false
  simular()
}
onMounted(async () => {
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
})

const statusChip = computed(() => STATUS_NEGOCIACAO[status.value] || [status.value, 'grey'])
const unitOf = (i) => i.unit || ''
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4">
      <div class="text-h5 font-weight-bold">{{ negotiationId ? `Negociação #${negotiationId}` : 'Nova negociação' }}</div>
      <v-chip v-if="negotiationId" class="ml-3" :color="statusChip[1]" variant="tonal">{{ statusChip[0] }}</v-chip>
      <v-progress-circular v-if="calculando" indeterminate size="20" width="2" color="primary" class="ml-3" />
      <v-spacer />
      <template v-if="negotiationId">
        <v-btn variant="text" prepend-icon="mdi-content-copy" @click="duplicar">Duplicar</v-btn>
        <v-btn v-if="editavel" variant="text" color="error" prepend-icon="mdi-close-circle-outline" @click="perdidaDialog.show = true">Perdida</v-btn>
        <v-btn v-if="editavel && !restricoes.noExtraAutonomy" variant="tonal" color="warning" prepend-icon="mdi-account-arrow-up-outline" class="ml-2" @click="ajusteDialog.show = true">Pedir exceção</v-btn>
      </template>
    </div>

    <!-- CONFIGURAÇÃO DE MANEJO -->
    <v-card class="pa-5 mb-4">
      <v-row dense>
        <v-col cols="12" md="4">
          <v-autocomplete
            v-model="cliente" v-model:search="clienteBusca" :items="clientes" item-title="name" return-object
            label="Cliente" prepend-inner-icon="mdi-account-search-outline" variant="outlined" rounded="lg"
            :disabled="!!negotiationId" no-filter hide-details @update:model-value="(c) => { escolherCliente(c); simular() }"
          >
            <template #item="{ props, item }">
              <v-list-item v-bind="props" :subtitle="[item.raw.segment || 'sem segmento', item.raw.regional, item.raw.city, item.raw.state].filter(Boolean).join(' · ')" />
            </template>
            <template v-if="cliente?.id" #append-inner>
              <v-btn icon="mdi-card-account-details-outline" size="small" variant="text" title="Ficha do cliente" :to="{ name: 'ficha', params: { id: cliente.id } }" @mousedown.stop @click.stop />
            </template>
          </v-autocomplete>
        </v-col>
        <template v-if="manejo">
          <v-col cols="6" md="2">
            <v-select v-model="form.season" :items="seasons" :label="rotuloPeriodo" variant="outlined" rounded="lg" hide-details :disabled="!!negotiationId" />
          </v-col>
          <template v-if="usaCultura">
            <v-col cols="6" md="2">
              <v-select v-model="form.culture" :items="cultures" label="Cultura" variant="outlined" rounded="lg" hide-details :disabled="!!negotiationId" />
            </v-col>
            <v-col cols="6" md="2">
              <v-text-field v-model="form.area" label="Área (ha)" type="number" hide-details :disabled="!editavel" />
            </v-col>
          </template>
          <v-col v-else cols="6" md="4" class="d-flex align-center">
            <div>
              <div class="text-caption text-medium-emphasis">Volume 12 meses</div>
              <div class="text-body-2">{{ manejo.client.volume12m != null ? `${Math.round(manejo.client.volume12m).toLocaleString('pt-BR')} galões` : '—' }}
                <span class="text-caption text-medium-emphasis">· {{ [manejo.client.city, manejo.client.state].filter(Boolean).join(' / ') }}</span></div>
            </div>
          </v-col>
          <v-col cols="6" md="2" class="d-flex align-center">
            <div>
              <div class="text-caption text-medium-emphasis">Segmento do cliente</div>
              <v-chip color="primary" variant="flat" size="small">{{ manejo.client.segment || '—' }}</v-chip>
              <span class="text-caption text-medium-emphasis ml-1">{{ manejo.client.segmentSource === 'CRM' ? (manejo.segmentationBasis === 'VOLUME' ? 'pelo volume' : 'via CRM') : 'manual' }}</span>
            </div>
          </v-col>

          <v-col cols="12" md="3">
            <v-select
              v-model="form.offerId" label="Oferta" variant="outlined" rounded="lg" hide-details :disabled="!!negotiationId"
              :items="[{ title: 'Venda transacional — sem oferta', value: null }, ...ofertasDisponiveis.map((o) => ({ title: o.name, value: o.id, props: { disabled: !o.enabled, subtitle: o.disabledReason || `vigência até ${data(o.validTo)}` } }))]"
            />
          </v-col>
          <v-col cols="12" md="3">
            <v-select v-model="form.priceListId" :items="(manejo.priceLists || []).filter((l) => l.season === form.season)" item-title="name" item-value="id" label="Lista de preços" variant="outlined" rounded="lg" hide-details :disabled="!editavel" />
          </v-col>
          <v-col cols="6" md="2">
            <v-select v-model="form.payment" :items="PAGAMENTOS" label="Modalidade" variant="outlined" rounded="lg" hide-details :disabled="!editavel" />
          </v-col>
          <v-col cols="6" md="2">
            <v-text-field v-model="form.dueDate" type="date" label="Vencimento" hide-details :disabled="!editavel" :hint="term?.maxDueDate ? `máx. ${data(term.maxDueDate)}` : ''" />
          </v-col>
          <v-col cols="12" md="2">
            <v-select v-model="form.channel" :items="canais" label="Canal de venda" variant="outlined" rounded="lg" hide-details :disabled="!editavel" />
          </v-col>
        </template>
      </v-row>
    </v-card>

    <v-alert v-if="erro" type="error" variant="tonal" class="mb-4">{{ erro }}</v-alert>

    <template v-if="result">
      <div v-if="result.offer" class="text-body-2 text-medium-emphasis mb-2">
        <v-icon size="small">mdi-information-outline</v-icon>
        Preços atualizados conforme lista vigente · {{ result.timeComponent === 'antecipação' ? 'antecipação' : 'juros' }} do período {{ pct(Math.abs(result.interestFactor - 1) * 100) }}
        · {{ result.context.offer?.name }} (vigência até {{ data(result.context.offer?.validTo) }})
      </div>
      <div class="d-flex flex-wrap ga-2 mb-3 align-center">
        <v-chip size="small" variant="tonal" prepend-icon="mdi-account-tie-outline">
          {{ result.context.role?.name || 'sem papel comercial' }} · autonomia {{ result.context.autonomyMode === 'TETO' ? 'teto por papel' : 'em cascata' }}
        </v-chip>
        <v-chip v-if="result.context.exceptionPct > 0" size="small" color="warning" variant="tonal" prepend-icon="mdi-check-decagram-outline">Exceção aprovada {{ pct(result.context.exceptionPct) }}</v-chip>
        <v-chip v-if="indicePreco" size="small" variant="tonal" :color="indicePreco.matched ? 'primary' : undefined" prepend-icon="mdi-store-outline"
          :title="indicePreco.matched ? 'Preço normal do perfil do cliente (desconto por tamanho que já damos hoje)' : 'Cliente sem tipo de loja/porte: preço de referência'">
          {{ indicePreco.matched ? `Preço do perfil ${indicePreco.key} · índice ${num(indicePreco.factor, 3)}` : 'Preço de referência (perfil não identificado)' }}
        </v-chip>
        <v-chip v-if="icms > 1" size="small" variant="tonal" prepend-icon="mdi-receipt-text-outline">Preços sem ICMS · fator {{ num(icms, 3) }} na UF</v-chip>
        <v-chip v-if="restricoes.noExtraAutonomy" size="small" color="error" variant="tonal">Oferta sem autonomia adicional</v-chip>
        <v-chip v-if="pricesHidden" size="small" variant="tonal">Preços unitários ocultos nesta oferta</v-chip>
        <v-chip v-for="gr in gruposOferta" :key="gr.code" size="small" :color="gr.progress >= 1 ? 'success' : gr.progress > 0 ? 'primary' : undefined" variant="outlined"
          :title="`share ${num(gr.sharePct, 1)}% · gatilho ${num(gr.msTriggerPct, 1)}% → objetivo ${num(gr.msObjectivePct, 1)}%`">
          {{ gr.name }} · {{ num(gr.sharePct, 0) }}% <span class="text-medium-emphasis ml-1">({{ num(gr.progress * 100, 0) }}% do caminho)</span>
        </v-chip>
      </div>

      <!-- LISTA DE PRODUTOS DA OFERTA, por segmento -->
      <v-card v-for="g in grupos" :key="g.segment" class="mb-4">
        <div class="px-4 py-3 d-flex align-center" style="background:#dfeaf7">
          <span class="font-weight-bold">{{ g.segment }}</span>
          <v-chip v-if="g.items.some((i) => i.volumeMin > 0)" size="x-small" color="primary" variant="flat" class="ml-2">Obrigatório</v-chip>
        </div>
        <v-table density="compact" class="zeus-grid">
          <thead>
            <tr>
              <th style="min-width:240px">Produto</th><th class="text-right">{{ usaCultura ? 'Dose' : 'Meta (emb.)' }}</th><th class="text-right">{{ usaCultura ? 'Vol. sugerido' : 'Vol. meta' }}</th><th class="text-right">{{ usaCultura ? 'Vol. potencial' : 'Vol. máximo' }}</th>
              <th class="text-right" style="min-width:140px">Vol. negociação</th><th class="text-right">{{ usaCultura ? 'MS% produtor' : '% da meta' }}</th><th class="text-right">{{ usaCultura ? 'MS% objetivo' : 'Objetivo % meta' }}</th>
              <th class="text-right">Desc. oferta</th>
              <template v-if="!pricesHidden">
                <th class="text-right">Preço lista</th><th v-if="seesCost" class="text-right">Preço cliente</th>
                <th class="text-right">Preço oferta</th><th class="text-right">Seu piso</th><th class="text-right" style="min-width:140px">Preço negociado</th>
              </template>
              <th v-if="seesCost" class="text-right">Margem</th><th v-if="!pricesHidden" class="text-right">Total</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="i in g.items" :key="i.code">
              <td>
                <v-icon v-if="i.locomotive" size="small" color="amber">mdi-star</v-icon>
                {{ i.productName }}
                <div class="text-caption text-medium-emphasis">{{ i.code }} · emb. {{ num(i.packageMultiple, 0) }} {{ unitOf(i) }}</div>
              </td>
              <td class="num">{{ num(i.dose, usaCultura ? 3 : 0) }}</td>
              <td class="num">{{ num(i.volumeSuggested, 0) }}</td>
              <td class="num">{{ num(i.volumePotential, 0) }}</td>
              <td class="num">
                <v-text-field
                  :model-value="i.volumeFinal" type="number" density="compact" hide-details variant="outlined"
                  :step="i.packageMultiple" :disabled="!editavel" class="zeus-vol" @change="(e) => setVolume(i.code, e.target.value)"
                />
              </td>
              <td class="num">
                <v-chip size="small" :color="i.sharePct + 1e-9 >= i.msObjectivePct ? 'success' : i.sharePct + 1e-9 >= i.msTriggerPct ? 'primary' : 'warning'" variant="tonal">{{ pct(i.sharePct, 1) }}</v-chip>
              </td>
              <td class="num">{{ pct(i.msObjectivePct, 0) }}<div class="text-caption text-medium-emphasis">gatilho {{ num(i.msTriggerPct, 0) }}</div></td>
              <td class="num" :title="contribTxt(i)" style="cursor:help">
                {{ pct(i.discountPct) }}
                <div v-if="i.maxDiscountPct > 0" class="text-caption text-medium-emphasis">máx {{ num(i.maxDiscountPct, 1) }}</div>
                <v-chip v-if="i.cappedByMatrixMax" size="x-small" color="warning" variant="tonal" title="Limitado pelo ajuste máximo da matriz">teto</v-chip>
              </td>
              <template v-if="!pricesHidden">
                <td class="num">{{ money(i.listPriceAtDue, currency) }}</td>
                <td v-if="seesCost" class="num">{{ money(i.clientPrice, currency) }}</td>
                <td class="num">{{ money(i.offerPrice, currency) }}</td>
                <td class="num" :title="i.floorLimitedBy ? `Limitado pelo ${LIMITE[i.floorLimitedBy]}` : `autonomia ${num(i.autonomyPct, 2)}%` + (i.exceptionPct ? ` + exceção ${num(i.exceptionPct, 2)}%` : '')">
                  {{ money(i.floorPrice, currency) }}
                  <v-icon v-if="i.floorLimitedBy" size="x-small" color="warning">mdi-arrow-collapse-down</v-icon>
                </td>
                <td class="num">
                  <v-text-field
                    :model-value="i.line ? +i.line.negotiatedPrice.toFixed(4) : ''" type="number" density="compact" hide-details variant="outlined"
                    :disabled="!editavel || !i.line" class="zeus-vol" :error="!!i.line && i.line.negotiatedPrice + 1e-9 < i.line.floorPrice"
                    @change="(e) => setPreco(i.code, e.target.value)"
                  />
                </td>
              </template>
              <td v-if="seesCost" class="num">{{ i.line?.margin ? pct(i.line.margin.marginPct) : '—' }}</td>
              <td v-if="!pricesHidden" class="num">{{ money((i.line?.negotiatedPrice ?? 0) * (i.line?.volume ?? 0), currency) }}</td>
            </tr>
          </tbody>
        </v-table>
      </v-card>

      <!-- VENDA TRANSACIONAL -->
      <v-card class="mb-4">
        <div class="px-4 py-3 d-flex align-center" style="background:#eef2f6">
          <span class="font-weight-bold">Venda transacional</span>
          <v-chip size="x-small" class="ml-2" variant="outlined">VT · sem benefício de oferta</v-chip>
          <v-btn v-if="editavel && cliente" size="small" variant="tonal" color="primary" class="ml-3" prepend-icon="mdi-package-variant-plus" @click="abrirKits">Kit de entrada</v-btn>
          <v-spacer />
          <v-autocomplete
            v-if="editavel" v-model:search="produtoBusca" :items="produtos" item-title="name" return-object no-filter
            placeholder="Buscar produto (nome ou código)" density="compact" variant="outlined" rounded="lg" hide-details
            prepend-inner-icon="mdi-magnify" style="max-width:420px" :model-value="null" @update:model-value="adicionarVt"
          />
        </div>
        <v-table v-if="linhasVt.length" density="compact" class="zeus-grid">
          <thead>
            <tr><th>Produto</th><th class="text-right" style="min-width:120px">Volume</th><th class="text-right">Preço lista</th><th class="text-right">Preço cliente</th><th class="text-right">Seu piso</th><th class="text-right" style="min-width:110px">Desc. %</th><th class="text-right" style="min-width:150px">Preço negociado</th><th v-if="seesCost" class="text-right">Margem</th><th class="text-right">Total</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="(l, k) in linhasVt" :key="l.productId">
              <td>{{ l.productName }} <span class="text-caption text-medium-emphasis">· emb. {{ num(l.packageMultiple, 0) }}</span></td>
              <td><v-text-field v-model="vt[k].volume" type="number" density="compact" hide-details variant="outlined" :disabled="!editavel" @update:model-value="simular" /></td>
              <td class="num">{{ money(l.listPrice, currency) }}</td>
              <td class="num">{{ money(l.offerPrice, currency) }}</td>
              <td class="num">
                {{ money(l.floorPrice, currency) }}
                <v-icon v-if="l.floorLimitedBy === 'DESCONTO_LIVRE'" size="x-small" color="primary" :title="`Desconto livre até ${num(l.freeDiscountMaxPct, 0)}%: quem segura é a margem do pedido`">mdi-sale</v-icon>
              </td>
              <td><v-text-field :model-value="vt[k].discountPct ?? ''" type="number" density="compact" hide-details variant="outlined" :placeholder="num(l.discountPct, 1)" :disabled="!editavel" @change="(e) => setVtDesconto(k, e.target.value)" /></td>
              <td><v-text-field :model-value="vt[k].negotiatedPrice ?? ''" type="number" density="compact" hide-details variant="outlined" :placeholder="num(l.negotiatedPrice)" :disabled="!editavel" @change="(e) => setVtPreco(k, e.target.value)" /></td>
              <td v-if="seesCost" class="num">{{ l.margin ? pct(l.margin.marginPct) : '—' }}</td>
              <td class="num">{{ money(l.negotiatedPrice * l.volume, currency) }}</td>
              <td><v-btn v-if="editavel" icon="mdi-delete-outline" size="small" variant="text" @click="removerVt(k)" /></td>
            </tr>
          </tbody>
        </v-table>
        <div v-else class="pa-4 text-medium-emphasis text-body-2">Inclua produtos fora da oferta (sem limite de volume; o preço parte da lista e desce até o preço cliente menos a sua autonomia).</div>
      </v-card>

      <!-- MARGEM DO PEDIDO (Futura) -->
      <v-card v-if="margemPedido && sinal" class="mb-4 pa-4" variant="outlined" :color="sinal[1]">
        <div class="d-flex align-center flex-wrap ga-3">
          <v-icon :color="sinal[1]">{{ sinal[2] }}</v-icon>
          <span class="font-weight-bold">{{ sinal[0] }}</span>
          <span v-if="seesCost && margemPedido.marginPct !== undefined" class="text-body-2">· margem de contribuição {{ pct(margemPedido.marginPct) }} (mínima {{ num(margemPedido.minPct, 0) }}%, ideal {{ num(margemPedido.idealPct, 0) }}%)</span>
          <v-spacer />
          <span class="text-body-2">Pedido com ICMS: <b>{{ money((totals.negotiated || 0) * icms, currency) }}</b></span>
        </div>
        <div v-if="margemPedido.room >= 1" class="text-body-2 mt-2">Folga: ainda cabe até {{ money(margemPedido.room * icms, currency) }} de desconto neste pedido (com ICMS).</div>
        <div v-if="margemPedido.status === 'ABAIXO'" class="text-body-2 mt-2">
          Para voltar à margem:
          <span v-for="(sg, i) in margemPedido.suggestions" :key="sg.productId">{{ i ? ' ou ' : ' ' }}+ {{ sg.addVolume }} de {{ sg.productName }}</span>
          <span v-if="margemPedido.suggestions.length"> — </span>ou reduza os descontos.
        </div>
        <div v-for="f in margemPedido.freeDiscount" :key="f.productId" class="text-body-2 mt-2 d-flex align-center ga-2">
          <v-icon size="small" color="primary">mdi-sale</v-icon>
          Com este pedido, {{ f.productName }} pode ter até {{ num(f.maxPct, 0) }}% de desconto<template v-if="f.recommendedPct < f.maxPct"> (recomendado {{ num(f.recommendedPct, 0) }}%)</template>.
          <v-btn v-if="editavel" size="x-small" variant="tonal" @click="aplicarDescontoLivre(f)">Aplicar</v-btn>
        </div>
        <div v-if="margemPedido.withoutCost?.length" class="text-caption text-medium-emphasis mt-2">Sem custo cadastrado (fora da conta): {{ margemPedido.withoutCost.join(', ') }}</div>
      </v-card>

      <!-- VALIDAÇÕES -->
      <v-alert v-if="issues.length" type="warning" variant="tonal" class="mb-4" title="Antes de enviar">
        <div v-for="(i, k) in issues" :key="k">• {{ i.message }}</div>
      </v-alert>
      <div style="height:110px" />

      <!-- RODAPÉ DE TOTAIS -->
      <v-footer app color="surface" elevation="8" class="px-6 py-3 zeus-footer">
        <div class="d-flex align-center flex-wrap ga-6 w-100">
          <div><div class="text-caption text-medium-emphasis">Total lista</div><div class="num">{{ money(totals.list, currency) }}</div></div>
          <div v-if="seesCost"><div class="text-caption text-medium-emphasis">Total cliente</div><div class="num">{{ money(totals.client, currency) }}</div></div>
          <div><div class="text-caption text-medium-emphasis">Total oferta</div><div class="num">{{ money(totals.offer, currency) }}</div></div>
          <div><div class="text-caption text-medium-emphasis">Piso do seu papel</div><div class="num">{{ money(totals.floor, currency) }}</div></div>
          <div style="width:200px">
            <v-text-field
              :model-value="negotiatedTotal ?? (totals.negotiated ? +totals.negotiated.toFixed(2) : '')" type="number" label="Preço negociado total"
              density="compact" hide-details variant="outlined" :disabled="!editavel" @change="(e) => editarTotal(e.target.value)"
            />
          </div>
          <div v-if="seesCost"><div class="text-caption text-medium-emphasis">Margem total</div><div class="num">{{ money(totals.marginValue, currency) }} · {{ pct(totals.marginPct) }}</div></div>
          <div><div class="text-caption text-medium-emphasis">Ajuste sobre a lista</div><div class="num">{{ money(totals.adjustmentValue, currency) }} · {{ pct(totals.adjustmentPct) }}</div></div>
          <div v-if="sinal"><div class="text-caption text-medium-emphasis">Margem do pedido</div><v-chip size="small" :color="sinal[1]" variant="flat">● {{ sinal[0] }}</v-chip></div>
          <v-spacer />
          <v-btn color="primary" size="large" prepend-icon="mdi-content-save-outline" :loading="salvando" :disabled="!editavel || !cliente" @click="salvar">Salvar negociação</v-btn>
        </div>
      </v-footer>
    </template>

    <v-dialog v-model="ajusteDialog.show" max-width="460">
      <v-card class="pa-4">
        <v-card-title>Pedir exceção</v-card-title>
        <v-card-text>
          <p class="text-body-2 mb-3">
            O pedido vai para quem está acima de você na hierarquia. Aprovada, a exceção desce o seu piso nesse percentual
            (abaixo da sua autonomia) e a negociação é recalculada. O teto da matriz continua valendo.
          </p>
          <v-text-field v-model="ajusteDialog.pct" type="number" label="Exceção solicitada (%)" />
          <v-textarea v-model="ajusteDialog.justificativa" label="Justificativa" rows="3" variant="outlined" />
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="ajusteDialog.show = false">Cancelar</v-btn><v-btn color="primary" @click="pedirAjuste">Enviar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-dialog v-model="kitDialog.show" max-width="720" scrollable>
      <v-card class="pa-2">
        <v-card-title>Kit de entrada</v-card-title>
        <v-card-subtitle v-if="kitDialog.kit">
          {{ TIPOS[kitDialog.kit.storeType] }}, {{ PORTES[kitDialog.kit.porte] }}, região {{ kitDialog.kit.region }} · montado com {{ kitDialog.kit.similarClients }} clientes parecidos ({{ kitDialog.kit.basis }})
        </v-card-subtitle>
        <v-card-text>
          <v-progress-linear v-if="kitDialog.carregando" indeterminate color="primary" />
          <v-alert v-else-if="!kitDialog.kit" type="info" variant="tonal">{{ kitDialog.motivo || 'Sem kit para este cliente.' }}</v-alert>
          <template v-else>
            <v-alert v-if="kitDialog.kit.assumed?.storeType || kitDialog.kit.assumed?.porte" type="warning" variant="tonal" density="compact" class="mb-3">
              Perfil do cliente incompleto: assumi {{ TIPOS[kitDialog.kit.storeType] }}, {{ PORTES[kitDialog.kit.porte] }}.
            </v-alert>
            <p class="text-body-2 mb-3">
              Os produtos normais vão no preço do perfil, sem desconto (cliente novo: depois não dá para subir o preço). A massa entra com desconto forte para a
              marca chegar à loja, e o resto do pedido paga a diferença. A margem do pedido aparece depois de carregar.
            </p>
            <v-card v-for="o in kitDialog.kit.options" :key="o.name" variant="outlined" class="mb-2 pa-3">
              <div class="d-flex align-center">
                <b>{{ o.name }}</b>
                <span class="text-caption text-medium-emphasis ml-2">{{ o.items.length }} produtos · massa com {{ num(o.massaDiscountPct, 0) }}% (até {{ num(o.massaMaxDiscountPct, 0) }}%) · 1 balde a cada {{ o.latexPerBalde }} lata(s) de látex</span>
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
    <v-dialog v-model="perdidaDialog.show" max-width="420">
      <v-card class="pa-4">
        <v-card-title>Marcar como perdida</v-card-title>
        <v-card-text><v-textarea v-model="perdidaDialog.motivo" label="Motivo" rows="3" variant="outlined" /></v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="perdidaDialog.show = false">Cancelar</v-btn><v-btn color="error" @click="marcarPerdida">Confirmar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="3500">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.zeus-grid th { font-size: 0.75rem !important; color: #616161 !important; white-space: nowrap; }
.zeus-vol :deep(input) { text-align: right; }
.zeus-footer { border-top: 1px solid rgba(0, 0, 0, 0.06); }
</style>
