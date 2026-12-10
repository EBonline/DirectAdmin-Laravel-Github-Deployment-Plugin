<script setup lang="ts">
// Artisan commands for a site: run one in the live release (it starts at once, as the user),
// follow its output, stop it, and look back at recent ones.
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError, toApiError } from '../../api/client'
import type { CommandEntry, CommandLogChunk, CommandsInfo } from '../../api/types'
import Alert from '../../components/Alert.vue'
import AsyncButton from '../../components/AsyncButton.vue'
import ErrorState from '../../components/ErrorState.vue'
import FormField from '../../components/FormField.vue'
import Icon from '../../components/Icon.vue'
import LogView from '../../components/LogView.vue'
import PageHeader from '../../components/PageHeader.vue'
import RelativeTime from '../../components/RelativeTime.vue'
import Skeleton from '../../components/Skeleton.vue'
import { useNow } from '../../composables/clock'
import { confirm } from '../../composables/confirm'
import { useTail, type LogSource } from '../../composables/logstream'
import { reportError, usePolling, useResource } from '../../composables/resource'
import { toasts } from '../../composables/toasts'
import { api } from '../../services'
import { commandStatusInfo, matchCommand } from '../../utils/artisan'
import { clock, duration } from '../../utils/format'

const OUTPUT_INTERVAL = 1500

const route = useRoute()
const router = useRouter()
const siteId = String(route.query.site ?? '')
const now = useNow()

const r = useResource(() => api().get<CommandsInfo>('commands', { site: siteId }))
const d = computed(() => r.data.value)
const poll = usePolling(() => r.refresh(), () => (d.value?.running ? OUTPUT_INTERVAL : 15000))

const input = ref('')
const fieldError = ref('')
const starting = ref(false)

// The command whose output is shown: from the URL, else the running or newest one.
const chosen = ref(String(route.query.id ?? ''))
const shownId = computed(() => chosen.value || d.value?.running || d.value?.history[0]?.id || '')
const shown = computed<CommandEntry | null>(() => d.value?.history.find((c) => c.id === shownId.value) ?? null)

const outRunning = ref(false)
const outEntry = ref<CommandEntry | null>(null)
const tail = useTail(
  (offset) => api().get<CommandLogChunk>('command_log', { site: siteId, id: shownId.value, offset }),
  {
    interval: (): number | null => (shownId.value !== '' && (outRunning.value || !tail.loaded.value) ? OUTPUT_INTERVAL : null),
    onChunk: (c) => {
      const was = outRunning.value
      outRunning.value = c.running
      outEntry.value = c.entry
      if (was && !c.running) {
        announce(c.entry)
        void r.refresh()
      }
    },
  },
)
const output: LogSource = { ...tail, running: outRunning }
const entry = computed(() => (outEntry.value?.id === shownId.value ? outEntry.value : shown.value))

watch(shownId, (id, old) => {
  if (id !== old && id !== '') {
    outRunning.value = false
    outEntry.value = null
    void tail.restart()
  }
})

function show(id: string): void {
  chosen.value = id
  void router.replace({ query: { ...route.query, id } })
}

function announce(e: CommandEntry): void {
  if (e.status === 'success') {
    toasts.success(`${e.command} finished.`)
  } else if (e.status === 'stopped') {
    toasts.info(`${e.command} was stopped.`)
  } else {
    toasts.error(`${e.command}: ${e.error ?? 'failed.'}`)
  }
}

const hostname = computed(() => d.value?.site.hostname ?? 'Site')
const production = computed(() => d.value?.site.environment === 'production')
const blockedReason = computed(() => {
  if (!d.value) {
    return ''
  }
  if (!d.value.available) {
    return 'This site has no live release yet.'
  }
  if (d.value.deploying) {
    return 'A deployment is running.'
  }
  if (d.value.running) {
    return 'A command is running.'
  }
  return ''
})

