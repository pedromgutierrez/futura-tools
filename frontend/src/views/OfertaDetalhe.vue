<script setup>
// Detalhe/edição da oferta estruturada (spec v2 §5): itens + grupos + combos + restrições.
// Rascunho é editável e salvo aos poucos; ativa é só leitura (copie para editar).
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { num } from '../format'
import { useVocab } from '../vocab'

const auth = useAuth()
const { agro, periodo } = useVocab()
const route = useRoute()
const router = useRouter()
const o = ref(null)
const listas = ref([])
const produtos = ref([])
const salvando = ref(false)
const snack = ref({ show: false, text: '', color: 'success' })
const combosDe = ref(null) // item aberto no diálogo de combos

const editavel = computed(() => auth.isPricing && o.value?.status === 'RASCUNHO')
const cfg = computed(() => auth.settings || { roles: [], channels: [] })
const nomeItem = (code) => {
  const i = o.value.items.find((x) => x.code === code)
  return i ? `${code} · ${nomeProduto(i.productId) || '—'}` : code
}
const nomeProduto = (id) => produtos.value.find((p) => String(p.id) === String(id))?.name
const refs = computed(() => ({
  ITEM: o.value.items.map((i) => ({ title: nomeItem(i.code), value: i.code })),
  GRUPO: o.value.groups.map((g) => ({ title: `${g.code} · ${g.name}`, value: g.code })),
}))
const gruposDoItem = (code) => o.value.groups.filter((g) => g.items.includes(code)).map((g) => g.name).join(', ')

async function carregar() {
  const [a, b, c] = await Promise.all([api.get(`/api/offers/${route.params.id}`), api.get('/api/price-lists'), api.get('/api/products'), auth.loadMe()])
  o.value = a.data
  o.value.roleAutonomyCapPct = { ...(o.value.roleAutonomyCapPct || {}) }
  o.value.groups = o.value.groups || []
  listas.value = b.data
  produtos.value = c.data
}
onMounted(carregar)

async function salvar() {
  salvando.value = true
  try {
    const payload = {
      ...o.value,
      items: o.value.items.map(({ productName, productClass, unit, ...i }) => i),
      roleAutonomyCapPct: Object.fromEntries(Object.entries(o.value.roleAutonomyCapPct).filter(([, v]) => v !== '' && v !== null)),
    }
    await api.put(`/api/offers/${o.value.id}`, payload)
    await carregar()
    snack.value = { show: true, text: 'Rascunho salvo.', color: 'success' }
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  } finally {
    salvando.value = false
  }
}
async function acao(nome) {
  try {
    const { data: r } = await api.post(`/api/offers/${o.value.id}/${nome}`)
    if (nome === 'copiar') return router.push({ name: 'oferta', params: { id: r.id } }).then(carregar)
    await carregar()
    snack.value = { show: true, text: nome === 'ativar' ? 'Oferta ativada.' : 'Oferta desativada.', color: 'success' }
  } catch (e) {
    snack.value = { show: true, text: erroDe(e), color: 'error' }
  }
}
function novoItem() {
  let n = o.value.items.length + 1
  while (o.value.items.some((i) => i.code === `I${n}`)) n++
  const code = `I${n}`
  // Tintas: "dose" = meta em embalagens; gatilho 50%, objetivo 100% e máximo 200% da meta.
  o.value.items.push(agro.value
    ? { code, productId: null, locomotive: false, adoptionPct: 100, usePct: 100, dose: 0, msOfferPct: 0, msTriggerPct: 10,
        msObjectivePct: 50, msMaxPct: 100, maxDiscountPct: 0, combos: [{ type: 'ITEM', ref: code, discountPct: 0 }] }
    : { code, productId: null, locomotive: false, adoptionPct: 100, usePct: 100, dose: 10, msOfferPct: 0, msTriggerPct: 50,
        msObjectivePct: 100, msMaxPct: 200, maxDiscountPct: 0, combos: [{ type: 'ITEM', ref: code, discountPct: 0 }] })
}
function removerItem(k) {
  const code = o.value.items[k].code
  o.value.items.splice(k, 1)
  o.value.items.forEach((i) => (i.combos = i.combos.filter((c) => !(c.type === 'ITEM' && c.ref === code))))
  o.value.groups.forEach((g) => (g.items = g.items.filter((c) => c !== code)))
}
function novoGrupo() {
  let n = o.value.groups.length + 1
  while (o.value.groups.some((g) => g.code === `G${n}`)) n++
  o.value.groups.push({ code: `G${n}`, name: `Grupo ${n}`, items: [], msTriggerPct: null, msObjectivePct: null })
}
function removerGrupo(k) {
  const code = o.value.groups[k].code
  o.value.groups.splice(k, 1)
  o.value.items.forEach((i) => (i.combos = i.combos.filter((c) => !(c.type === 'GRUPO' && c.ref === code))))
}
const somaCombos = (i) => i.combos.reduce((a, c) => a + (+c.discountPct || 0), 0)

