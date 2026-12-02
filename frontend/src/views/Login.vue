<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuth } from '../stores/auth'

const auth = useAuth()
const router = useRouter()
const email = ref('')
const password = ref('')
const loading = ref(false)
const erro = ref('')

async function entrar() {
  erro.value = ''
  loading.value = true
  try {
    await auth.login(email.value, password.value)
    router.push({ name: 'inicio' })
  } catch (e) {
    erro.value = e.response?.data?.message || 'Falha no login. Verifique e-mail e senha.'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <v-container class="fill-height" fluid style="background:#eef2f6">
    <v-row justify="center" align="center">
      <v-col cols="12" sm="8" md="4">
        <div class="text-center mb-6">
          <img src="/futura-logo.png" alt="Futura Tintas" height="64" class="mb-3" />
          <div class="text-h5 font-weight-bold" style="color:#004299">Futura Tools</div>
          <div class="text-medium-emphasis">Precificação e expansão · Futura Tintas</div>
        </div>
        <v-card elevation="0" class="pa-6">
          <v-form @submit.prevent="entrar">
            <v-text-field v-model="email" label="E-mail" type="email" prepend-inner-icon="mdi-email-outline" autofocus />
            <v-text-field v-model="password" label="Senha" type="password" prepend-inner-icon="mdi-lock-outline" />
            <v-alert v-if="erro" type="error" variant="tonal" density="compact" class="mb-3">{{ erro }}</v-alert>
            <v-btn type="submit" color="primary" block size="large" :loading="loading">Entrar</v-btn>
          </v-form>
        </v-card>
      </v-col>
    </v-row>
  </v-container>
</template>
