<script setup>
import { computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from './stores/auth'

const auth = useAuth()
const route = useRoute()
const router = useRouter()

const showShell = computed(() => auth.isAuthenticated && route.name !== 'login')

// Menu em grupos; cada grupo com mais de uma tela ganha sub-abas abaixo do cabeçalho.
const grupos = computed(() => [
  { key: 'inicio', label: 'Início', icon: 'mdi-home-outline', itens: [{ name: 'inicio', label: 'Início' }] },
  { key: 'clientes', label: 'Clientes', icon: 'mdi-account-group-outline', itens: [
    { name: 'carteira', label: 'Carteira', icon: 'mdi-format-list-bulleted' },
    { name: 'mapa', label: 'Mapa', icon: 'mdi-map-outline' },
    { name: 'ficha', label: 'Ficha', icon: 'mdi-card-account-details-outline' },
  ] },
  { key: 'vendas', label: 'Vendas', icon: 'mdi-calculator-variant-outline', itens: [
    { name: 'negociar', label: 'Negociar', icon: 'mdi-calculator-variant-outline' },
    { name: 'historico', label: 'Histórico', icon: 'mdi-history' },
    ...(auth.decidesExceptions ? [{ name: 'excecoes', label: 'Exceções', icon: 'mdi-check-decagram-outline' }] : []),
  ] },
  { key: 'precos', label: 'Preços', icon: 'mdi-tag-outline', itens: [
    { name: 'ofertas', label: auth.settings?.requireCulture === false ? 'Campanhas' : 'Ofertas', icon: 'mdi-package-variant-closed' },
    { name: 'produtos', label: 'Produtos', icon: 'mdi-format-paint' },
    ...(auth.isPricing ? [{ name: 'matriz', label: 'Matriz', icon: 'mdi-table-cog' }] : []),
    ...(auth.isPricing ? [{ name: 'configuracao', label: 'Configuração', icon: 'mdi-cog-outline' }] : []),
    ...(auth.isPricing ? [{ name: 'dados', label: 'Dados', icon: 'mdi-database-outline' }] : []),
  ] },
])
// telas filhas que não estão no menu: a oferta aberta pertence a "Ofertas"
const ALIAS = { oferta: 'ofertas' }
const telaAtual = computed(() => ALIAS[route.name] || route.name)
const grupoAtual = computed(() => grupos.value.find((g) => g.itens.some((i) => i.name === telaAtual.value)))
const subAbas = computed(() => (grupoAtual.value?.itens.length > 1 ? grupoAtual.value.itens : []))
// o botão do grupo volta para a última sub-aba visitada naquele grupo
const ultima = {}
watch(telaAtual, (t) => { if (grupoAtual.value) ultima[grupoAtual.value.key] = t }, { immediate: true })
const destino = (g) => ({ name: ultima[g.key] && g.itens.some((i) => i.name === ultima[g.key]) ? ultima[g.key] : g.itens[0].name })

function logout() {
  auth.logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <v-app>
    <template v-if="showShell">
      <!-- Header no padrão da plataforma X Agro: branco, 70px, borda inferior sutil, menu capitalize. -->
      <v-app-bar color="surface" elevation="0" height="70" class="px-2 xa-appbar">
        <div class="pa-2 d-flex align-center">
          <img src="/futura-logo.png" alt="Futura Tintas" height="40" />
          <span class="ml-3 zeus-wordmark d-none d-sm-inline">Tools</span>
        </div>

        <div class="ml-4 d-none d-md-flex align-center">
          <v-btn
            v-for="g in grupos"
            :key="g.key"
            :to="destino(g)"
            variant="text"
            class="text-capitalize xa-menu-btn"
            :prepend-icon="g.icon"
            :active="grupoAtual?.key === g.key"
            :color="grupoAtual?.key === g.key ? 'primary' : 'darkText'"
          >
            {{ g.label }}
          </v-btn>
        </div>

        <v-spacer />
        <span class="text-caption text-medium-emphasis mr-2 d-none d-sm-inline">{{ auth.email }}<template v-if="auth.roleName"> · {{ auth.roleName }}</template></span>
        <v-btn icon="mdi-logout" variant="text" color="lightText" @click="logout" />

        <v-menu>
          <template #activator="{ props }">
            <v-btn icon="mdi-menu" variant="text" class="d-md-none" v-bind="props" />
          </template>
          <v-list density="compact" min-width="220">
            <template v-for="g in grupos" :key="g.key">
              <v-list-item v-if="g.itens.length === 1" :to="{ name: g.itens[0].name }" :prepend-icon="g.icon" :title="g.label" />
              <template v-else>
                <v-list-subheader>{{ g.label }}</v-list-subheader>
                <v-list-item v-for="it in g.itens" :key="it.name" :to="{ name: it.name }" :prepend-icon="it.icon" :title="it.label" />
              </template>
            </template>
          </v-list>
        </v-menu>
      </v-app-bar>

      <v-app-bar v-if="subAbas.length" color="surface" elevation="0" height="44" class="px-4 xa-subbar">
        <v-tabs :model-value="telaAtual" color="primary" density="compact" height="44" show-arrows>
          <v-tab v-for="it in subAbas" :key="it.name" :value="it.name" :to="{ name: it.name }" :prepend-icon="it.icon" class="text-capitalize">{{ it.label }}</v-tab>
        </v-tabs>
      </v-app-bar>
    </template>

    <v-main class="xa-main">
      <router-view />
    </v-main>
  </v-app>
</template>

<style>
.xa-appbar { border-bottom: 1px solid rgba(0, 0, 0, 0.06); }
.xa-subbar { border-bottom: 1px solid rgba(0, 0, 0, 0.06); background: #f7f9fc !important; }
.xa-main { background: #eef2f6; }
.xa-menu-btn { font-weight: 500; }
.zeus-wordmark { font-weight: 600; font-size: 1.1rem; letter-spacing: 0.02em; color: #004299; border-left: 1px solid #d0d0d0; padding-left: 12px; }
.v-btn { letter-spacing: 0 !important; text-transform: none !important; }
.v-main .v-card:not(.v-card--variant-outlined) { box-shadow: 1px 0 20px rgb(0 0 0 / 8%) !important; }
.v-card--variant-outlined { border-color: rgba(208, 208, 208, 0.36) !important; box-shadow: none !important; }
.v-application { font-family: 'Roboto', sans-serif; }
.num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
</style>
