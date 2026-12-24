<script setup lang="ts">
import { ref, watch } from 'vue'
import { ApiError, toApiError } from '../../api/client'
import type { Message, SlackSettings, UserSettings } from '../../api/types'
import Alert from '../../components/Alert.vue'
import AsyncButton from '../../components/AsyncButton.vue'
import ErrorState from '../../components/ErrorState.vue'
import FormField from '../../components/FormField.vue'
import Icon from '../../components/Icon.vue'
import PageHeader from '../../components/PageHeader.vue'
import Skeleton from '../../components/Skeleton.vue'
import { confirm } from '../../composables/confirm'
import { useResource, useTask } from '../../composables/resource'
import { toasts } from '../../composables/toasts'
import { api } from '../../services'
import { BAD_SLACK_WEBHOOK, isSlackWebhook, isToken } from '../../utils/validate'

const r = useResource(() => api().get<UserSettings>('settings'))
void r.refresh()

const token = ref('')
const tokenError = ref('')

const save = useTask(async () => {
  const value = token.value.trim()
  if (!isToken(value)) {
    tokenError.value = value === '' ? 'Paste your GitHub token first.' : 'This does not look like a GitHub token.'
    throw new ApiError('validation', tokenError.value)
  }
  tokenError.value = ''
  try {
    const res = await api().post<Message>('save_token', { token: value })
    toasts.success(res.message)
    token.value = ''
    await r.refresh()
  } catch (e) {
    const err = toApiError(e)
    if (err.fields.token) {
      tokenError.value = err.fields.token
    }
    throw err
  }
})

async function removeToken(): Promise<void> {
  const ok = await confirm({
    title: 'Remove your GitHub token?',
    message: 'Sites without their own token can no longer check GitHub or deploy until you add a new token.',
    confirmLabel: 'Remove token',
    tone: 'danger',
  })
  if (!ok) {
    return
  }
  const res = await api().post<Message>('remove_token')
  toasts.success(res.message)
  await r.refresh()
}

// -------------------------------------------------------------------- Slack

const webhook = ref('')
const panelUrl = ref('')
const slackErrors = ref<Record<string, string>>({})

// Deployments run from cron, which does not know DirectAdmin's address, so the one this
// browser uses is suggested. Filled in once: later refreshes keep what the user typed.
const stop = watch(
  () => r.data.value,
  (d) => {
    if (d) {
      panelUrl.value = d.slack.panel_url ?? (d.slack.webhook ? '' : window.location.origin)
      queueMicrotask(() => stop())
    }
  },
)

const saveSlack = useTask(async () => {
  const value = webhook.value.trim()
  slackErrors.value = {}
  if (value === '' && !r.data.value?.slack.webhook) {
    slackErrors.value = { webhook: 'Paste your Slack webhook URL first.' }
  } else if (value !== '' && !isSlackWebhook(value)) {
    slackErrors.value = { webhook: BAD_SLACK_WEBHOOK }
  }
  if (slackErrors.value.webhook) {
    throw new ApiError('validation', slackErrors.value.webhook)
  }
  try {
    const res = await api().post<Message & { slack: SlackSettings }>('save_slack', { webhook: value, panel_url: panelUrl.value.trim() })
    toasts.success(res.message)
    webhook.value = ''
    panelUrl.value = res.slack.panel_url ?? ''
    await r.refresh()
  } catch (e) {
    slackErrors.value = toApiError(e).fields
    throw e
  }
})

async function testSlack(): Promise<void> {
  toasts.success((await api().post<Message>('test_slack')).message)
}

async function removeSlack(): Promise<void> {
  const ok = await confirm({
    title: 'Remove your Slack webhook?',
    message: 'Sites without their own webhook no longer send deployment results to Slack.',
    confirmLabel: 'Remove webhook',
    tone: 'danger',
  })
  if (!ok) {
    return
  }
  const res = await api().post<Message>('remove_slack')
  toasts.success(res.message)
  await r.refresh()
}
</script>

