// Formatação pt-BR usada nas telas.
const nf = (d) => new Intl.NumberFormat('pt-BR', { minimumFractionDigits: d, maximumFractionDigits: d })
const cache = {}
export function num(v, d = 2) {
  if (v === null || v === undefined || v === '' || Number.isNaN(+v)) return '—'
  const x = Math.abs(+v) < 1e-12 ? 0 : +v
  return (cache[d] ||= nf(d)).format(x)
}
export function money(v, currency = 'BRL') {
  if (v === null || v === undefined || Number.isNaN(+v)) return '—'
  return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: currency === 'US$' ? 'USD' : currency === 'R$' ? 'BRL' : currency }).format(+v)
}
export function pct(v, d = 2) {
  return v === null || v === undefined ? '—' : `${num(v, d)} %`
}
export function data(iso) {
  if (!iso) return '—'
  const [y, m, d] = iso.slice(0, 10).split('-')
  return `${d}/${m}/${y}`
}
// Agro (Zeus) e Futura; segmentos fora da lista vão para o fim, na ordem em que aparecem.
export const SEGMENT_ORDER = ['SEMENTES', 'FERTILIZANTES', 'DEFENSIVOS', 'TINTAS', 'COMPLEMENTOS', 'TEXTURAS', 'ESMALTES', 'ESPECIALIDADES']
export const PAGAMENTOS = [
  { value: 'A_PRAZO', title: 'A prazo · moeda' },
  { value: 'A_VISTA', title: 'À vista · moeda' },
]
export const STATUS_NEGOCIACAO = {
  EM_NEGOCIACAO: ['Em negociação', 'primary'],
  AGUARDANDO_AJUSTE: ['Aguardando exceção', 'warning'],
  OFERTA_INVALIDA: ['Campanha inválida', 'error'],
  EM_APROVACAO: ['Em aprovação', 'info'],
  ENVIADA: ['Pedido fechado', 'success'],
  PERDIDA: ['Perdida', 'grey'],
}
