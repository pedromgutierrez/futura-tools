// Vocabulário da empresa: o motor é o mesmo do Zeus (agro), mas a Futura (tintas) não tem safra,
// cultura nem área plantada. As telas usam estes rótulos em vez de escrever "safra/cultura" fixo.
//  - agro (requireCulture = true): safra, cultura, share sobre área × dose;
//  - tintas: período, sem cultura, ofertas por META DE VOLUME (a "dose" do item = meta em embalagens,
//    e o share = % da meta atingida).
import { computed } from 'vue'
import { useAuth } from './stores/auth'

export function useVocab() {
  const auth = useAuth()
  const s = computed(() => auth.settings || {})
  const agro = computed(() => s.value.requireCulture !== false)
  return {
    agro,
    periodo: computed(() => s.value.periodLabel || 'Safra'),
    /** "Soja 2026/2027" no agro; "2026" em tintas. */
    contexto: (culture, season) => (agro.value ? [culture, season] : [season]).filter(Boolean).join(' '),
    share: computed(() => (agro.value ? 'MS%' : '% da meta')),
  }
}
