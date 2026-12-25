<script setup>
import { Head } from '@statamic/cms/inertia'
import { Button, Header } from '@statamic/cms/ui'
import { ref } from 'vue'

const props = defineProps({
    researchers: { type: Array, default: () => [] },
    uploadUrl: { type: String, required: true },
})

const researcher = ref('')
const file = ref(null)
const input = ref(null)
const busy = ref(false)
const error = ref('')
const result = ref(null)

// Laravel accepts the decoded XSRF cookie as the CSRF header
function csrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)
    return match ? decodeURIComponent(match[1]) : ''
}

async function upload() {
    if (busy.value) return

    if (!researcher.value || !file.value) {
        error.value = 'Choose a researcher and a .bib or .csv file.'
        return
    }

    busy.value = true
    error.value = ''
    result.value = null

    const body = new FormData()
    body.append('researcher', researcher.value)
    body.append('file', file.value)

    try {
        const response = await fetch(props.uploadUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
            body,
        })
        const data = await response.json().catch(() => ({}))

        if (!response.ok) {
            // A refusal imports nothing
            error.value = data.message ?? 'The file was not imported.'
            return
        }

        result.value = data
        file.value = null
        if (input.value) input.value.value = ''
    } catch {
        error.value = 'The file was not imported. Check the connection and try again.'
    } finally {
        busy.value = false
    }
}
</script>

<template>
    <Head title="Import publications" />

    <div class="max-w-page mx-auto">
        <Header title="Import publications" />

        <p class="mb-4 text-sm text-gray-700 dark:text-gray-300">
            Upload a BibTeX (.bib) or CSV (.csv) export. Each work becomes a candidate for the chosen researcher and
            waits for a verifier; nothing is approved automatically.
        </p>

        <form class="mb-6 max-w-xl space-y-4" @submit.prevent="upload">
            <div>
                <label for="scholarly-import-researcher" class="mb-1 block text-sm font-medium text-gray-900 dark:text-gray-100">
                    Researcher
                </label>
                <select
                    id="scholarly-import-researcher"
                    v-model="researcher"
                    class="w-full rounded border border-gray-300 bg-white p-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                >
                    <option value="" disabled>Choose a researcher</option>
                    <option v-for="person in researchers" :key="person.id" :value="person.id">{{ person.title }}</option>
                </select>
            </div>

            <div>
                <label for="scholarly-import-file" class="mb-1 block text-sm font-medium text-gray-900 dark:text-gray-100">
                    File
                </label>
                <input
                    id="scholarly-import-file"
                    ref="input"
                    type="file"
                    accept=".bib,.csv"
                    class="block w-full text-sm text-gray-900 dark:text-gray-100"
                    @change="file = $event.target.files[0] ?? null"
                />
            </div>

            <Button type="submit" variant="primary" text="Import" :disabled="busy" />
        </form>

        <div role="status" aria-live="polite" data-scholarly-import-result>
            <p v-if="error" class="text-sm text-red-700 dark:text-red-400">{{ error }}</p>

            <div v-if="result" class="space-y-2 text-sm text-gray-900 dark:text-gray-100">
                <p class="text-green-700 dark:text-green-400">
                    Created {{ result.created }}, updated {{ result.updated }}, unchanged {{ result.unchanged }}.
                    {{ result.problems.length }} could not be read.
                </p>
                <ul v-if="result.problems.length" class="list-disc pl-5 text-gray-800 dark:text-gray-200">
                    <li v-for="(problem, index) in result.problems" :key="index">{{ problem }}</li>
                </ul>
            </div>
        </div>
    </div>
</template>
