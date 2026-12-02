<script setup>
// Configuração de precificação da EMPRESA (spec v2 §2): taxonomia, hierarquia, canais e modos.
// Tudo nasce com o padrão sugerido (Odin) e pode ser renomeado, criado ou removido.
import { ref, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { useVocab } from '../vocab'

const auth = useAuth()
const { agro, periodo } = useVocab()
const livres = ref([])
const indices = ref([])
const s = ref(null)
const defaults = ref(null)
const salvando = ref(false)
const snack = ref({ show: false, text: '', color: 'success' })
const culturas = ref([])
const safras = ref([])

async function carregar() {
  const { data } = await api.get('/api/company/settings')
  defaults.value = data.defaults
  delete data.defaults
  s.value = data
  culturas.value = Object.entries(data.cultureWeights).map(([culture, weight]) => ({ culture, weight }))
  safras.value = Object.entries(data.cashBenefit.pctBySeason || {}).map(([season, pct]) => ({ season, pct }))
  livres.value = Object.entries(data.freeDiscountProducts || {}).map(([code, pct]) => ({ code, pct }))
  indices.value = Object.entries(data.priceIndex || {}).sort().map(([key, factor]) => ({ key, factor }))
  if (!data.orderMargin) data.orderMargin = { minPct: null, idealPct: null }
}
onMounted(carregar)

async function salvar() {
  salvando.value = true
  try {
    const payload = {
      ...s.value,
      cultureWeights: Object.fromEntries(culturas.value.filter((c) => c.culture).map((c) => [c.culture, +c.weight])),
      cashBenefit: { mode: s.value.cashBenefit.mode, pctBySeason: Object.fromEntries(safras.value.filter((x) => x.season).map((x) => [x.season, +x.pct])) },
      clientSegments: s.value.clientSegments.map((x) => ({ ...x, minIndex: x.minIndex === '' || x.minIndex === null ? null : +x.minIndex })),
      orderMargin: s.value.orderMargin?.minPct === null || s.value.orderMargin?.minPct === ''
        ? null : { minPct: +s.value.orderMargin.minPct, idealPct: +s.value.orderMargin.idealPct },
      netRevenueTaxPct: +s.value.netRevenueTaxPct || 0,
      freeDiscountProducts: Object.fromEntries(livres.value.filter((x) => x.code).map((x) => [x.code, +x.pct])),
      priceIndex: Object.fromEntries(indices.value.filter((x) => x.key).map((x) => [x.key, +x.factor])),
      roles: s.value.roles.map((x) => ({ ...x, exceptionCapPct: +x.exceptionCapPct || 0 })),
      productClasses: s.value.productClasses.map((x) => ({ ...x, referenceMarginPct: x.referenceMarginPct === '' ? null : +x.referenceMarginPct })),
    }
    const { data } = await api.put('/api/company/settings', payload)
    await carregar()
    await auth.loadMe(true)
    snack.value = { show: true, text: 'Configuração salva.', color: 'success' }
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    salvando.value = false
  }
}
function restaurar(chave) {
  s.value[chave] = JSON.parse(JSON.stringify(defaults.value[chave]))
}
function mover(lista, i, d) {
  const j = i + d
  if (j < 0 || j >= lista.length) return
  ;[lista[i], lista[j]] = [lista[j], lista[i]]
}

const AUTONOMIA = [
  { value: 'CASCATA', title: 'Cascata — cada nível soma sobre o anterior' },
  { value: 'TETO', title: 'Teto por papel — cada papel tem o seu limite total' },
]
const AVISTA = [
  { value: 'DESLIGADO', title: 'Desligado — à vista não ganha benefício' },
  { value: 'FIXO_SAFRA', title: '% fixo por safra / período' },
  { value: 'POR_CELULA', title: '% por segmento × classe (na matriz)' },
]
</script>

<template>
  <v-container v-if="s" fluid class="pa-6">
    <div class="d-flex align-center mb-4 ga-3">
      <div>
        <div class="text-h5 font-weight-bold">Configuração de precificação</div>
        <div class="text-medium-emphasis">Taxonomia, hierarquia e regras da empresa. Códigos são usados na matriz e nas ofertas — renomeie o nome à vontade, mude o código com cuidado.</div>
      </div>
      <v-spacer />
      <v-btn color="primary" :loading="salvando" prepend-icon="mdi-content-save-outline" @click="salvar">Salvar</v-btn>
    </div>

    <v-row>
      <v-col cols="12" md="6">
        <v-card class="pa-4 mb-4">
          <div class="d-flex align-center mb-2">
            <div class="text-subtitle-1 font-weight-bold">Hierarquia comercial</div><v-spacer />
            <v-btn size="small" variant="text" @click="restaurar('roles')">Padrão</v-btn>
          </div>
          <div class="text-caption text-medium-emphasis mb-2">Do nível mais baixo ao mais alto — é a cadeia de alçada. Quem está acima decide as exceções de quem está abaixo, até o seu teto.</div>
          <v-table density="compact">
            <thead><tr><th>Código</th><th>Nome</th><th class="text-right">Teto de exceção %</th><th></th></tr></thead>
            <tbody>
              <tr v-for="(r, i) in s.roles" :key="i">
                <td><v-text-field v-model="r.code" density="compact" hide-details variant="plain" /></td>
                <td><v-text-field v-model="r.name" density="compact" hide-details variant="plain" /></td>
                <td><v-text-field v-model="r.exceptionCapPct" type="number" density="compact" hide-details variant="plain" class="text-right" /></td>
                <td class="text-right text-no-wrap">
                  <v-btn icon="mdi-arrow-up" size="x-small" variant="text" @click="mover(s.roles, i, -1)" />
                  <v-btn icon="mdi-arrow-down" size="x-small" variant="text" @click="mover(s.roles, i, 1)" />
                  <v-btn icon="mdi-close" size="x-small" variant="text" color="error" @click="s.roles.splice(i, 1)" />
                </td>
              </tr>
            </tbody>
          </v-table>
          <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-2" @click="s.roles.push({ code: '', name: '', exceptionCapPct: 0 })">Papel</v-btn>
        </v-card>

        <v-card class="pa-4 mb-4">
          <div class="text-subtitle-1 font-weight-bold mb-2">Regras</div>
          <v-select v-model="s.autonomyMode" :items="AUTONOMIA" label="Autonomia por papel" variant="outlined" rounded="lg" class="mb-2" hide-details />
          <v-select v-model="s.cashBenefit.mode" :items="AVISTA" label="Benefício à vista" variant="outlined" rounded="lg" class="mt-3" hide-details />
          <div v-if="s.cashBenefit.mode === 'FIXO_SAFRA'" class="mt-2">
            <v-row v-for="(x, i) in safras" :key="i" dense>
              <v-col cols="6"><v-text-field v-model="x.season" :label="periodo" density="compact" hide-details /></v-col>
              <v-col cols="4"><v-text-field v-model="x.pct" type="number" label="%" density="compact" hide-details /></v-col>
              <v-col cols="2"><v-btn icon="mdi-close" size="small" variant="text" @click="safras.splice(i, 1)" /></v-col>
            </v-row>
            <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-1" @click="safras.push({ season: '', pct: 0 })">{{ periodo }}</v-btn>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">O benefício à vista é somado à antecipação até a data do pagamento.</div>
          <v-switch v-model="s.capTotalDiscountAtMatrixMax" color="primary" class="mt-3" hide-details
            label="Ajuste máximo da matriz é teto do desconto total (cliente + oferta + autonomia + exceção)" />
          <div class="text-caption text-medium-emphasis">Ligado: o desconto total do cliente nunca passa o ajuste máximo da célula da matriz.</div>
        </v-card>

        <v-card class="pa-4 mb-4">
          <div class="d-flex align-center mb-2">
            <div class="text-subtitle-1 font-weight-bold">Canais de venda</div><v-spacer />
            <v-btn size="small" variant="text" @click="restaurar('channels')">Padrão</v-btn>
          </div>
          <v-row v-for="(c, i) in s.channels" :key="i" dense>
            <v-col cols="4"><v-text-field v-model="c.code" label="Código" density="compact" hide-details /></v-col>
            <v-col cols="6"><v-text-field v-model="c.name" label="Nome" density="compact" hide-details /></v-col>
            <v-col cols="2"><v-btn icon="mdi-close" size="small" variant="text" color="error" @click="s.channels.splice(i, 1)" /></v-col>
          </v-row>
          <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-2" @click="s.channels.push({ code: '', name: '' })">Canal</v-btn>
        </v-card>
      </v-col>

      <v-col cols="12" md="6">
        <v-card class="pa-4 mb-4">
          <div class="text-subtitle-1 font-weight-bold mb-1">Política de preço e margem</div>
          <div class="text-caption text-medium-emphasis mb-3">Margem do pedido sobre a receita líquida (preço − impostos sobre receita). Abaixo do mínimo o pedido pede exceção.</div>
          <v-row dense>
            <v-col cols="4"><v-text-field v-model="s.orderMargin.minPct" type="number" label="Margem mínima %" density="compact" hide-details /></v-col>
            <v-col cols="4"><v-text-field v-model="s.orderMargin.idealPct" type="number" label="Margem ideal %" density="compact" hide-details /></v-col>
            <v-col cols="4"><v-text-field v-model="s.netRevenueTaxPct" type="number" label="PIS/COFINS %" density="compact" hide-details /></v-col>
          </v-row>
          <div class="text-subtitle-2 mt-4 mb-1">Produtos com desconto livre</div>
          <div class="text-caption text-medium-emphasis mb-1">O vendedor pode dar até este % sem pedir exceção; quem segura é a margem do pedido (ex.: massa).</div>
          <v-row v-for="(x, i) in livres" :key="'l' + i" dense>
            <v-col cols="6"><v-text-field v-model="x.code" label="Código" density="compact" hide-details /></v-col>
            <v-col cols="4"><v-text-field v-model="x.pct" type="number" label="Até %" density="compact" hide-details /></v-col>
            <v-col cols="2"><v-btn icon="mdi-close" size="small" variant="text" @click="livres.splice(i, 1)" /></v-col>
          </v-row>
          <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-1" @click="livres.push({ code: '', pct: 0 })">Produto</v-btn>
          <template v-if="indices.length || !agro">
            <div class="text-subtitle-2 mt-4 mb-1">Índice de preço por perfil de loja</div>
            <div class="text-caption text-medium-emphasis mb-1">Chave = tipo de loja + porte + região (ex.: T1SE). Multiplica o preço de lista.</div>
            <div class="d-flex flex-wrap ga-2">
              <v-text-field v-for="(x, i) in indices" :key="'p' + i" v-model="x.factor" type="number" step="0.01" :label="x.key" density="compact" hide-details style="max-width:110px" />
            </div>
          </template>
          <div v-if="Object.keys(s.icmsFactorByUf || {}).length" class="text-caption text-medium-emphasis mt-3">
            Fator de ICMS por UF (só exibição): {{ Object.entries(s.icmsFactorByUf).map(([u, f]) => `${u} ${f}`).join(' · ') }}
          </div>
        </v-card>

        <v-card class="pa-4 mb-4">
          <div class="d-flex align-center mb-2">
            <div class="text-subtitle-1 font-weight-bold">Segmentos de cliente</div><v-spacer />
            <v-btn size="small" variant="text" @click="restaurar('clientSegments')">Padrão</v-btn>
          </div>
          <div class="text-caption text-medium-emphasis mb-2">{{ agro
            ? 'Índice = Σ área plantada × peso da cultura.'
            : 'Índice = volume comprado nos últimos 12 meses (galões).' }} Índice mínimo vazio = segmento só manual (ex.: key account).</div>
          <v-table density="compact">
            <thead><tr><th>Código</th><th>Nome</th><th class="text-right">Índice mínimo</th><th></th></tr></thead>
            <tbody>
              <tr v-for="(x, i) in s.clientSegments" :key="i">
                <td><v-text-field v-model="x.code" density="compact" hide-details variant="plain" /></td>
                <td><v-text-field v-model="x.name" density="compact" hide-details variant="plain" /></td>
                <td><v-text-field v-model="x.minIndex" type="number" density="compact" hide-details variant="plain" class="text-right" /></td>
                <td><v-btn icon="mdi-close" size="x-small" variant="text" color="error" @click="s.clientSegments.splice(i, 1)" /></td>
              </tr>
            </tbody>
          </v-table>
          <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-2" @click="s.clientSegments.push({ code: '', name: '', minIndex: null })">Segmento</v-btn>

          <template v-if="agro">
          <div class="text-subtitle-2 mt-4 mb-1">Peso da cultura no índice</div>
          <v-row v-for="(c, i) in culturas" :key="'c' + i" dense>
            <v-col cols="6"><v-text-field v-model="c.culture" label="Cultura" density="compact" hide-details /></v-col>
            <v-col cols="4"><v-text-field v-model="c.weight" type="number" label="Peso" density="compact" hide-details /></v-col>
            <v-col cols="2"><v-btn icon="mdi-close" size="small" variant="text" @click="culturas.splice(i, 1)" /></v-col>
          </v-row>
          <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-1" @click="culturas.push({ culture: '', weight: 1 })">Cultura</v-btn>
          </template>
        </v-card>

        <v-card class="pa-4 mb-4">
          <div class="d-flex align-center mb-2">
            <div class="text-subtitle-1 font-weight-bold">Classes de produto</div><v-spacer />
            <v-btn size="small" variant="text" @click="restaurar('productClasses')">Padrão</v-btn>
          </div>
          <v-table density="compact">
            <thead><tr><th>Código</th><th>Nome</th><th class="text-right">Margem de referência %</th><th></th></tr></thead>
            <tbody>
              <tr v-for="(x, i) in s.productClasses" :key="i">
                <td><v-text-field v-model="x.code" density="compact" hide-details variant="plain" /></td>
                <td><v-text-field v-model="x.name" density="compact" hide-details variant="plain" /></td>
                <td><v-text-field v-model="x.referenceMarginPct" type="number" density="compact" hide-details variant="plain" class="text-right" /></td>
                <td><v-btn icon="mdi-close" size="x-small" variant="text" color="error" @click="s.productClasses.splice(i, 1)" /></td>
              </tr>
            </tbody>
          </v-table>
          <v-btn size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-2" @click="s.productClasses.push({ code: '', name: '', referenceMarginPct: null })">Classe</v-btn>
        </v-card>
      </v-col>
    </v-row>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="4000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
