import fs from 'fs'
import path from 'path'
import type { AxiosAdapter } from 'axios'
import { psHttp } from '@/lib/privateSend/client'

describe('psHttp', () => {
  it('uses credentials and has no response interceptor that navigates', () => {
    expect(psHttp.defaults.withCredentials).toBe(true)
    const src = fs.readFileSync(path.resolve(__dirname, '..', '..', 'lib/privateSend/client.ts'), 'utf8')
    expect(src).not.toMatch(/interceptors\.response|\/maintenance|location\.href/)
  })

  it('rejects a 503 with the response intact and does not redirect', async () => {
    const adapter: AxiosAdapter = (config) =>
      Promise.reject({ config, response: { status: 503, data: { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE' } } })
    const before = window.location.href
    await expect(psHttp.get('/private-send/assets', { adapter })).rejects.toMatchObject({ response: { status: 503 } })
    expect(window.location.href).toBe(before)
  })
})
