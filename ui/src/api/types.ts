// Shapes of the JSON API (plugin/src/UserApi.php, AdminApi.php). Keys mirror the PHP
// side, which stores and returns snake_case.

/** testing follows a branch, staging follows pre-releases, production follows releases (Site::ENVIRONMENTS). */
export type Environment = 'testing' | 'staging' | 'production'

export type SlackNotify = 'all' | 'failures' | 'off'

export type DeployStatus = 'success' | 'running' | 'queued' | 'failed' | 'failed_after_activation'

export interface Blocked {
  code: string
  title: string
  message: string
}

export interface Boot {
  area: 'user' | 'admin'
  base: string
  api: string
  csrf: string
  version: string
  user: string
  server_time: number
  blocked: Blocked | null
}

export interface Site {
  id: string
  hostname: string
  base_path: string
  /** Folder in the repository that is deployed as the release; '' = the repository root. */
  app_dir: string
  web_dir: string
  environment: Environment
  repo: string
  branch: string
  auto_deploy: boolean
  php: string
  shared_paths: string[]
  /** Folder in the base path that holds the shared paths; '' keeps them in the base path itself. */
  shared_dir: string
  keep_releases: number
  script?: string
  created_at: number
  /** Which deployment results go to Slack (Site::SLACK_NOTIFY). */
  slack_notify: SlackNotify
  /** Queue worker groups, run by the administrator's process manager (WorkerGroup). */
  workers: WorkerGroup[]
  source_label: string
  docroot_path: string
  current_path: string
}

/** One group of `php artisan queue:work` processes (plugin/src/WorkerGroup.php). */
export interface WorkerGroup {
  name: string
  enabled: boolean
  /** '' = the app's default connection. */
  connection: string
  /** Comma-separated; '' = the connection's default queue. */
  queues: string
  processes: number
  tries: number
  timeout: number
  sleep: number
  max_time: number
  memory: number
  backoff: number
}

export type WorkerNumber = 'processes' | 'tries' | 'timeout' | 'sleep' | 'max_time' | 'memory' | 'backoff'

/** 'pending': saved, not yet picked up; 'off': the administrator turned workers off. */
export type WorkerState =
  | 'running' | 'starting' | 'restarting' | 'stopping' | 'stopped' | 'failed' | 'unknown'
  | 'not_started' | 'disabled' | 'pending' | 'off'

export interface WorkerGroupStatus {
  name: string
  enabled: boolean
  connection: string
  queues: string
  processes: number
  state: WorkerState
  running: number
  since: number | null
  restarts: number | null
  reason: string | null
  /** The last lines of ~/.laravel-github-deploy/workers/<site>-<group>.log. */
  log: string[]
}

export interface WorkersStatus {
  backend: 'off' | 'systemd' | 'supervisor'
  backend_label: string
  /** Saved settings the server has not applied yet (within a minute). */
  pending: boolean
  synced_at: number | null
  updated_at: number | null
  error: string | null
  groups: WorkerGroupStatus[]
}

/** A commit or release on GitHub (GitHub::commitTarget / releaseTarget). */
export interface Target {
  id: string
  type: 'commit' | 'release'
  ref: string
  sha: string | null
  label: string
  message: string
  author: string
  url: string | null
  date: number | null
  prerelease: boolean
}

/**
 * One deployment or rollback in a site's history. Entries come from state files written by
 * different code paths (and versions), so everything but id, status and started_at may be
 * missing; the UI must cope.
 */
export interface HistoryEntry {
  id: string
  type: 'deploy' | 'rollback'
  release: string | null
  trigger?: 'auto' | 'manual'
  environment?: Environment
  target_id?: string
  ref?: string
  label: string
  sha?: string | null
  message?: string
  author?: string
  url?: string | null
  status: DeployStatus
  activated: boolean
  error: string | null
  started_at: number
  finished_at: number | null
}

export interface QueuedAction {
  action: 'deploy' | 'deploy_ref' | 'rollback'
  ref?: string
  release?: string
  message?: string
  requested_at: number
}

export interface DocrootResult {
  ok: boolean
  message: string
  checked_at: number
}

export interface SiteStatus {
  site: Site
  current_id: string | null
  current: HistoryEntry | null
  last: HistoryEntry | null
  remote: Target | null
  queued: QueuedAction | null
  running: { id: string; started_at: number } | null
  /** The Artisan command running now; queued actions wait for it. */
  command: { id: string; command: string } | null
  update_available: boolean
  docroot: DocrootResult | null
  last_poll: number | null
  poll_error: string | null
}

