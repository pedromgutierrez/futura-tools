<script setup>
// DADOS: de onde vem cada informação. ERP (a conectar), carga inicial (planilha + artifact),
// valores provisórios a confirmar com a Futura e o que é criado no próprio sistema.
import { ref, computed, onMounted } from 'vue'
import api, { erroDe } from '../api'
import { num, data } from '../format'

const d = ref(null)
const erro = ref('')
const salvando = ref(null)
const snack = ref({ show: false, text: '', color: 'success' })

async function carregar() {
  try {
    d.value = (await api.get('/api/dados')).data
  } catch (e) {
    erro.value = erroDe(e, 'Não foi possível carregar as fontes de dados.')
  }
}
onMounted(carregar)

async function confirmar(p, sim) {
  salvando.value = p.key
  try {
    const { data: r } = await api.post('/api/dados/confirmar', { key: p.key, confirmado: sim })
    p.confirmado = r.confirmado
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    salvando.value = null
  }
}

const pendentes = computed(() => (d.value?.provisorios || []).filter((p) => !p.confirmado).length)
const STATUS_NEG = { EM_NEGOCIACAO: 'em negociação', AGUARDANDO_AJUSTE: 'aguardando exceção', EM_APROVACAO: 'em aprovação', ENVIADA: 'enviadas', PERDIDA: 'perdidas', OFERTA_INVALIDA: 'com campanha inválida' }
const STATUS_CAMP = { ATIVA: 'ativas', RASCUNHO: 'rascunhos', INATIVA: 'encerradas' }
const soma = (o) => Object.values(o || {}).reduce((a, b) => a + +b, 0)
const lista = (o, nomes) => Object.entries(o || {}).map(([k, v]) => `${v} ${nomes[k] || k.toLowerCase()}`).join(' · ')
const dataHora = (iso) => (iso ? `${data(iso)} ${iso.slice(11, 16)}` : '—')

const ERP_ITENS = [
  ['mdi-receipt-text-outline', 'Pedidos e notas fiscais', 'vendas por cliente e produto: volume, mix, recompra, segmento'],
  ['mdi-account-group-outline', 'Cadastro de clientes', 'CNPJ, endereço, vendedor responsável, situação'],
  ['mdi-tag-outline', 'Produtos e tabela de preço', 'códigos, embalagens, preço de tabela e vigência'],
  ['mdi-cash', 'Custos', 'custo de cada produto para calcular a margem'],
  ['mdi-calendar-clock', 'Condições de pagamento', 'prazos e juros praticados (opcional)'],
]
const PERGUNTAS_TI = [
  'Qual é o ERP (nome e versão)?',
  'Como dá para ler os dados: API, acesso de leitura ao banco (ou uma cópia dele) ou exportação automática de arquivos?',
  'Um usuário só de leitura, com acesso pela internet ou VPN.',
  'Com que frequência atualizar: diária de madrugada basta?',
]
</script>