<template>
  <PageHeader title="Settings" />
  <Skeleton v-if="!r.data.value && !r.error.value" :cards="2" />
  <ErrorState v-else-if="!r.data.value && r.error.value" :error="r.error.value" :retry="r.refresh" />

  <template v-else-if="r.data.value">
    <form class="gd-card" novalidate @submit.prevent="save.run()">
      <h2>GitHub token</h2>
      <p v-if="r.data.value.has_token" class="gd-ok-text gd-inline-flex"><Icon name="circleCheck" />Token saved: <code>{{ r.data.value.token }}</code></p>
      <Alert v-else tone="warn">No token yet. The plugin needs one to see your repositories.</Alert>
      <p class="gd-hint">
        Create a
        <a href="https://github.com/settings/personal-access-tokens/new" target="_blank" rel="noopener">fine-grained personal access token <Icon name="external" /></a>
        with access to the repositories you deploy and the repository permission <strong>Contents: Read-only</strong>
        (Metadata: Read-only is added automatically). It is stored in <code>~/.laravel-github-deploy/credentials.json</code>, readable
        only by your account, and is never passed to deploy scripts.
      </p>
      <FormField id="gd-token" :label="r.data.value.has_token ? 'Replace the token' : 'Token'" :error="tokenError">
        <input id="gd-token" v-model="token" type="password" autocomplete="new-password" placeholder="github_pat_…" spellcheck="false" />
      </FormField>
      <div class="gd-actions">
        <AsyncButton type="submit" variant="primary" icon="key" :busy="save.busy.value" busy-label="Checking with GitHub…">Save token</AsyncButton>
        <AsyncButton v-if="r.data.value.has_token" variant="danger" icon="trash" busy-label="Removing…" :run="removeToken">Remove token</AsyncButton>
      </div>
    </form>

    <form class="gd-card" novalidate @submit.prevent="saveSlack.run()">
      <h2>Slack notifications</h2>
      <p v-if="r.data.value.slack.webhook" class="gd-ok-text gd-inline-flex"><Icon name="circleCheck" />Webhook saved: <code>{{ r.data.value.slack.webhook }}</code></p>
      <p class="gd-hint">
        Get a Slack message when a deployment or rollback finishes. Create an app at
        <a href="https://api.slack.com/apps" target="_blank" rel="noopener">api.slack.com/apps <Icon name="external" /></a>, turn on
        <strong>Incoming Webhooks</strong>, add a webhook to a channel and paste its URL here. All your sites use it, except sites with
        their own webhook. Each site's settings choose which results are sent.
      </p>
      <FormField id="gd-slack" :label="r.data.value.slack.webhook ? 'Replace the webhook URL' : 'Webhook URL'" :error="slackErrors.webhook">
        <input id="gd-slack" v-model="webhook" type="password" autocomplete="new-password" placeholder="https://hooks.slack.com/services/…" spellcheck="false" />
      </FormField>
      <FormField
        id="gd-panel"
        label="DirectAdmin address"
        optional
        :error="slackErrors.panel_url"
        hint="Messages link to the deployment log at this address. Leave it empty for messages without that link."
      >
        <input id="gd-panel" v-model="panelUrl" type="url" autocomplete="off" placeholder="https://server.example.com:2222" spellcheck="false" />
      </FormField>
      <div class="gd-actions">
        <AsyncButton type="submit" variant="primary" icon="check" :busy="saveSlack.busy.value" busy-label="Saving…">Save Slack settings</AsyncButton>
        <AsyncButton v-if="r.data.value.slack.webhook" icon="play" busy-label="Sending…" :run="testSlack">Send test message</AsyncButton>
        <AsyncButton v-if="r.data.value.slack.webhook" variant="danger" icon="trash" busy-label="Removing…" :run="removeSlack">Remove webhook</AsyncButton>
      </div>
    </form>

    <section class="gd-card">
      <h2>Server settings</h2>
      <dl class="gd-dl">
        <dt>GitHub is checked every</dt>
        <dd>{{ r.data.value.server.poll_interval }} minutes</dd>
        <dt>A deployment may take</dt>
        <dd>up to {{ r.data.value.server.deploy_timeout }} minutes</dd>
        <dt>Releases a site may keep</dt>
        <dd>up to {{ r.data.value.server.max_keep_releases }}</dd>
        <dt>PHP versions</dt>
        <dd>{{ r.data.value.php_versions.map((v) => v.label).join(', ') }}</dd>
        <dt>Composer</dt>
        <dd><code v-if="r.data.value.composer">{{ r.data.value.composer }}</code><span v-else>not installed on this server</span></dd>
      </dl>
      <p class="gd-hint">These are set by your hosting administrator.</p>
    </section>
  </template>
</template>
