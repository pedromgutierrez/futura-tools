<script setup>
// Tela de NEGOCIAÇÃO (Odin: Home → Configuração de manejo → Negociação → Resumo).
// Toda edição chama o simulador do servidor (POST /api/pricing/simulate); a tela só desenha.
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
  mode: 'COLETIVO',
  area: null,
})
const volumes = reactive({}) // slot -> volume
const vt = ref([]) // [{productId, name, volume, negotiatedPrice}]
const negotiatedTotal = ref(null)
const result = ref(null)
const erro = ref('')
const calculando = ref(false)
const salvando = ref(false)
const snack = ref({ show: false, text: '', color: 'success' })
const ajusteDialog = ref({ show: false, pct: 2, justificativa: '' })
const perdidaDialog = ref({ show: false, motivo: '' })
const produtoBusca = ref('')
const produtos = ref([])

const editavel = computed(() => status.value === 'EM_NEGOCIACAO')
const seesCost = computed(() => manejo.value?.seesCost ?? auth.isPricing)
const currency = computed(() => result.value?.context?.priceList?.currency || 'BRL')

const seasons = computed(() => Object.keys(manejo.value?.areas || {}))
const cultures = computed(() => Object.keys(manejo.value?.areas?.[form.season] || {}))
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
  form.area = manejo.value?.areas?.[form.season]?.[form.culture] ?? null
  const of = ofertasDisponiveis.value.find((o) => o.enabled)
  form.offerId = of ? of.id : null
  form.priceListId = of?.priceListId || (manejo.value?.priceLists || []).find((l) => l.season === form.season)?.id || null
  form.dueDate = term.value?.interestStartDate || null
  Object.keys(volumes).forEach((k) => delete volumes[k])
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
    mode: form.mode,
    areaByCulture: form.area !== null && form.area !== '' ? { [form.culture]: +form.area } : undefined,
    items: Object.entries(volumes).map(([slot, volume]) => ({ slot, volume: +volume })),
    transactional: vt.value.map((v) => ({
      productId: v.productId,
      volume: +v.volume || 0,
      ...(v.negotiatedPrice ? { negotiatedPrice: +v.negotiatedPrice } : {}),
    })),
    negotiatedTotal: negotiatedTotal.value ? +negotiatedTotal.value : null,
  }
}