/** Asks before a command that deletes data; `name` is null when only the server recognised it. */
function confirmDestructive(name: string | null): Promise<boolean> {
  const what = name ?? 'This command'
  return confirm({
    title: name ? `Run ${name}?` : 'Run this command?',
    message:
      (production.value
        ? `${what} can delete data of ${hostname.value}, a production site. Type the hostname to run it.`
        : `${what} can delete data of ${hostname.value}.`) + ' Laravel will not ask again.',
    confirmLabel: 'Run it',
    tone: 'danger',
    requireText: production.value ? hostname.value : undefined,
  })
}

/** `confirmed`: the user has already agreed to run a destructive command. */
async function run(command = input.value, confirmed = false): Promise<void> {
  const info = d.value
  if (!info || starting.value) {
    return
  }
  fieldError.value = ''
  const blocked = matchCommand(command, info.blocked)
  if (blocked) {
    fieldError.value = `php artisan ${blocked} waits for input or keeps running, so it cannot run here. Use SSH for it.`
    return
  }
  const destructive = matchCommand(command, info.destructive)
  if (destructive && !confirmed) {
    if (!(await confirmDestructive(destructive))) {
      return
    }
    confirmed = true
  }
  // The hostname tells the server the user confirmed: it then adds --force.
  const confirmText = confirmed ? hostname.value : ''
  let askFirst = false
  starting.value = true
  try {
    const res = await api().post<{ command: CommandEntry; message: string }>('run_command', {
      site: siteId,
      command,
      confirm: confirmText,
    })
    input.value = ''
    show(res.command.id)
    await r.refresh()
    outRunning.value = true
    void tail.restart()
  } catch (e) {
    const err = toApiError(e)
    if (err instanceof ApiError && err.fields.command) {
      fieldError.value = err.fields.command
    } else if (err instanceof ApiError && err.fields.confirm && !confirmed) {
      askFirst = true // destructive after all, written in a way this page did not recognise
    } else {
      reportError(err)
    }
    if (err.code === 'busy' || err.code === 'no_release') {
      void poll.trigger()
    }
  } finally {
    starting.value = false
  }
  if (askFirst && (await confirmDestructive(null))) {
    await run(command, true)
  }
}

async function stop(): Promise<void> {
  const id = shownId.value
  try {
    const res = await api().post<{ message: string }>('stop_command', { site: siteId, id })
    toasts.info(res.message)
    void tail.refresh()
  } catch (e) {
    reportError(e)
  }
}

function again(c: CommandEntry): void {
  input.value = c.command.replace(/^php artisan /, '')
  fieldError.value = ''
  document.getElementById('artisan-command')?.focus()
}
</script>

