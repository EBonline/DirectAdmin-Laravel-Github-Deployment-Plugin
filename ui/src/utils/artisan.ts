// Mirrors the server's reading of an Artisan command (Artisan::parse() and friends) just far
// enough to know which command was typed, so the page can ask for confirmation first. The
// server decides; this only avoids a round trip.
import type { CommandStatus } from '../api/types'
import type { Tone } from './format'

/** The command name typed (lowercase), without a leading `php artisan`; null for options only or nothing. */
export function artisanName(input: string): string | null {
  const words = input.trim().split(/\s+/).filter((w) => w !== '')
  if (words[0] === 'php' && words[1] === 'artisan') {
    words.splice(0, 2)
  } else if (words[0] === 'artisan') {
    words.splice(0, 1)
  }
  const first = (words[0] ?? '').replace(/^['"]|['"]$/g, '')
  return first === '' || first.startsWith('-') ? null : first.toLowerCase()
}

/** Whether `name` is `full` or an abbreviation Artisan expands to it (`m:f` is migrate:fresh). */
export function abbreviates(name: string, full: string): boolean {
  const a = name.toLowerCase().split(':')
  const b = full.split(':')
  return a.length === b.length && a.every((part, i) => part !== '' && (b[i] ?? '').startsWith(part))
}

/** The command of `list` that `input` runs, if any. */
export function matchCommand(input: string, list: string[]): string | null {
  const name = artisanName(input)
  return name === null ? null : (list.find((full) => abbreviates(name, full)) ?? null)
}

export function commandStatusInfo(status: CommandStatus): { label: string; tone: Tone } {
  switch (status) {
    case 'running':
      return { label: 'Running…', tone: 'run' }
    case 'success':
      return { label: 'Done', tone: 'ok' }
    case 'stopped':
      return { label: 'Stopped', tone: 'muted' }
    case 'timed_out':
      return { label: 'Timed out', tone: 'err' }
    default:
      return { label: 'Failed', tone: 'err' }
  }
}
