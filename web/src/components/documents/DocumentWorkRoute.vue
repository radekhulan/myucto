<script setup lang="ts">
import { inject, onBeforeUnmount, onMounted, provide, shallowReactive, ref } from 'vue'
import {
  RouterView, START_LOCATION, routeLocationKey, routerKey, viewDepthKey,
  type RouteLocationNormalizedLoaded, type Router,
} from 'vue-router'
import { documentWorkLinks } from '@/composables/useDocumentWorkEditor'
import { windowContextKey } from '@/workspace/windowContext'

const props = defineProps<{ router: Router; generation: number }>()
const parentWindow = inject(windowContextKey, null)
const element = ref<HTMLElement | null>(null)
const route = {} as RouteLocationNormalizedLoaded
for (const key of Object.keys(START_LOCATION) as (keyof RouteLocationNormalizedLoaded)[]) {
  Object.defineProperty(route, key, {
    enumerable: true,
    get: () => props.router.currentRoute.value[key],
  })
}
provide(routerKey, props.router)
provide(routeLocationKey, shallowReactive(route))
provide(viewDepthKey, 0)
if (parentWindow) {
  provide(windowContextKey, {
    ...parentWindow,
    get root() { return element.value ?? parentWindow.root },
    navigate: async to => { await props.router.push(to) },
    setTitle: undefined,
  })
}
onMounted(() => {
  if (element.value) documentWorkLinks.set(element.value, to => { void props.router.push(to) })
})
onBeforeUnmount(() => {
  if (element.value) documentWorkLinks.delete(element.value)
})
</script>

<template>
  <div ref="element" class="min-w-0" data-document-work-editor>
    <RouterView :route="router.currentRoute.value" v-slot="{ Component }">
      <component :is="Component" :key="generation" />
    </RouterView>
  </div>
</template>

<style scoped>
[data-document-work-editor] { container-type: inline-size; container-name: workspace; }
</style>