let tSim
function simular() {
  clearTimeout(tSim)
  tSim = setTimeout(async () => {
    if (!cliente.value || !form.season || !form.culture || !form.dueDate) return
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
watch(() => [form.offerId, form.priceListId, form.payment, form.dueDate, form.mode, form.area], simular)
watch(() => [form.season, form.culture], () => { if (cliente.value && !carregando.value) { aplicarDefaults(); simular() } })

// ── linhas da tela
const linhasOferta = computed(() => {
  const items = result.value?.offer?.items || []
  const lines = Object.fromEntries((result.value?.lines || []).filter((l) => l.kind === 'OFERTA').map((l) => [l.slot, l]))
  return items.filter((i) => i.productId).map((i) => ({ ...i, line: lines[i.slot] }))
})
const grupos = computed(() => {
  const g = {}
  for (const l of linhasOferta.value) {
    const s = l.portfolioSegment || 'DEFENSIVOS'
    ;(g[s] ||= []).push(l)
  }
  return SEGMENT_ORDER.filter((s) => g[s]).map((s) => ({ segment: s, items: g[s] }))
})
const linhasVt = computed(() => (result.value?.lines || []).filter((l) => l.kind === 'VT'))
const totals = computed(() => result.value?.totals || {})
const issues = computed(() => result.value?.issues || [])

function setVolume(slot, v) {
  volumes[slot] = v === '' ? 0 : +v
  negotiatedTotal.value = null
  simular()
}
function editarTotal(v) {
  negotiatedTotal.value = v
  simular()
}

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
  vt.value.push({ productId: String(p.id), name: p.name, volume: p.packageMultiple || 1, negotiatedPrice: null })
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
    await api.post(`/api/negotiations/${negotiationId.value}/ajuste-coletivo`, { pct: +ajusteDialog.value.pct, justificativa: ajusteDialog.value.justificativa })
    status.value = 'AGUARDANDO_AJUSTE'
    ajusteDialog.value.show = false
    snack.value = { show: true, text: 'Pedido de ajuste enviado à alçada.', color: 'success' }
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
    payment: req.payment, dueDate: req.dueDate, mode: req.mode || 'COLETIVO',
    area: manejo.value?.areas?.[req.season]?.[req.culture] ?? null,
  })
  Object.keys(volumes).forEach((k) => delete volumes[k])
  for (const i of req.items || []) if (i.volume !== undefined) volumes[i.slot] = i.volume
  vt.value = (req.transactional || []).map((t) => ({ ...t, name: t.productId }))
  negotiatedTotal.value = req.negotiatedTotal ?? null
  carregando.value = false
  simular()
}
onMounted(async () => {
  clientes.value = (await api.get('/api/clients')).data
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
        <v-btn v-if="editavel && form.mode === 'COLETIVO'" variant="tonal" color="warning" prepend-icon="mdi-account-arrow-up-outline" class="ml-2" @click="ajusteDialog.show = true">Pedir ajuste coletivo</v-btn>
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
              <v-list-item v-bind="props" :subtitle="`${item.raw.segment || 'sem segmento'} · ${item.raw.regional || ''}`" />
            </template>
          </v-autocomplete>
        </v-col>
        <template v-if="manejo">
          <v-col cols="6" md="2">
            <v-select v-model="form.season" :items="seasons" label="Safra" variant="outlined" rounded="lg" hide-details :disabled="!!negotiationId" />
          </v-col>
          <v-col cols="6" md="2">
            <v-select v-model="form.culture" :items="cultures" label="Cultura" variant="outlined" rounded="lg" hide-details :disabled="!!negotiationId" />
          </v-col>
          <v-col cols="6" md="2">
            <v-text-field v-model="form.area" label="Área (ha)" type="number" hide-details :disabled="!editavel" />
          </v-col>
          <v-col cols="6" md="2" class="d-flex align-center">
            <div>
              <div class="text-caption text-medium-emphasis">Segmento do cliente</div>
              <v-chip color="primary" variant="flat" size="small">{{ manejo.client.segment || '—' }}</v-chip>
              <span class="text-caption text-medium-emphasis ml-1">{{ manejo.client.segmentSource === 'CRM' ? 'via CRM' : 'manual' }}</span>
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
            <v-select v-model="form.mode" :items="[{ title: 'Coletivo', value: 'COLETIVO' }, { title: 'Individual', value: 'INDIVIDUAL' }]" label="Ajuste" variant="outlined" rounded="lg" hide-details :disabled="!editavel" />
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

      <!-- LISTA DE PRODUTOS DA OFERTA, por segmento -->
      <v-card v-for="g in grupos" :key="g.segment" class="mb-4">
        <div class="px-4 py-3 d-flex align-center" style="background:#dfeaf7">
          <span class="font-weight-bold">{{ g.segment }}</span>
          <v-chip v-if="g.items.some((i) => i.volumeMin > 0)" size="x-small" color="primary" variant="flat" class="ml-2">Obrigatório</v-chip>
        </div>
        <v-table density="compact" class="zeus-grid">
          <thead>
            <tr>
              <th style="min-width:240px">Produto</th><th class="text-right">Dose</th><th class="text-right">Vol. sugerido</th><th class="text-right">Vol. potencial</th>
              <th class="text-right" style="min-width:140px">Vol. negociação</th><th class="text-right">MS% produtor</th><th class="text-right">MS% objetivo</th>
              <th class="text-right">Desc. oferta</th>
              <th v-if="seesCost" class="text-right">Preço lista</th><th v-if="seesCost" class="text-right">Preço cliente</th>
              <th class="text-right">Preço oferta</th><th class="text-right">Preço negociado</th>
              <th v-if="seesCost" class="text-right">Margem</th><th class="text-right">Total</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="i in g.items" :key="i.slot">
              <td>
                <v-icon v-if="i.locomotive" size="small" color="amber">mdi-star</v-icon>
                {{ i.productName }}
                <div class="text-caption text-medium-emphasis">{{ i.slot }} · emb. {{ num(i.packageMultiple, 0) }} {{ unitOf(i) }}</div>
              </td>
              <td class="num">{{ num(i.dose, 3) }}</td>
              <td class="num">{{ num(i.volumeSuggested, 0) }}</td>
              <td class="num">{{ num(i.volumePotential, 0) }}</td>
              <td class="num">
                <v-text-field
                  :model-value="i.volumeFinal" type="number" density="compact" hide-details variant="outlined"
                  :step="i.packageMultiple" :disabled="!editavel" class="zeus-vol" @change="(e) => setVolume(i.slot, e.target.value)"
                />
              </td>
              <td class="num">
                <v-chip size="small" :color="i.msRealPct >= i.msObjectivePct ? 'success' : 'warning'" variant="tonal">{{ pct(i.msRealPct, 1) }}</v-chip>
              </td>
              <td class="num">{{ pct(i.msObjectivePct, 0) }}</td>
              <td class="num">{{ pct(i.offerDiscountPct) }}</td>
              <td v-if="seesCost" class="num">{{ money(i.listPriceAtDue, currency) }}</td>
              <td v-if="seesCost" class="num">{{ money(i.calculatedUnitPrice, currency) }}</td>
              <td class="num">{{ money(i.offerPrice, currency) }}</td>
              <td class="num font-weight-bold">{{ money(i.line?.negotiatedPrice ?? i.offerPrice, currency) }}</td>
              <td v-if="seesCost" class="num">{{ i.line?.margin ? pct(i.line.margin.marginPct) : '—' }}</td>
              <td class="num">{{ money((i.line?.negotiatedPrice ?? 0) * (i.line?.volume ?? 0), currency) }}</td>
            </tr>
          </tbody>
        </v-table>
      </v-card>

      <!-- VENDA TRANSACIONAL -->
      <v-card class="mb-4">
        <div class="px-4 py-3 d-flex align-center" style="background:#eef2f6">
          <span class="font-weight-bold">Venda transacional</span>
          <v-chip size="x-small" class="ml-2" variant="outlined">VT · sem benefício de oferta</v-chip>
          <v-spacer />
          <v-autocomplete
            v-if="editavel" v-model:search="produtoBusca" :items="produtos" item-title="name" return-object no-filter
            placeholder="Buscar produto ou princípio ativo" density="compact" variant="outlined" rounded="lg" hide-details
            prepend-inner-icon="mdi-magnify" style="max-width:420px" :model-value="null" @update:model-value="adicionarVt"
          />
        </div>
        <v-table v-if="linhasVt.length" density="compact" class="zeus-grid">
          <thead>
            <tr><th>Produto</th><th class="text-right" style="min-width:140px">Volume</th><th v-if="seesCost" class="text-right">Preço lista</th><th class="text-right">Preço cliente (mín.)</th><th class="text-right" style="min-width:150px">Preço negociado</th><th v-if="seesCost" class="text-right">Margem</th><th class="text-right">Total</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="(l, k) in linhasVt" :key="l.productId">
              <td>{{ l.productName }} <span class="text-caption text-medium-emphasis">· emb. {{ num(l.packageMultiple, 0) }}</span></td>
              <td><v-text-field v-model="vt[k].volume" type="number" density="compact" hide-details variant="outlined" :disabled="!editavel" @update:model-value="simular" /></td>
              <td v-if="seesCost" class="num">{{ money(l.listPrice, currency) }}</td>
              <td class="num">{{ money(l.offerPrice, currency) }}</td>
              <td><v-text-field v-model="vt[k].negotiatedPrice" type="number" density="compact" hide-details variant="outlined" :placeholder="num(l.negotiatedPrice)" :disabled="!editavel" @update:model-value="simular" /></td>
              <td v-if="seesCost" class="num">{{ l.margin ? pct(l.margin.marginPct) : '—' }}</td>
              <td class="num">{{ money(l.negotiatedPrice * l.volume, currency) }}</td>
              <td><v-btn v-if="editavel" icon="mdi-delete-outline" size="small" variant="text" @click="removerVt(k)" /></td>
            </tr>
          </tbody>
        </v-table>
        <div v-else class="pa-4 text-medium-emphasis text-body-2">Inclua produtos fora da oferta (sem limite de volume; preço mínimo = preço cliente).</div>
      </v-card>

      <!-- VALIDAÇÕES -->
      <v-alert v-if="issues.length" type="warning" variant="tonal" class="mb-4" title="Antes de enviar">
        <div v-for="(i, k) in issues" :key="k">• {{ i.message }}</div>
      </v-alert>
      <div style="height:110px" />

      <!-- RODAPÉ DE TOTAIS -->
      <v-footer app color="surface" elevation="8" class="px-6 py-3 zeus-footer">
        <div class="d-flex align-center flex-wrap ga-6 w-100">
          <div v-if="seesCost"><div class="text-caption text-medium-emphasis">Total lista</div><div class="num">{{ money(totals.list, currency) }}</div></div>
          <div v-if="seesCost"><div class="text-caption text-medium-emphasis">Total cliente</div><div class="num">{{ money(totals.client, currency) }}</div></div>
          <div><div class="text-caption text-medium-emphasis">Total oferta</div><div class="num">{{ money(totals.offer, currency) }}</div></div>
          <div v-if="totals.floor !== undefined && totals.floor < totals.offer - 0.005"><div class="text-caption text-medium-emphasis">Piso do seu papel</div><div class="num">{{ money(totals.floor, currency) }}</div></div>
          <div style="width:200px">
            <v-text-field
              :model-value="negotiatedTotal ?? (totals.negotiated ? +totals.negotiated.toFixed(2) : '')" type="number" label="Preço negociado total"
              density="compact" hide-details variant="outlined" :disabled="!editavel" @change="(e) => editarTotal(e.target.value)"
            />
          </div>
          <div v-if="seesCost"><div class="text-caption text-medium-emphasis">Margem total</div><div class="num">{{ money(totals.marginValue, currency) }} · {{ pct(totals.marginPct) }}</div></div>
          <div><div class="text-caption text-medium-emphasis">Ajuste total</div><div class="num">{{ money(totals.adjustmentValue, currency) }} · {{ pct(totals.adjustmentPct) }}</div></div>
          <v-spacer />
          <v-btn color="primary" size="large" prepend-icon="mdi-content-save-outline" :loading="salvando" :disabled="!editavel || !cliente" @click="salvar">Salvar negociação</v-btn>
        </div>
      </v-footer>
    </template>

    <v-dialog v-model="ajusteDialog.show" max-width="460">
      <v-card class="pa-4">
        <v-card-title>Pedir ajuste coletivo</v-card-title>
        <v-card-text>
          <p class="text-body-2 mb-3">O pedido vai para a alçada (GRV/DN). Aprovado, o percentual entra no preço e a negociação é recalculada.</p>
          <v-text-field v-model="ajusteDialog.pct" type="number" label="Ajuste solicitado (%)" />
          <v-textarea v-model="ajusteDialog.justificativa" label="Justificativa" rows="3" variant="outlined" />
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="ajusteDialog.show = false">Cancelar</v-btn><v-btn color="primary" @click="pedirAjuste">Enviar</v-btn></v-card-actions>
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
