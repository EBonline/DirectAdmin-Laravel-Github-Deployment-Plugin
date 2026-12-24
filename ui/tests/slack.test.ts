import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SettingsPage from '../src/user/pages/SettingsPage.vue'
import { isSlackWebhook } from '../src/utils/validate'

const get = vi.fn()
const post = vi.fn()
vi.mock('../src/services', () => ({ api: () => ({ get, post }) }))

const settings = (slack: { webhook: string | null; panel_url: string | null }) => ({
  token: null,
  has_token: false,
  slack,
  server: { poll_interval: 5, deploy_timeout: 15, max_keep_releases: 20 },
  php_versions: [],
  composer: null,
})

// Mirrors Validate::slackWebhook(); the server checks again.
describe('Slack webhook', () => {
  it('accepts incoming webhooks on Slack only', () => {
    expect(isSlackWebhook('https://hooks.slack.com/services/T000/B000/abcDEF123')).toBe(true)
    for (const bad of ['', 'http://hooks.slack.com/services/T0/B0/x', 'https://hooks.slack.com.evil.test/services/T0/B0/x', 'https://hooks.slack.com/services/T0/B0']) {
      expect(isSlackWebhook(bad), bad).toBe(false)
    }
  })
})

describe('Slack settings', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
  })

  it("suggests the browser's address and saves it with the webhook", async () => {
    get.mockResolvedValue(settings({ webhook: null, panel_url: null }))
    const w = mount(SettingsPage)
    await flushPromises()
    expect((w.get('#gd-panel').element as HTMLInputElement).value).toBe(window.location.origin)
    expect(w.text()).not.toContain('Send test message')

    const form = w.findAll('form')[1]!
    await form.trigger('submit')
    await flushPromises()
    expect(post).not.toHaveBeenCalled()
    expect(form.text()).toContain('Paste your Slack webhook URL first.')

    post.mockResolvedValue({ message: 'Saved', slack: { webhook: 'masked', panel_url: 'https://da.test:2222' } })
    get.mockResolvedValue(settings({ webhook: 'masked', panel_url: 'https://da.test:2222' }))
    await w.get('#gd-slack').setValue('https://hooks.slack.com/services/T0/B0/x')
    await form.trigger('submit')
    await flushPromises()
    expect(post).toHaveBeenCalledWith('save_slack', { webhook: 'https://hooks.slack.com/services/T0/B0/x', panel_url: window.location.origin })
    expect((w.get('#gd-slack').element as HTMLInputElement).value).toBe('')
    expect(w.text()).toContain('Send test message')
  })

  it('keeps an address that was left empty on purpose', async () => {
    get.mockResolvedValue(settings({ webhook: 'masked', panel_url: null }))
    const w = mount(SettingsPage)
    await flushPromises()
    expect((w.get('#gd-panel').element as HTMLInputElement).value).toBe('')
  })
})
