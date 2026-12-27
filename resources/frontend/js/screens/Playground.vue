<script setup>
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ChatComposer from '../components/ChatComposer.vue';
import ChatEmptyState from '../components/ChatEmptyState.vue';
import ChatThread from '../components/ChatThread.vue';
import ConversationMenu from '../components/ConversationMenu.vue';
import ConversationTokens from '../components/ConversationTokens.vue';
import EmptyState from '../components/EmptyState.vue';
import InfoPanel from '../components/InfoPanel.vue';
import Icon from '../components/Icon.vue';
import UnresolvableHint from '../components/UnresolvableHint.vue';
import { useAgent } from '../composables/useAgent';
import { useConversation } from '../composables/useConversation';
import { forget, recall, remember } from '../utils/lastConversation';
import { ref, watch } from 'vue';

const props = defineProps({
    agent: {
        type: String,
        default: null,
    },
});

const route = useRoute();
const router = useRouter();

const slug = computed(() => props.agent ?? route.params.agent ?? null);
const conversationId = computed(() => route.query.c ?? null);
const infoParam = computed(() => route.query.info ?? null);

const slugRef = computed(() => slug.value);
const conversationIdRef = computed(() => conversationId.value);

const { agent: agentDetail, loading, notFound, error } = useAgent(slugRef);
const { entries, approval, approvalError, sending, send, retry, reset, clear, totals } = useConversation(slugRef, conversationIdRef);

const decisions = ref({});

watch(() => approval.value?.revision, () => {
    decisions.value = {};
});
watch(conversationId, () => {
    decisions.value = {};
});

function onDecision(id, decision) {
    decisions.value = { ...decisions.value, [id]: decision };

    if (approval.value?.requests.length === 1) {
        send('', setConversation, { approval: { messageId: approval.value.messageId, revision: approval.value.revision, decisions: { ...decisions.value } } });
    }
}

function onContinueApproval() {
    if (approval.value) {
        send('', setConversation, { approval: { messageId: approval.value.messageId, revision: approval.value.revision, decisions: { ...decisions.value } } });
    }
}

function approvalFor(entry) {
    if (!approval.value || entry.kind !== 'tool' || entry.turnId !== approval.value.messageId) {
        return null;
    }

    const request = approval.value.requests.find((candidate) => candidate.id === entry.toolCallId);

    if (!request) {
        return null;
    }

    return {
        reason: request.reason,
        decision: decisions.value[request.id],
        disabled: sending.value || approval.value.state === 'running' || notFound.value || agentDetail.value?.available === false,
        onDecide: (decision) => onDecision(request.id, decision),
    };
}

const agentMissing = computed(() => notFound.value);

const model = ref(null);

watch(() => slug.value, (next) => {
    model.value = null;

    if (next && !route.query.c) {
        const remembered = recall(next);

        if (remembered !== null) {
            router.replace({ query: { ...route.query, c: remembered } });
        }
    }
});

if (slug.value && conversationId.value === null) {
    const remembered = recall(slug.value);

    if (remembered !== null) {
        router.replace({ query: { ...route.query, c: remembered } });
    }
}

watch([() => slug.value, () => conversationId.value], ([nextSlug, nextId]) => {
    if (nextSlug && nextId) {
        remember(nextSlug, nextId);
    }
});

function dropRemembered() {
    if (conversationId.value) {
        forget(conversationId.value);
    }
}

function setConversation(id) {
    const query = { ...route.query };

    if (id) {
        query.c = id;
    } else {
        delete query.c;
    }

    router.replace({ query });
}

function setInfo(tab) {
    if (tab === null) {
        const query = { ...route.query };

        delete query.info;
        router.replace({ query });

        return;
    }

    router.replace({ query: { ...route.query, info: tab === 'config' ? '1' : tab } });
}

function infoTab() {
    if (infoParam.value === null || infoParam.value === undefined) {
        return null;
    }

    if (infoParam.value === 'prompt' || infoParam.value === 'tools') {
        return infoParam.value;
    }

    return 'config';
}

const streaming = window.AiNexus?.streaming ?? true;
</script>

