<script setup>
import { Fieldtype } from '@statamic/cms'
import { Badge } from '@statamic/cms/ui'
import { computed } from 'vue'

// Read-only summary: the data is loaded by the fieldtype's `preload()`, and nothing is edited.
const emit = defineEmits(Fieldtype.emits)
const props = defineProps(Fieldtype.props)
const { expose } = Fieldtype.use(emit, props)
defineExpose(expose)

const summary = computed(() => props.meta ?? { count: 0, recent: [], url: '' })
const heading = computed(() => (summary.value.count === 1 ? 'approved publication' : 'approved publications'))
</script>

<template>
    <div class="space-y-3" data-scholarly-publications>
        <p class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
            <Badge :text="String(summary.count)" pill />
            <span>{{ heading }}</span>
        </p>

        <ul v-if="summary.recent.length" class="space-y-1 text-sm text-gray-800 dark:text-gray-200">
            <li v-for="(publication, index) in summary.recent" :key="index">
                {{ publication.title }}
                <span v-if="publication.journal || publication.year" class="text-gray-600 dark:text-gray-400">
                    ({{ [publication.journal, publication.year].filter(Boolean).join(', ') }})
                </span>
            </li>
        </ul>
        <p v-else class="text-sm text-gray-600 dark:text-gray-400">No approved publications yet.</p>

        <a v-if="summary.url" :href="summary.url" class="text-sm underline focus:outline-2 focus:outline-offset-2">
            Open the publications list
        </a>
    </div>
</template>
