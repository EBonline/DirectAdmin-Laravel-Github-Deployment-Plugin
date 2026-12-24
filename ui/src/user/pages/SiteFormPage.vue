<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError, toApiError } from '../../api/client'
import type { Environment, Message, RepoCheck, SiteFormData, SlackNotify, WorkerGroup } from '../../api/types'
import Alert from '../../components/Alert.vue'
import AsyncButton from '../../components/AsyncButton.vue'
import CodeEditor from '../../components/CodeEditor.vue'
import ErrorState from '../../components/ErrorState.vue'
import FormField from '../../components/FormField.vue'
import Icon from '../../components/Icon.vue'
import PageHeader from '../../components/PageHeader.vue'
import Skeleton from '../../components/Skeleton.vue'
import ToggleSwitch from '../../components/ToggleSwitch.vue'
import { confirm } from '../../composables/confirm'
import { useResource, useTask } from '../../composables/resource'
import { toasts } from '../../composables/toasts'
import { useSaveShortcut, useUnsavedGuard } from '../../composables/unsaved'
import { api } from '../../services'
import {
  BAD_SLACK_WEBHOOK,
  defaultBase,
  domainOwner,
  isBranch,
  isHostname,
  isSharedDirName,
  isSlackWebhook,
  isToken,
  normalizeRepo,
  RESERVED_NAMES,
  splitQueues,
  workerGroupErrors,
} from '../../utils/validate'

const route = useRoute()
const router = useRouter()
const siteId = String(route.query.site ?? '')

const r = useResource(() =>
  api().get<SiteFormData>('site_form', { site: siteId || undefined, hostname: (route.query.hostname as string) || undefined }),
)
void r.refresh()

const meta = computed(() => r.data.value)
const isNew = computed(() => meta.value?.is_new ?? !siteId)

const form = reactive({
  hostname: '',
  environment: 'testing' as Environment,
  repo: '',
  branch: 'main',
  auto_deploy: true,
  php: 'default',
  app_dir: '',
  web_dir: 'public',
  base_path: '',
  shared_paths: '',
  shared_dir: 'shared',
  keep_releases: 5,
  script: '',
  site_token: '',
  clear_site_token: false,
  slack_notify: 'all' as SlackNotify,
  slack_webhook: '',
  clear_slack_webhook: false,
  workers: [] as WorkerGroup[],
})
const errors = reactive<Record<string, string>>({})
const snapshot = ref<string | null>(null)
const dirty = computed(() => snapshot.value !== null && JSON.stringify(form) !== snapshot.value)

watch(meta, (m) => {
  if (!m) {
    return
  }
  const s = m.site
  Object.assign(form, {
    hostname: s.hostname,
    environment: s.environment,
    repo: s.repo,
    branch: s.branch,
    auto_deploy: s.auto_deploy,
    php: s.php,
    app_dir: s.app_dir ?? '',
    web_dir: s.web_dir,
    base_path: m.is_new ? '' : s.base_path,
    shared_paths: s.shared_paths.join('\n'),
    shared_dir: s.shared_dir ?? 'shared',
    keep_releases: s.keep_releases,
    script: s.script ?? m.default_script,
    site_token: '',
    clear_site_token: false,
    slack_notify: s.slack_notify ?? 'all',
    slack_webhook: '',
    clear_slack_webhook: false,
    workers: (s.workers ?? []).map((g) => ({ ...g })),
  })
  snapshot.value = JSON.stringify(form)
})

useUnsavedGuard(() => dirty.value)

// ------------------------------------------------------------- validation

const host = computed(() => form.hostname.trim().toLowerCase())
const basePreview = computed(() => {
  if (form.base_path.trim() !== '') {
    return form.base_path.trim()
  }
  return meta.value ? defaultBase(meta.value.home, host.value, meta.value.domains) : null
})
const docrootPreview = computed(() => {
  const base = basePreview.value
  if (!base) {
    return null
  }
  const web = form.web_dir.trim().replace(/^\/+|\/+$/g, '')
  return web === '' || web === '.' ? `${base}/current` : `${base}/current/${web}`
})
const normalizedRepo = computed(() => normalizeRepo(form.repo))
/** The application directory as saved ('' = the repository root). */
const appDir = computed(() => {
  const d = form.app_dir.trim().replace(/^\/+|\/+$/g, '')
  return d === '.' ? '' : d
})

/** The shared directory as saved ('' = the base path itself). */
const sharedDir = computed(() => form.shared_dir.trim().replace(/^\/+|\/+$/g, ''))
/** Where the shared paths will live, or null while the base path is unknown. */
const sharedPreview = computed(() => {
  const base = basePreview.value
  if (!base || !isSharedDirName(sharedDir.value)) {
    return null
  }
  return sharedDir.value === '' ? base : `${base}/${sharedDir.value}`
})
/** A deployed site keeps its shared directory: the live release links to it. A new base path starts fresh. */
const sharedDirLocked = computed(() => !!meta.value?.shared_dir_locked && form.base_path.trim() === meta.value.site.base_path)

// ------------------------------------- "what happens when you create the site"

/** Values shown in the explanation; null while the field is empty or invalid, so generic wording is shown instead. */
const createHost = computed(() => (isHostname(host.value) ? host.value : null))
/** The branch as saved: empty is main for testing, any branch for staging (''), and unused for production. */
const branchValue = computed(() => (form.environment === 'staging' ? form.branch.trim() : form.branch.trim() || 'main'))
const branchValid = computed(() => form.environment === 'production' || branchValue.value === '' || isBranch(branchValue.value))
const createBranch = computed(() => (form.environment !== 'production' && branchValue.value !== '' && branchValid.value ? branchValue.value : null))