const campos = computed(() => (agro.value
  ? [['adoptionPct', '% Adoção', 1], ['usePct', '% Uso', 1], ['dose', 'Dose', 4], ['msOfferPct', 'MS% oferta', 0], ['msTriggerPct', 'MS% gatilho', 0],
      ['msObjectivePct', 'MS% objetivo', 0], ['msMaxPct', 'MS% máximo', 0], ['maxDiscountPct', 'Desc. máx %', 1]]
  : [['dose', 'Meta (emb.)', 0], ['msOfferPct', 'Mínimo % meta', 0], ['msTriggerPct', 'Gatilho % meta', 0],
      ['msObjectivePct', 'Objetivo % meta', 0], ['msMaxPct', 'Máximo % meta', 0], ['maxDiscountPct', 'Desc. máx %', 1]]))
</script>

<template>
  <v-container v-if="o" fluid class="pa-6">
    <div class="d-flex align-center mb-4 ga-2">
      <v-btn icon="mdi-arrow-left" variant="text" :to="{ name: 'ofertas' }" />
      <div class="text-h5 font-weight-bold">{{ o.name }}</div>
      <v-chip variant="tonal" :color="{ RASCUNHO: 'warning', ATIVA: 'success', INATIVA: 'grey' }[o.status]">{{ o.status }}</v-chip>
      <v-spacer />
      <template v-if="auth.isPricing">
        <v-btn variant="text" prepend-icon="mdi-content-copy" @click="acao('copiar')">Copiar</v-btn>
        <v-btn v-if="o.status === 'ATIVA'" variant="text" color="error" @click="acao('desativar')">Desativar</v-btn>
        <template v-if="editavel">
          <v-btn variant="tonal" :loading="salvando" prepend-icon="mdi-content-save-outline" @click="salvar">Salvar rascunho</v-btn>
          <v-btn color="primary" prepend-icon="mdi-check" @click="acao('ativar')">Ativar</v-btn>
        </template>
      </template>
    </div>

    <v-alert v-if="editavel && o.problemsToActivate?.length" type="info" variant="tonal" class="mb-4" title="Para ativar">
      <div v-for="(p, k) in o.problemsToActivate" :key="k">• {{ p }}</div>
    </v-alert>

    <v-card class="pa-5 mb-4">
      <v-row dense>
        <v-col cols="12" md="4"><v-text-field v-model="o.name" label="Nome" :disabled="!editavel" hide-details /></v-col>
        <v-col v-if="agro" cols="6" md="2"><v-text-field v-model="o.culture" label="Cultura" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-select v-model="o.season" :items="[...new Set(listas.map((l) => l.season))]" :label="periodo" variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.validFrom" type="date" label="Início" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.validTo" type="date" label="Fim" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-select v-model="o.priceListId" :items="listas" item-title="name" item-value="id" label="Lista de preços" variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-combobox v-model="o.regionals" :label="agro ? 'Regionais' : 'Regiões (vazio = todas)'" multiple chips closable-chips variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-select v-model="o.paymentModalities" :items="[{ title: 'A prazo', value: 'A_PRAZO' }, { title: 'À vista', value: 'A_VISTA' }]" label="Modalidades de pagamento" multiple chips variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-select v-model="o.channels" :items="cfg.channels.map((c) => ({ title: c.name, value: c.code }))" label="Canais (vazio = todos)" multiple chips variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
      </v-row>
      <div class="text-subtitle-2 mt-4">Restrições</div>
      <v-row dense align="center">
        <v-col cols="12" md="3"><v-switch v-model="o.noExtraAutonomy" color="primary" label="Sem autonomia adicional" :disabled="!editavel" hide-details density="compact" /></v-col>
        <v-col cols="12" md="3"><v-switch v-model="o.hidePrices" color="primary" label="Sem preços visíveis (só o total)" :disabled="!editavel" hide-details density="compact" /></v-col>
        <template v-if="!o.noExtraAutonomy">
          <v-col v-for="p in cfg.roles" :key="p.code" cols="6" md="2">
            <v-text-field v-model="o.roleAutonomyCapPct[p.code]" type="number" :label="`Limite ${p.name} %`" placeholder="matriz" :disabled="!editavel" hide-details density="compact" persistent-placeholder />
          </v-col>
        </template>
      </v-row>
      <div class="text-caption text-medium-emphasis mt-1">Limite por papel vazio = vale o da matriz. Preenchido, vale o menor entre oferta e matriz.</div>
    </v-card>

    <v-card class="mb-4">
      <div class="px-4 py-3 d-flex align-center" style="background:#dfeaf7">
        <span class="font-weight-bold">Itens</span>
        <span class="text-caption text-medium-emphasis ml-2">{{ agro
          ? 'desconto do item = Σ (desconto do combo × progresso do catalisador entre gatilho e objetivo), até o desconto máximo (0 = sem teto)'
          : 'meta em embalagens por loja; desconto do item = Σ (desconto do combo × quanto o catalisador andou entre o gatilho e o objetivo da meta), até o desconto máximo (0 = sem teto)' }}</span>
        <v-spacer /><v-btn v-if="editavel" size="small" variant="tonal" prepend-icon="mdi-plus" @click="novoItem">Item</v-btn>
      </div>
      <v-table density="compact">
        <thead>
          <tr><th>Item</th><th style="min-width:240px">Produto</th><th v-for="[k, t] in campos" :key="k" class="text-right">{{ t }}</th><th class="text-right">Combos</th><th></th></tr>
        </thead>
        <tbody>
          <tr v-for="(i, k) in o.items" :key="i.code">
            <td class="text-no-wrap">
              {{ i.code }}
              <v-icon v-if="i.locomotive" size="x-small" color="amber" title="Locomotiva">mdi-star</v-icon>
              <div class="text-caption text-medium-emphasis">{{ gruposDoItem(i.code) }}</div>
            </td>
            <td>
              <v-autocomplete v-if="editavel" v-model="i.productId" :items="produtos.map((p) => ({ title: p.name, value: String(p.id) }))" density="compact" hide-details variant="plain" placeholder="Selecione o produto" />
              <span v-else>{{ i.productName }}</span>
            </td>
            <td v-for="[c, , d] in campos" :key="c" class="num" style="width:92px">
              <v-text-field v-if="editavel" v-model.number="i[c]" type="number" density="compact" hide-details variant="plain" class="text-right" />
              <span v-else>{{ num(i[c], d) }}</span>
            </td>
            <td class="num"><v-btn size="small" variant="tonal" @click="combosDe = i">{{ i.combos.length }} · {{ num(somaCombos(i), 1) }}%</v-btn></td>
            <td class="text-no-wrap">
              <template v-if="editavel">
                <v-btn :icon="i.locomotive ? 'mdi-star' : 'mdi-star-outline'" size="x-small" variant="text" color="amber" title="Locomotiva" @click="i.locomotive = !i.locomotive" />
                <v-btn icon="mdi-close" size="x-small" variant="text" color="error" @click="removerItem(k)" />
              </template>
            </td>
          </tr>
          <tr v-if="!o.items.length"><td :colspan="campos.length + 4" class="text-center text-medium-emphasis py-4">Nenhum item. Use + Item para incluir produtos{{ agro ? '' : ' e definir a meta de cada um' }}.</td></tr>
        </tbody>
      </v-table>
    </v-card>

    <v-card class="mb-4">
      <div class="px-4 py-3 d-flex align-center" style="background:#dfeaf7">
        <span class="font-weight-bold">Grupos</span>
        <span class="text-caption text-medium-emphasis ml-2">{{ agro
          ? 'share do grupo = Σ volume ÷ dose ÷ Σ área tratada; gatilho/objetivo vazios = média dos itens ponderada pela área'
          : 'ex.: "Preparação" = massa + selador + fundo; % da meta do grupo = média do quanto cada item atingiu; gatilho/objetivo vazios = média dos itens' }}</span>
        <v-spacer /><v-btn v-if="editavel" size="small" variant="tonal" prepend-icon="mdi-plus" @click="novoGrupo">Grupo</v-btn>
      </div>
      <v-table density="compact">
        <thead><tr><th style="width:90px">Código</th><th style="width:220px">Nome</th><th>Itens</th><th class="text-right" style="width:120px">{{ agro ? 'MS% gatilho' : 'Gatilho % meta' }}</th><th class="text-right" style="width:120px">{{ agro ? 'MS% objetivo' : 'Objetivo % meta' }}</th><th></th></tr></thead>
        <tbody>
          <tr v-for="(g, k) in o.groups" :key="k">
            <td><v-text-field v-model="g.code" density="compact" hide-details variant="plain" :disabled="!editavel" /></td>
            <td><v-text-field v-model="g.name" density="compact" hide-details variant="plain" :disabled="!editavel" /></td>
            <td><v-autocomplete v-model="g.items" :items="refs.ITEM" multiple chips closable-chips density="compact" hide-details variant="plain" :disabled="!editavel" /></td>
            <td><v-text-field v-model="g.msTriggerPct" type="number" density="compact" hide-details variant="plain" placeholder="média" :disabled="!editavel" /></td>
            <td><v-text-field v-model="g.msObjectivePct" type="number" density="compact" hide-details variant="plain" placeholder="média" :disabled="!editavel" /></td>
            <td><v-btn v-if="editavel" icon="mdi-close" size="x-small" variant="text" color="error" @click="removerGrupo(k)" /></td>
          </tr>
          <tr v-if="!o.groups.length"><td colspan="6" class="text-center text-medium-emphasis py-4">Sem grupos (opcional).</td></tr>
        </tbody>
      </v-table>
    </v-card>

    <v-dialog :model-value="!!combosDe" max-width="720" @update:model-value="(v) => !v && (combosDe = null)">
      <v-card v-if="combosDe" class="pa-4">
        <v-card-title>Combos de {{ nomeItem(combosDe.code) }}</v-card-title>
        <v-card-text>
          <p class="text-body-2 mb-3">
            Cada combo é um catalisador (um item — inclusive o próprio — ou um grupo) e o desconto que ele rende a este item quando o
            cliente chega ao {{ agro ? 'MS% objetivo' : 'objetivo da meta' }} do catalisador. Entre o gatilho e o objetivo rende em proporção; abaixo do gatilho, nada.
          </p>
          <v-row v-for="(c, k) in combosDe.combos" :key="k" dense align="center">
            <v-col cols="3"><v-select v-model="c.type" :items="[{ title: 'Item', value: 'ITEM' }, { title: 'Grupo', value: 'GRUPO' }]" density="compact" hide-details :disabled="!editavel" @update:model-value="c.ref = null" /></v-col>
            <v-col cols="5"><v-select v-model="c.ref" :items="refs[c.type]" density="compact" hide-details :disabled="!editavel" /></v-col>
            <v-col cols="3"><v-text-field v-model.number="c.discountPct" type="number" label="Desconto %" density="compact" hide-details :disabled="!editavel" /></v-col>
            <v-col cols="1"><v-btn v-if="editavel" icon="mdi-close" size="x-small" variant="text" color="error" @click="combosDe.combos.splice(k, 1)" /></v-col>
          </v-row>
          <v-btn v-if="editavel" size="small" variant="tonal" prepend-icon="mdi-plus" class="mt-2" @click="combosDe.combos.push({ type: 'ITEM', ref: null, discountPct: 0 })">Combo</v-btn>
          <div class="text-caption mt-3">
            Soma dos combos: <b>{{ num(somaCombos(combosDe), 2) }}%</b>
            <template v-if="+combosDe.maxDiscountPct > 0"> · desconto máximo do item: <b>{{ num(combosDe.maxDiscountPct, 2) }}%</b></template>
          </div>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="combosDe = null">Fechar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="5000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
