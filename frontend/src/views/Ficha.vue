<script setup>
// Ficha do cliente (Futura): cadastro, compras da planilha, oportunidades de cross-sell,
// negociações no sistema e a loja no mapa de mercado (CNPJ). Sem :id, busca um cliente.
import { ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { erroDe } from '../api'
import { num, money, data, STATUS_NEGOCIACAO } from '../format'

const route = useRoute()
const router = useRouter()
const f = ref(null)
const erro = ref('')
const loading = ref(false)
const aba = ref('resumo')
const busca = ref('')
const opcoes = ref([])
const buscando = ref(false)

async function carregar() {
  f.value = null
  erro.value = ''
  if (!route.params.id) return
  loading.value = true
  try {
    f.value = (await api.get(`/api/futura/clientes/${route.params.id}/ficha`)).data
    if (route.query.aba) aba.value = route.query.aba
  } catch (e) {
    erro.value = erroDe(e)
  } finally {
    loading.value = false
  }
}
watch(() => route.params.id, carregar, { immediate: true })

async function sugestoes() {
  if (!opcoes.value.length) opcoes.value = (await api.get('/api/clients', { params: { carteira: 1 } })).data.slice(0, 30)
}
let t
watch(busca, (q) => {
  clearTimeout(t)
  if (!q || q.length < 2) return
  t = setTimeout(async () => {
    buscando.value = true
    try { opcoes.value = (await api.get('/api/clients', { params: { q } })).data } finally { buscando.value = false }
  }, 250)
})
const abrir = (id) => id && router.push({ name: 'ficha', params: { id } })

const c = computed(() => f.value?.cliente)
const k = computed(() => f.value?.compras)
const maxSerie = computed(() => Math.max(1, ...(k.value?.serie || []).map((s) => s.gal)))
const maxMix = computed(() => Math.max(1, ...(k.value?.mix || []).map((m) => m.pct)))
const novo = computed(() => !k.value || ['Novo', 'Comprou 1 vez'].includes(c.value?.purchaseStatus))

const RECOMPRA = {
  EM_DIA: ['Em dia', 'success', 'mdi-check-circle-outline'],
  HORA_DE_LIGAR: ['Hora de ligar', 'warning', 'mdi-phone-outline'],
  ATRASADO: ['Atrasado', 'error', 'mdi-alert-outline'],
  SEM_HISTORICO: ['Pouco histórico', 'grey', 'mdi-help-circle-outline'],
}
const TEND = { ALTA: ['mdi-trending-up', 'success'], ESTAVEL: ['mdi-trending-neutral', 'grey'], QUEDA: ['mdi-trending-down', 'error'] }
const TIPO = { T: 'Loja de tintas', M: 'Material de construção', AT: 'Atacado de tintas', AM: 'Atacado de material', S: 'Supermercado', F: 'Ferragem' }
const PORTE = { 1: 'Pequeno', 2: 'Médio', 3: 'Grande' }
const mes = (m) => { const [a, b] = m.split('-'); return ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'][+b - 1] + '/' + a.slice(2) }
const negociar = (kit = false) => router.push({ name: 'negociar', query: { clientId: c.value.id, nome: c.value.name, ...(kit ? { kit: 1 } : {}) } })
const fone = (x) => (x && x.length >= 10 ? `(${x.slice(0, 2)}) ${x.slice(2, -4)}-${x.slice(-4)}` : x)
</script>

<template>
  <v-container fluid class="pa-6">
    <!-- Sem cliente: busca -->
    <v-card v-if="!route.params.id" class="pa-6 mx-auto" max-width="640">
      <div class="text-h6 font-weight-bold mb-1">Ficha do cliente</div>
      <div class="text-medium-emphasis mb-4">Busque pelo nome, CNPJ ou código ERP. Também dá para abrir pela Carteira ou pelo Mapa.</div>
      <v-autocomplete
        v-model:search="busca" :items="opcoes" item-title="name" item-value="id" :loading="buscando" no-filter autofocus
        label="Cliente" variant="outlined" rounded="lg" prepend-inner-icon="mdi-magnify" @update:model-value="abrir" @focus="sugestoes"
        :no-data-text="busca && busca.length >= 2 ? 'Nenhum cliente encontrado' : 'Digite ao menos 2 letras'"
      >
        <template #item="{ props, item }">
          <v-list-item v-bind="props" :subtitle="[item.raw.erpCode, item.raw.city, item.raw.state, item.raw.volume12m ? `${Math.round(item.raw.volume12m).toLocaleString('pt-BR')} gal/ano` : ''].filter(Boolean).join(' · ')" />
        </template>
      </v-autocomplete>
    </v-card>

    <v-progress-linear v-else-if="loading" indeterminate color="primary" />
    <v-alert v-else-if="erro" type="error" variant="tonal">{{ erro }}</v-alert>

    <template v-else-if="f">
      <!-- Cabeçalho -->
      <div class="d-flex flex-wrap align-start ga-3 mb-4">
        <div>
          <div class="text-h5 font-weight-bold">{{ c.name }}</div>
          <div class="text-medium-emphasis">
            {{ [c.erpCode && `ERP ${c.erpCode}`, c.city, c.state, c.region].filter(Boolean).join(' · ') }}
            <template v-if="c.owner"> · carteira de {{ c.owner }}</template>
          </div>
          <div class="d-flex flex-wrap ga-2 mt-2">
            <v-chip v-if="c.segment" size="small" color="primary" variant="flat">{{ c.segment }}</v-chip>
            <v-chip v-if="c.purchaseStatus" size="small" variant="tonal">{{ c.purchaseStatus }}</v-chip>
            <v-chip v-if="k" size="small" :color="RECOMPRA[k.recompra][1]" variant="tonal" :prepend-icon="RECOMPRA[k.recompra][2]">{{ RECOMPRA[k.recompra][0] }}</v-chip>
            <v-chip v-if="c.storeType" size="small" variant="outlined">{{ TIPO[c.storeType] || c.storeType }}<template v-if="c.porte"> · {{ PORTE[c.porte] }}</template></v-chip>
            <v-chip v-if="c.negotiatorCode" size="small" variant="outlined">Negociador {{ c.negotiatorCode }}</v-chip>
          </div>
        </div>
        <v-spacer />
        <v-btn v-if="novo" variant="tonal" prepend-icon="mdi-package-variant-plus" @click="negociar(true)">Kit de entrada</v-btn>
        <v-btn color="primary" prepend-icon="mdi-calculator-variant-outline" @click="negociar()">Negociar</v-btn>
      </div>

      <v-card>
        <v-tabs v-model="aba" color="primary" density="comfortable" show-arrows>
          <v-tab value="resumo">Resumo</v-tab>
          <v-tab value="compras">Compras</v-tab>
          <v-tab value="oportunidades">Oportunidades<v-badge v-if="k?.oportunidades.length" :content="k.oportunidades.length" color="secondary" inline /></v-tab>
          <v-tab value="negociacoes">Negociações<v-badge v-if="f.negociacoes.length" :content="f.negociacoes.length" color="grey" inline /></v-tab>
          <v-tab value="loja">Contato</v-tab>
        </v-tabs>
        <v-divider />

        <v-window v-model="aba" class="pa-4">
          <!-- Resumo -->
          <v-window-item value="resumo">
            <v-alert v-if="!k" type="info" variant="tonal" class="mb-4">
              {{ f.comprasDisponiveis ? 'Sem compras na base de vendas — cliente novo ou prospect.' : 'Histórico de compras ainda não carregado no servidor (tools/futura/build_compras.py).' }}
            </v-alert>
            <v-row v-if="k" dense>
              <v-col v-for="[t, v, s] in [
                ['Volume 12 meses', `${num(k.volumeGal12m, 0)} gal`, `faixa ${k.faixa} de 5 da base`],
                ['Pedidos', num(k.pedidos, 0), `ticket médio ${num(k.ticketGal, 0)} gal`],
                ['Intervalo entre pedidos', k.intervaloDias ? `${k.intervaloDias} dias` : '—', `primeira compra ${data(k.primeira)}`],
                ['Última compra', data(k.ultima), k.diasDesdeUltima !== null ? `${k.diasDesdeUltima} dias antes do fim da base (${data(f.baseAte)})` : ''],
              ]" :key="t" cols="6" md="3">
                <v-card variant="outlined" class="pa-3 h-100">
                  <div class="text-caption text-medium-emphasis">{{ t }}</div>
                  <div class="text-h6 font-weight-bold">{{ v }}</div>
                  <div class="text-caption text-medium-emphasis">{{ s }}</div>
                </v-card>
              </v-col>
            </v-row>
            <v-row v-if="k" class="mt-2">
              <v-col cols="12" md="7">
                <div class="d-flex align-center mb-2">
                  <div class="text-subtitle-2 font-weight-bold">Volume por mês (gal)</div>
                  <v-spacer />
                  <span v-if="k.tendencia" class="text-caption" :class="`text-${TEND[k.tendencia][1]}`">
                    <v-icon size="small">{{ TEND[k.tendencia][0] }}</v-icon> {{ k.tendenciaPct > 0 ? '+' : '' }}{{ num(k.tendenciaPct, 0) }}% nos últimos 3 meses
                  </span>
                </div>
                <div class="d-flex align-end ga-1" style="height:140px">
                  <div v-for="s in k.serie" :key="s.mes" class="d-flex flex-column align-center flex-grow-1" style="height:100%">
                    <div class="flex-grow-1 d-flex align-end w-100">
                      <div class="w-100 rounded-t" :title="`${num(s.gal, 0)} gal`" :style="{ height: (s.gal / maxSerie * 100) + '%', minHeight: s.gal ? '2px' : '0', background: '#004299' }" />
                    </div>
                    <div class="text-caption text-medium-emphasis mt-1">{{ mes(s.mes) }}</div>
                  </div>
                </div>
              </v-col>
              <v-col cols="12" md="5">
                <div class="text-subtitle-2 font-weight-bold mb-2">Mix por linha</div>
                <div v-for="m in k.mix" :key="m.portfolio" class="mb-2">
                  <div class="d-flex text-caption"><span>{{ m.portfolio }}</span><v-spacer /><span class="num">{{ num(m.pct, 0) }}% · {{ num(m.gal, 0) }} gal</span></div>
                  <v-progress-linear :model-value="m.pct / maxMix * 100" color="secondary" height="8" rounded />
                </div>
              </v-col>
            </v-row>
            <v-row class="mt-2">
              <v-col cols="12" md="6">
                <v-card variant="outlined" class="pa-3">
                  <div class="text-subtitle-2 font-weight-bold mb-1">No sistema</div>
                  <div class="text-body-2">{{ f.resumoNegociacoes.total }} negociação(ões)<template v-if="f.resumoNegociacoes.ultima"> · última em {{ data(f.resumoNegociacoes.ultima) }}</template></div>
                  <div v-if="f.resumoNegociacoes.valorEnviado" class="text-body-2">Enviado: {{ money(f.resumoNegociacoes.valorEnviado) }}</div>
                </v-card>
              </v-col>
              <v-col v-if="k?.oportunidades.length" cols="12" md="6">
                <v-card variant="outlined" class="pa-3" style="cursor:pointer" @click="aba = 'oportunidades'">
                  <div class="text-subtitle-2 font-weight-bold mb-1">Oportunidade principal</div>
                  <div class="text-body-2">{{ k.oportunidades[0].name }} ({{ k.oportunidades[0].code }}) — {{ k.oportunidades[0].penetracaoPct }}% das revendas parecidas compram.</div>
                </v-card>
              </v-col>
            </v-row>
          </v-window-item>

          <!-- Compras -->
          <v-window-item value="compras">
            <v-alert v-if="!k" type="info" variant="tonal">Sem compras na base de vendas.</v-alert>
            <template v-else>
              <div class="text-caption text-medium-emphasis mb-2">Os 15 produtos (linha + embalagem) com mais volume no período da planilha.</div>
              <v-table density="compact">
                <thead><tr><th>Produto</th><th>Linha</th><th class="text-right">Galões</th><th class="text-right">% do cliente</th><th class="text-right">Pedidos</th><th>Última</th></tr></thead>
                <tbody>
                  <tr v-for="p in k.produtos" :key="p.code">
                    <td>{{ p.name }} <span class="text-caption text-medium-emphasis">{{ p.code }}</span></td>
                    <td>{{ p.portfolio }}</td>
                    <td class="num">{{ num(p.gal, 0) }}</td>
                    <td class="num">{{ num(p.gal / k.volumeGal * 100, 1) }}%</td>
                    <td class="num">{{ p.pedidos }}</td>
                    <td>{{ data(p.ultima) }}</td>
                  </tr>
                </tbody>
              </v-table>
            </template>
          </v-window-item>

          <!-- Oportunidades -->
          <v-window-item value="oportunidades">
            <div class="text-caption text-medium-emphasis mb-2">
              Produtos que pelo menos 40% das revendas da mesma faixa de volume compram e este cliente não. Volume de referência = mediana anual de quem compra.
            </div>
            <v-alert v-if="!k?.oportunidades.length" type="info" variant="tonal">Nenhuma lacuna relevante no mix (ou sem histórico).</v-alert>
            <v-table v-else density="compact">
              <thead><tr><th>Produto</th><th>Linha</th><th class="text-right">Revendas parecidas que compram</th><th class="text-right">Volume ref. (gal/ano)</th><th></th></tr></thead>
              <tbody>
                <tr v-for="o in k.oportunidades" :key="o.code">
                  <td>{{ o.name }} <span class="text-caption text-medium-emphasis">{{ o.code }}</span></td>
                  <td>{{ o.portfolio }}</td>
                  <td class="num">{{ o.penetracaoPct }}%</td>
                  <td class="num">{{ num(o.volumeRefGal12m, 0) }}</td>
                  <td class="text-right"><v-btn size="small" variant="text" color="primary" @click="negociar()">Negociar</v-btn></td>
                </tr>
              </tbody>
            </v-table>
          </v-window-item>

          <!-- Negociações -->
          <v-window-item value="negociacoes">
            <v-alert v-if="!f.negociacoes.length" type="info" variant="tonal">Nenhuma negociação no sistema para este cliente.</v-alert>
            <v-table v-else density="compact">
              <thead><tr><th>#</th><th>Período</th><th>Tipo</th><th>Pagamento</th><th class="text-right">Negociado</th><th>Margem</th><th>Status</th><th>Criada</th></tr></thead>
              <tbody>
                <tr v-for="n in f.negociacoes" :key="n.id" style="cursor:pointer" @click="router.push({ name: 'negociar', params: { id: n.id } })">
                  <td>{{ n.id }}</td><td>{{ n.season }}</td>
                  <td>{{ n.offer || 'Venda transacional' }}</td>
                  <td>{{ n.payment === 'A_VISTA' ? 'À vista' : 'A prazo' }}</td>
                  <td class="num">{{ money(n.negotiatedTotal, n.currency) }}</td>
                  <td><v-chip v-if="n.marginStatus" size="x-small" variant="tonal" :color="{ OK: 'success', LIMITE: 'warning', ABAIXO: 'error' }[n.marginStatus]">{{ n.marginStatus }}</v-chip></td>
                  <td><v-chip size="small" :color="(STATUS_NEGOCIACAO[n.status] || [])[1]" variant="tonal">{{ (STATUS_NEGOCIACAO[n.status] || [n.status])[0] }}</v-chip></td>
                  <td>{{ data(n.createdAt) }} <span class="text-caption text-medium-emphasis">{{ n.createdBy }}</span></td>
                </tr>
              </tbody>
            </v-table>
          </v-window-item>

          <!-- Loja -->
          <v-window-item value="loja">
            <v-row>
              <v-col cols="12" md="6">
                <div class="text-subtitle-2 font-weight-bold mb-2">Cadastro</div>
                <v-table density="compact">
                  <tbody>
                    <tr><td class="text-medium-emphasis">CNPJ (raiz)</td><td>{{ c.document || '—' }}</td></tr>
                    <tr><td class="text-medium-emphasis">Código ERP</td><td>{{ c.erpCode || '—' }}</td></tr>
                    <tr><td class="text-medium-emphasis">Município</td><td>{{ [c.city, c.state].filter(Boolean).join(' / ') || '—' }}</td></tr>
                    <tr><td class="text-medium-emphasis">Região</td><td>{{ c.region || '—' }}</td></tr>
                    <tr><td class="text-medium-emphasis">Segmento</td><td>{{ c.segment || '—' }} <span class="text-caption text-medium-emphasis">({{ c.segmentSource === 'MANUAL' ? 'manual' : 'automático' }})</span></td></tr>
                    <tr v-if="c.icmsFactor"><td class="text-medium-emphasis">Fator ICMS</td><td>{{ num(c.icmsFactor, 4) }}</td></tr>
                  </tbody>
                </v-table>
              </v-col>
              <v-col cols="12" md="6">
                <div class="text-subtitle-2 font-weight-bold mb-2">Loja no mapa de mercado</div>
                <v-alert v-if="!f.loja" type="info" variant="tonal" density="compact">Loja não encontrada pelo CNPJ no município.</v-alert>
                <v-table v-else density="compact">
                  <tbody>
                    <tr><td class="text-medium-emphasis">Razão / fantasia</td><td>{{ f.loja.nome }}</td></tr>
                    <tr><td class="text-medium-emphasis">Endereço</td><td>{{ f.loja.endereco }}<template v-if="f.loja.bairro"> — {{ f.loja.bairro }}</template><template v-if="f.loja.cep"> · CEP {{ f.loja.cep }}</template></td></tr>
                    <tr v-if="f.loja.fone1"><td class="text-medium-emphasis">Telefone</td><td><a :href="`tel:${f.loja.fone1}`">{{ fone(f.loja.fone1) }}</a><template v-if="f.loja.fone2"> · <a :href="`tel:${f.loja.fone2}`">{{ fone(f.loja.fone2) }}</a></template></td></tr>
                    <tr v-if="f.loja.email"><td class="text-medium-emphasis">E-mail</td><td><a :href="`mailto:${f.loja.email}`">{{ f.loja.email }}</a></td></tr>
                    <tr><td class="text-medium-emphasis">Tipo / porte</td><td>{{ TIPO[f.loja.tipo] || f.loja.tipo }} · {{ PORTE[f.loja.porte] || '—' }}</td></tr>
                    <tr v-if="f.loja.capital"><td class="text-medium-emphasis">Capital social</td><td>{{ money(f.loja.capital) }}</td></tr>
                    <tr v-if="f.loja.rede > 1"><td class="text-medium-emphasis">Rede</td><td>{{ f.loja.rede }} lojas no mesmo CNPJ</td></tr>
                  </tbody>
                </v-table>
              </v-col>
            </v-row>
          </v-window-item>
        </v-window>
      </v-card>
    </template>
  </v-container>
</template>