const autoDeployHint = computed(() => {
  switch (form.environment) {
    case 'testing':
      return `New commits on ${form.branch.trim() || 'main'} are deployed within a few minutes.`
    case 'staging':
      return `New pre-releases${createBranch.value ? ` on ${createBranch.value}` : ''} are deployed within a few minutes of being published.`
    default:
      return 'New releases are deployed within a few minutes of being published.'
  }
})

// ---------------------------------------------------------------- Node.js

/** The script runs npm/node or the Node.js check. */
const usesNode = computed(() => /\$REQUIRE_NODE\(\)|\bnpm\b|\bnode\b/.test(form.script))
/** The script puts Node.js on PATH itself (nvm, Volta, fnm, PATH=…), which the server cannot see in advance. */
const scriptSetsPath = computed(() => /nvm\.sh|\bnvm use\b|volta|\bfnm\b|\bPATH=/.test(form.script))
/** Why $REQUIRE_NODE() would stop with the PATH deploy scripts start with; `code` is shown as code after `text`. */
const nodeProblem = computed((): { title: string; text: string; code: string } | null => {
  const n = meta.value?.node
  if (!n) {
    return null
  }
  if (n.admin.node && !n.admin.usable) {
    return {
      title: 'The Node.js your server administrator set for deploy scripts cannot be run.',
      text: 'Ask them to check the path:',
      code: n.admin.node,
    }
  }
  const missing = [n.node ? null : 'Node.js', n.npm ? null : 'npm'].filter((x): x is string => x !== null)
  if (missing.length > 0) {
    return {
      title: `${missing.join(' and ')} ${missing.length === 1 ? 'is' : 'are'} not available to deploy scripts.`,
      text: 'Not found on the PATH deploy scripts start with:',
      code: n.path,
    }
  }
  if (n.node && !n.node.supported) {
    return n.node.version === null
      ? { title: 'Node.js does not work for deploy scripts.', text: 'This command failed:', code: `${n.node.path} --version` }
      : {
          title: `Node.js ${n.node.version} is too old for deploy scripts.`,
          text: `They need Node.js ${n.min_major} or newer, and the first one on their PATH is`,
          code: n.node.path,
        }
  }
  return null
})

function scriptError(script: string): string | null {
  const count = (needle: string): number => script.split(needle).length - 1
  const c = count('$CREATE_RELEASE()')
  const a = count('$ACTIVATE_RELEASE()')
  if (c !== 1) {
    return 'The deploy script must contain $CREATE_RELEASE() exactly once.'
  }
  if (a !== 1) {
    return 'The deploy script must contain $ACTIVATE_RELEASE() exactly once.'
  }
  if (script.indexOf('$CREATE_RELEASE()') > script.indexOf('$ACTIVATE_RELEASE()')) {
    return '$CREATE_RELEASE() must come before $ACTIVATE_RELEASE().'
  }
  return null
}

function check(field: string): void {
  const m = meta.value
  let msg: string | null = null
  switch (field) {
    case 'hostname':
      if (host.value === '') {
        msg = 'Enter the domain or subdomain to deploy to.'
      } else if (!isHostname(host.value)) {
        msg = 'Enter a valid domain name, for example test.example.com.'
      } else if (m && domainOwner(host.value, m.domains) === null) {
        msg = m.domains.length
          ? `This is not one of your domains or a subdomain of one (${m.domains.join(', ')}).`
          : 'This is not one of your domains. Add the domain in DirectAdmin first.'
      }
      break
    case 'repo':
      msg = form.repo.trim() === '' ? 'Enter the GitHub repository.' : normalizedRepo.value ? null : 'Use the form owner/repository (or paste the GitHub URL).'
      break
    case 'branch':
      msg = branchValid.value ? null : 'Enter a valid branch name.'
      break
    case 'keep_releases': {
      const max = m?.max_keep ?? 20
      const n = Number(form.keep_releases)
      msg = !Number.isInteger(n) || n < 1 || n > max ? `Choose a number between 1 and ${max}.` : null
      break
    }
    case 'shared_dir':
      msg = isSharedDirName(sharedDir.value)
        ? null
        : `Use a single folder name such as shared, or leave it empty for the base path. Not allowed: ${RESERVED_NAMES.join(', ')}.`
      break
    case 'site_token':
      msg = form.site_token.trim() !== '' && !isToken(form.site_token.trim()) ? 'This does not look like a GitHub token.' : null
      break
    case 'slack_webhook':
      msg = form.slack_webhook.trim() !== '' && !isSlackWebhook(form.slack_webhook.trim()) ? BAD_SLACK_WEBHOOK : null
      break
    case 'script':
      msg = scriptError(form.script)
      break
  }
  if (msg) {
    errors[field] = msg
  } else {
    delete errors[field]
  }
}

const CHECKED = ['hostname', 'repo', 'branch', 'shared_dir', 'keep_releases', 'site_token', 'slack_webhook', 'script']

function validateAll(): boolean {
  CHECKED.forEach(check)
  checkWorkers()
  return Object.keys(errors).length === 0
}

// ---------------------------------------------------------- queue workers

const workersShown = computed(() => !!meta.value && (meta.value.workers.backend !== 'off' || form.workers.length > 0))
/** Processes of this site's enabled groups. */
const workerProcesses = computed(() => form.workers.reduce((n, g) => n + (g.enabled ? Number(g.processes) || 0 : 0), 0))
const workersLeft = computed(() => (meta.value ? meta.value.workers.max_processes - meta.value.workers.used_elsewhere : 0))

