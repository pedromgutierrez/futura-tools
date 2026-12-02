<script setup>
// PRODUTOS: o catálogo que a Futura vende — linha, classe, embalagem, preço de tabela,
// custo e margem (só para quem vê custo) e o volume vendido na base de vendas.
import { ref, computed, onMounted } from 'vue'
import api from '../api'
import { useAuth } from '../stores/auth'
import { num, money, data } from '../format'

const auth = useAuth()
const produtos = ref([])
const tabela = ref(null)
const vendas = ref({ periodo: null, produtos: {} })
const carregando = ref(true)
const busca = ref('')
const linha = ref(null)
const classe = ref(null)
const so = ref(null) // null | 'sem-preco' | 'livre'

onMounted(async () => {
  try {
    await auth.loadMe()
    const [p, l, v] = await Promise.all([
      api.get('/api/products', { params: { todos: 1 } }),
      api.get('/api/price-lists'),
      api.get('/api/futura/produtos/vendas').catch(() => ({ data: { periodo: null, produtos: {} } })),
    ])
    produtos.value = p.data
    vendas.value = v.data
    const atual = l.data.find((x) => x.kind === 'PADRAO') || l.data[0]
    if (atual) tabela.value = (await api.get(`/api/price-lists/${atual.id}`)).data
  } finally {
    carregando.value = false
  }
})

const cfg = computed(() => auth.settings || { productClasses: [], freeDiscountProducts: {} })
const nomeClasse = (c) => cfg.value.productClasses.find((x) => x.code === c)?.name || c
const precoPorCodigo = computed(() => new Map((tabela.value?.items || []).map((i) => [i.code, i])))
const totalGal = computed(() => Object.values(vendas.value.produtos || {}).reduce((s, x) => s + (x.gal || 0), 0) || 1)
const EMB = { LT: 'Lata', BD: 'Balde', GL: 'Galão', QT: 'Quarto', GP: 'Galão plástico', ML: 'Mililitros', L: 'Litro' }
const embalagem = (u) => EMB[u] || u || '—'
const veCusto = computed(() => (tabela.value?.items || []).some((i) => i.managementCost != null))

const linhas = computed(() => {
  const c = {}
  for (const p of produtos.value) c[p.portfolioSegment || 'Outros'] = (c[p.portfolioSegment || 'Outros'] || 0) + 1
  return Object.entries(c).sort((a, b) => b[1] - a[1])
})
const lista = computed(() => {
  const q = busca.value.trim().toLowerCase()
  return produtos.value
    .map((p) => {
      const it = precoPorCodigo.value.get(p.code)
      const v = vendas.value.produtos?.[p.code]
      const margem = it && it.managementCost != null && it.listPrice > 0 ? (1 - it.managementCost / it.listPrice) * 100 : null
      return { ...p, preco: it?.listPrice ?? null, custo: it?.managementCost ?? null, margem, gal: v?.gal || 0, skus: v?.skus, livre: cfg.value.freeDiscountProducts?.[p.code] }
    })
    .filter((p) => (!q || `${p.name} ${p.code}`.toLowerCase().includes(q))
      && (!linha.value || (p.portfolioSegment || 'Outros') === linha.value)
      && (!classe.value || p.productClass === classe.value)
      && (so.value !== 'sem-preco' || p.preco === null)
      && (so.value !== 'livre' || p.livre))
    .sort((a, b) => b.gal - a.gal || a.name.localeCompare(b.name))
})
const semPreco = computed(() => produtos.value.filter((p) => !precoPorCodigo.value.has(p.code)).length)

