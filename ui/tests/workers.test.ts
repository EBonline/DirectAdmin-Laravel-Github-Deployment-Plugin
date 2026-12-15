import { describe, expect, it } from 'vitest'
import { workerStateInfo } from '../src/utils/format'
import { splitQueues, workerGroupErrors } from '../src/utils/validate'

// Mirrors plugin/src/WorkerGroup.php; the server checks again.
const LIMITS = {
  processes: { min: 1, max: 32 },
  tries: { min: 0, max: 100 },
  timeout: { min: 0, max: 86400 },
  sleep: { min: 0, max: 60 },
  max_time: { min: 0, max: 86400 },
  memory: { min: 32, max: 4096 },
  backoff: { min: 0, max: 3600 },
}
const group = { name: 'default', enabled: true, connection: '', queues: '', processes: 1, tries: 3, timeout: 60, sleep: 3, max_time: 3600, memory: 128, backoff: 0 }

describe('worker groups', () => {
  it('accepts the defaults', () => {
    expect(workerGroupErrors(group, LIMITS)).toEqual({})
  })

  it('splits queues on commas and whitespace, without duplicates', () => {
    expect(splitQueues(' high, default\nhigh ')).toEqual(['high', 'default'])
  })

  it('refuses what cannot go into a worker command line', () => {
    expect(workerGroupErrors({ ...group, queues: 'default;rm' }, LIMITS)).toHaveProperty('queues')
    expect(workerGroupErrors({ ...group, queues: 'a%h' }, LIMITS)).toHaveProperty('queues')
    expect(workerGroupErrors({ ...group, connection: '$HOME' }, LIMITS)).toHaveProperty('connection')
    expect(workerGroupErrors({ ...group, name: 'a b' }, LIMITS)).toHaveProperty('name')
  })

  it('checks numbers against the limits', () => {
    expect(workerGroupErrors({ ...group, processes: 0 }, LIMITS)).toHaveProperty('processes')
    expect(workerGroupErrors({ ...group, memory: 8 }, LIMITS)).toHaveProperty('memory')
    expect(workerGroupErrors({ ...group, tries: 1.5 }, LIMITS)).toHaveProperty('tries')
    expect(workerGroupErrors({ ...group, sleep: '' as unknown as number }, LIMITS)).toHaveProperty('sleep')
  })

  it('describes states', () => {
    expect(workerStateInfo('running', 2, 2)).toEqual({ label: 'Running 2/2', tone: 'ok', live: false })
    expect(workerStateInfo('failed', 1, 2).tone).toBe('err')
    expect(workerStateInfo('pending', 0, 0).live).toBe(true)
  })
})
