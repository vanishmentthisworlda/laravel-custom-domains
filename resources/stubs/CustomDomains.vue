<!--
  Starter page for vanishmentthisworlda/laravel-custom-domains (Inertia + Vue 3).
  Copy, then adapt to your layout. Your controller passes:
    domains: CustomDomain::present()[]      plan: Plan::toArray() | null (after a preview)
    urls:    { preview, store, check: (id) => url, retry: (id) => url, destroy: (id) => url }
  Server rule: POST store with acknowledge=true only after the user ticked the warning.
-->
<script setup>
import { ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'

const props = defineProps({
  domains: { type: Array, required: true },
  plan: { type: Object, default: null },
  urls: { type: Object, required: true },
})

const form = useForm({ hostname: '', acknowledge: false })
const busy = ref(null)

const statusClass = {
  active: 'bg-green-100 text-green-800',
  awaiting_nameservers: 'bg-amber-100 text-amber-800',
  pending: 'bg-gray-100 text-gray-700',
  delegation_lost: 'bg-orange-100 text-orange-800',
  failed: 'bg-red-100 text-red-800',
}

function preview() {
  form.acknowledge = false
  form.post(props.urls.preview, { preserveScroll: true })
}

function add() {
  form.post(props.urls.store, { preserveScroll: true, onSuccess: () => form.reset() })
}

function act(method, url, id) {
  busy.value = id
  router[method](url, {}, { preserveScroll: true, onFinish: () => (busy.value = null) })
}
</script>

<template>
  <section class="space-y-6">
    <form class="space-y-3" @submit.prevent="plan && plan.hostname === form.hostname ? add() : preview()">
      <label class="block text-sm font-medium">Domain</label>
      <div class="flex gap-2">
        <input v-model="form.hostname" class="flex-1 rounded border px-3 py-2" placeholder="shop.example.com" />
        <button class="rounded bg-black px-4 py-2 text-white" :disabled="form.processing">
          {{ plan && plan.hostname === form.hostname ? 'Add domain' : 'Continue' }}
        </button>
      </div>
      <p v-if="form.errors.hostname" class="text-sm text-red-600">{{ form.errors.hostname }}</p>

      <div v-if="plan && plan.needs_acknowledgement && plan.hostname === form.hostname"
           class="rounded border border-amber-300 bg-amber-50 p-4 text-sm">
        <p class="font-medium">You will need to change the nameservers of {{ plan.apex }}.</p>
        <p class="mt-1">{{ plan.warning }}</p>
        <label class="mt-3 flex items-start gap-2">
          <input v-model="form.acknowledge" type="checkbox" class="mt-1" />
          <span>I understand that all DNS for {{ plan.apex }} will move to this service.</span>
        </label>
      </div>
    </form>

    <ul class="divide-y rounded border">
      <li v-for="d in domains" :key="d.id" class="space-y-2 p-4">
        <div class="flex items-center justify-between gap-3">
          <div>
            <span class="font-mono">{{ d.hostname }}</span>
            <span class="ml-2 rounded px-2 py-0.5 text-xs" :class="statusClass[d.status]">{{ d.status_label }}</span>
          </div>
          <div class="flex gap-2 text-sm">
            <button v-if="d.status !== 'active' && d.status !== 'failed'" :disabled="busy === d.id"
                    @click="act('post', urls.check(d.id), d.id)">Check now</button>
            <button v-if="d.status === 'failed'" @click="act('post', urls.retry(d.id), d.id)">Retry</button>
            <button class="text-red-600" @click="act('delete', urls.destroy(d.id), d.id)">Remove</button>
          </div>
        </div>
        <p v-if="d.message" class="text-sm text-gray-600">{{ d.message }}</p>
        <div v-if="d.nameservers.length && d.status === 'awaiting_nameservers'" class="text-sm">
          <p>Set these nameservers at your registrar for <strong>{{ d.apex }}</strong>:</p>
          <ul class="mt-1 font-mono">
            <li v-for="ns in d.nameservers" :key="ns">{{ ns }}</li>
          </ul>
        </div>
      </li>
      <li v-if="!domains.length" class="p-4 text-sm text-gray-500">No custom domains yet.</li>
    </ul>
  </section>
</template>