<template>
  <v-container fluid class="pa-6">
    <div class="mb-4">
      <div class="text-h5 font-weight-bold">Dados</div>
      <div class="text-medium-emphasis text-body-2">De onde vem cada informação do sistema e o que ainda precisa ser confirmado pela Futura.</div>
    </div>

    <v-alert v-if="erro" type="warning" variant="tonal">{{ erro }}</v-alert>
    <v-progress-linear v-else-if="!d" indeterminate color="primary" />

    <template v-else>
      <!-- 1. ERP -->
      <v-card class="pa-5 mb-4">
        <div class="d-flex align-center mb-1">
          <div class="passo"><span class="n">1</span>ERP da Futura</div>
          <v-spacer />
          <v-chip :color="d.erp.conectado ? 'success' : 'grey'" variant="tonal" :prepend-icon="d.erp.conectado ? 'mdi-lan-connect' : 'mdi-lan-disconnect'">{{ d.erp.conectado ? 'Conectado' : 'Ainda não conectado' }}</v-chip>
        </div>
        <p class="ajuda">Quando conectado, o sistema passa a se atualizar sozinho a partir do ERP e a carga inicial (item 2) deixa de ser usada.</p>
        <v-row>
          <v-col cols="12" md="7">
            <div class="text-subtitle-2 mb-2">O que vai vir do ERP</div>
            <div v-for="[ic, t, s] in ERP_ITENS" :key="t" class="d-flex ga-3 mb-2">
              <v-icon color="primary">{{ ic }}</v-icon>
              <div><div class="text-body-2 font-weight-medium">{{ t }}</div><div class="text-caption text-medium-emphasis">{{ s }}</div></div>
            </div>
          </v-col>
          <v-col cols="12" md="5">
            <div class="caixa">
              <div class="text-subtitle-2 mb-2">Para conectar, precisamos da TI da Futura</div>
              <div v-for="(q, i) in PERGUNTAS_TI" :key="i" class="text-body-2 mb-1">{{ i + 1 }}. {{ q }}</div>
            </div>
          </v-col>
        </v-row>
      </v-card>

      <!-- 2. Carga inicial -->
      <v-card class="pa-5 mb-4">
        <div class="d-flex align-center mb-1">
          <div class="passo"><span class="n">2</span>Carga inicial <v-chip size="x-small" variant="tonal" color="warning" class="ml-2">temporária, até o ERP</v-chip></div>
        </div>
        <p class="ajuda">Arquivos que alimentam o sistema hoje. Atenção: as fontes cobrem períodos diferentes, então os números de venda podem não bater entre o Mapa e a Ficha.</p>
        <v-row>
          <v-col v-for="c in d.carga" :key="c.key" cols="12" md="6">
            <v-card variant="outlined" class="pa-4 h-100">
              <div class="d-flex align-center">
                <v-icon class="mr-2" color="primary">{{ c.key === 'planilha' ? 'mdi-microsoft-excel' : 'mdi-language-html5' }}</v-icon>
                <div class="font-weight-bold">{{ c.nome }}</div><v-spacer />
                <v-chip size="x-small" :color="c.disponivel ? 'success' : 'error'" variant="tonal">{{ c.disponivel ? 'carregado' : 'ausente' }}</v-chip>
              </div>
              <div class="text-caption text-medium-emphasis mt-1">
                <template v-if="c.periodo?.de">Vendas de {{ data(c.periodo.de) }} a {{ data(c.periodo.ate) }}</template>
                <template v-else-if="c.periodo?.texto">Vendas de {{ c.periodo.texto }}</template>
                · carregado em {{ dataHora(c.geradoEm) }}
              </div>
              <div class="d-flex flex-wrap ga-4 my-3">
                <div v-for="[t, v] in c.numeros" :key="t"><div class="text-h6 font-weight-bold">{{ num(v, 0) }}</div><div class="text-caption text-medium-emphasis">{{ t }}</div></div>
              </div>
              <div class="text-caption text-medium-emphasis">Alimenta</div>
              <div class="d-flex flex-wrap ga-1 mb-2"><v-chip v-for="a in c.alimenta" :key="a" size="x-small" variant="tonal">{{ a }}</v-chip></div>
              <div class="text-caption"><v-icon size="x-small" class="mr-1">mdi-arrow-right-bold</v-icon>No ERP: {{ c.erp }}</div>
            </v-card>
          </v-col>
        </v-row>
      </v-card>

      <!-- 3. Provisórios -->
      <v-card class="pa-5 mb-4">
        <div class="d-flex align-center mb-1">
          <div class="passo"><span class="n">3</span>Valores a confirmar com a Futura</div>
          <v-spacer />
          <v-chip :color="pendentes ? 'warning' : 'success'" variant="tonal">{{ pendentes ? `${pendentes} pendente${pendentes > 1 ? 's' : ''}` : 'tudo confirmado' }}</v-chip>
        </div>
        <p class="ajuda">Definidos por nós para o sistema funcionar. Revise com a Futura, ajuste onde indicado e marque como confirmado.</p>
        <div v-for="p in d.provisorios" :key="p.key" class="prov" :class="{ ok: p.confirmado }">
          <v-icon :color="p.confirmado ? 'success' : 'warning'">{{ p.confirmado ? 'mdi-check-circle' : 'mdi-alert-circle-outline' }}</v-icon>
          <div class="flex-grow-1" style="min-width:0">
            <div class="font-weight-medium">{{ p.titulo }}</div>
            <div class="text-body-2 text-medium-emphasis">{{ p.valor }}</div>
            <div v-if="p.confirmado" class="text-caption text-success">confirmado por {{ p.confirmado.by }} em {{ data(p.confirmado.at) }}</div>
          </div>
          <v-btn v-if="p.rota" size="small" variant="text" append-icon="mdi-arrow-right" :to="{ name: p.rota, query: p.aba ? { aba: p.aba } : {} }">Ajustar</v-btn>
          <span v-else class="text-caption text-medium-emphasis" style="width:90px">sem tela ainda</span>
          <v-btn v-if="!p.confirmado" size="small" variant="tonal" color="success" :loading="salvando === p.key" @click="confirmar(p, true)">Confirmar</v-btn>
          <v-btn v-else size="small" variant="text" :loading="salvando === p.key" @click="confirmar(p, false)">Desfazer</v-btn>
        </div>
      </v-card>

      <!-- 4. Criado no sistema -->
      <v-card class="pa-5">
        <div class="passo"><span class="n">4</span>Criado no próprio sistema</div>
        <p class="ajuda">Fica guardado no banco de dados do servidor (com backup diário) e não é apagado quando os dados de origem são atualizados.</p>
        <v-row dense>
          <v-col v-for="[ic, t, v, s] in [
            ['mdi-calculator-variant-outline', 'Negociações', soma(d.sistema.negociacoes), lista(d.sistema.negociacoes, STATUS_NEG)],
            ['mdi-package-variant-closed', 'Campanhas', soma(d.sistema.campanhas), lista(d.sistema.campanhas, STATUS_CAMP)],
            ['mdi-check-decagram-outline', 'Exceções', d.sistema.excecoesPendentes + d.sistema.excecoesDecididas, `${d.sistema.excecoesPendentes} pendentes · ${d.sistema.excecoesDecididas} decididas`],
            ['mdi-table-cog', 'Alterações na Matriz', d.sistema.matrizAlteracoes, 'versões gravadas por usuários'],
            ['mdi-store-plus-outline', 'Prospects', d.sistema.prospects, 'lojas cadastradas pelo Mapa'],
            ['mdi-account-outline', 'Usuários', d.sistema.usuarios, 'com acesso ao sistema'],
          ]" :key="t" cols="6" md="4" lg="2">
            <v-card variant="outlined" class="pa-3 h-100">
              <v-icon color="primary" size="small">{{ ic }}</v-icon>
              <div class="text-h6 font-weight-bold">{{ num(v, 0) }}</div>
              <div class="text-body-2 font-weight-medium">{{ t }}</div>
              <div class="text-caption text-medium-emphasis">{{ s || '—' }}</div>
            </v-card>
          </v-col>
        </v-row>
      </v-card>
    </template>
    <v-snackbar v-model="snack.show" :color="snack.color">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.passo { display: flex; align-items: center; font-size: 1.05rem; font-weight: 700; margin-bottom: 6px; }
.passo .n { width: 26px; height: 26px; border-radius: 50%; background: #004299; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 0.8rem; margin-right: 10px; }
.ajuda { font-size: 0.85rem; color: rgba(0, 0, 0, 0.6); margin: 0 0 14px 36px; max-width: 860px; }
.caixa { background: #f4f7fb; border-radius: 10px; padding: 14px 16px; }
.prov { display: flex; align-items: center; gap: 12px; padding: 12px 14px; border: 1px solid rgba(0, 0, 0, 0.08); border-radius: 10px; margin-bottom: 8px; }
.prov.ok { background: #f3faf5; border-color: rgba(46, 158, 91, 0.25); }
</style>
