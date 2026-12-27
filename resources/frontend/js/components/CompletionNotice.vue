<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';

const props = defineProps({
    reason: {
        type: String,
        default: null,
    },
    status: {
        type: String,
        default: null,
    },
});

const explanations = {
    length: 'Output token limit reached.',
    content_filter: 'Stopped by content filtering.',
    cancelled: 'Generation was cancelled.',
    error: 'SDK reported an error completion.',
    unknown: 'Completion reason unavailable.',
};

const explanation = computed(() => (props.reason === null ? null : (explanations[props.reason] ?? null)));
</script>

<template>
    <p
        v-if="props.status === 'completed' && explanation"
        role="status"
        data-testid="completion-notice"
        class="mt-2 mb-0 d-flex align-items-start gap-2 small text-muted"
    >
        <Icon name="info" />
        <span>{{ explanation }}</span>
    </p>
</template>
