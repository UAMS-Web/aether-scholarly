<script setup>
import { Fieldtype } from '@statamic/cms'
import { Badge } from '@statamic/cms/ui'
import { computed } from 'vue'

// Read-only display of the breakdown the scorer stored; nothing is edited here.
const emit = defineEmits(Fieldtype.emits)
const props = defineProps(Fieldtype.props)
const { expose } = Fieldtype.use(emit, props)
defineExpose(expose)

const bands = {
    auto_approve: { text: 'Auto-approved', color: 'green' },
    queue: { text: 'Needs review', color: 'amber' },
    discard: { text: 'Below the discard floor', color: 'red' },
}

const breakdown = computed(() => (props.value && typeof props.value === 'object' ? props.value : null))
const band = computed(() => bands[breakdown.value?.band] ?? { text: 'No score', color: 'default' })
const signals = computed(() => breakdown.value?.signals ?? [])
const percent = (value) => `${Math.round(value * 100)}%`
</script>

<template>
    <div class="space-y-3" data-scholarly-confidence>
        <p v-if="!breakdown" class="text-sm text-gray-600 dark:text-gray-400">
            No breakdown is stored. Scoring starts once the researcher has confirmed publications.
        </p>

        <template v-else>
            <p class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                <Badge :text="band.text" :color="band.color" pill />
            </p>

            <p v-if="breakdown.anchored" class="text-sm text-gray-800 dark:text-gray-200">
                A hard identifier matched this researcher, so the work was not scored by signals.
            </p>

            <ul v-else class="space-y-2" aria-label="Contribution of each signal to the score">
                <li v-for="signal in signals" :key="signal.signal" class="text-sm">
                    <div class="flex items-baseline justify-between gap-3 text-gray-800 dark:text-gray-200">
                        <span class="font-medium">{{ signal.label }}</span>
                        <span>{{ percent(signal.contribution) }} of the score</span>
                    </div>
                    <div
                        class="mt-1 h-2 rounded bg-gray-200 dark:bg-gray-700"
                        role="img"
                        :aria-label="`${signal.label}: ${percent(signal.value)} match`"
                    >
                        <div class="h-2 rounded bg-blue-600 dark:bg-blue-400" :style="{ width: percent(signal.value) }" />
                    </div>
                    <p class="mt-1 text-gray-600 dark:text-gray-400">{{ signal.reason }}</p>
                </li>
            </ul>
        </template>
    </div>
</template>
