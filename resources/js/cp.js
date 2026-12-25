import ConfidenceFieldtype from './components/ConfidenceFieldtype.vue'
import PublicationsFieldtype from './components/PublicationsFieldtype.vue'
import Import from './pages/Import.vue'
import ReviewQueue from './pages/ReviewQueue.vue'

// Control Panel entry point. Components and fieldtypes register inside the booting callback so
// they run once Statamic has initialized. The component name is the fieldtype handle plus
// `-fieldtype`.
Statamic.booting(() => {
    Statamic.$components.register('scholarly_confidence-fieldtype', ConfidenceFieldtype)
    Statamic.$components.register('scholarly_publications-fieldtype', PublicationsFieldtype)
    Statamic.$inertia.register('scholarly::Import', Import)
    Statamic.$inertia.register('scholarly::ReviewQueue', ReviewQueue)
})
