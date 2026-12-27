<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import { sourceUrl } from '../utils/sources';

const props = defineProps({
    sources: {
        type: Array,
        default: () => [],
    },
});

const links = computed(() => props.sources.flatMap((source) => {
    const url = sourceUrl(source.url);

    return url ? [{ ...source, hostname: url.hostname }] : [];
}));
</script>

<template>
    <section
        v-if="links.length > 0"
        aria-label="Sources"
        data-testid="sources"
        class="mt-3 border-top pt-2"
    >
        <h3 class="mb-2 small text-muted fw-medium">
            Sources
        </h3>
        <ul class="list-unstyled d-flex flex-column gap-2 mb-0">
            <li
                v-for="source in links"
                :key="source.url"
            >
                <a
                    :href="source.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :title="source.url"
                    class="d-flex align-items-start gap-2 small"
                >
                    <Icon name="arrowUpRight" />
                    <span class="text-break">
                        {{ source.title || source.hostname || source.url }}
                        <span
                            v-if="source.title"
                            class="d-block text-muted"
                        >{{ source.hostname }}</span>
                    </span>
                </a>
            </li>
        </ul>
    </section>
</template>
