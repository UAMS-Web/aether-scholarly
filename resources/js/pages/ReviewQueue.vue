<script setup>
import { Head } from '@statamic/cms/inertia'
import { Badge, Button, Header } from '@statamic/cms/ui'
import { computed, ref } from 'vue'

const props = defineProps({
    candidates: { type: Array, default: () => [] },
    decideUrl: { type: String, required: true },
})

const rows = ref([...props.candidates])
const selected = ref([])
const busy = ref(false)
const message = ref({ kind: '', text: '' })

const allSelected = computed(() => rows.value.length > 0 && selected.value.length === rows.value.length)

function toggleAll(checked) {
    selected.value = checked ? rows.value.map((row) => row.id) : []
}

// Laravel accepts the decoded XSRF cookie as the CSRF header
function csrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)
    return match ? decodeURIComponent(match[1]) : ''
}

async function decide(status, ids) {
    if (busy.value || ids.length === 0) return

    busy.value = true
    message.value = { kind: '', text: '' }

    try {
        const response = await fetch(props.decideUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({ status, ids }),
        })
        const body = await response.json().catch(() => ({}))

        if (!response.ok) {
            // A refusal changes nothing, so the rows stay as they are
            message.value = { kind: 'error', text: body.message ?? 'The decision was not recorded.' }
            return
        }

        rows.value = rows.value.filter((row) => !ids.includes(row.id))
        selected.value = selected.value.filter((id) => !ids.includes(id))
        message.value = {
            kind: 'success',
            text: `${body.decided} ${body.decided === 1 ? 'publication' : 'publications'} ${status}.`,
        }
    } catch {
        message.value = { kind: 'error', text: 'The decision was not recorded. Check the connection and try again.' }
    } finally {
        busy.value = false
    }
}
</script>

<template>
    <Head title="Review publications" />

    <div class="max-w-page mx-auto">
        <Header title="Review publications" />

        <p class="mb-4 text-sm text-gray-700 dark:text-gray-300">
            Candidates you may decide on. A decision records you as the verifier.
        </p>

        <div
            role="status"
            aria-live="polite"
            class="mb-4 text-sm"
            :class="message.kind === 'error' ? 'text-red-700 dark:text-red-400' : 'text-green-700 dark:text-green-400'"
            data-scholarly-message
        >
            {{ message.text }}
        </div>

        <p v-if="rows.length === 0" class="text-sm text-gray-700 dark:text-gray-300" data-scholarly-empty>
            Nothing is waiting for your review.
        </p>

        <template v-else>
            <div class="mb-3 flex flex-wrap items-center gap-2">
                <Button
                    variant="primary"
                    text="Approve selected"
                    :disabled="busy || selected.length === 0"
                    @click="decide('approved', selected)"
                />
                <Button
                    text="Reject selected"
                    :disabled="busy || selected.length === 0"
                    @click="decide('rejected', selected)"
                />
                <span class="text-sm text-gray-700 dark:text-gray-300">{{ selected.length }} selected</span>
            </div>

            <table class="w-full text-left text-sm" data-scholarly-review>
                <thead class="text-gray-700 dark:text-gray-300">
                    <tr>
                        <th class="w-8 py-2">
                            <input
                                type="checkbox"
                                :checked="allSelected"
                                aria-label="Select all publications"
                                @change="toggleAll($event.target.checked)"
                            />
                        </th>
                        <th class="py-2">Publication</th>
                        <th class="py-2">Score</th>
                        <th class="py-2">Decide</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.id" class="border-t border-gray-200 align-top dark:border-gray-700">
                        <td class="py-3">
                            <input
                                v-model="selected"
                                type="checkbox"
                                :value="row.id"
                                :aria-label="`Select ${row.title}`"
                            />
                        </td>
                        <td class="py-3 pr-4">
                            <div class="font-medium text-gray-900 dark:text-gray-100">{{ row.title }}</div>
                            <div class="text-gray-700 dark:text-gray-300">
                                {{ [row.journal, row.date].filter(Boolean).join(', ') }}
                            </div>
                            <div v-if="row.authors" class="text-gray-600 dark:text-gray-400">{{ row.authors }}</div>
                            <ul v-if="row.links.length" class="mt-1 flex flex-wrap gap-x-3">
                                <li v-for="link in row.links" :key="link.url">
                                    <a :href="link.url" target="_blank" rel="noopener noreferrer" class="underline">
                                        {{ link.label }}
                                    </a>
                                </li>
                            </ul>
                        </td>
                        <td class="py-3 pr-4">
                            <Badge v-if="row.score !== null" :text="row.score.toFixed(2)" pill />
                            <span v-else class="text-gray-600 dark:text-gray-400">No score</span>
                        </td>
                        <td class="py-3">
                            <div class="flex gap-2">
                                <Button
                                    size="sm"
                                    text="Approve"
                                    :disabled="busy"
                                    :aria-label="`Approve ${row.title}`"
                                    @click="decide('approved', [row.id])"
                                />
                                <Button
                                    size="sm"
                                    text="Reject"
                                    :disabled="busy"
                                    :aria-label="`Reject ${row.title}`"
                                    @click="decide('rejected', [row.id])"
                                />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </template>
    </div>
</template>