<template>
    <div
        v-if="notFound && conversationId === null"
        class="p-3"
    >
        <EmptyState title="Agent not found">
            <p>No discovered agent matches <code>{{ slug }}</code>. It may have been renamed or removed — head back to Discovery.</p>
        </EmptyState>
    </div>
    <div
        v-else
        class="playground"
    >
        <div class="playground-main">
            <header class="d-flex align-items-start justify-content-between gap-3 border-bottom px-3 py-3">
                <div class="d-flex min-w-0 flex-column gap-2">
                    <div class="d-flex min-w-0 align-items-baseline gap-2">
                        <h1 class="fs-5 fw-semibold text-truncate mb-0">
                            {{ agentDetail?.name ?? (loading ? 'Loading…' : 'Agent') }}
                        </h1>
                        <span
                            v-if="agentDetail?.provider"
                            class="small text-muted text-truncate"
                        >
                            {{ agentDetail.provider }}<template v-if="agentDetail.model"> / {{ agentDetail.model }}</template><template v-else-if="agentDetail.model_tier && agentDetail.model_tier !== 'default'"> / {{ agentDetail.model_tier }}</template>
                        </span>
                    </div>
                    <ConversationTokens
                        v-if="entries.length > 0"
                        :prompt="totals.prompt"
                        :completion="totals.completion"
                    />
                    <span
                        v-if="notFound"
                        data-testid="agent-missing-notice"
                        class="badge badge-danger"
                    >This agent no longer exists — the conversation is read-only</span>
                    <span
                        v-if="agentDetail?.available && !agentDetail.capabilities?.conversational"
                        data-testid="stateless-notice"
                        title="This agent does not keep conversation state"
                        class="badge badge-secondary d-inline-flex align-items-center gap-1"
                    ><Icon name="info" />Stateless agent — each message is sent independently.</span>
                    <span
                        v-if="!streaming"
                        data-testid="streaming-notice"
                        title="This server adapter buffers AiNexus's response until the turn finishes. Use a supported streaming runtime for live updates."
                        class="badge badge-warning d-inline-flex align-items-center gap-1"
                    ><Icon name="info" />This runtime buffers responses — replies appear all at once.</span>
                </div>
                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                    <ConversationMenu
                        :can-clear="entries.length > 0 && !sending && approval?.state !== 'running'"
                        @new="dropRemembered(); reset(); setConversation(null)"
                        @clear="dropRemembered(); clear().then(() => setConversation(null))"
                    />
                    <button
                        v-if="infoTab() === null"
                        class="ai-nexus-icon-btn"
                        aria-label="Open info panel"
                        title="Agent info"
                        @click.prevent="setInfo('config')"
                    >
                        <Icon name="info" />
                    </button>
                </div>
            </header>
            <div
                v-if="agentDetail?.available === false"
                class="px-3 pt-3"
            >
                <UnresolvableHint
                    :kind="agentDetail.error_kind"
                    :dependencies="agentDetail.unresolvable ?? []"
                    :error="agentDetail.error"
                />
                <p class="mt-2 small text-muted">
                    Fix the error above, then refresh. Saved conversations remain readable.
                </p>
            </div>
            <div
                v-if="agentDetail?.available !== false || entries.length > 0"
                class="playground-thread"
                :class="{ 'playground-thread-empty': entries.length === 0 }"
            >
                <ChatEmptyState v-if="entries.length === 0" />
                <ChatThread
                    v-else
                    :entries="entries"
                    :agent-model="agentDetail?.model ?? null"
                    :approval-for="approvalFor"
                    :on-retry="agentDetail?.available ? (entry) => retry(entry.id, setConversation, model) : null"
                />
            </div>
            <div
                v-else
                class="flex-grow-1"
            />
            <div
                v-if="agentDetail?.available !== false"
                class="playground-composer"
            >
                <div class="playground-composer-inner">
                    <div
                        v-if="approval"
                        data-testid="approval-summary"
                        role="status"
                        class="mb-3 d-flex flex-column gap-2 small text-muted"
                    >
                        <p class="mb-0">
                            {{ approval.state === 'running'
                                ? 'Approval decisions submitted. The run may still be processing. Reload to check its status; do not repeat the action.'
                                : 'Review the tool calls above to continue, or start a new conversation.' }}
                        </p>
                        <button
                            v-if="approval.requests.length > 1 && approval.state === 'pending'"
                            type="button"
                            class="btn btn-sm btn-primary align-self-start"
                            :disabled="sending || agentMissing || !approval.requests.every((request) => decisions[request.id])"
                            @click="onContinueApproval"
                        >
                            Continue with decisions
                        </button>
                    </div>
                    <p
                        v-if="approvalError"
                        role="alert"
                        class="mb-3 small text-danger"
                    >
                        {{ approvalError }}
                    </p>
                    <ChatComposer
                        :models="agentDetail?.models ?? []"
                        :model="model"
                        :disabled="sending || notFound || Boolean(approval)"
                        :auto-focus="entries.length === 0"
                        @send="(message, files) => send(message, setConversation, { files, model })"
                        @model-change="(next) => model = next"
                    />
                </div>
            </div>
        </div>
        <InfoPanel
            v-if="infoTab() !== null"
            :agent="agentDetail"
            :loading="loading"
            :error="error"
            :tab="infoTab()"
            @tab-change="setInfo"
            @close="setInfo(null)"
        />
    </div>
</template>

