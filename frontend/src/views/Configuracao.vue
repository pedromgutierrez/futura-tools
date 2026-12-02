<script setup>
// Configuração de precificação da EMPRESA, em abas e em linguagem de negócio:
//   Preço e margem · Clientes · Produtos · Equipe e alçadas · Pagamento.
// Códigos (usados na matriz e nas campanhas) ficam em segundo plano: nascem do nome e só se editam
// em "editar código", para não quebrar a matriz sem querer.
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { onBeforeRouteLeave, useRoute } from 'vue-router'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { useVocab } from '../vocab'
import { num } from '../format'

const auth = useAuth()
const { agro, periodo } = useVocab()
const route = useRoute()
const aba = ref(route.query.aba || 'preco')
const s = ref(null)
const defaults = ref(null)
const salvando = ref(false)
const snack = ref({ show: false, text: '', color: 'success' })
const culturas = ref([])
const safras = ref([])
const livres = ref([])
const indices = ref({}) // { 'T1': { N: 0.956, … }, … }
const produtos = ref([])
const original = ref('')
const editandoCodigo = ref({})

const REGIOES = [['N', 'Norte'], ['NE', 'Nordeste'], ['CO', 'Centro-Oeste'], ['SE', 'Sudeste'], ['S', 'Sul']]
const PERFIS = [['T1', 'Loja de tintas · pequena'], ['T2', 'Loja de tintas · média'], ['T3', 'Loja de tintas · grande'],
  ['M1', 'Material de construção · pequena'], ['M2', 'Material de construção · média'], ['M3', 'Material de construção · grande']]

function snapshot() {
  return JSON.stringify([s.value, culturas.value, safras.value, livres.value, indices.value])
}
const alterado = computed(() => !!s.value && snapshot() !== original.value)

async function carregar() {
  const [{ data }, prods] = await Promise.all([api.get('/api/company/settings'), api.get('/api/products').catch(() => ({ data: [] }))])
  defaults.value = data.defaults
  delete data.defaults
  if (!data.orderMargin) data.orderMargin = { minPct: null, idealPct: null }
  s.value = data
  produtos.value = prods.data
  culturas.value = Object.entries(data.cultureWeights || {}).map(([culture, weight]) => ({ culture, weight }))
  safras.value = Object.entries(data.cashBenefit.pctBySeason || {}).map(([season, pct]) => ({ season, pct }))
  livres.value = Object.entries(data.freeDiscountProducts || {}).map(([code, pct]) => ({ code, pct }))
  const idx = {}
  for (const [k, f] of Object.entries(data.priceIndex || {})) {
    const m = k.match(/^([A-Z]\d)(N|NE|CO|SE|S)$/)
    if (m) (idx[m[1]] ||= {})[m[2]] = f
  }
  indices.value = idx
  original.value = snapshot()
}
onMounted(carregar)

// avisa antes de sair com alteração não salva
const antesDeSair = (e) => { if (alterado.value) { e.preventDefault(); e.returnValue = '' } }
onMounted(() => window.addEventListener('beforeunload', antesDeSair))
onBeforeUnmount(() => window.removeEventListener('beforeunload', antesDeSair))
onBeforeRouteLeave(() => !alterado.value || window.confirm('Há alterações não salvas na configuração. Sair mesmo assim?'))