/** Errors of the worker groups: keys like workers.0.queues (as the server returns them), and workers. */
function checkWorkers(): void {
  for (const key of Object.keys(errors)) {
    if (key === 'workers' || key.startsWith('workers.')) {
      delete errors[key]
    }
  }
  const m = meta.value
  if (!m || m.workers.backend === 'off') {
    return
  }
  const names = new Set<string>()
  form.workers.forEach((g, i) => {
    const groupErrors = workerGroupErrors(g, m.workers.limits)
    const name = g.name.trim().toLowerCase()
    if (!groupErrors.name && names.has(name)) {
      groupErrors.name = 'Another group of this site has this name.'
    }
    names.add(name)
    for (const [field, msg] of Object.entries(groupErrors)) {
      errors[`workers.${i}.${field}`] = msg
    }
  })
  if (workerProcesses.value > 0 && workerProcesses.value > workersLeft.value) {
    const { max_processes: max, used_elsewhere: used } = m.workers
    errors.workers =
      max === 0
        ? 'Your server administrator does not allow queue workers for your account.'
        : `Your account may run ${max} worker processes in all${used > 0 ? `, and your other sites use ${used}` : ''}.`
  }
}

// Re-check while the user fixes a group, once there are worker errors to clear.
watch(
  () => JSON.stringify(form.workers),
  () => {
    if (Object.keys(errors).some((k) => k === 'workers' || k.startsWith('workers.'))) {
      checkWorkers()
    }
  },
)

function addWorkerGroup(): void {
  const m = meta.value
  if (!m) {
    return
  }
  const used = new Set(form.workers.map((g) => g.name))
  let name = 'default'
  for (let n = 2; used.has(name); n++) {
    name = `worker-${n}`
  }
  form.workers.push({ ...m.workers.defaults, name, processes: Math.max(1, Math.min(m.workers.defaults.processes, workersLeft.value - workerProcesses.value)) })
}

function removeWorkerGroup(i: number): void {
  form.workers.splice(i, 1)
  checkWorkers()
}

/** What the group runs, for the preview under it. */
function workerCommand(g: WorkerGroup): string {
  const args = ['php artisan queue:work']
  if (g.connection.trim() !== '') {
    args.push(g.connection.trim())
  }
  const queues = splitQueues(g.queues)
  if (queues.length) {
    args.push(`--queue=${queues.join(',')}`)
  }
  args.push(`--tries=${g.tries}`, `--timeout=${g.timeout}`, `--sleep=${g.sleep}`, `--max-time=${g.max_time}`, `--memory=${g.memory}`, `--backoff=${g.backoff}`)
  return args.join(' ')
}

const WORKER_ADVANCED: { key: 'tries' | 'timeout' | 'sleep' | 'max_time' | 'memory' | 'backoff'; label: string; hint: string }[] = [
  { key: 'tries', label: 'Tries', hint: 'Attempts per job before it fails; 0 = unlimited.' },
  { key: 'timeout', label: 'Timeout (seconds)', hint: 'A job running longer is killed; 0 = no limit. Keep it below retry_after in config/queue.php.' },
  { key: 'sleep', label: 'Sleep (seconds)', hint: 'Wait when the queue is empty.' },
  { key: 'max_time', label: 'Restart after (seconds)', hint: 'The worker restarts after this long, which frees memory; 0 = never.' },
  { key: 'memory', label: 'Memory limit (MB)', hint: 'The worker restarts when it uses more.' },
  { key: 'backoff', label: 'Backoff (seconds)', hint: 'Wait before retrying a failed job.' },
]

async function focusFirstError(): Promise<void> {
  await nextTick()
  const el = document.querySelector<HTMLElement>('.gd-field.has-error input, .gd-field.has-error textarea, .gd-field.has-error select')
  el?.scrollIntoView({ block: 'center', behavior: 'smooth' })
  el?.focus({ preventScroll: true })
}

// Clear a field's error as soon as the user changes it.
for (const field of CHECKED) {
  watch(
    () => form[field as keyof typeof form],
    () => {
      if (errors[field]) {
        check(field)
      }
    },
  )
}

// ------------------------------------------------- live repository check

const repoCheck = reactive({ state: 'idle' as 'idle' | 'busy' | 'ok' | 'err', message: '', key: '' })

async function checkRepo(force = false): Promise<void> {
  const repo = normalizedRepo.value
  const branch = branchValue.value
  if (!repo || !branchValid.value || (form.site_token.trim() !== '' && !isToken(form.site_token.trim()))) {
    repoCheck.state = 'idle'
    return
  }
  const key = JSON.stringify([repo, form.environment, branch, form.site_token.trim(), form.clear_site_token])
  if (!force && key === repoCheck.key && repoCheck.state !== 'err') {
    return
  }
  repoCheck.key = key
  repoCheck.state = 'busy'
  repoCheck.message = ''
  try {
    const res = await api().post<RepoCheck>('check_repo', {
      site: siteId,
      repo,
      environment: form.environment,
      branch,
      site_token: form.site_token.trim(),
      clear_site_token: form.clear_site_token,
    })
    if (repoCheck.key !== key) {
      return
    }
    repoCheck.state = 'ok'
    repoCheck.message = res.message
    for (const f of ['repo', 'branch', 'site_token']) {
      delete errors[f]
    }
  } catch (e) {
    if (repoCheck.key !== key) {
      return
    }
    const err = toApiError(e)
    repoCheck.state = 'err'
    repoCheck.message = Object.values(err.fields)[0] ?? err.message
  }
}

