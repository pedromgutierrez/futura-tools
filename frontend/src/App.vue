<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from './stores/auth'

const auth = useAuth()
const route = useRoute()
const router = useRouter()

const showShell = computed(() => auth.isAuthenticated && route.name !== 'login')

const nav = computed(() => [
  { name: 'inicio', label: 'Início', icon: 'mdi-home-outline' },
  { name: 'carteira', label: 'Carteira', icon: 'mdi-account-group-outline' },
  { name: 'mapa', label: 'Mapa', icon: 'mdi-map-outline' },
  { name: 'negociar', label: 'Negociar', icon: 'mdi-calculator-variant-outline' },
  { name: 'historico', label: 'Histórico', icon: 'mdi-history' },
  { name: 'ofertas', label: 'Ofertas', icon: 'mdi-package-variant-closed' },
  ...(auth.isPricing ? [{ name: 'matriz', label: 'Matriz', icon: 'mdi-table-cog' }] : []),
  ...(auth.decidesExceptions ? [{ name: 'excecoes', label: 'Exceções', icon: 'mdi-check-decagram-outline' }] : []),
  ...(auth.isPricing ? [{ name: 'configuracao', label: 'Configuração', icon: 'mdi-cog-outline' }] : []),
])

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
          <img src="/favicon.svg" alt="Futura Tools" height="36" />
          <span class="ml-2 zeus-wordmark">Futura Tools</span>
          <span class="text-medium-emphasis ml-2 d-none d-sm-inline" style="font-weight:500">· Precificação</span>
        </div>

        <div class="ml-4 d-none d-md-flex align-center">
          <v-btn
            v-for="it in nav"
            :key="it.name"
            :to="{ name: it.name }"
            variant="text"
            class="text-capitalize xa-menu-btn"
            :prepend-icon="it.icon"
            :active="route.name === it.name || (it.name === 'ofertas' && route.name === 'oferta')"
            :color="route.name === it.name ? 'primary' : 'darkText'"
          >
            {{ it.label }}
          </v-btn>
        </div>

        <v-spacer />
        <span class="text-caption text-medium-emphasis mr-2 d-none d-sm-inline">{{ auth.email }}<template v-if="auth.roleName"> · {{ auth.roleName }}</template></span>
        <v-btn icon="mdi-logout" variant="text" color="lightText" @click="logout" />

        <v-menu>
          <template #activator="{ props }">
            <v-btn icon="mdi-menu" variant="text" class="d-md-none" v-bind="props" />
          </template>
          <v-list density="compact" min-width="200">
            <v-list-item v-for="it in nav" :key="it.name" :to="{ name: it.name }" :prepend-icon="it.icon" :title="it.label" />
          </v-list>
        </v-menu>
      </v-app-bar>
    </template>

    <v-main class="xa-main">
      <router-view />
    </v-main>
  </v-app>
</template>

<style>
.xa-appbar { border-bottom: 1px solid rgba(0, 0, 0, 0.06); }
.xa-main { background: #eef2f6; }
.xa-menu-btn { font-weight: 500; }
.zeus-wordmark { font-weight: 700; font-size: 1.35rem; letter-spacing: 0.02em; color: #149d80; }
.v-btn { letter-spacing: 0 !important; text-transform: capitalize; }
.v-main .v-card:not(.v-card--variant-outlined) { box-shadow: 1px 0 20px rgb(0 0 0 / 8%) !important; }
.v-card--variant-outlined { border-color: rgba(208, 208, 208, 0.36) !important; box-shadow: none !important; }
.v-application { font-family: 'Roboto', sans-serif; }
.num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
</style>