const codigo = (nome) => nome.normalize('NFD').replace(/[̀-ͯ]/g, '').toUpperCase().replace(/[^A-Z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 16)
// código nasce do nome enquanto o item é novo (sem código salvo)
function nomeMudou(item) {
  if (item._novo) item.code = codigo(item.name || '')
}

async function salvar() {
  salvando.value = true
  try {
    const limpa = (lista) => lista.map(({ _novo, ...x }) => x)
    const priceIndex = {}
    for (const [perfil, porRegiao] of Object.entries(indices.value)) {
      for (const [r, f] of Object.entries(porRegiao)) if (f !== '' && f !== null) priceIndex[perfil + r] = +f
    }
    const payload = {
      ...s.value,
      roles: limpa(s.value.roles).map((x) => ({ ...x, exceptionCapPct: +x.exceptionCapPct || 0 })),
      channels: limpa(s.value.channels),
      clientSegments: limpa(s.value.clientSegments).map((x) => ({ ...x, minIndex: x.minIndex === '' || x.minIndex === null ? null : +x.minIndex })),
      productClasses: limpa(s.value.productClasses).map((x) => ({ ...x, referenceMarginPct: x.referenceMarginPct === '' || x.referenceMarginPct === null ? null : +x.referenceMarginPct })),
      cultureWeights: Object.fromEntries(culturas.value.filter((c) => c.culture).map((c) => [c.culture, +c.weight])),
      cashBenefit: { mode: s.value.cashBenefit.mode, pctBySeason: Object.fromEntries(safras.value.filter((x) => x.season).map((x) => [x.season, +x.pct])) },
      orderMargin: s.value.orderMargin?.minPct === null || s.value.orderMargin?.minPct === ''
        ? null : { minPct: +s.value.orderMargin.minPct, idealPct: +s.value.orderMargin.idealPct },
      netRevenueTaxPct: +s.value.netRevenueTaxPct || 0,
      freeDiscountProducts: Object.fromEntries(livres.value.filter((x) => x.code).map((x) => [x.code, +x.pct])),
      priceIndex,
    }
    await api.put('/api/company/settings', payload)
    await carregar()
    await auth.loadMe(true)
    snack.value = { show: true, text: 'Configuração salva.', color: 'success' }
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    salvando.value = false
  }
}
function descartar() {
  carregar()
}
function restaurar(chave) {
  s.value[chave] = JSON.parse(JSON.stringify(defaults.value[chave]))
}
function mover(lista, i, d) {
  const j = i + d
  if (j < 0 || j >= lista.length) return
  ;[lista[i], lista[j]] = [lista[j], lista[i]]
}

// ── exemplos ao vivo ─────────────────────────────────────────────────────────────────────────
const margemFaixa = computed(() => {
  const min = +s.value?.orderMargin?.minPct || 0
  const ideal = +s.value?.orderMargin?.idealPct || 0
  const topo = Math.max(ideal * 1.4, 40)
  return { min, ideal, topo, wMin: (min / topo) * 100, wIdeal: ((ideal - min) / topo) * 100 }
})
const nomeProduto = (code) => {
  const p = produtos.value.find((x) => x.code === code)
  return p ? p.name : ''
}
const indiceTxt = (f) => {
  if (f === undefined || f === null || f === '') return '—'
  const d = (+f - 1) * 100
  return d === 0 ? 'base' : `${d > 0 ? '+' : ''}${num(d, 1)}%`
}
const indiceCor = (f) => (f === undefined || f === '' ? '' : +f > 1.0005 ? 'text-success' : +f < 0.9995 ? 'text-error' : 'text-medium-emphasis')
const editIdx = ref(null) // 'T1|SE' em edição
watch(aba, () => (editIdx.value = null))
const icmsLista = computed(() => Object.entries(s.value?.icmsFactorByUf || {}).sort())

const AUTONOMIA = [
  { value: 'CASCATA', title: 'Somando (cascata)', desc: 'Cada nível acrescenta a sua parte à do nível de baixo. Ex.: vendedor 2% + supervisor 2% = o supervisor chega a 4%.' },
  { value: 'TETO', title: 'Limite de cada um', desc: 'Cada nível tem o seu limite total, sem somar. Ex.: vendedor até 2%, supervisor até 4%.' },
]
const AVISTA = [
  { value: 'DESLIGADO', title: 'Sem desconto à vista', desc: 'Pagar à vista não muda o preço.' },
  { value: 'FIXO_SAFRA', title: `% fixo por ${agro.value ? 'safra' : 'período'}`, desc: 'Um único % para toda a empresa em cada período.' },
  { value: 'POR_CELULA', title: '% por segmento × classe', desc: 'Definido célula a célula na Matriz de descontos.' },
]
</script>

<template>
  <v-container v-if="s" fluid class="pa-6 cfg">
    <div class="d-flex align-center mb-4 ga-3 flex-wrap">
      <div>
        <div class="text-h5 font-weight-bold">Configuração</div>
        <div class="text-medium-emphasis">Regras de preço da empresa. Mudanças valem para as próximas negociações depois de salvar.</div>
      </div>
      <v-spacer />
      <template v-if="alterado">
        <span class="text-caption text-warning"><v-icon size="small">mdi-circle-medium</v-icon>Alterações não salvas</span>
        <v-btn variant="text" @click="descartar">Descartar</v-btn>
      </template>
      <v-btn color="primary" :loading="salvando" :disabled="!alterado" prepend-icon="mdi-content-save-outline" @click="salvar">Salvar</v-btn>
    </div>

    <v-card>
      <v-tabs v-model="aba" color="primary" show-arrows>
        <v-tab value="preco" prepend-icon="mdi-cash-multiple">Preço e margem</v-tab>
        <v-tab value="clientes" prepend-icon="mdi-account-group-outline">Clientes</v-tab>
        <v-tab value="produtos" prepend-icon="mdi-format-paint">Produtos</v-tab>
        <v-tab value="equipe" prepend-icon="mdi-account-tie-outline">Equipe e alçadas</v-tab>
        <v-tab value="pagamento" prepend-icon="mdi-credit-card-outline">Pagamento</v-tab>
      </v-tabs>
      <v-divider />

      <v-window v-model="aba">
        <!-- ═════ PREÇO E MARGEM ═════ -->
        <v-window-item value="preco" class="pa-6">
          <section class="mb-8">
            <h3 class="sec">Margem mínima do pedido</h3>
            <p class="ajuda">Calculada sobre a receita líquida (preço menos PIS/COFINS). Abaixo do mínimo, o pedido só sai com exceção aprovada.</p>
            <v-row>
              <v-col cols="12" sm="4" md="3"><v-text-field v-model="s.orderMargin.minPct" type="number" label="Margem mínima" suffix="%" /></v-col>
              <v-col cols="12" sm="4" md="3"><v-text-field v-model="s.orderMargin.idealPct" type="number" label="Margem ideal" suffix="%" /></v-col>
              <v-col cols="12" sm="4" md="3"><v-text-field v-model="s.netRevenueTaxPct" type="number" label="PIS/COFINS" suffix="%" /></v-col>
            </v-row>
            <div v-if="margemFaixa.min" class="faixa">
              <div class="bg-error-lighten" :style="{ width: margemFaixa.wMin + '%' }"><span>Abaixo · pede exceção</span></div>
              <div class="bg-warning-lighten" :style="{ width: margemFaixa.wIdeal + '%' }"><span>No limite</span></div>
              <div class="bg-success-lighten flex-grow-1"><span>Ok a partir de {{ num(margemFaixa.ideal, 0) }}%</span></div>
            </div>
          </section>

          <section class="mb-8">
            <h3 class="sec">Produtos com desconto livre</h3>
            <p class="ajuda">O vendedor pode dar até o % indicado sem pedir exceção. Quem controla é a margem do pedido inteiro (ex.: massa corrida para puxar a venda).</p>
            <div v-for="(x, i) in livres" :key="'l' + i" class="d-flex align-center ga-3 mb-2" style="max-width:720px">
              <v-autocomplete v-model="x.code" :items="produtos" :item-title="(p) => `${p.code} · ${p.name}`" item-value="code" label="Produto" hide-details style="flex:3" />
              <v-text-field v-model="x.pct" type="number" label="Desconto até" suffix="%" hide-details style="flex:1" />
              <v-btn icon="mdi-delete-outline" variant="text" @click="livres.splice(i, 1)" />
            </div>
            <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="livres.push({ code: '', pct: 0 })">Adicionar produto</v-btn>
          </section>

          <section v-if="Object.keys(indices).length || !agro" class="mb-8">
            <h3 class="sec">Preço por perfil de loja e região</h3>
            <p class="ajuda">Quanto o preço de tabela sobe (+) ou desce (−) para cada tipo de loja em cada região. Clique num valor para alterar.</p>
            <v-table density="comfortable" class="tabela-indice">
              <thead><tr><th>Perfil da loja</th><th v-for="[r, nome] in REGIOES" :key="r" class="text-center">{{ nome }}</th></tr></thead>
              <tbody>
                <tr v-for="[p, nome] in PERFIS" :key="p">
                  <td class="font-weight-medium">{{ nome }}</td>
                  <td v-for="[r] in REGIOES" :key="r" class="text-center" style="cursor:pointer;width:130px" @click="editIdx = `${p}|${r}`">
                    <v-text-field
                      v-if="editIdx === `${p}|${r}`" v-model.number="(indices[p] ||= {})[r]" type="number" step="0.001" density="compact"
                      hide-details autofocus style="max-width:110px;margin:auto" hint="1 = tabela" @blur="editIdx = null" @keyup.enter="editIdx = null"
                    />
                    <span v-else :class="indiceCor(indices[p]?.[r])" class="font-weight-medium">{{ indiceTxt(indices[p]?.[r]) }}</span>
                  </td>
                </tr>
              </tbody>
            </v-table>
          </section>

          <section v-if="icmsLista.length">
            <h3 class="sec">ICMS por estado <v-chip size="x-small" variant="tonal" class="ml-1">só consulta</v-chip></h3>
            <p class="ajuda">Fator mostrado no simulador para o preço com ICMS. Não muda o cálculo da margem.</p>
            <div class="d-flex flex-wrap ga-2">
              <v-chip v-for="[uf, f] in icmsLista" :key="uf" size="small" variant="outlined">{{ uf }} <b class="ml-1">{{ num(f, 3) }}</b></v-chip>
            </div>
          </section>
        </v-window-item>

        <!-- ═════ CLIENTES ═════ -->
        <v-window-item value="clientes" class="pa-6">
          <section class="mb-8">
            <div class="d-flex align-center">
              <h3 class="sec">Segmentos de cliente</h3><v-spacer />
              <v-btn size="small" variant="text" prepend-icon="mdi-restore" @click="restaurar('clientSegments')">Voltar ao padrão</v-btn>
            </div>
            <p class="ajuda">
              {{ agro ? 'O cliente entra no segmento pela área plantada ponderada pela cultura.' : 'O cliente entra no segmento pelo volume que comprou nos últimos 12 meses.' }}
              Deixe o mínimo em branco para um segmento só manual (ex.: key account). Do menor para o maior.
            </p>
            <div v-for="(x, i) in s.clientSegments" :key="i" class="linha">
              <v-avatar size="28" color="primary" variant="tonal" class="text-caption">{{ i + 1 }}</v-avatar>
              <v-text-field v-model="x.name" label="Nome" hide-details style="flex:2" @update:model-value="nomeMudou(x)" />
              <v-text-field v-model="x.minIndex" type="number" :label="agro ? 'Índice mínimo' : 'A partir de'" :suffix="agro ? '' : 'gal/ano'" placeholder="manual" persistent-placeholder hide-details style="flex:2" />
              <div class="codigo">
                <v-text-field v-if="editandoCodigo['s' + i] || x._novo" v-model="x.code" label="Código" density="compact" hide-details />
                <span v-else class="text-caption text-medium-emphasis" title="Usado na matriz. Clique para editar." @click="editandoCodigo['s' + i] = true">{{ x.code }} <v-icon size="x-small">mdi-pencil-outline</v-icon></span>
              </div>
              <v-btn icon="mdi-delete-outline" variant="text" size="small" @click="s.clientSegments.splice(i, 1)" />
            </div>
            <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="s.clientSegments.push({ code: '', name: '', minIndex: null, _novo: true })">Adicionar segmento</v-btn>
          </section>

          <section v-if="agro" class="mb-8">
            <h3 class="sec">Peso de cada cultura</h3>
            <p class="ajuda">Multiplica a área plantada no cálculo do segmento.</p>
            <div v-for="(c, i) in culturas" :key="'c' + i" class="linha" style="max-width:600px">
              <v-text-field v-model="c.culture" label="Cultura" hide-details />
              <v-text-field v-model="c.weight" type="number" label="Peso" hide-details />
              <v-btn icon="mdi-delete-outline" variant="text" size="small" @click="culturas.splice(i, 1)" />
            </div>
            <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="culturas.push({ culture: '', weight: 1 })">Adicionar cultura</v-btn>
          </section>

          <section>
            <div class="d-flex align-center">
              <h3 class="sec">Canais de venda</h3><v-spacer />
              <v-btn size="small" variant="text" prepend-icon="mdi-restore" @click="restaurar('channels')">Voltar ao padrão</v-btn>
            </div>
            <p class="ajuda">Por onde a venda acontece. A matriz e as campanhas podem ter regras diferentes por canal.</p>
            <div v-for="(c, i) in s.channels" :key="i" class="linha" style="max-width:720px">
              <v-text-field v-model="c.name" label="Nome" hide-details style="flex:3" @update:model-value="nomeMudou(c)" />
              <div class="codigo">
                <v-text-field v-if="editandoCodigo['c' + i] || c._novo" v-model="c.code" label="Código" density="compact" hide-details />
                <span v-else class="text-caption text-medium-emphasis" @click="editandoCodigo['c' + i] = true">{{ c.code }} <v-icon size="x-small">mdi-pencil-outline</v-icon></span>
              </div>
              <v-btn icon="mdi-delete-outline" variant="text" size="small" @click="s.channels.splice(i, 1)" />
            </div>
            <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="s.channels.push({ code: '', name: '', _novo: true })">Adicionar canal</v-btn>
          </section>
        </v-window-item>

        <!-- ═════ PRODUTOS ═════ -->
        <v-window-item value="produtos" class="pa-6">
          <div class="d-flex align-center">
            <h3 class="sec">Classes de produto</h3><v-spacer />
            <v-btn size="small" variant="text" prepend-icon="mdi-restore" @click="restaurar('productClasses')">Voltar ao padrão</v-btn>
          </div>
          <p class="ajuda">Agrupam os produtos na Matriz de descontos. A margem de referência é só um guia exibido para quem vê custo.</p>
          <div v-for="(x, i) in s.productClasses" :key="i" class="linha" style="max-width:860px">
            <v-text-field v-model="x.name" label="Nome" hide-details style="flex:3" @update:model-value="nomeMudou(x)" />
            <v-text-field v-model="x.referenceMarginPct" type="number" label="Margem de referência" suffix="%" placeholder="—" persistent-placeholder hide-details style="flex:2" />
            <div class="codigo">
              <v-text-field v-if="editandoCodigo['p' + i] || x._novo" v-model="x.code" label="Código" density="compact" hide-details />
              <span v-else class="text-caption text-medium-emphasis" @click="editandoCodigo['p' + i] = true">{{ x.code }} <v-icon size="x-small">mdi-pencil-outline</v-icon></span>
            </div>
            <v-btn icon="mdi-delete-outline" variant="text" size="small" @click="s.productClasses.splice(i, 1)" />
          </div>
          <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="s.productClasses.push({ code: '', name: '', referenceMarginPct: null, _novo: true })">Adicionar classe</v-btn>
        </v-window-item>

        <!-- ═════ EQUIPE E ALÇADAS ═════ -->
        <v-window-item value="equipe" class="pa-6">
          <section class="mb-8">
            <div class="d-flex align-center">
              <h3 class="sec">Níveis da equipe comercial</h3><v-spacer />
              <v-btn size="small" variant="text" prepend-icon="mdi-restore" @click="restaurar('roles')">Voltar ao padrão</v-btn>
            </div>
            <p class="ajuda">Do mais baixo ao mais alto. Quando o vendedor precisa de mais desconto do que a alçada dele permite, pede uma exceção, que é aprovada por um nível acima até o limite de quem aprova. A alçada de cada nível (quanto pode dar sem pedir) fica na Matriz de descontos.</p>
            <div v-for="(r, i) in s.roles" :key="i" class="linha" style="max-width:900px">
              <div class="d-flex flex-column">
                <v-btn icon="mdi-chevron-up" size="x-small" variant="text" :disabled="i === 0" @click="mover(s.roles, i, -1)" />
                <v-btn icon="mdi-chevron-down" size="x-small" variant="text" :disabled="i === s.roles.length - 1" @click="mover(s.roles, i, 1)" />
              </div>
              <v-text-field v-model="r.name" label="Nível" hide-details style="flex:2" @update:model-value="nomeMudou(r)" />
              <v-text-field v-model="r.exceptionCapPct" type="number" label="Aprova exceção de até" suffix="%" :placeholder="i === 0 ? '0 = não aprova' : ''" persistent-placeholder hide-details style="flex:1.5" />
              <div class="codigo">
                <v-text-field v-if="editandoCodigo['r' + i] || r._novo" v-model="r.code" label="Código" density="compact" hide-details />
                <span v-else class="text-caption text-medium-emphasis" @click="editandoCodigo['r' + i] = true">{{ r.code }} <v-icon size="x-small">mdi-pencil-outline</v-icon></span>
              </div>
              <v-btn icon="mdi-delete-outline" variant="text" size="small" @click="s.roles.splice(i, 1)" />
            </div>
            <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="s.roles.push({ code: '', name: '', exceptionCapPct: 0, _novo: true })">Adicionar nível</v-btn>
          </section>

          <section class="mb-8">
            <h3 class="sec">Como as alçadas da Matriz se combinam</h3>
            <p class="ajuda">Define como somar a alçada de cada nível que aparece na Matriz de descontos.</p>
            <v-row>
              <v-col v-for="o in AUTONOMIA" :key="o.value" cols="12" md="6">
                <v-card :variant="s.autonomyMode === o.value ? 'tonal' : 'outlined'" :color="s.autonomyMode === o.value ? 'primary' : undefined" class="pa-4 h-100" @click="s.autonomyMode = o.value">
                  <div class="d-flex align-center mb-1"><v-icon class="mr-2">{{ s.autonomyMode === o.value ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}</v-icon><b>{{ o.title }}</b></div>
                  <div class="text-body-2">{{ o.desc }}</div>
                </v-card>
              </v-col>
            </v-row>
          </section>

          <section>
            <h3 class="sec">Teto de desconto</h3>
            <v-switch v-model="s.capTotalDiscountAtMatrixMax" color="primary" inset hide-details
              label="Nenhuma combinação de descontos passa o teto definido na Matriz" />
            <p class="ajuda mt-1">Ligado (recomendado): desconto inicial + campanha + alçada + exceção nunca ultrapassam o teto da célula. Desligado: o teto vale só para a alçada.</p>
          </section>
        </v-window-item>

        <!-- ═════ PAGAMENTO ═════ -->
        <v-window-item value="pagamento" class="pa-6">
          <h3 class="sec">Desconto por pagamento à vista</h3>
          <p class="ajuda">Somado ao ganho financeiro de receber antes do vencimento.</p>
          <v-row class="mb-4">
            <v-col v-for="o in AVISTA" :key="o.value" cols="12" md="4">
              <v-card :variant="s.cashBenefit.mode === o.value ? 'tonal' : 'outlined'" :color="s.cashBenefit.mode === o.value ? 'primary' : undefined" class="pa-4 h-100" @click="s.cashBenefit.mode = o.value">
                <div class="d-flex align-center mb-1"><v-icon class="mr-2">{{ s.cashBenefit.mode === o.value ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}</v-icon><b>{{ o.title }}</b></div>
                <div class="text-body-2">{{ o.desc }}</div>
              </v-card>
            </v-col>
          </v-row>
          <div v-if="s.cashBenefit.mode === 'FIXO_SAFRA'" style="max-width:520px">
            <div v-for="(x, i) in safras" :key="i" class="linha">
              <v-text-field v-model="x.season" :label="periodo" hide-details />
              <v-text-field v-model="x.pct" type="number" label="Desconto à vista" suffix="%" hide-details />
              <v-btn icon="mdi-delete-outline" variant="text" size="small" @click="safras.splice(i, 1)" />
            </div>
            <v-btn variant="tonal" size="small" prepend-icon="mdi-plus" @click="safras.push({ season: '', pct: 0 })">Adicionar {{ periodo.toLowerCase() }}</v-btn>
          </div>
          <v-alert v-else-if="s.cashBenefit.mode === 'POR_CELULA'" type="info" variant="tonal" density="compact" style="max-width:720px">
            O % aparece em cada célula da <router-link :to="{ name: 'matriz' }">Matriz de descontos</router-link>.
          </v-alert>
        </v-window-item>
      </v-window>
    </v-card>

    <v-snackbar v-model="snack.show" :color="snack.color" timeout="4000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.sec { font-size: 1.05rem; font-weight: 700; margin-bottom: 2px; }
.ajuda { font-size: 0.85rem; color: rgba(0, 0, 0, 0.6); margin-bottom: 14px; max-width: 760px; }
.linha { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; max-width: 900px; }
.codigo { width: 140px; cursor: pointer; }
.faixa { display: flex; max-width: 720px; height: 30px; border-radius: 8px; overflow: hidden; font-size: 0.75rem; }
.faixa > div { display: flex; align-items: center; padding: 0 8px; white-space: nowrap; overflow: hidden; }
.bg-error-lighten { background: #fde3e1; color: #a1261b; }
.bg-warning-lighten { background: #fff1d1; color: #8a5a00; }
.bg-success-lighten { background: #dff3e6; color: #1e6b3a; }
.cfg :deep(.v-field) { border-radius: 8px; }
</style>
