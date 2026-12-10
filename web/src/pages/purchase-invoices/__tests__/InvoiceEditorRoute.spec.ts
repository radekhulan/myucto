import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, h, onMounted } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'

// Přechod z editoru jednoho dokladu do editoru dalšího (Po uložení otevřít další doklad)
// musí editor připojit znovu; nový doklad uložený z /new (import ISDOC) instanci zachová.

const mounts = vi.hoisted(() => ({ count: 0 }))
vi.mock('../InvoiceEditor.vue', () => ({
  default: defineComponent({
    setup() {
      onMounted(() => { mounts.count++ })
      return () => h('div', 'editor')
    },
  }),
}))

import InvoiceEditorRoute from '../InvoiceEditorRoute.vue'

async function setup(start: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/purchase-invoices/new', name: 'purchase-invoice-new', component: InvoiceEditorRoute },
      { path: '/purchase-invoices/:id(\\d+)/edit', name: 'purchase-invoice-edit', component: InvoiceEditorRoute },
      { path: '/purchase-invoices/:id(\\d+)', name: 'purchase-invoice-detail', component: { render: () => null } },
    ],
  })
  await router.push(start)
  await router.isReady()
  mount(defineComponent({ setup: () => () => h(RouterView) }), { global: { plugins: [router] } })
  await flushPromises()
  return router
}

describe('InvoiceEditorRoute', () => {
  it('připojí editor znovu při přechodu na editor jiného dokladu', async () => {
    mounts.count = 0
    const router = await setup('/purchase-invoices/10/edit')
    expect(mounts.count).toBe(1)
    await router.replace('/purchase-invoices/11/edit')
    await flushPromises()
    expect(mounts.count).toBe(2)
  })

  it('přechod z nového dokladu na uložený editor nepřipojuje znovu', async () => {
    mounts.count = 0
    const router = await setup('/purchase-invoices/new')
    await router.replace('/purchase-invoices/12/edit')
    await flushPromises()
    expect(mounts.count).toBe(1)
  })
})