export interface ReleaseOnDisk {
  id: string
  entry: HistoryEntry | null
  current: boolean
  can_activate: boolean
}

export interface SiteDetail extends SiteStatus {
  history: HistoryEntry[]
  releases: ReleaseOnDisk[]
  poll_interval: number
  deploy_timeout: number
  env_shared: boolean
  env_exists: boolean
  has_token: boolean
  /** The last message to the site's current Slack webhook failed. */
  slack_error: { message: string; at: number } | null
  docroot_rule: DocrootRule | null
  /** Null when the administrator has turned workers off and the site has none. */
  workers: WorkersStatus | null
}

/** Custom HTTPD Configurations lines that set the document root (Docroot::httpdRule). */
export interface DocrootRule {
  /** The DirectAdmin domain whose configuration takes the lines. */
  domain: string
  /** The subdomain label when the site is on a subdomain of that domain. */
  sub: string | null
  snippet: string
}

export interface Overview {
  sites: SiteStatus[]
  has_token: boolean
  poll_interval: number
}

export interface Option {
  key: string
  label: string
}

export interface SiteFormData {
  site: Site
  is_new: boolean
  domains: string[]
  php_versions: Option[]
  max_keep: number
  max_shared: number
  /** The site has a live release, which links to the current shared directory: it can no longer change. */
  shared_dir_locked: boolean
  site_token: string | null
  has_default_token: boolean
  /** The site's own Slack webhook, masked. */
  slack_webhook: string | null
  has_default_slack: boolean
  home: string
  default_script: string
  /** The saved script is an earlier default, unchanged (it lacks the Node.js check). */
  outdated_script: boolean
  node: NodeStatus
  workers: {
    backend: 'off' | 'systemd' | 'supervisor'
    /** Worker processes the account may run, all sites together. */
    max_processes: number
    /** Processes of enabled groups on the account's other sites. */
    used_elsewhere: number
    max_groups: number
    defaults: WorkerGroup
    limits: Record<WorkerNumber, { min: number; max: number }>
  }
}

/** Node.js and npm as a deploy script finds them on the PATH it starts with. */
export interface NodeStatus {
  /** `supported`: at least `min_major` (false when node does not report its version). */
  node: { path: string; version: string | null; supported: boolean } | null
  npm: { path: string; version: string | null } | null
  path: string
  /**
   * A version manager installed for the account (nvm, Volta, fnm): what was found, and a command
   * to run once over SSH (`ssh`) or a line to add to the deploy script.
   */
  hint: { text: string; line: string; ssh: boolean } | null
  /** Oldest Node.js major version $REQUIRE_NODE() accepts. */
  min_major: number
  /** The administrator's override (comes first on PATH); `usable`: the Node.js file can be run. */
  admin: { node: string | null; npm: string | null; usable: boolean }
}

export interface RepoCheck {
  check: {
    repo: string
    private: boolean
    default_branch: string | null
    branch_head: Target | null
    latest_release?: Target | null
  }
  message: string
}

export interface Refs {
  site: Site
  kind: 'release' | 'prerelease' | 'commit'
  items: Target[]
  current_target: string | null
}

export interface EnvFile {
  site: Site
  path: string
  content: string
  exists: boolean
  valid_utf8: boolean
  shared: boolean
  /** The site has a live release with an artisan file, so the config cache can be refreshed. */
  live: boolean
  max_bytes: number
}

/** A piece of a growing log file (UserApi::tailChunk). */
export interface TailChunk {
  chunk: string
  /** Where the next request continues. */
  offset: number
  /** More was appended than one answer carries; ask again right away. */
  more: boolean
  /** The first answer starts somewhere in the file, not at its beginning. */
  truncated: boolean
  /** The file became shorter (truncated or replaced): `chunk` starts over. */
  reset: boolean
  size: number
}

export interface LogChunk extends TailChunk {
  site: Pick<Site, 'id' | 'hostname' | 'environment'>
  entry: HistoryEntry | null
  running: boolean
}

/** A file in the live release's storage/logs. */
export interface AppLogFile {
  name: string
  size: number
  modified_at: number
  readable: boolean
}

export interface AppLogChunk extends TailChunk {
  site: Pick<Site, 'id' | 'hostname' | 'environment'>
  /** storage/logs of the live release, resolved (usually <base>/shared/storage/logs). */
  dir: string
  exists: boolean
  /** Newest first. */
  files: AppLogFile[]
  /** The file this chunk is from; null when there is no readable log file. */
  file: string | null
}