const headers = computed(() => [
  { title: 'Produto', key: 'name' },
  { title: 'Linha', key: 'portfolioSegment' },
  { title: 'Classe', key: 'productClass' },
  { title: 'Embalagem', key: 'emb', sortable: false },
  { title: 'Preço de tabela', key: 'preco', align: 'end' },
  ...(veCusto.value ? [{ title: 'Custo', key: 'custo', align: 'end' }, { title: 'Margem na tabela', key: 'margem', align: 'end' }] : []),
  { title: 'Vendido (gal)', key: 'gal', align: 'end' },
  { title: '% das vendas', key: 'share', align: 'end', sortable: false },
])
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="d-flex align-center mb-4 flex-wrap ga-3">
      <div>
        <div class="text-h5 font-weight-bold">Produtos</div>
        <div class="text-medium-emphasis text-body-2">
          O que a Futura vende, com o preço da {{ tabela?.name || 'tabela vigente' }}
          <template v-if="vendas.periodo"> e o volume vendido de {{ data(vendas.periodo.from) }} a {{ data(vendas.periodo.to) }}</template>. Mais vendidos primeiro.
        </div>
      </div>
    </div>

    <v-row dense class="mb-3">
      <v-col cols="6" md="3">
        <v-card class="pa-3 h-100"><div class="text-caption text-medium-emphasis">Produtos</div><div class="text-h5 font-weight-bold">{{ num(produtos.length, 0) }}</div><div class="text-caption text-medium-emphasis">linha + embalagem (as cores ficam juntas)</div></v-card>
      </v-col>
      <v-col cols="6" md="3">
        <v-card class="pa-3 h-100"><div class="text-caption text-medium-emphasis">Na tabela de preço</div><div class="text-h5 font-weight-bold">{{ num(produtos.length - semPreco, 0) }}</div>
          <div class="text-caption" :class="semPreco ? 'text-warning' : 'text-medium-emphasis'">{{ semPreco ? `${semPreco} sem preço: não aparecem para negociar` : 'todos com preço' }}</div></v-card>
      </v-col>
      <v-col cols="12" md="6">
        <v-card class="pa-3 h-100">
          <div class="text-caption text-medium-emphasis mb-1">Linhas</div>
          <div class="d-flex flex-wrap ga-2">
            <v-chip v-for="[l, n] in linhas" :key="l" size="small" :variant="linha === l ? 'flat' : 'tonal'" color="primary" @click="linha = linha === l ? null : l">{{ l }} · {{ n }}</v-chip>
          </div>
        </v-card>
      </v-col>
    </v-row>

    <v-card>
      <div class="d-flex flex-wrap ga-3 pa-4 align-center">
        <v-text-field v-model="busca" prepend-inner-icon="mdi-magnify" placeholder="Nome ou código" hide-details density="compact" style="max-width:300px" />
        <v-select v-model="classe" :items="cfg.productClasses.map((c) => ({ title: c.name, value: c.code }))" label="Classe" clearable hide-details density="compact" style="max-width:240px" />
        <v-btn-toggle v-model="so" density="compact" color="primary" variant="outlined" divided>
          <v-btn value="sem-preco" size="small">Sem preço</v-btn>
          <v-btn value="livre" size="small">Desconto livre</v-btn>
        </v-btn-toggle>
        <v-spacer />
        <span class="text-body-2 text-medium-emphasis">{{ num(lista.length, 0) }} produtos</span>
      </div>
      <v-data-table :headers="headers" :items="lista" :loading="carregando" density="comfortable" items-per-page="50" hover>
        <template #item.name="{ item }">
          <div class="font-weight-medium">{{ item.name }}</div>
          <div class="text-caption text-medium-emphasis">{{ item.code }}<template v-if="item.skus > 1"> · {{ item.skus }} cores/variações</template></div>
        </template>
        <template #item.portfolioSegment="{ item }">{{ item.portfolioSegment || '—' }}</template>
        <template #item.productClass="{ item }">{{ nomeClasse(item.productClass) }}</template>
        <template #item.emb="{ item }">{{ embalagem(item.unit) }}</template>
        <template #item.preco="{ item }">
          <span v-if="item.preco !== null" class="num">{{ money(item.preco) }}</span>
          <v-chip v-else size="x-small" color="warning" variant="tonal">sem preço</v-chip>
          <div v-if="item.livre" class="text-caption text-primary">desconto livre até {{ num(item.livre, 0) }}%</div>
        </template>
        <template #item.custo="{ item }"><span class="num">{{ item.custo !== null ? money(item.custo) : '—' }}</span></template>
        <template #item.margem="{ item }">
          <span v-if="item.margem !== null" class="num" :class="item.margem < (cfg.orderMargin?.minPct || 0) ? 'text-error' : ''">{{ num(item.margem, 1) }}%</span>
          <span v-else>—</span>
        </template>
        <template #item.gal="{ item }"><span class="num">{{ item.gal ? num(item.gal, 0) : '—' }}</span></template>
        <template #item.share="{ item }">
          <div v-if="item.gal" class="d-flex align-center justify-end ga-2">
            <v-progress-linear :model-value="item.gal / totalGal * 100 * 5" color="secondary" height="6" rounded style="width:60px" />
            <span class="num text-caption">{{ num(item.gal / totalGal * 100, 1) }}%</span>
          </div>
        </template>
      </v-data-table>
    </v-card>
  </v-container>
</template>
