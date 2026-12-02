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
const combosDe = ref(null) // item aberto no editor lateral
const simPct = ref(100) // simulação: % da meta atingido em todos os catalisadores
const mostrarRegras = ref(false)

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
async function ativar() {
  await salvar()
  await acao('ativar')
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
const maxItem = (i) => (+i.maxDiscountPct > 0 ? Math.min(somaCombos(i), +i.maxDiscountPct) : somaCombos(i))
const nomeRef = (c) => {
  if (c.type === 'GRUPO') return o.value.groups.find((g) => g.code === c.ref)?.name || c.ref || '—'
  const it = o.value.items.find((x) => x.code === c.ref)
  return it ? nomeProduto(it.productId) || it.productName || it.code : c.ref || '—'
}
const fraseCombo = (i, c) => {
  const alvo = c.type === 'ITEM' && c.ref === i.code ? (agro.value ? 'o share deste produto' : 'a meta deste produto') : `${agro.value ? 'o share de' : 'a meta de'} ${nomeRef(c)}`
  return `${num(c.discountPct, 1)}% quando a loja bate ${alvo}`
}
/** desconto simulado: todos os catalisadores no mesmo % da meta */
function simular(i, p) {
  let d = 0
  for (const c of i.combos) {
    const cat = c.type === 'ITEM' ? o.value.items.find((x) => x.code === c.ref) : o.value.groups.find((g) => g.code === c.ref)
    const trig = +(cat?.msTriggerPct ?? i.msTriggerPct) || 0
    const obj = +(cat?.msObjectivePct ?? i.msObjectivePct) || 0
    const prog = obj > trig ? Math.max(0, Math.min(1, (p - trig) / (obj - trig))) : p >= obj ? 1 : 0
    d += prog * (+c.discountPct || 0)
  }
  return +i.maxDiscountPct > 0 ? Math.min(d, +i.maxDiscountPct) : d
}
const STATUS = { RASCUNHO: ['Rascunho', 'warning'], ATIVA: ['Ativa', 'success'], INATIVA: ['Encerrada', 'grey'] }

const campos = computed(() => (agro.value
  ? [['adoptionPct', '% Adoção', 1], ['usePct', '% Uso', 1], ['dose', 'Dose', 4], ['msOfferPct', 'MS% oferta', 0], ['msTriggerPct', 'MS% gatilho', 0],
      ['msObjectivePct', 'MS% objetivo', 0], ['msMaxPct', 'MS% máximo', 0], ['maxDiscountPct', 'Desc. máx %', 1]]
  : [['dose', 'Meta (emb.)', 0], ['msOfferPct', 'Mínimo % meta', 0], ['msTriggerPct', 'Gatilho % meta', 0],
      ['msObjectivePct', 'Objetivo % meta', 0], ['msMaxPct', 'Máximo % meta', 0], ['maxDiscountPct', 'Desc. máx %', 1]]))
</script>

<template>
  <v-container v-if="o" fluid class="pa-6">
    <div class="d-flex align-center mb-1 ga-2 flex-wrap">
      <v-btn icon="mdi-arrow-left" variant="text" :to="{ name: 'ofertas' }" />
      <div class="text-h5 font-weight-bold">{{ o.name }}</div>
      <v-chip variant="tonal" :color="STATUS[o.status]?.[1]">{{ STATUS[o.status]?.[0] || o.status }}</v-chip>
      <v-spacer />
      <template v-if="auth.isPricing">
        <v-btn variant="text" prepend-icon="mdi-content-copy" @click="acao('copiar')">Duplicar</v-btn>
        <v-btn v-if="o.status === 'ATIVA'" variant="text" color="error" prepend-icon="mdi-stop-circle-outline" @click="acao('desativar')">Encerrar</v-btn>
        <template v-if="editavel">
          <v-btn variant="tonal" :loading="salvando" prepend-icon="mdi-content-save-outline" @click="salvar">Salvar rascunho</v-btn>
          <v-btn color="primary" prepend-icon="mdi-rocket-launch-outline" @click="ativar">Ativar</v-btn>
        </template>
      </template>
    </div>
    <div class="text-medium-emphasis text-body-2 mb-4 ml-12">
      {{ editavel ? 'Rascunho: edite à vontade e salve. Ao ativar, a campanha fica disponível para os vendedores e não pode mais ser editada (duplique para mudar).' : o.status === 'ATIVA' ? 'Em uso pelos vendedores. Para mudar, duplique e ative a nova versão.' : 'Somente leitura.' }}
    </div>

    <v-alert v-if="editavel && o.problemsToActivate?.length" type="info" variant="tonal" class="mb-4" title="Falta para ativar">
      <div v-for="(p, k) in o.problemsToActivate" :key="k">• {{ p }}</div>
    </v-alert>

    <!-- 1. Quando e para quem -->
    <v-card class="pa-5 mb-4">
      <div class="passo"><span class="n">1</span>Quando e para quem</div>
      <v-row dense>
        <v-col cols="12" md="4"><v-text-field v-model="o.name" label="Nome da campanha" :disabled="!editavel" hide-details /></v-col>
        <v-col v-if="agro" cols="6" md="2"><v-text-field v-model="o.culture" label="Cultura" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-select v-model="o.season" :items="[...new Set(listas.map((l) => l.season))]" :label="periodo" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.validFrom" type="date" label="Começa em" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.validTo" type="date" label="Termina em" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-select v-model="o.priceListId" :items="listas" item-title="name" item-value="id" label="Tabela de preço" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-combobox v-model="o.regionals" :label="agro ? 'Regionais' : 'Regiões'" placeholder="todas" persistent-placeholder multiple chips closable-chips :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="3"><v-select v-model="o.paymentModalities" :items="[{ title: 'A prazo', value: 'A_PRAZO' }, { title: 'À vista', value: 'A_VISTA' }]" label="Formas de pagamento" multiple chips :disabled="!editavel" hide-details /></v-col>
        <v-col v-if="cfg.channels.length > 1" cols="12" md="3"><v-select v-model="o.channels" :items="cfg.channels.map((c) => ({ title: c.name, value: c.code }))" label="Canais" placeholder="todos" persistent-placeholder multiple chips :disabled="!editavel" hide-details /></v-col>
      </v-row>
    </v-card>

    <!-- 2. Produtos e metas -->
    <v-card class="pa-5 mb-4">
      <div class="d-flex align-center">
        <div class="passo"><span class="n">2</span>{{ agro ? 'Produtos e shares' : 'Produtos e metas' }}</div>
        <v-spacer /><v-btn v-if="editavel" color="primary" variant="tonal" prepend-icon="mdi-plus" @click="novoItem(); combosDe = o.items.at(-1)">Adicionar produto</v-btn>
      </div>
      <p class="ajuda">
        {{ agro ? 'Cada produto tem um share alvo. O desconto cresce conforme o produtor avança entre o gatilho e o objetivo.' : 'Cada produto tem uma meta em embalagens por loja. O desconto começa no gatilho e chega ao total no objetivo da meta; pode depender da meta de outros produtos (ex.: massa com desconto se a loja bater a meta de látex).' }}
      </p>
      <div v-if="!o.items.length" class="vazio">Nenhum produto ainda. {{ editavel ? 'Clique em "Adicionar produto".' : '' }}</div>
      <div v-for="(i, k) in o.items" :key="i.code" class="item" @click="combosDe = i">
        <v-icon :color="i.locomotive ? 'amber' : 'grey-lighten-1'" :title="i.locomotive ? 'Produto que puxa a venda' : ''">{{ i.locomotive ? 'mdi-star' : 'mdi-star-outline' }}</v-icon>
        <div class="flex-grow-1" style="min-width:0">
          <div class="font-weight-bold text-truncate">{{ nomeProduto(i.productId) || i.productName || 'Produto não escolhido' }}</div>
          <div class="text-caption text-medium-emphasis">
            <template v-if="agro">share {{ num(i.msTriggerPct, 0) }}% → {{ num(i.msObjectivePct, 0) }}% · dose {{ num(i.dose, 2) }}</template>
            <template v-else>meta <b>{{ num(i.dose, 0) }} emb.</b> · desconto começa em {{ num(i.msTriggerPct, 0) }}% e completa em {{ num(i.msObjectivePct, 0) }}% da meta</template>
            <template v-if="gruposDoItem(i.code)"> · grupo {{ gruposDoItem(i.code) }}</template>
          </div>
          <div class="d-flex flex-wrap ga-1 mt-1">
            <v-chip v-for="(c, n) in i.combos" :key="n" size="x-small" variant="tonal" :color="c.type === 'ITEM' && c.ref === i.code ? 'primary' : 'secondary'">{{ fraseCombo(i, c) }}</v-chip>
            <span v-if="!i.combos.length" class="text-caption text-error">sem desconto definido</span>
          </div>
        </div>
        <div class="text-right" style="width:110px">
          <div class="text-caption text-medium-emphasis">desconto até</div>
          <div class="text-h6 font-weight-bold text-primary">{{ num(maxItem(i), 1) }}%</div>
        </div>
        <v-btn icon="mdi-chevron-right" variant="text" size="small" />
        <v-btn v-if="editavel" icon="mdi-delete-outline" variant="text" size="small" @click.stop="removerItem(k)" />
      </div>
    </v-card>

    <!-- 3. Grupos -->
    <v-card class="pa-5 mb-4">
      <div class="d-flex align-center">
        <div class="passo"><span class="n">3</span>Grupos de produtos <v-chip size="x-small" variant="tonal" class="ml-2">opcional</v-chip></div>
        <v-spacer /><v-btn v-if="editavel" variant="tonal" prepend-icon="mdi-plus" @click="novoGrupo">Adicionar grupo</v-btn>
      </div>
      <p class="ajuda">Junte produtos para dar desconto pela meta do conjunto. {{ agro ? '' : 'Ex.: "Preparação" = massa + selador + fundo.' }} Gatilho e objetivo em branco = média dos produtos.</p>
      <div v-if="!o.groups.length" class="vazio">Nenhum grupo.</div>
      <div v-for="(g, k) in o.groups" :key="k" class="d-flex align-center ga-3 mb-3 flex-wrap">
        <v-text-field v-model="g.name" label="Nome do grupo" :disabled="!editavel" hide-details style="max-width:220px" />
        <v-autocomplete v-model="g.items" :items="o.items.map((i) => ({ title: nomeProduto(i.productId) || i.code, value: i.code }))" label="Produtos" multiple chips closable-chips :disabled="!editavel" hide-details style="flex:1;min-width:260px" />
        <v-text-field v-model="g.msTriggerPct" type="number" :label="agro ? 'Gatilho' : 'Gatilho'" suffix="%" placeholder="média" persistent-placeholder :disabled="!editavel" hide-details style="max-width:120px" />
        <v-text-field v-model="g.msObjectivePct" type="number" label="Objetivo" suffix="%" placeholder="média" persistent-placeholder :disabled="!editavel" hide-details style="max-width:120px" />
        <v-btn v-if="editavel" icon="mdi-delete-outline" variant="text" size="small" @click="removerGrupo(k)" />
      </div>
    </v-card>

    <!-- 4. Regras extras -->
    <v-card class="pa-5 mb-4">
      <div class="d-flex align-center" style="cursor:pointer" @click="mostrarRegras = !mostrarRegras">
        <div class="passo"><span class="n">4</span>Regras para os vendedores <v-chip size="x-small" variant="tonal" class="ml-2">opcional</v-chip></div>
        <v-spacer /><v-icon>{{ mostrarRegras ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
      </div>
      <template v-if="mostrarRegras">
        <v-switch v-model="o.noExtraAutonomy" color="primary" inset :disabled="!editavel" hide-details label="Só o desconto da campanha: o vendedor não pode dar desconto extra pela alçada" />
        <v-switch v-model="o.hidePrices" color="primary" inset :disabled="!editavel" hide-details label="Esconder o preço de cada produto (o vendedor vê só o total)" />
        <template v-if="!o.noExtraAutonomy">
          <div class="text-subtitle-2 mt-3">Limitar a alçada nesta campanha</div>
          <div class="text-caption text-medium-emphasis mb-2">Em branco = vale a da Matriz. Preenchido = vale o menor dos dois.</div>
          <div class="d-flex flex-wrap ga-3">
            <v-text-field v-for="p in cfg.roles" :key="p.code" v-model="o.roleAutonomyCapPct[p.code]" type="number" :label="p.name" suffix="%" placeholder="matriz" persistent-placeholder :disabled="!editavel" hide-details style="max-width:170px" />
          </div>
        </template>
      </template>
    </v-card>

    <!-- Editor do produto -->
    <v-navigation-drawer :model-value="!!combosDe" location="right" temporary width="500" @update:model-value="(v) => !v && (combosDe = null)">
      <div v-if="combosDe" class="pa-5">
        <div class="d-flex align-center mb-3">
          <div class="text-h6 font-weight-bold">{{ nomeProduto(combosDe.productId) || 'Novo produto' }}</div>
          <v-spacer /><v-btn icon="mdi-close" variant="text" size="small" @click="combosDe = null" />
        </div>
        <v-autocomplete v-model="combosDe.productId" :items="produtos.map((p) => ({ title: `${p.code} · ${p.name}`, value: String(p.id) }))" label="Produto" :disabled="!editavel" />
        <v-switch v-model="combosDe.locomotive" color="amber" inset hide-details :disabled="!editavel" label="Produto que puxa a venda (destaque para o vendedor)" />

        <div class="text-subtitle-2 font-weight-bold mt-4 mb-1">{{ agro ? 'Share' : 'Meta' }}</div>
        <v-row dense>
          <template v-if="agro">
            <v-col cols="4"><v-text-field v-model.number="combosDe.adoptionPct" type="number" label="Adoção" suffix="%" :disabled="!editavel" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="combosDe.usePct" type="number" label="Uso" suffix="%" :disabled="!editavel" /></v-col>
            <v-col cols="4"><v-text-field v-model.number="combosDe.dose" type="number" label="Dose" :disabled="!editavel" /></v-col>
          </template>
          <v-col v-else cols="6"><v-text-field v-model.number="combosDe.dose" type="number" label="Meta por loja" suffix="emb." :disabled="!editavel" /></v-col>
          <v-col cols="6"><v-text-field v-model.number="combosDe.maxDiscountPct" type="number" label="Desconto máximo" suffix="%" hint="0 = sem limite" persistent-hint :disabled="!editavel" /></v-col>
        </v-row>
        <div class="regua mt-2">
          <div v-for="[campo, rot, dica] in [
            ['msOfferPct', 'Mínimo', 'para entrar'],
            ['msTriggerPct', 'Gatilho', 'desconto começa'],
            ['msObjectivePct', 'Objetivo', 'desconto completo'],
            ['msMaxPct', 'Máximo', 'teto de volume'],
          ]" :key="campo" class="degrau">
            <v-text-field v-model.number="combosDe[campo]" type="number" :label="rot" suffix="%" density="compact" hide-details :disabled="!editavel" />
            <div class="text-caption text-medium-emphasis text-center">{{ dica }}</div>
          </div>
        </div>
        <div class="text-caption text-medium-emphasis mt-1">{{ agro ? 'Em % de share do produtor.' : 'Em % da meta da loja.' }}</div>

        <div class="text-subtitle-2 font-weight-bold mt-5 mb-1">De onde vem o desconto</div>
        <div class="text-caption text-medium-emphasis mb-2">Cada linha soma desconto quando a loja avança na meta indicada (proporcional entre gatilho e objetivo).</div>
        <div v-for="(c, k) in combosDe.combos" :key="k" class="combo">
          <v-text-field v-model.number="c.discountPct" type="number" suffix="%" density="compact" hide-details :disabled="!editavel" style="max-width:96px" />
          <span class="text-body-2">quando bate</span>
          <v-select
            :model-value="`${c.type}|${c.ref}`"
            :items="[...o.items.map((x) => ({ title: x.code === combosDe.code ? 'a meta deste produto' : `meta de ${nomeProduto(x.productId) || x.code}`, value: `ITEM|${x.code}` })), ...o.groups.map((g) => ({ title: `meta do grupo ${g.name}`, value: `GRUPO|${g.code}` }))]"
            density="compact" hide-details :disabled="!editavel" style="flex:1"
            @update:model-value="(v) => { const [t, r] = v.split('|'); c.type = t; c.ref = r }"
          />
          <v-btn v-if="editavel" icon="mdi-close" size="x-small" variant="text" @click="combosDe.combos.splice(k, 1)" />
        </div>
        <v-btn v-if="editavel" size="small" variant="tonal" prepend-icon="mdi-plus" @click="combosDe.combos.push({ type: 'ITEM', ref: combosDe.code, discountPct: 0 })">Adicionar regra de desconto</v-btn>

        <v-card variant="tonal" color="primary" class="pa-4 mt-5">
          <div class="text-caption font-weight-bold">Simulação</div>
          <div class="text-body-2">Se a loja chegar a <b>{{ simPct }}%</b> {{ agro ? 'do share' : 'da meta' }}{{ combosDe.combos.some((c) => c.ref !== combosDe.code) ? ' (em todos os produtos da regra)' : '' }}:</div>
          <v-slider v-model="simPct" :min="0" :max="Math.max(200, +combosDe.msMaxPct || 0)" :step="5" color="primary" hide-details class="my-1" />
          <div class="d-flex align-center">
            <span class="text-body-2">desconto neste produto</span><v-spacer />
            <span class="text-h6 font-weight-bold">{{ num(simular(combosDe, simPct), 1) }}%</span>
          </div>
          <div v-if="!agro && +combosDe.dose" class="text-caption">= {{ num((combosDe.dose * simPct) / 100, 0) }} embalagens</div>
        </v-card>
        <v-btn block color="primary" class="mt-5" @click="combosDe = null">Pronto</v-btn>
        <div v-if="editavel" class="text-caption text-medium-emphasis text-center mt-2">Lembre de clicar em "Salvar rascunho".</div>
      </div>
    </v-navigation-drawer>

    <v-snackbar v-model="snack.show" :color="snack.color" timeout="5000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>

<style scoped>
.passo { display: flex; align-items: center; font-size: 1.05rem; font-weight: 700; margin-bottom: 10px; }
.passo .n { width: 26px; height: 26px; border-radius: 50%; background: #004299; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 0.8rem; margin-right: 10px; }
.ajuda { font-size: 0.85rem; color: rgba(0, 0, 0, 0.6); margin: -4px 0 14px 36px; max-width: 820px; }
.vazio { padding: 18px; text-align: center; color: rgba(0, 0, 0, 0.45); border: 1px dashed rgba(0, 0, 0, 0.15); border-radius: 10px; }
.item { display: flex; align-items: center; gap: 14px; padding: 12px 14px; border: 1px solid rgba(0, 0, 0, 0.08); border-radius: 10px; margin-bottom: 8px; cursor: pointer; transition: border-color 0.15s, background 0.15s; }
.item:hover { border-color: #004299; background: #f7f9fc; }
.regua { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
.combo { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
</style>