export type CommandStatus = 'running' | 'success' | 'failed' | 'timed_out' | 'stopped'

/** An Artisan command run from the interface. */
export interface CommandEntry {
  id: string
  /** As run, e.g. "php artisan migrate --force". */
  command: string
  destructive: boolean
  status: CommandStatus
  exit_code: number | null
  error: string | null
  /** The release it ran in. */
  release: string | null
  started_at: number
  finished_at: number | null
}

export interface CommandsInfo {
  site: Pick<Site, 'id' | 'hostname' | 'environment'>
  /** The live release has an artisan file. */
  available: boolean
  /** Where commands run: the live release. */
  cwd: string
  deploying: boolean
  /** Id of the running command. */
  running: string | null
  /** Newest first. */
  history: CommandEntry[]
  /** Minutes before a command is stopped. */
  timeout: number
  shortcuts: string[]
  destructive: string[]
  blocked: string[]
}

export interface CommandLogChunk extends TailChunk {
  site: Pick<Site, 'id' | 'hostname' | 'environment'>
  entry: CommandEntry
  running: boolean
}

/** The global Slack webhook (masked) and the DirectAdmin address its messages link to. */
export interface SlackSettings {
  webhook: string | null
  panel_url: string | null
}

export interface UserSettings {
  slack: SlackSettings
  token: string | null
  has_token: boolean
  server: { poll_interval: number; deploy_timeout: number; max_keep_releases: number }
  php_versions: Option[]
  composer: string | null
}

export interface Message {
  message: string
}

// ------------------------------------------------------------------ admin

export interface AdminSiteStatus {
  id: string
  hostname: string
  environment: Environment
  repo: string
  source: string
  auto_deploy: boolean
  current_release: string | null
  current_label: string | null
  current_sha: string | null
  last_status: DeployStatus | null
  last_at: number | null
  last_error: string | null
  last_poll: number | null
  poll_error: string | null
}

export interface AdminUserStatus {
  user: string
  updated_at: number | null
  error: string | null
  sites: AdminSiteStatus[]
}

export interface AdminSettings {
  poll_interval: number
  keep_releases: number
  max_keep_releases: number
  deploy_timeout: number
  reload_fpm: boolean
  max_parallel: number
  access_policy: string
  /** Node.js for deploy scripts; '' = from PATH. */
  node_path: string
  /** npm for deploy scripts; '' = next to node_path, else from PATH. */
  npm_path: string
  /** What runs users' queue workers. */
  workers_backend: 'off' | 'systemd' | 'supervisor'
  /** Queue worker processes per account, all sites together. */
  max_worker_processes: number
}

/** Queue workers as root last saw them (data/status/_workers.json). */
export interface AdminWorkers {
  backend: AdminSettings['workers_backend']
  /** The process manager the workers run under now; differs while switching. */
  applied_backend: string | null
  updated_at: number | null
  error: string | null
  running: number
  processes: number
  failed: number
  users: Record<string, { sites: Record<string, { running: number; processes: number; failed: number }> }>
}

export interface AccessOverride {
  user: string
  value: 'allow' | 'deny'
}

export interface AdminOverview {
  users: AdminUserStatus[]
  dispatcher: { last_run?: number; eligible_users?: number; [k: string]: unknown } | null
  cron_stale_after: number
  /** Optional rows (Node.js, npm) are a warning when not ok, not a problem. */
  diagnostics: { label: string; value: string; ok: boolean; optional: boolean }[]
  writable: boolean
  /** Account DirectAdmin runs admin pages as (the logged-in admin). */
  identity: string
  /** Account that owns the data directory: the main admin account after install.sh. */
  data_owner: string | null
  /** How to make an unwritable data directory writable: run install.sh, or log in as data_owner. */
  permission_fix: 'install' | 'main_admin' | null
  /** Whether this account can read the status files root writes for the overview. */
  status_readable: boolean
  install_command: string
  version: string
  /** Oldest Node.js major version deploy scripts accept. */
  node_min_major: number
  settings: AdminSettings
  policies: Option[]
  overrides: AccessOverride[]
  /** `problem`: why it cannot be used on this server (null when it can). */
  worker_backends: { key: AdminSettings['workers_backend']; label: string; problem: string | null }[]
  workers: AdminWorkers | null
}