// A new staging site deploys pre-releases from any branch unless one is chosen, so the
// untouched testing default (main) is cleared, and put back when switching back to testing.
let branchCleared = false
watch(
  () => form.environment,
  (env) => {
    if (isNew.value && env === 'staging' && form.branch.trim() === 'main') {
      form.branch = ''
      branchCleared = true
    } else if (env === 'testing' && branchCleared && form.branch === '') {
      form.branch = 'main'
      branchCleared = false
    }
    if (normalizedRepo.value) {
      void checkRepo()
    }
  },
)

// -------------------------------------------------------------- actions

const save = useTask(async () => {
  if (!validateAll()) {
    await focusFirstError()
    throw new ApiError('validation', 'Please correct the highlighted fields.')
  }
  try {
    // Worker groups are sent only while workers are on, so turning them off keeps what is saved.
    const { workers, ...fields } = form
    const res = await api().post<{ site: { id: string }; created: boolean; message: string }>('save_site', {
      site: siteId,
      ...fields,
      ...(meta.value?.workers.backend !== 'off' ? { workers: workers.map((g) => ({ ...g, name: g.name.trim().toLowerCase() })) } : {}),
      hostname: host.value,
      repo: normalizedRepo.value ?? form.repo,
      site_token: form.site_token.trim(),
      slack_webhook: form.slack_webhook.trim(),
      panel_url: window.location.origin,
    })
    snapshot.value = JSON.stringify(form)
    toasts.success(res.message)
    await router.push({ name: 'site', query: { site: res.site.id } })
  } catch (e) {
    const err = toApiError(e)
    if (err.code === 'validation') {
      Object.assign(errors, err.fields)
      if (err.fields.repo || err.fields.branch || err.fields.site_token) {
        repoCheck.state = 'err'
        repoCheck.message = err.fields.repo ?? err.fields.branch ?? err.fields.site_token ?? ''
      }
      await focusFirstError()
    }
    throw err
  }
})
useSaveShortcut(() => void save.run())

async function resetScript(): Promise<void> {
  const m = meta.value
  if (!m || form.script === m.default_script) {
    return
  }
  const ok = await confirm({
    title: 'Use the default deploy script?',
    message: 'This replaces the script below with the default Laravel deploy script. Nothing is saved until you press Save.',
    confirmLabel: 'Replace script',
  })
  if (ok) {
    form.script = m.default_script
    toasts.info('Default script restored. Press Save to keep it.')
  }
}

async function removeSite(): Promise<void> {
  const m = meta.value
  if (!m) {
    return
  }
  const ok = await confirm({
    title: `Remove ${m.site.hostname}?`,
    message: `Deployments stop, and the site's configuration, history and logs are deleted. The deployed files in ${m.site.base_path} stay where they are, so the domain keeps working.`,
    confirmLabel: 'Remove site',
    tone: 'danger',
    requireText: m.site.hostname,
  })
  if (!ok) {
    return
  }
  const res = await api().post<Message>('delete_site', { site: siteId, confirm: m.site.hostname })
  snapshot.value = JSON.stringify(form)
  toasts.success(res.message)
  await router.push({ name: 'sites' })
}

const back = computed(() => (siteId ? { to: { name: 'site', query: { site: siteId } }, label: meta.value?.site.hostname ?? 'Site' } : { to: { name: 'sites' }, label: 'All sites' }))
</script>

