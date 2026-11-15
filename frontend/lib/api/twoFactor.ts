import { http } from './http'

export const TwoFactorApi = {
  setup: () =>
    http.post('/auth/2fa/setup', {}),

  enable: (code: string) =>
    http.post('/auth/2fa/enable', { code }),

  status: () =>
    http.get('/auth/2fa/status'),

  verify: (challengeToken: string, code: string) =>
    http.post('/auth/2fa/verify', { challenge_token: challengeToken, code }),

  recovery: (challengeToken: string, recoveryCode: string) =>
    http.post('/auth/2fa/recovery', { challenge_token: challengeToken, recovery_code: recoveryCode }),

  disable: (password: string, code: string, type: 'totp' | 'recovery_code' = 'totp') =>
    http.post('/auth/2fa/disable', { password, code, type }),

  regenerateRecoveryCodes: (password: string, code: string) =>
    http.post('/auth/2fa/recovery-codes/regenerate', { password, code }),

  challenge: (code: string) =>
    http.post('/auth/2fa/challenge', { code }),
}