<template>
  <PageHeader title="Artisan" :back="{ to: { name: 'site', query: { site: siteId } }, label: hostname }">
    <template v-if="d" #sub>Runs as your account in <code>{{ d.cwd }}</code></template>
  </PageHeader>

  <ErrorState v-if="!d && r.error.value" :error="r.error.value" :retry="r.refresh">
    <p><RouterLink :to="{ name: 'site', query: { site: siteId } }">Back to the site</RouterLink></p>
  </ErrorState>
  <Skeleton v-else-if="!d" :cards="1" :lines="6" />

  <template v-else>
    <Alert v-if="!d.available" tone="info">
      This site has no live release yet. Artisan commands run in the live release, so deploy the site first.
    </Alert>
    <Alert v-else-if="d.deploying" tone="run">
      A deployment is running. Commands can run again when it has finished.
    </Alert>

    <section class="gd-card">
      <form @submit.prevent="run()">
        <FormField id="artisan-command" label="Command" :error="fieldError">
          <div class="gd-row" style="margin-top: 0; flex-wrap: nowrap; align-items: center">
            <code class="gd-nowrap">php artisan</code>
            <input
              id="artisan-command"
              v-model="input"
              type="text"
              class="gd-code"
              style="flex: 1; min-width: 0"
              placeholder="migrate:status"
              autocomplete="off"
              autocapitalize="off"
              spellcheck="false"
              :disabled="!d.available"
              :aria-invalid="fieldError ? 'true' : undefined"
              :aria-describedby="fieldError ? 'artisan-command-error' : 'artisan-command-hint'"
              @input="fieldError = ''"
            />
            <AsyncButton type="submit" variant="primary" icon="play" :busy="starting" busy-label="Starting…" :disabled="!!blockedReason" :reason="blockedReason">
              Run
            </AsyncButton>
          </div>
          <template #hint>
            Quote arguments with spaces. Commands that wait for input or keep running (such as
            <code>tinker</code> and <code>queue:work</code>) cannot run here. A command stops after {{ d.timeout }} minutes.
          </template>
        </FormField>
      </form>
      <div class="gd-btn-row" style="margin-top: 12px">
        <span class="gd-muted gd-small">Common:</span>
        <button
          v-for="s in d.shortcuts"
          :key="s"
          type="button"
          class="gd-btn gd-btn-sm"
          :disabled="!!blockedReason || starting"
          :title="blockedReason || `Run php artisan ${s}`"
          @click="run(s)"
        >
          <span style="font-family: var(--gd-mono)">{{ s }}</span>
        </button>
      </div>
    </section>

    <section v-if="entry" class="gd-card">
      <div class="gd-card-head">
        <h2><code>{{ entry.command }}</code></h2>
        <div class="gd-btn-row">
          <span class="gd-badge" :class="`gd-badge-${commandStatusInfo(outRunning ? 'running' : entry.status).tone}`">
            <span v-if="outRunning" class="gd-dot is-live" aria-hidden="true"></span>
            {{ commandStatusInfo(outRunning ? 'running' : entry.status).label }}
          </span>
          <span v-if="outRunning" class="gd-timer">{{ clock(now - entry.started_at) }}</span>
          <span v-else-if="entry.finished_at" class="gd-muted gd-small">took {{ duration(entry.finished_at - entry.started_at) }}</span>
          <AsyncButton v-if="outRunning" size="sm" variant="danger" icon="x" busy-label="Stopping…" :run="stop">Stop</AsyncButton>
        </div>
      </div>
      <Alert v-if="!outRunning && entry.error && entry.status !== 'stopped' && entry.status !== 'running'" tone="err">{{ entry.error }}</Alert>
      <LogView :stream="output" label="Command output" :filename="`${siteId}-${entry.id}.log`" empty="No output." :interval="OUTPUT_INTERVAL" />
    </section>

    <section class="gd-card gd-flush">
      <div class="gd-card-head gd-pad" style="margin-bottom: 0"><h2>Recent commands</h2></div>
      <p v-if="d.history.length === 0" class="gd-pad gd-muted">No commands yet.</p>
      <table v-else class="gd-table">
        <thead>
          <tr>
            <th>Started</th>
            <th>Command</th>
            <th>Status</th>
            <th class="gd-hide-sm">Duration</th>
            <th><span class="gd-sr">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="c in d.history" :key="c.id" :class="{ 'is-busy': c.id === d.running, 'is-current': c.id === shownId && c.id !== d.running }">
            <td class="gd-nowrap"><RelativeTime :ts="c.started_at" /></td>
            <td><code>{{ c.command }}</code></td>
            <td>
              <span class="gd-badge" :class="`gd-badge-${commandStatusInfo(c.status).tone}`">{{ commandStatusInfo(c.status).label }}</span>
            </td>
            <td class="gd-hide-sm">{{ c.finished_at ? duration(c.finished_at - c.started_at) : '—' }}</td>
            <td class="gd-right gd-nowrap">
              <button v-if="c.id !== shownId" type="button" class="gd-link" @click="show(c.id)">Output</button>
              <span v-else class="gd-muted">Shown above</span>
              <button type="button" class="gd-link" style="margin-left: 12px" @click="again(c)"><Icon name="refresh" />Again</button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
  </template>
</template>