<template>
  <PageHeader :title="isNew ? 'Add a site' : `Settings of ${meta?.site.hostname ?? ''}`" :back="back" />

  <Skeleton v-if="!meta && !r.error.value" :cards="3" />
  <ErrorState v-else-if="!meta && r.error.value" :error="r.error.value" :retry="r.error.value.status === 404 ? undefined : r.refresh" />

  <form v-else-if="meta" novalidate @submit.prevent="save.run()">
    <Alert v-if="!meta.has_default_token && isNew" tone="warn">
      You have no GitHub token yet. Add one in <RouterLink :to="{ name: 'settings' }">Settings</RouterLink>, or enter a token for this
      site below.
    </Alert>
    <Alert v-if="Object.keys(errors).length > 0" tone="err">Please correct the highlighted fields.</Alert>

    <section class="gd-card">
      <h2>Site</h2>
      <FormField id="gd-hostname" label="Domain or subdomain" :error="errors.hostname">
        <input
          id="gd-hostname"
          v-model="form.hostname"
          type="text"
          list="gd-domains"
          placeholder="test.example.com"
          autocomplete="off"
          autocapitalize="off"
          spellcheck="false"
          :aria-invalid="!!errors.hostname"
          aria-describedby="gd-hostname-hint"
          @blur="check('hostname')"
        />
        <datalist id="gd-domains">
          <option v-for="dom in meta.domains" :key="dom" :value="dom"></option>
        </datalist>
        <template v-if="!errors.hostname" #hint>
          <template v-if="basePreview">Deployed to <code>{{ basePreview }}</code>.</template>
          <template v-else>One of your domains ({{ meta.domains.join(', ') || 'none found' }}) or a subdomain of one.</template>
        </template>
      </FormField>

      <fieldset class="gd-field">
        <legend>What should be deployed?</legend>
        <div class="gd-choices">
          <label class="gd-choice" :class="{ 'is-selected': form.environment === 'testing' }">
            <input v-model="form.environment" type="radio" name="environment" value="testing" />
            <span><strong>Testing</strong><span class="gd-muted">Every new commit on a branch.</span></span>
          </label>
          <label class="gd-choice" :class="{ 'is-selected': form.environment === 'staging' }">
            <input v-model="form.environment" type="radio" name="environment" value="staging" />
            <span><strong>Staging</strong><span class="gd-muted">Every new GitHub pre-release, optionally only from one branch.</span></span>
          </label>
          <label class="gd-choice" :class="{ 'is-selected': form.environment === 'production' }">
            <input v-model="form.environment" type="radio" name="environment" value="production" />
            <span><strong>Production</strong><span class="gd-muted">Every new published GitHub release (drafts and pre-releases are skipped).</span></span>
          </label>
        </div>
      </fieldset>

      <div class="gd-grid">
        <FormField id="gd-repo" label="GitHub repository" :error="errors.repo">
          <input
            id="gd-repo"
            v-model="form.repo"
            type="text"
            placeholder="owner/repository"
            autocomplete="off"
            autocapitalize="off"
            spellcheck="false"
            :aria-invalid="!!errors.repo"
            @blur="check('repo'), checkRepo()"
          />
          <template v-if="normalizedRepo && normalizedRepo !== form.repo.trim()" #hint>Saved as <code>{{ normalizedRepo }}</code>.</template>
        </FormField>
        <FormField
          v-if="form.environment !== 'production'"
          id="gd-branch"
          label="Branch"
          :optional="form.environment === 'staging'"
          :error="errors.branch"
        >
          <input
            id="gd-branch"
            v-model="form.branch"
            type="text"
            :placeholder="form.environment === 'staging' ? 'any branch' : 'main'"
            autocomplete="off"
            autocapitalize="off"
            spellcheck="false"
            :aria-invalid="!!errors.branch"
            @blur="check('branch'), checkRepo()"
          />
          <template v-if="form.environment === 'staging' && !errors.branch" #hint>
            Only pre-releases whose tag is on this branch. Leave empty for any branch.
          </template>
        </FormField>
      </div>
      <div v-if="repoCheck.state !== 'idle'" class="gd-check-status" :class="`is-${repoCheck.state}`" role="status" style="margin: -6px 0 14px">
        <template v-if="repoCheck.state === 'busy'"><span class="gd-spinner" aria-hidden="true"></span>Checking access on GitHub…</template>
        <template v-else-if="repoCheck.state === 'ok'"><Icon name="circleCheck" /><span>{{ repoCheck.message }}</span></template>
        <template v-else>
          <Icon name="alert" />
          <span>{{ repoCheck.message }} <button type="button" class="gd-link" @click="checkRepo(true)">Check again</button></span>
        </template>
      </div>

      <label class="gd-check">
        <input v-model="form.auto_deploy" type="checkbox" />
        <span>
          Deploy automatically
          <span class="gd-hint" style="display: block; margin: 0">
            {{ autoDeployHint }}
            When off, you deploy by hand and the site page tells you when something new is available.
          </span>
        </span>
      </label>
    </section>

    <section class="gd-card">
      <h2>Server</h2>
      <div class="gd-grid">
        <FormField id="gd-php" label="PHP version" :error="errors.php" hint="Used by the deploy script. Choose the version your domain runs.">
          <select id="gd-php" v-model="form.php">
            <option v-for="v in meta.php_versions" :key="v.key" :value="v.key">{{ v.label }}</option>
          </select>
        </FormField>
        <FormField id="gd-webdir" label="Web directory" :error="errors.web_dir">
          <input id="gd-webdir" v-model="form.web_dir" type="text" placeholder="public" autocomplete="off" spellcheck="false" />
          <template #hint>
            The directory that is served, e.g. <code>public</code>, inside
            <template v-if="appDir">the application directory</template><template v-else>the repository</template>. Use <code>.</code> for
            <template v-if="appDir">the application directory itself</template><template v-else>the repository root</template>.
          </template>
        </FormField>
      </div>
      <FormField id="gd-appdir" label="Application directory" optional :error="errors.app_dir">
        <input id="gd-appdir" v-model="form.app_dir" type="text" placeholder="website" autocomplete="off" spellcheck="false" />
        <template #hint>
          The folder in the repository that holds the Laravel application, when it is not the repository root. Only its contents are
          deployed: the web directory, shared paths and deploy script are relative to it. Leave empty to deploy the whole repository.
        </template>
      </FormField>
      <FormField id="gd-base" label="Base path" optional :error="errors.base_path">
        <input
          id="gd-base"
          v-model="form.base_path"
          type="text"
          :placeholder="(meta && host && defaultBase(meta.home, host, meta.domains)) || `${meta.home}/domains/<domain>`"
          autocomplete="off"
          spellcheck="false"
        />
        <template #hint>
          Holds <code>releases/</code>, the <code>current</code> symlink and
          <template v-if="sharedDir">the shared directory <code>{{ sharedDir }}/</code></template><template v-else>the shared paths</template>.
          Leave empty for the default.
          <template v-if="docrootPreview"><br />The document root will be <code>{{ docrootPreview }}</code>.</template>
        </template>
      </FormField>
      <FormField id="gd-shareddir" label="Shared directory" :error="errors.shared_dir">
        <input
          id="gd-shareddir"
          v-model="form.shared_dir"
          type="text"
          placeholder="none: the base path itself"
          autocomplete="off"
          spellcheck="false"
          :disabled="sharedDirLocked"
          @blur="check('shared_dir')"
        />
        <template #hint>
          <template v-if="sharedDirLocked">
            This site has been deployed and its releases link to the shared paths in <code>{{ sharedPreview }}</code>, so this can no
            longer be changed.
          </template>
          <template v-else>
            A folder in the base path for the shared paths, such as <code>shared</code>. Leave empty to keep them directly in the base
            path.
            <template v-if="sharedPreview"><br />The shared paths will be in <code>{{ sharedPreview }}</code>.</template>
          </template>
        </template>
      </FormField>
      <div class="gd-grid">
        <FormField id="gd-shared" label="Shared paths" :error="errors.shared_paths">
          <textarea id="gd-shared" v-model="form.shared_paths" rows="3" class="gd-code" spellcheck="false"></textarea>
          <template #hint>
            One per line. Kept <template v-if="sharedDir">in <code>{{ sharedDir }}/</code></template><template v-else>in the base path</template>
            and linked into every release, so they survive deployments.
          </template>
        </FormField>
        <FormField
          id="gd-keep"
          label="Releases to keep"
          :error="errors.keep_releases"
          :hint="`1–${meta.max_keep}. Older releases are removed after each deployment; the ones kept allow an instant rollback.`"
        >
          <input id="gd-keep" v-model.number="form.keep_releases" type="number" min="1" :max="meta.max_keep" @blur="check('keep_releases')" />
        </FormField>
      </div>
    </section>

    <section v-if="workersShown" class="gd-card">
      <div class="gd-card-head">
        <h2>Queue workers</h2>
        <button
          v-if="meta.workers.backend !== 'off'"
          type="button"
          class="gd-link"
          :disabled="form.workers.length >= meta.workers.max_groups"
          @click="addWorkerGroup"
        >
          <Icon name="plus" />Add a worker group
        </button>
      </div>
      <Alert v-if="meta.workers.backend === 'off'" tone="info">
        Your server administrator has turned queue workers off. The groups below are kept, but no workers run.
      </Alert>
      <p v-else class="gd-hint" style="margin-top: 0">
        Each group runs <code>php artisan queue:work</code> in the live release as your account, and the server keeps it running. After
        a deployment, <code>$RESTART_QUEUES()</code> in the deploy script makes them restart on the new code. Your account may run
        {{ meta.workers.max_processes }} worker processes<template v-if="meta.workers.used_elsewhere">, of which your other sites use
        {{ meta.workers.used_elsewhere }}</template>.
      </p>
      <Alert v-if="errors.workers" tone="err">{{ errors.workers }}</Alert>
      <p v-if="form.workers.length === 0" class="gd-muted">
        No queue workers. Add a group if the application dispatches jobs to a queue (not needed with <code>QUEUE_CONNECTION=sync</code>).
      </p>
      <fieldset
        v-for="(g, i) in form.workers"
        :key="i"
        class="gd-worker"
        :aria-label="`Worker group ${g.name.trim() || i + 1}`"
        :disabled="meta.workers.backend === 'off'"
      >
        <div class="gd-card-head">
          <h3 class="gd-worker-title">{{ g.name.trim() || 'New group' }}</h3>
          <div class="gd-worker-tools">
            <ToggleSwitch v-model="g.enabled" :label="`Run the ${g.name || 'new'} workers`" on-text="On" off-text="Off" />
            <button type="button" class="gd-link" @click="removeWorkerGroup(i)"><Icon name="trash" />Remove</button>
          </div>
        </div>
        <div class="gd-grid">
          <FormField :id="`gd-w${i}-name`" label="Name" :error="errors[`workers.${i}.name`]" hint="Names the group and its log.">
            <input :id="`gd-w${i}-name`" v-model="g.name" type="text" autocomplete="off" spellcheck="false" />
          </FormField>
          <FormField
            :id="`gd-w${i}-processes`"
            label="Processes"
            :error="errors[`workers.${i}.processes`]"
            hint="Workers that take jobs at the same time."
          >
            <input :id="`gd-w${i}-processes`" v-model.number="g.processes" type="number" min="1" :max="meta.workers.limits.processes.max" />
          </FormField>
        </div>
        <div class="gd-grid">
          <FormField :id="`gd-w${i}-connection`" label="Connection" optional :error="errors[`workers.${i}.connection`]">
            <input :id="`gd-w${i}-connection`" v-model="g.connection" type="text" placeholder="QUEUE_CONNECTION" autocomplete="off" spellcheck="false" />
            <template #hint>A connection in <code>config/queue.php</code>, such as <code>redis</code>. Empty: the default.</template>
          </FormField>
          <FormField :id="`gd-w${i}-queues`" label="Queues" optional :error="errors[`workers.${i}.queues`]">
            <input :id="`gd-w${i}-queues`" v-model="g.queues" type="text" placeholder="default" autocomplete="off" spellcheck="false" />
            <template #hint>Comma-separated, highest priority first, such as <code>high,default</code>. Empty: the default queue.</template>
          </FormField>
        </div>
        <details class="gd-details">
          <summary>Tries, timeout and restarts</summary>
          <div class="gd-grid">
            <FormField v-for="f in WORKER_ADVANCED" :id="`gd-w${i}-${f.key}`" :key="f.key" :label="f.label" :hint="f.hint" :error="errors[`workers.${i}.${f.key}`]">
              <input
                :id="`gd-w${i}-${f.key}`"
                v-model.number="g[f.key]"
                type="number"
                :min="meta.workers.limits[f.key].min"
                :max="meta.workers.limits[f.key].max"
              />
            </FormField>
          </div>
        </details>
        <p class="gd-hint"><code>{{ workerCommand(g) }}</code></p>
      </fieldset>
    </section>

    <section class="gd-card">
      <div class="gd-card-head">
        <h2>Deploy script</h2>
        <button type="button" class="gd-link" :disabled="form.script === meta.default_script" @click="resetScript">
          <Icon name="refresh" />Use the default script
        </button>
      </div>
      <p class="gd-hint" style="margin-top: 0">
        Runs with bash as your user. <code>$CREATE_RELEASE()</code> checks out the commit into a new release directory
        <template v-if="appDir">(only the contents of <code>{{ appDir }}/</code>)</template> and links the shared paths; <code>$ACTIVATE_RELEASE()</code> makes it live. If a command fails before activation, the release is thrown
        away and the site keeps running the previous one.
      </p>
      <Alert v-if="meta.outdated_script && form.script !== meta.default_script" tone="info">
        This is the previous default script. When npm is missing it skips the frontend build without a warning, so a release can
        go live without its assets. The current default stops the deployment instead and says why.
        <button type="button" class="gd-link" @click="resetScript">Use the current default script</button>
      </Alert>
      <template v-if="usesNode">
        <Alert v-if="nodeProblem && !scriptSetsPath" tone="warn">
          <strong>{{ nodeProblem.title }}</strong> {{ nodeProblem.text }} <code>{{ nodeProblem.code }}</code>. Deployments that need a
          frontend build stop at <code>$REQUIRE_NODE()</code>, and the live release keeps running.
          <template v-if="meta.node.hint?.ssh">{{ meta.node.hint.text }}: run <code>{{ meta.node.hint.line }}</code> once over SSH.</template>
          <template v-else-if="meta.node.hint">
            {{ meta.node.hint.text }}: add <code>{{ meta.node.hint.line }}</code> above <code>$REQUIRE_NODE()</code>.
          </template>
          <template v-else>
            Install Node.js {{ meta.node.min_major }} or newer for your account (for example with nvm), or ask your hosting provider.
          </template>
        </Alert>
        <Alert v-else-if="nodeProblem" tone="info">
          <strong>Before your script changes PATH:</strong> {{ nodeProblem.title }} The log of the next deployment shows what your
          script finds; <code>$REQUIRE_NODE()</code> needs Node.js {{ meta.node.min_major }} or newer and npm.
        </Alert>
        <p v-else class="gd-hint">
          <Icon name="check" class="gd-ok-text" /> Node.js {{ meta.node.node?.version ?? '(version unknown)' }} and npm are available to
          deploy scripts<template v-if="meta.node.node?.path.includes('/versions/node/')">, from nvm</template>.
          <template v-if="meta.node.admin.node">
            Set by your server administrator: <code>{{ meta.node.admin.node }}</code>
            <template v-if="meta.node.admin.npm"> and <code>{{ meta.node.admin.npm }}</code></template>.
          </template>
        </p>
      </template>
      <FormField id="gd-script" :error="errors.script">
        <CodeEditor id="gd-script" v-model="form.script" :rows="16" label="Deploy script" :max-bytes="65536" @blur="check('script')" />
      </FormField>
      <details class="gd-details">
        <summary>Available variables and macros</summary>
        <table class="gd-table gd-compact">
          <tbody>
            <tr><td><code>$CREATE_RELEASE()</code></td><td>Create the release directory (required)</td></tr>
            <tr><td><code>$ACTIVATE_RELEASE()</code></td><td>Make the release live (required)</td></tr>
            <tr><td><code>$RESTART_QUEUES()</code></td><td><code>php artisan queue:restart</code> in the live release</td></tr>
            <tr>
              <td><code>$REQUIRE_NODE()</code></td>
              <td>
                Stop the deployment unless Node.js {{ meta.node.min_major }} or newer and <code>npm</code> are on <code>PATH</code>; logs
                their versions
              </td>
            </tr>
            <tr><td><code>$DEPLOY_RELEASE_DIRECTORY</code></td><td>The new release</td></tr>
            <tr><td><code>$DEPLOY_SITE_PATH</code></td><td>The <code>current</code> symlink</td></tr>
            <tr><td><code>$DEPLOY_SITE_ROOT</code>, <code>$DEPLOY_SHARED_DIRECTORY</code></td><td>Base path and the shared directory (the base path itself when there is none)</td></tr>
            <tr><td><code>$DEPLOY_PHP</code>, <code>$DEPLOY_COMPOSER</code></td><td>The selected PHP binary and Composer</td></tr>
            <tr><td><code>$DEPLOY_COMMIT</code>, <code>$DEPLOY_BRANCH</code>, <code>$DEPLOY_TAG</code></td><td>What is being deployed</td></tr>
            <tr><td><code>$DEPLOY_COMMIT_MESSAGE</code>, <code>$DEPLOY_AUTHOR</code></td><td>Commit details</td></tr>
            <tr><td><code>$DEPLOY_ENVIRONMENT</code>, <code>$DEPLOY_MANUAL</code></td><td><code>testing</code>/<code>staging</code>/<code>production</code>; <code>1</code> when started by hand</td></tr>
            <tr><td><code>$FORGE_*</code></td><td>Forge-compatible aliases (<code>FORGE_RELEASE_DIRECTORY</code>, <code>FORGE_PHP</code>, …)</td></tr>
          </tbody>
        </table>
      </details>
    </section>

    <section class="gd-card">
      <h2>GitHub token for this site</h2>
      <p class="gd-hint" style="margin-top: 0">
        {{ meta.has_default_token ? 'This site uses your default token from Settings.' : 'You have no default token yet.' }}
        Enter a token here only if this repository needs a different one.
      </p>
      <FormField
        id="gd-token"
        :label="meta.site_token ? `Replace the site token (currently ${meta.site_token})` : 'Token for this site'"
        optional
        :error="errors.site_token"
      >
        <input
          id="gd-token"
          v-model="form.site_token"
          type="password"
          autocomplete="new-password"
          placeholder="github_pat_…"
          spellcheck="false"
          @blur="check('site_token'), checkRepo()"
        />
      </FormField>
      <label v-if="meta.site_token" class="gd-check">
        <input v-model="form.clear_site_token" type="checkbox" @change="checkRepo()" />
        Remove the site token and use the default token
      </label>
    </section>

    <section class="gd-card">
      <h2>Slack notifications</h2>
      <FormField id="gd-slack-notify" label="Send to Slack" :error="errors.slack_notify">
        <select id="gd-slack-notify" v-model="form.slack_notify">
          <option value="all">All results</option>
          <option value="failures">Failures only</option>
          <option value="off">Off</option>
        </select>
        <template #hint>
          <template v-if="meta.slack_webhook && !form.clear_slack_webhook">Sent to this site's own webhook.</template>
          <template v-else-if="meta.has_default_slack">Sent to your webhook from Settings, unless you enter one for this site.</template>
          <template v-else>
            Nothing is sent yet: add a webhook in <RouterLink :to="{ name: 'settings' }">Settings</RouterLink>, or enter one for this site.
          </template>
        </template>
      </FormField>
      <FormField
        id="gd-slack-webhook"
        :label="meta.slack_webhook ? `Replace the site webhook (currently ${meta.slack_webhook})` : 'Webhook URL for this site'"
        optional
        :error="errors.slack_webhook"
        hint="Used instead of your webhook from Settings, for example to post in another channel."
      >
        <input
          id="gd-slack-webhook"
          v-model="form.slack_webhook"
          type="password"
          autocomplete="new-password"
          placeholder="https://hooks.slack.com/services/…"
          spellcheck="false"
          @blur="check('slack_webhook')"
        />
      </FormField>
      <label v-if="meta.slack_webhook" class="gd-check">
        <input v-model="form.clear_slack_webhook" type="checkbox" />
        Remove the site webhook and use the one from Settings
      </label>
    </section>

    <section v-if="isNew" class="gd-card">
      <h2>What happens when you create the site</h2>
      <ol class="gd-steps">
        <li>
          <span class="gd-step-mark">1</span>
          <div class="gd-step-body">
            <div class="gd-step-title">Access check on GitHub</div>
            <p class="gd-muted">
              We check that <template v-if="normalizedRepo"><code>{{ normalizedRepo }}</code></template><template v-else>the repository</template>
              <template v-if="createBranch"> (branch <code>{{ createBranch }}</code>)</template>
              can be reached with {{ form.site_token.trim() !== '' ? 'the token entered above' : 'your default token from Settings' }}.
              If it can't, nothing is saved and the form shows why.
            </p>
          </div>
        </li>
        <li>
          <span class="gd-step-mark">2</span>
          <div class="gd-step-body">
            <div class="gd-step-title">The settings are saved</div>
            <p class="gd-muted">
              No files are created yet. <template v-if="createHost"><strong>{{ createHost }}</strong></template><template v-else>Your domain</template>
              keeps serving what it serves now, and <code>public_html</code> is never changed.
            </p>
          </div>
        </li>
        <li>
          <span class="gd-step-mark">3</span>
          <div class="gd-step-body">
            <div class="gd-step-title">First deployment</div>
            <p v-if="!form.auto_deploy" class="gd-muted">
              Automatic deployments are off, so nothing is deployed until you press <strong>Deploy</strong> on the site page.
            </p>
            <p v-else class="gd-muted">
              Within a minute,
              <template v-if="form.environment === 'testing'">
                the latest commit on <template v-if="createBranch"><code>{{ createBranch }}</code></template><template v-else>the branch</template>
              </template>
              <template v-else-if="form.environment === 'staging'">
                the latest published GitHub pre-release<template v-if="createBranch"> on <code>{{ createBranch }}</code></template>
              </template>
              <template v-else>the latest published GitHub release</template>
              is checked out into <template v-if="basePreview"><code>{{ basePreview }}/releases/</code></template><template v-else>a new
              release directory</template> and the deploy script runs. <code>current</code> switches to the new release only when the
              script reaches <code>$ACTIVATE_RELEASE()</code> without errors.
              <template v-if="form.environment === 'production'">If there is no release yet, it starts when you publish one.</template>
              <template v-else-if="form.environment === 'staging'">If there is no pre-release yet, it starts when you publish one.</template>
            </p>
          </div>
        </li>
        <li>
          <span class="gd-step-mark">4</span>
          <div class="gd-step-body">
            <div class="gd-step-title">Finish on the site page</div>
            <p class="gd-muted">
              You are taken to the site page. It guides you through filling in <code>.env</code> (created from
              <code>.env.example</code> on the first deployment) and changing the document root of
              <template v-if="createHost"><strong>{{ createHost }}</strong></template><template v-else>your domain</template> in DirectAdmin to
              <template v-if="docrootPreview"><code>{{ docrootPreview }}</code></template><template v-else>the path shown there</template>.
            </p>
          </div>
        </li>
      </ol>
    </section>

    <div class="gd-actions gd-actions-sticky">
      <AsyncButton type="submit" variant="primary" :busy="save.busy.value" busy-label="Checking GitHub and saving…">
        {{ isNew ? 'Create site' : 'Save changes' }}
      </AsyncButton>
      <RouterLink class="gd-btn" :to="back.to">Cancel</RouterLink>
      <span v-if="dirty" class="gd-muted gd-small">Unsaved changes · Ctrl+S saves</span>
    </div>
  </form>

  <section v-if="meta && !isNew" class="gd-card gd-danger">
    <h2>Remove site</h2>
    <p>
      Stops deployments and removes the configuration, history and logs. The deployed files in <code>{{ meta.site.base_path }}</code>
      are left untouched.
    </p>
    <AsyncButton variant="danger" icon="trash" busy-label="Removing…" :run="removeSite">Remove site…</AsyncButton>
  </section>
</template>
