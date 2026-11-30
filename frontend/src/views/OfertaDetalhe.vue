<script setup>
// Detalhe/edição da oferta (Odin: "Configuração da oferta" + combo de catalisadores).
// Rascunho é editável e salvo aos poucos; ativa é só leitura (copie para editar).
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { erroDe } from '../api'
import { useAuth } from '../stores/auth'
import { num, pct } from '../format'

const auth = useAuth()
const route = useRoute()
const router = useRouter()
const o = ref(null)
const listas = ref([])
const produtos = ref([])
const salvando = ref(false)
const snack = ref({ show: false, text: '', color: 'success' })
const catalisadoresDe = ref(null) // item aberto no diálogo de catalisadores

const editavel = computed(() => auth.isPricing && o.value?.status === 'RASCUNHO')
const fases = computed(() =>
  (o.value?.phases || []).map((ph) => ({ ...ph, items: o.value.items.filter((i) => i.phase === ph.phase) })).filter((f) => f.items.some((i) => i.productId) || editavel.value),
)
const slotsCatalisadores = computed(() => (o.value?.items || []).filter((i) => i.position !== null).map((i) => i.slot))

async function carregar() {
  const [a, b, c] = await Promise.all([api.get(`/api/offers/${route.params.id}`), api.get('/api/price-lists'), api.get('/api/products')])
  o.value = a.data
  o.value.items.forEach((i) => {
    i.catalystFactorsPct = { ...(i.catalystFactorsPct || {}) }
    i.phaseTotalFactorsPct = { ...(i.phaseTotalFactorsPct || {}) }
  })
  listas.value = b.data
  produtos.value = c.data
}
onMounted(carregar)

async function salvar() {
  salvando.value = true
  try {
    const payload = { ...o.value, items: o.value.items.map(({ productName, ...i }) => i) }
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
function contaCatalisadores(i) {
  return Object.values(i.catalystFactorsPct).filter((v) => +v).length + Object.values(i.phaseTotalFactorsPct).filter((v) => +v).length
}
const campos = [
  ['adoptionPct', '% Adoção'], ['usePct', '% Uso'], ['dose', 'Dose'], ['msOfferPct', 'MS% oferta'], ['msMinPct', 'MS% gatilho'],
  ['msObjectivePct', 'MS% obj'], ['msMaxPct', 'MS% máx'], ['selfFactorPct', 'Fator isolado'],
]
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
        <v-col cols="6" md="2"><v-text-field v-model="o.culture" label="Cultura" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.season" label="Safra" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.validFrom" type="date" label="Início" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="6" md="2"><v-text-field v-model="o.validTo" type="date" label="Fim" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="4"><v-select v-model="o.priceListId" :items="listas" item-title="name" item-value="id" label="Lista de preços" variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="4"><v-combobox v-model="o.regionals" label="Regionais" multiple chips closable-chips variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
        <v-col cols="12" md="4"><v-select v-model="o.paymentModalities" :items="[{ title: 'A prazo', value: 'A_PRAZO' }, { title: 'À vista', value: 'A_VISTA' }]" label="Modalidades de pagamento" multiple chips variant="outlined" rounded="lg" :disabled="!editavel" hide-details /></v-col>
      </v-row>
    </v-card>

    <v-card v-for="f in fases" :key="f.phase" class="mb-4">
      <div class="px-4 py-3" style="background:#dfeaf7"><span class="font-weight-bold">F{{ f.phase }} · {{ f.name }}</span> <span class="text-caption text-medium-emphasis">({{ f.cultureGroup || 'sem grupo de cultura' }})</span></div>
      <v-table density="compact">
        <thead>
          <tr><th>Slot</th><th style="min-width:260px">Produto</th><th v-for="[k, t] in campos" :key="k" class="text-right">{{ t }}</th><th class="text-right">Catalisadores</th></tr>
        </thead>
        <tbody>
          <tr v-for="i in f.items" :key="i.slot" :class="{ 'text-disabled': !i.productId }">
            <td>{{ i.slot }} <v-icon v-if="i.locomotive" size="x-small" color="amber">mdi-star</v-icon></td>
            <td>
              <v-autocomplete v-if="editavel" v-model="i.productId" :items="produtos.map((p) => ({ title: p.name, value: String(p.id) }))" density="compact" hide-details variant="plain" clearable placeholder="— slot vazio —" />
              <span v-else>{{ i.productName || '— slot vazio —' }}</span>
            </td>
            <td v-for="[k] in campos" :key="k" class="num" style="width:96px">
              <v-text-field v-if="editavel" v-model.number="i[k]" type="number" density="compact" hide-details variant="plain" class="text-right" />
              <span v-else>{{ k === 'dose' ? num(i[k], 4) : num(i[k], 0) }}</span>
            </td>
            <td class="num">
              <v-btn size="small" variant="tonal" :disabled="i.position === null && !contaCatalisadores(i)" @click="catalisadoresDe = i">{{ contaCatalisadores(i) }}</v-btn>
            </td>
          </tr>
        </tbody>
      </v-table>
    </v-card>

    <v-dialog :model-value="!!catalisadoresDe" max-width="640" @update:model-value="(v) => !v && (catalisadoresDe = null)">
      <v-card v-if="catalisadoresDe" class="pa-4">
        <v-card-title>Catalisadores de {{ catalisadoresDe.productName || catalisadoresDe.slot }}</v-card-title>
        <v-card-text>
          <p class="text-body-2 mb-3">
            Peso (%) do desvio de MS% de cada slot/fase no desconto deste item.
            Desconto = %Oferta Marca × (1 + índice), limitado ao mín/máx do produto.
            Um catalisador só contribui a partir do MS% gatilho dele; abaixo disso conta como nada comprado.
          </p>
          <div class="text-subtitle-2 mb-1">Slots</div>
          <v-row dense>
            <v-col v-for="s in slotsCatalisadores.filter((s) => s !== catalisadoresDe.slot)" :key="s" cols="4" md="3">
              <v-text-field v-model.number="catalisadoresDe.catalystFactorsPct[s]" :label="s" type="number" density="compact" hide-details :disabled="!editavel" />
            </v-col>
          </v-row>
          <div class="text-subtitle-2 mt-4 mb-1">Totais de fase (desvio em p.p.)</div>
          <v-row dense>
            <v-col v-for="ph in o.phases" :key="ph.phase" cols="4" md="3">
              <v-text-field v-model.number="catalisadoresDe.phaseTotalFactorsPct[ph.phase]" :label="`Total F${ph.phase}`" type="number" density="compact" hide-details :disabled="!editavel" />
            </v-col>
          </v-row>
          <v-alert v-if="catalisadoresDe.volumeLinks" type="info" variant="tonal" density="compact" class="mt-4">
            Vínculo de volume (venda casada): {{ JSON.stringify(catalisadoresDe.volumeLinks) }}
          </v-alert>
        </v-card-text>
        <v-card-actions><v-spacer /><v-btn @click="catalisadoresDe = null">Fechar</v-btn></v-card-actions>
      </v-card>
    </v-dialog>
    <v-snackbar v-model="snack.show" :color="snack.color" timeout="5000">{{ snack.text }}</v-snackbar>
  </v-container>
</template>
