// Client-side mirrors of plugin/src/Validate.php and Domains.php, for instant feedback.
// The server always validates again.

/** owner/repo from owner/repo, a GitHub URL or an SSH remote; null if it is not one. */
export function normalizeRepo(input: string): string | null {
  let s = input.trim()
  s = s.replace(/^(?:https?:\/\/)?(?:www\.)?github\.com[/:]/i, '')
  s = s.replace(/^git@github\.com:/i, '')
  s = s.replace(/\/+$/, '').replace(/\.git$/, '')
  if (!/^[A-Za-z0-9][A-Za-z0-9-]{0,38}\/[A-Za-z0-9._-]{1,100}$/.test(s)) {
    return null
  }
  if (s.endsWith('/.') || s.endsWith('/..')) {
    return null
  }
  return s
}

export function isBranch(branch: string): boolean {
  return (
    branch.length > 0 &&
    branch.length <= 200 &&
    /^[A-Za-z0-9._/+-]+$/.test(branch) &&
    !branch.startsWith('-') &&
    !branch.startsWith('/') &&
    !branch.endsWith('/') &&
    !branch.endsWith('.lock') &&
    !branch.includes('..') &&
    !branch.includes('//')
  )
}

export function isSha(sha: string): boolean {
  return /^[0-9a-f]{7,40}$/.test(sha)
}

export function isHostname(host: string): boolean {
  return host.length <= 253 && /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/.test(host)
}

/** Names in the base path that the shared directory may not take (Site::RESERVED_NAMES). */
export const RESERVED_NAMES = ['releases', 'current', 'public_html', 'private_html']

/** A single folder name for the shared paths, or '' for the base path itself. */
export function isSharedDirName(name: string): boolean {
  return (
    name === '' ||
    (name.length <= 100 && /^[A-Za-z0-9._-]+$/.test(name) && name !== '.' && name !== '..' && !RESERVED_NAMES.includes(name))
  )
}

export function isToken(token: string): boolean {
  return /^[A-Za-z0-9_]{20,255}$/.test(token)
}

/** A Slack incoming webhook URL. */
export function isSlackWebhook(url: string): boolean {
  return /^https:\/\/hooks\.slack\.com\/services\/[A-Za-z0-9]{1,50}\/[A-Za-z0-9]{1,50}\/[A-Za-z0-9]{1,100}$/.test(url)
}

export const BAD_SLACK_WEBHOOK = 'Use an incoming webhook URL from Slack, such as https://hooks.slack.com/services/T…/B…/….'

/** The domain that owns `host` (exact match or longest parent), if any. */
export function domainOwner(host: string, domains: string[]): string | null {
  if (domains.includes(host)) {
    return host
  }
  let best: string | null = null
  for (const d of domains) {
    if (host.endsWith(`.${d}`) && (best === null || d.length > best.length)) {
      best = d
    }
  }
  return best
}

/** ~/domains/<domain> for a domain, ~/domains/<parent>/apps/<sub> for a subdomain. */
export function defaultBase(home: string, host: string, domains: string[]): string | null {
  const owner = domainOwner(host, domains)
  if (owner === null) {
    return null
  }
  if (owner === host) {
    return `${home}/domains/${host}`
  }
  return `${home}/domains/${owner}/apps/${host.slice(0, -owner.length - 1)}`
}

/** Byte length of a string as UTF-8 (what the server limits). */
export function utf8Length(s: string): number {
  return new TextEncoder().encode(s).length
}

// Queue worker groups: mirrors of plugin/src/WorkerGroup.php.

export const WORKER_NAME = /^[a-z0-9][a-z0-9-]{0,19}$/
export const QUEUE_CONNECTION = /^[A-Za-z0-9_-]{1,64}$/
export const QUEUE_NAME = /^[A-Za-z0-9_.:-]{1,64}$/
export const MAX_QUEUES = 10

/** Queue names from a comma- or space-separated list, without duplicates. */
export function splitQueues(input: string): string[] {
  return [...new Set(input.split(/[\s,]+/).filter((q) => q !== ''))]
}

/**
 * Errors per field of one worker group (empty when valid). Numbers are checked against the
 * limits the server sends with the form.
 */
export function workerGroupErrors(
  g: {
    name: string
    connection: string
    queues: string
    [key: string]: unknown
  },
  limits: Record<string, { min: number; max: number }>,
): Record<string, string> {
  const errors: Record<string, string> = {}
  if (!WORKER_NAME.test(g.name.trim().toLowerCase())) {
    errors.name = 'Use 1–20 lowercase letters, digits and dashes, for example default.'
  }
  const connection = g.connection.trim()
  if (connection !== '' && !QUEUE_CONNECTION.test(connection)) {
    errors.connection = 'Use the name of a connection in config/queue.php, such as redis or database, or leave it empty for the default.'
  }
  const queues = splitQueues(g.queues)
  const bad = queues.find((q) => !QUEUE_NAME.test(q))
  if (bad !== undefined) {
    errors.queues = `Invalid queue name: ${bad}. Use letters, digits and . _ : -`
  } else if (queues.length > MAX_QUEUES) {
    errors.queues = `At most ${MAX_QUEUES} queues.`
  }
  for (const [key, { min, max }] of Object.entries(limits)) {
    const v = g[key]
    if (typeof v !== 'number' || !Number.isInteger(v) || v < min || v > max) {
      errors[key] = `Choose a number between ${min} and ${max}.`
    }
  }
  return errors
}
