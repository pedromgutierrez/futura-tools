import 'vuetify/styles'
import '@mdi/font/css/materialdesignicons.css'
import 'roboto-fontface/css/roboto/roboto-fontface.css'
import { createVuetify } from 'vuetify'

// Zeus usa o MESMO tema da plataforma X Agro ("PurpleTheme" — apesar do nome, a marca é verde-teal #149d80).
// Tokens espelham src/theme/LightTheme.ts da plataforma (xagro-frontend-vue-masterdata).
const xagro = {
  dark: false,
  variables: {
    'border-color': '#149d80',
    'border-opacity': 1,
  },
  colors: {
    background: '#eef2f6',
    surface: '#ffffff',
    primary: '#149d80',
    secondary: '#149d80',
    info: '#03c9d7',
    success: '#00c853',
    accent: '#FFAB91',
    warning: '#ffc107',
    error: '#f44336',
    lightprimary: '#eef2f6',
    lightsecondary: '#dfeaf7',
    lightsuccess: '#b9f6ca',
    lighterror: '#f9d8d8',
    lightwarning: '#fff8e1',
    darkText: '#212121',
    lightText: '#616161',
    borderLight: '#d0d0d0',
    inputBorder: '#787878',
    containerBg: '#eef2f6',
    gray100: '#fafafa',
    'on-primary': '#ffffff',
  },
}

// Defaults idênticos à plataforma: card rounded 'md' (12px), text-field rounded 'lg', tooltip no topo.
export default createVuetify({
  theme: { defaultTheme: 'xagro', themes: { xagro } },
  defaults: {
    VCard: { rounded: 'md' },
    VTextField: { variant: 'outlined', rounded: 'lg', density: 'comfortable' },
    VTooltip: { location: 'top' },
  },
})
