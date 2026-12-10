import { describe, expect, it } from 'vitest'
import { abbreviates, artisanName, matchCommand } from '../src/utils/artisan'

const DESTRUCTIVE = ['migrate:fresh', 'migrate:reset', 'db:wipe']

describe('artisan', () => {
  it('finds the command name that was typed', () => {
    expect(artisanName('php artisan migrate --force')).toBe('migrate')
    expect(artisanName('artisan Cache:Clear')).toBe('cache:clear')
    expect(artisanName('  about ')).toBe('about')
    expect(artisanName('--version')).toBeNull()
    expect(artisanName('')).toBeNull()
  })

  it('knows the abbreviations Artisan accepts', () => {
    expect(abbreviates('m:f', 'migrate:fresh')).toBe(true)
    expect(abbreviates('tink', 'tinker')).toBe(true)
    expect(abbreviates('migrate', 'migrate:fresh')).toBe(false)
    expect(abbreviates('migrate:status', 'migrate:fresh')).toBe(false)
    expect(abbreviates('m:', 'migrate:fresh')).toBe(false)
  })

  it('matches typed input against a list of commands', () => {
    expect(matchCommand('php artisan migrate:fresh --seed', DESTRUCTIVE)).toBe('migrate:fresh')
    expect(matchCommand('db:w', DESTRUCTIVE)).toBe('db:wipe')
    expect(matchCommand('migrate --force', DESTRUCTIVE)).toBeNull()
  })
})
